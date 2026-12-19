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

declare(strict_types=1);

namespace Somethingwithproof\Api\Tests\Unit\Integration;

use Somethingwithproof\Api\Aip\OperationManager;
use Somethingwithproof\Api\Auth\TokenService;
use Somethingwithproof\Api\Cli\CliRunner;
use Somethingwithproof\Api\Extension\ExtensionResourceDescriptor;
use Somethingwithproof\Api\Extension\ResourceRegistry;
use Somethingwithproof\Api\Http\Request;
use Somethingwithproof\Api\Integration\CascProvider;
use Somethingwithproof\Api\Integration\DoctorChecks;
use Somethingwithproof\Api\Integration\McpAbilities;
use Somethingwithproof\Api\Log;
use Somethingwithproof\Api\Pages;
use Somethingwithproof\Api\Repository\InMemoryApiRepository;
use Somethingwithproof\Api\Schema;
use Somethingwithproof\Api\Settings;
use Somethingwithproof\Api\Ui\PagesRenderer;

/**
 * Unit tests for ecosystem integrations (CasC, Doctor, MCP Abilities),
 * CLI commands, Console UI renderer, Settings, Pages, Log, and setup.php helpers.
 */

function wm_test_ecosystem_and_cli_test_assertSchemaClosedAndBounded(array $schema, string $path) {
		$type = is_array($schema['type'] ?? null) ? ($schema['type'][0] ?? null) : ($schema['type'] ?? null);

		if ($type === 'object') {
			expect($schema)->toHaveKey('properties');
			expect($schema['additionalProperties'] ?? null)->toBeFalse();
			$props = is_array($schema['properties']) ? $schema['properties'] : (array) $schema['properties'];

			foreach ((array) ($schema['required'] ?? []) as $req) {
				expect($props)->toHaveKey((string) $req);
			}

			foreach ($props as $k => $prop) {
				if (is_array($prop)) {
					wm_test_ecosystem_and_cli_test_assertSchemaClosedAndBounded($prop, $path . '.' . $k);
				}
			}
		}

		if ($type === 'array') {
			expect($schema)->toHaveKey('items');
			expect($schema)->toHaveKey('maxItems');
			expect($schema['maxItems'])->toBeInt();

			if (is_array($schema['items'])) {
				wm_test_ecosystem_and_cli_test_assertSchemaClosedAndBounded($schema['items'], $path . '[]');
			}
		}
	}

it('casc provider export validate plan apply', function () {
		$stored   = [];
		$settings = new Settings(rateLimitPerMin: 120, corsOrigins: ['https://ops.example.com']);
		$desc     = CascProvider::descriptor(
			static fn (): Settings => $settings,
			static function (array $vals) use (&$stored): void {
				$stored = array_merge($stored, $vals);
			}
		);

		$exported = ($desc['export'])([]);
		expect($exported['api_rate_limit_per_min'])->toBe(120);
		expect($exported)->not->toHaveKey('tokens');

		expect(($desc['validate'])(['api_rate_limit_per_min' => 240, 'api_require_tls' => true, 'api_trusted_proxies' => ['10.0.0.0/8', '2001:db8::/32']]))->toBe([]);
		$badErrors = ($desc['validate'])([
			'unknown_key'                => 1,
			'api_rate_limit_per_min'     => 0,
			'api_default_token_ttl_days' => -1,
			'api_max_body_bytes'         => 100,
			'api_cors_origins'           => ['*'],
			'api_cors_allow_credentials' => true,
			'api_trusted_proxies'        => ['not-a-cidr'],
		]);
		expect($badErrors)->toHaveCount(6);

		$plan = ($desc['plan'])(['api_rate_limit_per_min' => 300, 'api_require_tls' => true], []);
		expect($plan)->toHaveCount(2);

		$apply = ($desc['apply'])(['api_rate_limit_per_min' => 300, 'api_require_tls' => true, 'api_cors_origins' => ['https://a.example']], 'hash123', []);
		expect($apply['ok'])->toBeTrue();
		expect($stored['api_rate_limit_per_min'])->toBe('300');
		expect($stored['api_require_tls'])->toBe('on');
		expect($stored['api_cors_origins'])->toBe('https://a.example');

		// Register into both array registrar and object registrar cleanly.
		$arrReg = CascProvider::register([], static fn (): Settings => $settings, static function (array $v): void {
		});
		expect($arrReg)->toBeArray();
		expect($arrReg)->toHaveKey('api');

		$captured = null;
		$objReg   = new class ($captured) {
			/** @var mixed */
			public mixed $captured;

			/** @param mixed $captured */
			public function __construct(mixed &$captured) {
				$this->captured = &$captured;
			}

			/** @param array<string, mixed> $d */
			public function register(array $d): void {
				$this->captured = $d;
			}
		};
		CascProvider::register($objReg, static fn (): Settings => $settings, static function (array $v): void {
		});
		expect($captured)->toBeArray();
		expect($captured['slug'])->toBe('api');
	});

it('doctor checks ok and warning states', function () {
		$repo     = InMemoryApiRepository::withDefaultFixtures();
		$registry = new ResourceRegistry();
		$now      = 1700005000;

		// Add a stuck operation (> 1h old) to verify stuck_operations warn status.
		(new OperationManager($repo))->create(1, 'device.poll', 'devices/1', [], $now - 7200);

		// mode=list must return metadata-only descriptors with status=info without invoking factories.
		$factoryCalls = 0;
		$listChecks   = DoctorChecks::build(
			static function () use ($repo, &$factoryCalls): InMemoryApiRepository {
				$factoryCalls++;

				return $repo;
			},
			static function () use (&$factoryCalls): Settings {
				$factoryCalls++;

				return new Settings();
			},
			static function () use ($registry, &$factoryCalls): ResourceRegistry {
				$factoryCalls++;

				return $registry;
			},
			static fn (): int => $now,
			['mode' => 'list', 'plugin' => 'rest']
		);
		expect($factoryCalls)->toBe(0);
		expect($listChecks)->toHaveCount(4);

		foreach ($listChecks as $check) {
			expect($check['id'])->toStartWith('api.');
			expect($check['plugin'])->toBe('rest');
			expect($check['category'])->toBe('API');
			expect($check['status'])->toBe('info');
			expect($check['title'])->not->toBe('');
			expect($check['message'])->not->toBe('');
			expect($check)->toHaveKey('details');
			expect($check)->toHaveKey('remediation');
		}

		// mode=run evaluates checks directly and returns ok|warn|fail|info statuses.
		$checks = DoctorChecks::build(
			static fn (): InMemoryApiRepository => $repo,
			static fn (): Settings => new Settings(requireTls: false),
			static fn (): ResourceRegistry => $registry,
			static fn (): int => $now,
			['mode' => 'run', 'plugin' => 'rest']
		);
		expect($checks)->toHaveCount(4);

		$byId = [];

		foreach ($checks as $check) {
			expect($check['id'])->toStartWith('api.');
			expect($check['plugin'])->toBe('rest');
			expect(['ok', 'warn', 'fail', 'info'])->toContain($check['status']);
			expect($check['title'])->not->toBe('');
			expect($check['message'])->not->toBe('');
			$byId[$check['id']] = $check;
		}

		expect($byId['api.token_hygiene']['status'])->toBe('ok');
		expect($byId['api.stuck_operations']['status'])->toBe('warn');
		expect($byId['api.stuck_operations']['remediation'])->not->toBe('');
		expect($byId['api.rate_limit_table']['status'])->toBe('ok');
		expect($byId['api.security_posture']['status'])->toBe('warn');
		expect($byId['api.security_posture']['remediation'])->not->toBe('');

		// With requireTls=true and no faults, security posture check reports ok.
		$okChecks = DoctorChecks::build(
			static fn (): InMemoryApiRepository => new InMemoryApiRepository(),
			static fn (): Settings => new Settings(requireTls: true),
			static fn (): ResourceRegistry => new ResourceRegistry(),
			static fn (): int => $now
		);
		expect($okChecks[3]['status'])->toBe('ok');
		expect($okChecks[3]['message'])->toContain('TLS enforcement active');

		// With enabled=false and requireTls=false, message must not claim TLS enforcement is active.
		$disabledChecks = DoctorChecks::build(
			static fn (): InMemoryApiRepository => new InMemoryApiRepository(),
			static fn (): Settings => new Settings(enabled: false, requireTls: false),
			static fn (): ResourceRegistry => new ResourceRegistry(),
			static fn (): int => $now
		);
		expect($disabledChecks[3]['status'])->toBe('ok');
		expect($disabledChecks[3]['details']['require_tls'])->toBeFalse();
		expect($disabledChecks[3]['message'])->not->toContain('TLS enforcement active');
	});

it('mcp abilities registration and execution', function () {
		$repo     = InMemoryApiRepository::withDefaultFixtures();
		$registry = new ResourceRegistry();
		$opMgr    = new OperationManager($repo);
		$opMgr->create(1, 'device.poll', 'devices/1', [], 1700000000);
		$cancelled = $opMgr->create(1, 'device.reindex', 'devices/2', [], 1700000010);
		$opMgr->cancel((string) $cancelled['id'], 1, true, 1700000020);

		$registered = [];
		$registrar  = new class ($registered) {
			/** @var array<string, array<string, mixed>> */
			public array $registered;

			/** @param array<string, array<string, mixed>> $registered */
			public function __construct(array &$registered) {
				$this->registered = &$registered;
			}

			/**
			 * @param string               $name
			 * @param array<string, mixed> $spec
			 */
			public function register(string $name, array $spec): void {
				$this->registered[$name] = $spec;
			}
		};

		McpAbilities::register(
			$registrar,
			static fn (): InMemoryApiRepository => $repo,
			static fn (): Settings => new Settings(),
			static fn (): ResourceRegistry => $registry,
			static fn (int $uid): bool => in_array($uid, [1, 2], true),
			'0.1.0',
			static fn (): string => str_repeat('t', 32)
		);

		expect($registered)->toHaveCount(23);
		foreach (['devices' => 'device', 'sites' => 'site', 'pollers' => 'poller', 'graphs' => 'graph', 'data-sources' => 'data-source', 'trees' => 'tree', 'plugins' => 'plugin'] as $plural => $singular) {
			$listed = ($registered['rest-list-' . $plural]['execute'])(1, new \stdClass());
			$rows = $listed[$plural === 'data-sources' ? 'dataSources' : $plural];
			expect($rows)->not->toBeEmpty();
			$row = ($registered['rest-get-' . $singular]['execute'])(1, (object) ['id' => (string) $rows[0]['id']]);
			expect($row)->toBe($rows[0]);
		}
		expect(($registered['rest-list-sites']['permission'])(2))->toBeFalse();
		expect(($registered['rest-list-devices']['permission'])(3))->toBeFalse();
		$repo->deniedGraphs[2] = [10];
		expect(($registered['rest-list-graphs']['execute'])(2, (object) ['device' => 1])['graphs'])->toBe([]);
		expect(($registered['rest-get-graph']['execute'])(1, (object) ['device' => 1, 'id' => '10'])['name'])->toBe('devices/1/graphs/10');
		$repo->createSite(['name' => 'Second']);
		$first = ($registered['rest-list-sites']['execute'])(1, (object) ['page_size' => 1, 'read_mask' => 'id']);
		$second = ($registered['rest-list-sites']['execute'])(1, (object) ['page_size' => 1, 'page_token' => $first['nextPageToken'], 'read_mask' => 'id']);
		expect($first['sites'])->toBe([['id' => 1]]);
		expect($second['sites'])->toBe([['id' => 2]]);

		// Recursively verify every object schema is closed and every array schema declares items + maxItems.
		foreach ($registered as $abilityId => $spec) {
			foreach (['input_schema', 'output_schema'] as $schemaKey) {
				$schema = $spec[$schemaKey] ?? [];
				expect($schema)->toBeArray();
				wm_test_ecosystem_and_cli_test_assertSchemaClosedAndBounded($schema, $abilityId . '.' . $schemaKey);
			}
		}

		expect($registered['rest-get-status']['output_schema']['properties']['extensionCollections']['maxItems'])->toBe(256);

		$status = ($registered['rest-get-status']['execute'])(1, new \stdClass());
		expect($status['enabled'])->toBeTrue();
		expect($status['pendingOperations'])->toBe(1);

		$ops = ($registered['rest-list-operations']['execute'])(1, new \stdClass());
		expect($ops['totalSize'])->toBe(2);
		expect($ops['operations'])->toHaveCount(2);
		expect(json_decode($ops['operations'][0]['metadataJson'], true)['operationType'])->toBe('device.poll');
		expect($ops['operations'][1])->toHaveKey('errorJson');
		expect(json_decode($ops['operations'][1]['errorJson'], true)['status'])->toBe('CANCELLED');

		$openapi = ($registered['rest-get-openapi']['execute'])(1, new \stdClass());
		expect($openapi['openapi'])->toBe('3.1.0');
		expect($openapi['pathCount'])->toBeGreaterThan(15);
	});

it('cli runner commands', function () {
		$repo   = InMemoryApiRepository::withDefaultFixtures();
		$runner = new CliRunner($repo, new Settings(), new ResourceRegistry(), '0.1.0');
		$now    = 1700000000;

		$help = $runner->run(['--help'], $now);
		expect($help['exitCode'])->toBe(0);
		expect($help['stdout'])->toContain('token-create');

		$health = $runner->run(['health'], $now);
		expect($health['exitCode'])->toBe(0);
		expect($health['stdout'])->toContain('"status": "ok"');

		$spec = $runner->run(['openapi'], $now);
		expect($spec['exitCode'])->toBe(0);
		expect($spec['stdout'])->toContain('"openapi": "3.1.0"');

		$created = $runner->run(['token-create', '--user-id=1', '--name=cli-bot', '--scopes=read,write', '--ttl-days=30'], $now);
		expect($created['exitCode'])->toBe(0);
		$decoded = json_decode($created['stdout'], true, 16, JSON_THROW_ON_ERROR);
		expect($decoded)->toBeArray();
		$tokenId = (string) ($decoded['id'] ?? '');
		expect((string) ($decoded['plainTextToken'] ?? ''))->toStartWith('cacti_pat_');

		$list = $runner->run(['token-list', '--user-id=1'], $now);
		expect($list['exitCode'])->toBe(0);
		expect($list['stdout'])->toContain($tokenId);

		$revoked = $runner->run(['token-revoke', '--id=' . $tokenId], $now + 5);
		expect($revoked['exitCode'])->toBe(0);
		expect($revoked['stdout'])->toContain('"revoked": true');

		$ops = $runner->run(['operations'], $now);
		expect($ops['exitCode'])->toBe(0);

		$unknown = $runner->run(['bogus'], $now);
		expect($unknown['exitCode'])->toBe(2);

		$badUser = $runner->run(['token-create', '--user-id=999', '--name=x'], $now);
		expect($badUser['exitCode'])->toBe(2);
	});

it('ui renderer settings pages log and setup helpers', function () {
		$ext = new ExtensionResourceDescriptor(
			'demo',
			'demoItems',
			'demoItem',
			'Demo',
			'demo_view.php',
			'demo_admin.php',
			['list' => static fn (): array => []]
		);
		$overview = PagesRenderer::renderOverview(new Settings(), ['active_tokens' => 2, 'pending_operations' => 1], [$ext], [['plugin' => 'bad', 'reason' => '<script>x</script>']], 25);
		expect($overview)->toContain('/v1/demoItems');
		expect($overview)->not->toContain('<script>x</script>');
		expect($overview)->toContain('&lt;script&gt;x&lt;/script&gt;');

		$repo = InMemoryApiRepository::withDefaultFixtures();
		$tok  = (new TokenService($repo))->create(1, '<b>XSS</b>', ['read'], null, [], 1700000000);
		$html = PagesRenderer::renderTokensTable([$tok['resource']], $tok['token'], 'csrf-123');
		expect($html)->toContain('&lt;b&gt;XSS&lt;/b&gt;');
		expect($html)->toContain($tok['token']);

		$op     = (new OperationManager($repo))->create(1, 'device.poll', 'devices/1', [], 1700000000);
		$opHtml = PagesRenderer::renderOperationsTable([$op], 'csrf-123');
		expect($opHtml)->toContain('devices/1');

		expect(Pages::realms())->toHaveCount(3);
		expect(Pages::menu())->toHaveCount(3);
		expect(Pages::navigation())->toHaveCount(3);
		expect(Pages::upgradeTriggers())->toContain('plugins.php');

		$settings = Settings::fromRow([
			'api_enabled'                 => 'on',
			'api_rate_limit_per_min'      => '250',
			'api_default_token_ttl_days'  => '30',
			'api_cors_origins'            => "https://a.example\nhttps://b.example",
			'api_cors_allow_credentials'  => 'on',
			'api_require_tls'             => 'on',
			'api_max_body_bytes'          => '2097152',
			'api_enable_yaml_negotiation' => 'on',
			'api_uninstall_keep_tables'   => 'on',
		]);
		expect($settings->rateLimitPerMin)->toBe(250);
		expect($settings->corsOrigins)->toBe(['https://a.example', 'https://b.example']);
		expect($settings->requireTls)->toBeTrue();
		expect($settings->enabled)->toBeTrue();
		expect(Settings::fromRow([])->enabled)->toBeTrue();
		expect(Settings::fromRow(['api_enabled' => ''])->enabled)->toBeFalse();
		expect(Settings::fromRow(['api_enabled' => false])->enabled)->toBeFalse();
		expect(Settings::fromRow(['api_trusted_proxies' => "10.0.0.0/8\ninvalid\n10.0.0.1/abc"])->trustedProxies)->toBe(['10.0.0.0/8']);
		expect(Settings::form())->toHaveCount(11);

		expect(Schema::tables())->toHaveCount(4);
		expect(api_php_supported())->toBeTrue();
		expect(plugin_rest_version()['name'])->toBe('rest');

		Log::info('unit info');
		Log::warning('unit warn');
		Log::error('unit err');
		expect($GLOBALS['__api_log'])->not->toBeEmpty();

		expect(Request::extractApiPath(['REQUEST_URI' => '/plugins/rest/api.php/v1/devices/1?foo=bar']))->toBe('/v1/devices/1');
		expect(Request::extractApiPath(['REQUEST_URI' => '/plugins/api/api.php/v1/devices/1?foo=bar']))->toBe('/v1/devices/1');
		foreach (['/cacti/plugins/api/api.php', '/cacti/plugins/rest/api.php', '/cacti/api'] as $prefix) {
			expect(Request::extractApiPath([
				'SCRIPT_NAME' => '/cacti/plugins/rest/api.php',
				'REQUEST_URI' => $prefix . '/v1/devices/1?foo=bar',
			]))->toBe('/v1/devices/1');
		}
		expect(Request::extractApiPath(['REQUEST_URI' => '/api/v1/sites']))->toBe('/v1/sites');
		expect(Request::extractApiPath(['PATH_INFO' => '/v1/trees']))->toBe('/v1/trees');
	});
