# SPDX-FileCopyrightText: 2026 Thomas Vincent
# SPDX-License-Identifier: GPL-2.0-or-later
"""Exercise REST authentication through a running, disposable Cacti web installation."""

import argparse
import base64
import http.cookiejar
import json
import os
import secrets
import subprocess
from html.parser import HTMLParser
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import (
    HTTPCookieProcessor, HTTPRedirectHandler, ProxyHandler, Request, build_opener,
)


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


class Fields(HTMLParser):
    def __init__(self, body):
        super().__init__()
        self.values = {}
        self.feed(body.decode())

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == "input" and attrs.get("name") and "value" in attrs:
            self.values[attrs["name"]] = attrs["value"]


def request(client, url, method="GET", data=None, headers=None):
    req = Request(url, data=data, headers=headers or {}, method=method)
    try:
        response = client.open(req, timeout=20)
    except HTTPError as error:
        response = error
    with response:
        return response.status, response.headers, response.read()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--base-url", required=True, help="Loopback Cacti installation URL, including its mount path")
    parser.add_argument("--user", required=True, help="Disposable local Cacti user with site creation and REST token page access")
    parser.add_argument("--password-file", type=Path, required=True, help="File containing the disposable user's password")
    args = parser.parse_args()
    base = args.base_url.rstrip("/")
    parsed = urlsplit(base)
    if parsed.scheme not in {"http", "https"} or parsed.hostname not in {"localhost", "127.0.0.1", "::1"}:
        parser.error("Use a disposable loopback Cacti instance")
    if not os.environ.get("CACTI_PATH"):
        parser.error("Set CACTI_PATH to the same installation served by --base-url")
    password = args.password_file.read_text().strip()
    run = "rest-e2e-" + secrets.token_hex(8)
    fixture_script = Path(__file__).with_name("http_auth_fixture.php")
    machine = build_opener(ProxyHandler({}), NoRedirect())
    browser = build_opener(ProxyHandler({}), NoRedirect(), HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def fixture(action):
        proc = subprocess.run(
            ["php", str(fixture_script), action, args.user, run],
            check=True, stdout=subprocess.PIPE, text=True,
        )
        return json.loads(proc.stdout) if action != "cleanup" else None

    def check(name, client, headers, expected):
        site = run + "-" + name
        status, response_headers, body = request(
            client, base + "/plugins/rest/api.php/v1/sites", "POST",
            json.dumps({"display_name": site}).encode(),
            {"Content-Type": "application/json", **headers},
        )
        if status != expected:
            raise RuntimeError(f"{name}: expected HTTP {expected}, received {status}")
        if client is machine and response_headers.get("Set-Cookie") is not None:
            raise RuntimeError(f"{name}: machine response set a cookie")
        if expected == 201 and json.loads(body).get("display_name") != site:
            raise RuntimeError(f"{name}: site representation did not match the request")
        print(f"PASS {name}: HTTP {status}")

    try:
        tokens = fixture("create")
        for state, expected in [("valid", 201), ("expired", 401), ("revoked", 401)]:
            check(state, machine, {"Authorization": "Bearer " + tokens[state]}, expected)
        _, _, form = request(browser, base + "/index.php")
        login = {"action": "login", "login_username": args.user, "login_password": password,
                 "__csrf_magic": Fields(form).values["__csrf_magic"]}
        status, _, _ = request(browser, base + "/index.php", "POST", urlencode(login).encode(),
                               {"Content-Type": "application/x-www-form-urlencoded"})
        if status not in {200, 302}:
            raise RuntimeError(f"Cacti login returned HTTP {status}")
        _, _, form = request(browser, base + "/plugins/rest/api_tokens.php")
        fields = Fields(form).values
        native = {"X-Cacti-CSRF-Token": fields["__csrf_magic"]}
        rest = {"X-CSRF-Token": fields["api_csrf_token"]}
        basic = {"Authorization": "Basic " + base64.b64encode(f"{args.user}:{password}".encode()).decode()}
        check("browser", browser, {**native, **rest}, 201)
        check("browser-server-auth", browser, {**native, **rest, **basic}, 201)
        check("browser-server-auth-missing-rest", browser, {**native, **basic}, 403)
        check("mixed", browser, {**native, **rest, "Authorization": "Bearer " + tokens["valid"]}, 400)
        check("browser-missing-rest", browser, native, 403)
        check("browser-missing-native", browser, rest, 302)
        expected_sites = {f"{run}-{name}" for name in ["valid", "browser", "browser-server-auth"]}
        if {row["name"] for row in fixture("sites")} != expected_sites:
            raise RuntimeError("Unexpected persisted sites for the test run")
        print("PASS persisted sites match the three accepted HTTP writes")
    finally:
        fixture("cleanup")


if __name__ == "__main__":
    main()
