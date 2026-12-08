<?php
/*
 * SPDX-FileCopyrightText: 2026 Thomas Vincent <thomasvincent@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * This file is part of plugin_rest, a plugin for Cacti.
 * https://github.com/somethingwithproof/plugin_rest
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation; either version 2 of the License, or (at your option)
 * any later version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
 * more details.
 */

/*
 * HTTP Front Controller for /plugins/rest/api.php/v1/... (and web server rewrites
 * from /plugins/rest/v1/... or /api/v1/...). Kept PHP 8.0 parseable so older
 * PHP runtimes return a clean JSON error rather than a parse fatal.
 */

use Somethingwithproof\Api\Aip\ApiException;
use Somethingwithproof\Api\Auth\RateLimiter;
use Somethingwithproof\Api\Auth\TokenService;
use Somethingwithproof\Api\Http\Request;
use Somethingwithproof\Api\Http\Response;
use Somethingwithproof\Api\Repository\CactiApiRepository;

/**
 * Cacti starts its CSRF checker inside global.php, before the REST router runs.
 * Defer its form check only for an authenticated, cookie-free API POST. The
 * router checks the credential again after Cacti's remaining startup hooks.
 */
function rest_bearer_csrf_startup(): void {
	csrf_startup();
	if (isset($_SESSION['sess_user_id'])) {
		rest_transport_error(400, 'INVALID_ARGUMENT', 'Send a bearer token or browser credentials separately.');
	}
	if (!api_boot() || !api_plugin_is_enabled('rest')) {
		rest_transport_error(503, 'UNAVAILABLE', 'The Cacti REST API plugin is unavailable.');
	}

	try {
		$settings = api_settings();
		$request = Request::fromGlobals($settings->maxBodyBytes, $settings->trustedProxies);
		if (!$settings->enabled) {
			throw ApiException::unavailable('The REST API is disabled.');
		}
		if ($settings->requireTls && !$request->isHttps) {
			throw ApiException::failedPrecondition('HTTPS is required for all API requests.');
		}
		$repo = new CactiApiRepository(false);
		$now = time();
		try {
			(new TokenService($repo))->authenticate($request->bearerToken() ?? '', $request->clientIp, $now, false);
		} catch (ApiException $e) {
			(new RateLimiter($repo))->consume('ip:' . $request->clientIp, $settings->rateLimitPerMin, $now);
			throw $e;
		}
	} catch (ApiException $e) {
		Response::fromError($e->errorStatus, $e->headers)->send();
		exit;
	} catch (Throwable $e) {
		rest_transport_error(503, 'UNAVAILABLE', 'Token authentication is unavailable.');
	}
	csrf_conf('defer', true);
	csrf_conf('rewrite', false);
}

/** Respond before bootstrapping Cacti when request credentials conflict. */
function rest_transport_error(int $code, string $status, string $message): void {
	http_response_code($code);
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	header('X-Frame-Options: DENY');
	header('X-Content-Type-Options: nosniff');
	echo json_encode(['error' => ['code' => $code, 'status' => $status, 'message' => $message, 'details' => []]]);
	exit;
}

$guest_account = true;
require_once __DIR__ . '/setup.php';
chdir(dirname(__DIR__, 2));

// Apache can carry Authorization through an internal redirect to the front controller.
if (!isset($_SERVER['HTTP_AUTHORIZATION']) && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
	$_SERVER['HTTP_AUTHORIZATION'] = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
}

// Web-server authentication is ambient. Leave the header available to Cacti
// through bootstrap, then let the REST router authenticate its browser session.
$rest_web_auth = is_string($_SERVER['HTTP_AUTHORIZATION'] ?? null)
	&& preg_match('/^(?:Basic|Digest|Negotiate|NTLM)\s/i', $_SERVER['HTTP_AUTHORIZATION']) === 1;
if (isset($_SERVER['HTTP_AUTHORIZATION']) && !$rest_web_auth) {
	// Cacti's get_basic_auth_username() also recognizes the redirected and HTTP variants.
	$serverCredentials = ['REMOTE_USER', 'PHP_AUTH_USER', 'PHP_AUTH_PW', 'PHP_AUTH_DIGEST',
		'REDIRECT_REMOTE_USER', 'HTTP_PHP_AUTH_USER', 'HTTP_REMOTE_USER', 'HTTP_REDIRECT_REMOTE_USER'];
	if ($_COOKIE !== [] || !empty($_SERVER['HTTP_COOKIE']) || session_id() !== ''
		|| array_intersect_key($_SERVER, array_flip($serverCredentials)) !== []) {
		rest_transport_error(400, 'INVALID_ARGUMENT', 'Send a bearer token or browser credentials separately.');
	}
	header_register_callback(static function (): void {
		header_remove('Set-Cookie');
	});
	if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
		if ($_POST !== [] || $_FILES !== []) {
			rest_transport_error(400, 'INVALID_ARGUMENT', 'API writes accept JSON requests.');
		}
		$GLOBALS['csrf']['startup'] = 'rest_bearer_csrf_startup';
	}
} elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $_POST === []
	&& isset($_SERVER['HTTP_X_CACTI_CSRF_TOKEN']) && is_string($_SERVER['HTTP_X_CACTI_CSRF_TOKEN'])) {
	// JSON does not populate PHP form fields. Submit the caller's native token
	// to the ordinary Cacti check; the router also checks its REST session token.
	$_POST['__csrf_magic'] = $_SERVER['HTTP_X_CACTI_CSRF_TOKEN'];
}

include('./include/global.php');

if ($rest_web_auth) {
	unset($_SERVER['HTTP_AUTHORIZATION']);
}

if (!api_boot() || !api_plugin_is_enabled('rest')) {
	http_response_code(503);
	header('Content-Type: application/json; charset=utf-8');
	header('X-Content-Type-Options: nosniff');
	header('Cache-Control: no-store');
	echo json_encode(array(
		'error' => array(
			'code'    => 503,
			'message' => 'The Cacti REST API plugin is not enabled or requires PHP 8.2+.',
			'status'  => 'UNAVAILABLE',
			'details' => array(),
		),
	));
	exit;
}

$settings = api_settings();

try {
	$request  = \Somethingwithproof\Api\Http\Request::fromGlobals($settings->maxBodyBytes, $settings->trustedProxies);
	$response = api_router()->handle($request);
} catch (\Somethingwithproof\Api\Aip\ApiException $e) {
	$response = \Somethingwithproof\Api\Http\Response::fromError($e->errorStatus, $e->headers);
}

$response->send();
