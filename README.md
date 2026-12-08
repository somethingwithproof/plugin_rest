# plugin_rest

`plugin_rest` is a Google API Design Guide (AIP) compliant REST API plugin for Cacti 1.2 that exposes Cacti resources under `/plugins/rest/api.php/v1/` (or `/api/v1/` with web server rewrites) while maintaining zero runtime Composer dependencies and strict standalone plugin independence.

## Why this plugin exists

Cacti 1.2 ships a web console and CLI scripts, but automation tools such as Terraform providers, CI pipelines, and inventory sync jobs need a typed HTTP interface with predictable pagination, filtering, concurrency control, and scoped credentials. `plugin_rest` adds a resource-oriented HTTP/JSON API that honors Cacti's existing RBAC realms and per-object device, graph, and tree policies without modifying core Cacti files.

## Key capabilities

- **Google AIP v1 contract:** Implements AIP-121 and AIP-122 resource names, AIP-131 through AIP-136 standard and custom methods (`:enable`, `:disable`, `:reindex`, `:poll`, `:render`, `:cancel`, `:revoke`), AIP-151 Long-Running Operations, AIP-154 strong ETags with `If-Match`, AIP-155 `request_id` / `Idempotency-Key` replay protection, AIP-158 HMAC-signed cursor pagination (`page_size` 1 to 1000, default 50), AIP-160 recursive-descent filtering compiled to allowlisted prepared SQL parameters, AIP-161 `update_mask` and `read_mask` field masks, and AIP-193 `google.rpc.Status` error envelopes.
- **Application Passwords authentication:** Issues per-user revocable bearer tokens (`cacti_pat_<8-hex-prefix>_<48-hex-secret>`) inspired by WordPress Application Passwords. Tokens are stored as SHA-256 digests, verified with `hash_equals()`, bound to the owner's Cacti RBAC realms, and restricted by optional scopes (`read`, `write`, `admin`), expiration timestamps, and IPv4/IPv6 CIDR allowlists.
- **Composable authorization:** Uses a Drupal-inspired tri-state `AccessResult` (`allowed`, `forbidden`, `neutral`) where explicit denial always dominates, combining token scopes, Cacti realm permissions, and Cacti per-object ACLs (`policy_hosts`, `policy_graphs`, `policy_trees`, and `user_auth_perms`).
- **Live OpenAPI 3.1 discovery:** Serves `/v1/openapi.json` dynamically describing all core endpoints and any sibling plugin collections registered through `api_register_resources`.
- **Decoupled plugin ecosystem hooks:** Zero hard PHP imports of sibling plugins. Sibling plugins optionally register collections via plain PHP array descriptors (`api_register_resources`), while `plugin_rest` registers `casc_register_providers` (`slug: api`, declarative config only), `doctor_register_checks`, `doctor_register_debug_info` (redacted diagnostic snapshot with zero tokens or hashes), and `abilities_register` (read-only `rest-*` tools), alongside static `schema/api.schema.yaml` separating Config from State.
- **Self-graphing Cacti telemetry:** Ships a PHP 8.0-parseable Cacti script-server entry point (`scripts/ss_api_stats.php`) backed by `lib/Metrics/ApiMetricsCollector.php` emitting `active_tokens`, `revoked_tokens`, `operations_pending`, `operations_running`, `operations_failed`, `idempotency_keys`, `rate_limit_buckets`, and `registered_collections` in Cacti `field:value` format (or `field:U` on database/runtime failure).
- **Console UI and CLI:** Provides 3-tier RBAC Console pages (`api_view.php`, `api_tokens.php`, `api_admin.php`) and `cli/api.php` for token lifecycle management, OpenAPI export, operations listing, and health checks.


### Read-only MCP tools

REST v0.1.0 implements 38 HTTP operations across 29 paths, including OpenAPI
discovery. With the MCP plugin enabled, administrators can expose 23 read-only
tools through **Management > MCP > Abilities**. MCP clients use their MCP personal
token. Direct REST clients use a REST application password or an authenticated
Cacti session. The caller's Cacti realms and object permissions apply to both.

- Use `rest-list-*` and `rest-get-*` to read all nine core collections. List calls accept `page_size`, `page_token`, `filter`, `order_by`, and `read_mask`. Pass the resource ID as a string for a single read.
- Use `rest-list-graphs` with a numeric `device` ID to find its graphs. Call `rest-render-graph` with the graph ID and `format` to retrieve the PNG or SVG in `imageData`.
- Use `rest-get-status` to discover extension collections and `rest-get-openapi` to list documented paths. The `rest-list-extensions` and `rest-get-extension` tools take a collection name and return each provider record in `resourceJson`.

Site and device changes, poll and reindex requests, and token management use REST.
MCP clients can inspect the resulting operation or their own token metadata. When
upgrading from the earlier API plugin, switch clients to the new tool IDs and
expose the tools you need. All new REST tool IDs start hidden.

### Device operations and graph images

`POST /v1/devices/{id}:poll` makes the device's poller items due on its assigned collector. Poll the returned operation name with `GET /v1/operations/{id}`. Success means Cacti recorded a subsequent successful device availability check. Individual data source values can still be unknown. `:reindex` runs each assigned data query and reports the number completed. A disabled device, missing poller items, missing queries or an unsuccessful query produces an operation error.

The plugin starts `cli/device-operations.php` after each poller cycle. You can run the same command manually on the assigned collector. The worker checks the originating account and token again before starting. A queued request can be cancelled. Once claimed, it runs to completion or returns an error. Requests expire after one hour when a worker next checks them. An interrupted reindex reports an uncertain outcome and requires a fresh request to run again.

`POST /v1/graphs/{id}:render` returns image metadata and a browser URL. Send `{"format":"svg","includeImage":true}` to receive base64-encoded image bytes in `imageData` using the caller's REST credentials. The supported formats are `png` and `svg`. Inline images are limited to 700 KiB before encoding. The nested device-graph route accepts the same options.

## Architecture

```mermaid
flowchart LR
    Client["HTTP Client / CLI"] --> Front["api.php -> Http\\Router"]
    Front --> Auth["Auth\\TokenService / Session + CSRF"]
    Auth --> Rate["Auth\\RateLimiter (429 + Retry-After)"]
    Rate --> Idem["Aip\\IdempotencyStore (AIP-155)"]
    Idem --> Res["Core Resources (sites, pollers, devices, graphs, dataSources, trees, plugins, operations, tokens)"]
    Idem --> Ext["Extension\\ResourceRegistry (api_register_resources)"]
    Idem --> Spec["OpenApi\\OpenApiGenerator (/v1/openapi.json)"]
    Res --> Repo["Repository\\CactiApiRepository (Prepared SQL)"]
    Res --> LRO["Aip\\OperationManager (plugin_api_operations)"]
```

### Core collections

| Resource Name | Collection Path | Standard Methods | Custom Methods (AIP-136) |
| --- | --- | --- | --- |
| `sites/{site}` | `/v1/sites` | `List`, `Get`, `Create`, `Update`, `Delete` | |
| `pollers/{poller}` | `/v1/pollers` | `List`, `Get` | |
| `devices/{device}` | `/v1/devices` | `List`, `Get`, `Create`, `Update`, `Delete` | `:enable`, `:disable`, `:reindex`, `:poll` |
| `devices/{device}/graphs/{graph}` | `/v1/devices/{device}/graphs` | `List`, `Get` | `:render` |
| `graphs/{graph}` | `/v1/graphs` | `List`, `Get` | `:render` |
| `dataSources/{data_source}` | `/v1/dataSources` | `List`, `Get` | |
| `trees/{tree}` | `/v1/trees` | `List`, `Get` | |
| `plugins/{plugin}` | `/v1/plugins` | `List`, `Get` | |
| `operations/{operation}` | `/v1/operations` | `List`, `Get`, `Delete` | `:cancel` |
| `tokens/{token}` | `/v1/tokens` | `List`, `Get`, `Create`, `Delete` | `:revoke` |

### Config vs State boundary

Static configuration schema lives in `schema/api.schema.yaml`. Declarative configuration stored in Cacti's `settings` table (`api_enabled`, `api_rate_limit_per_min`, `api_default_token_ttl_days`, `api_cors_origins`, `api_cors_allow_credentials`, `api_require_tls`, `api_max_body_bytes`, `api_enable_yaml_negotiation`, `api_uninstall_keep_tables`) is exportable via CasC. Runtime state tables (`plugin_api_tokens`, `plugin_api_operations`, `plugin_api_idempotency`, `plugin_api_rate_limits`) are never exported.

## Installation and Quick Start

For a new installation, use the steps below. To upgrade an existing installation in
`plugins/api`, take Cacti into maintenance, back up the database, and replace
the old plugin directory with this distribution at `plugins/rest` on each collector.
Leave the plugin registered. Before reopening Cacti, run
`php plugins/rest/cli/migrate-directory.php` on the primary poller. The command
updates Cacti's existing plugin registration, hooks, realms and table ownership
in one transaction, preserving realm IDs, token data and configuration. It is
safe to retry. Cacti replicates plugin configuration to online collectors. After an offline collector reconnects, rerun the command on the primary and verify its registration, hooks and realms. The primary owns the plugin table-change records. Avoid installing or uninstalling a second copy during the move.
For clients using the old URL, configure an internal web-server rewrite from
`/plugins/api/api.php/<path>` to `/plugins/rest/api.php/<path>`, preserving the
method, query string, body and Authorization header. Update cron entries and custom Cacti Data Input Methods that call the plugin CLI or `scripts/ss_api_stats.php`. Update any existing
`/api/v1/` rewrites to point at the new front controller.

1. Download [rest.tar.gz](https://github.com/somethingwithproof/plugin_rest/releases/download/v0.1.0/rest.tar.gz) and [SHA256SUMS](https://github.com/somethingwithproof/plugin_rest/releases/download/v0.1.0/SHA256SUMS) from the [v0.1.0 release](https://github.com/somethingwithproof/plugin_rest/releases/tag/v0.1.0) into the same directory. From that directory, verify the checksum and extract the plugin into your Cacti installation.

   ```bash
   sha256sum -c SHA256SUMS && tar -xzf rest.tar.gz -C /path/to/cacti/plugins
   ```

   The archive creates `plugins/rest/`. Run the remaining commands from the Cacti root.

2. Install and enable the plugin via Cacti CLI or Console:

```bash
php cli/plugin_manage.php --plugin=rest --install --enable
```

3. Issue a scoped Application Password via CLI (secret is displayed once):

```bash
php plugins/rest/cli/api.php token-create --user-id=1 --name="automation" --scopes=read,write --ttl-days=90
```

4. Query the API:

```bash
curl -sS \
  -H "Authorization: Bearer cacti_pat_<prefix>_<secret>" \
  "https://cacti.example.com/plugins/rest/api.php/v1/devices?filter=status%20%3D%203&page_size=25"
```

5. Perform an idempotent create and optimistic-concurrency partial update. An overlapping request with the same key can return HTTP 409 while the first request runs. Retry with the same key to retrieve its recorded result. If a worker exits before recording a result, check the resource before issuing a new key.

```bash
curl -sS -X POST \
  -H "Authorization: Bearer cacti_pat_<prefix>_<secret>" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: 550e8400-e29b-41d4-a716-446655440000" \
  -d '{"display_name":"West DC","city":"Seattle","country":"US"}' \
  "https://cacti.example.com/plugins/rest/api.php/v1/sites"

curl -sS -X PATCH \
  -H "Authorization: Bearer cacti_pat_<prefix>_<secret>" \
  -H "Content-Type: application/json" \
  -H 'If-Match: "<etag-from-get>"' \
  -d '{"city":"Bellevue"}' \
  "https://cacti.example.com/plugins/rest/api.php/v1/sites/2?update_mask=city"
```

## Registering sibling plugin resources

Sibling plugins expose collections through the `api_register_resources` Cacti hook using plain PHP arrays and callables with no PHP imports from `plugin_rest`:

```php
function myplugin_api_register_resources(array $registrar): array {
	$registrar[] = [
		'plugin'         => 'myplugin',
		'collection'     => 'mypluginWidgets',
		'singleton'      => 'mypluginWidget',
		'realm_read'     => 'myplugin_view.php',
		'realm_write'    => 'myplugin_admin.php',
		'filter_fields'  => ['id', 'label'],
		'order_fields'   => ['id', 'label'],
		'mutable_fields' => ['label'],
		'handlers'       => [
			'list' => 'myplugin_api_list_widgets',
			'get'  => 'myplugin_api_get_widget',
		],
	];

	return $registrar;
}
```

## Security model

- **Secrets at rest:** Only SHA-256 digests of Application Passwords are stored in `plugin_api_tokens`. Plaintext secrets are emitted once at creation and never logged or exported. Poller DB credentials and SNMP credentials are excluded from API serializers.
- **Injection defense:** AIP-160 filters and AIP-132 `order_by` clauses are parsed by recursive descent and compiled exclusively against per-resource allowlisted column identifiers with bound SQL parameters.
- **Mass-assignment defense:** `PATCH` requests require an explicit `update_mask` validated against mutable allowlists; fields outside the mask are discarded and immutable fields fail with `400 INVALID_ARGUMENT`.
- **Transport and browser headers:** Every response emits `X-Content-Type-Options: nosniff`, `Cache-Control: no-store`, and `X-Frame-Options: DENY`. Request bodies are bounded (`api_max_body_bytes`, default 1 MiB) and require `application/json`. CORS honors an explicit allowlist and never emits `Access-Control-Allow-Credentials: true` with `*`. Send application passwords on cookie-free requests. Browser writes use the Cacti session cookie and the REST form's `api_csrf_token` value in `X-CSRF-Token`. A browser JSON POST must also send its Cacti form's `__csrf_magic` value in `X-Cacti-CSRF-Token`.
- **Rate limiting:** Fixed-window counters throttle both authenticated principals and repeated failed token attempts by IP, returning `429 RESOURCE_EXHAUSTED`, `Retry-After`, and `X-RateLimit-*` headers.

## Requirements and compatibility

- **Cacti:** 1.2.31 or later in the 1.2.x series.
- **PHP:** 8.2, 8.3, 8.4, or 8.5 at runtime (`setup.php`, `api.php`, Console pages, `include/autoload.php`, `cli/api.php`, and `scripts/ss_api_stats.php` remain PHP 8.0 parseable so older runtimes fail cleanly without parse errors).
- **Runtime dependencies:** None (`ext-json` only).

## Development and testing

```bash
composer install
composer test
CACTI_PATH=/path/to/cacti composer phpstan
```

CI runs PHP 8.0 entry-point lint, unit/security/PHPDoc coverage suites across PHP 8.2 to 8.5 with `pcov` (`clover.xml` enforcing >= 85% line coverage), PHPStan Level 9 against Cacti 1.2.31 symbols, and live MariaDB 11.8 integration tests against Cacti `release/1.2.31` and `1.2.x`.

To exercise bearer and browser authentication, run the opt-in HTTP test against a disposable loopback Cacti installation. Use a local Cacti account with permission to create sites and open the REST token page. The test issues temporary application passwords, signs in through the Cacti login form, checks persisted writes in MariaDB, and cleans up its fixtures.

```bash
CACTI_PATH=/path/to/cacti python3 tests/E2E/http_auth.py \
  --base-url http://localhost/cacti --user test-admin --password-file /path/to/private-password
```

## References

- **Google API Improvement Proposals (AIPs):** AIP-121, AIP-122, AIP-131 to AIP-136, AIP-151, AIP-154, AIP-155, AIP-158, AIP-160, AIP-161, and AIP-193 ([https://google.aip.dev/](https://google.aip.dev/)).
- **Fielding, R. T. (2000):** *Architectural Styles and the Design of Network-based Software Architectures* (Doctoral dissertation, University of California, Irvine). Grounding for resource-oriented representations, uniform interface semantics, and conditional ETag concurrency control.
- **Helland, P. (2012):** "Idempotence Is Not a Medical Condition," *ACM Queue*, 10(4), 30-40. Grounding for AIP-155 deterministic retry replay and non-duplicate mutation guarantees.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
