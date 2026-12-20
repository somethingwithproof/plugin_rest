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

namespace Somethingwithproof\Api\Tests\Unit\Repository;

use Somethingwithproof\Api\Aip\FilterParser;
use Somethingwithproof\Api\Aip\OrderByParser;
use Somethingwithproof\Api\Repository\CactiApiRepository;
use Somethingwithproof\Api\Schema;

/**
 * Isolated unit tests exercising CactiApiRepository and Schema SQL generation
 * against deterministic Cacti DB function stubs.
 */

it('cacti api repository prepared queries', function () {
	$root = dirname(__DIR__, 3);
	$script = tempnam(sys_get_temp_dir(), 'rest-repo-');
	$code = '<?php
require ' . var_export($root . '/vendor/autoload.php', true) . ';
require ' . var_export($root . '/tests/bootstrap-unit.php', true) . ';
// The isolated process needs PHPUnit configuration to format negated Pest assertions.
(new PHPUnit\\TextUI\\Configuration\\Builder())->build([\'pest\', \'--no-configuration\']);
use Somethingwithproof\\Api\\Aip\\FilterParser;
use Somethingwithproof\\Api\\Aip\\OrderByParser;
use Somethingwithproof\\Api\\Repository\\CactiApiRepository;
use Somethingwithproof\\Api\\Schema;
' . '
		$GLOBALS[\'__db_calls\'] = [];
		$GLOBALS[\'__db_next\']  = [
			\'assoc\' => [],
			\'row\'   => [],
			\'cell\'  => 1,
		];

		eval(\'
			function is_graph_allowed($graph, $user) { return isset($_SESSION["sess_simple_perms"]) || ($graph === 7 && $user === 2); }
			function db_affected_rows($connection = false) { return 1; }
			function api_device_save(...$args) { $GLOBALS["__db_calls"][] = ["save", $args]; return 1; }
			function api_device_disable_devices($ids) { $GLOBALS["__db_calls"][] = ["disable", $ids]; }
			function api_device_enable_devices($ids) { $GLOBALS["__db_calls"][] = ["enable", $ids]; }
			function api_delete_graphs(&$ids, $delete_type) {}
			function api_data_source_remove_multi($ids) {}
			function remote_poller_up($poller_id) { return false; }
			function api_device_remove($id) {
				$GLOBALS["__db_calls"][] = ["device_remove", $id];
				$GLOBALS["__db_next"]["row"] = [];
			}
			function db_fetch_assoc_prepared($sql, $params = [], $log = true, $db_conn = false) {
				$GLOBALS["__db_calls"][] = ["assoc", $sql, $params];
				return $GLOBALS["__db_next"]["assoc"];
			}
			function db_fetch_row_prepared($sql, $params = [], $log = true, $db_conn = false) {
				$GLOBALS["__db_calls"][] = ["row", $sql, $params];
				return $GLOBALS["__db_next"]["row"];
			}
			function db_fetch_cell_prepared($sql, $params = [], $col = "", $log = true, $db_conn = false) {
				$GLOBALS["__db_calls"][] = ["cell", $sql, $params];
				return $GLOBALS["__db_next"]["cell"];
			}
			function db_execute_prepared($sql, $params = [], $log = true, $db_conn = false) {
				$GLOBALS["__db_calls"][] = ["exec", $sql, $params];
				return true;
			}
			function db_fetch_insert_id($db_conn = false) {
				return 42;
			}
			function api_plugin_db_table_create($plugin, $table, $data) {
				$GLOBALS["__db_calls"][] = ["create_table", $plugin, $table];
				return true;
			}
		\');

		$repo = new CactiApiRepository(false);

		$GLOBALS[\'__db_next\'][\'assoc\'] = [[\'id\' => 1, \'name\' => \'HQ\', \'city\' => \'Austin\']];
		$GLOBALS[\'__db_next\'][\'row\']   = [\'id\' => 1, \'name\' => \'HQ\', \'city\' => \'Austin\'];

		$sites = $repo->listSites(FilterParser::parse(\'city = "Austin"\'), OrderByParser::parse(\'name desc\', [\'name\' => \'name\']));
		expect($sites)->toHaveCount(1);
		expect($repo->getSite(1))->not->toBeNull();
		expect($repo->createSite([\'name\' => \'New\'])[\'id\'])->toBe(1);
		expect($repo->updateSite(1, [\'city\' => \'Dallas\']))->not->toBeNull();
		expect($repo->deleteSite(1))->toBeTrue();

		expect($repo->listPollers())->toHaveCount(1);
		expect($repo->getPoller(1))->not->toBeNull();

		expect($repo->listDevices(FilterParser::parse(\'hostname : "10."\')))->toHaveCount(1);
		expect($repo->getDevice(1))->not->toBeNull();
		expect($repo->createDevice([\'description\' => \'SW\', \'hostname\' => \'10.0.0.1\']))->not->toBeNull();
		$GLOBALS[\'__db_next\'][\'row\'] += [\'hostname\' => \'10.0.0.1\', \'snmp_password\' => \'preserved-fixture\'];
		expect($repo->updateDevice(1, [\'description\' => \'SW2\', \'disabled\' => true, \'snmp_port\' => 161]))->not->toBeNull();
		expect($repo->setDeviceDisabled(1, true))->not->toBeNull();
		expect($repo->setDeviceDisabled(1, false))->not->toBeNull();
		expect($GLOBALS[\'__db_calls\'])->toContain([\'enable\', [1]]);
		expect($GLOBALS[\'__db_calls\'])->toContain([\'disable\', [1]]);
		$saves = array_values(array_filter($GLOBALS[\'__db_calls\'], static fn ($c) => $c[0] === \'save\'));
		expect($saves[1][1][7])->toBe(\'preserved-fixture\');
		expect($repo->deleteDevice(1))->toBeTrue();
		expect($GLOBALS[\'__db_calls\'])->toContain([\'device_remove\', 1]);
		$GLOBALS[\'__db_next\'][\'row\'] = [\'id\' => \'1\', \'enabled\' => \'on\'];

		expect($repo->listGraphs(1, FilterParser::parse(\'title_cache : "Traffic"\')))->toHaveCount(1);
		expect($repo->getGraph(10, 1))->not->toBeNull();
		expect($repo->listDataSources())->toHaveCount(1);
		expect($repo->getDataSource(20))->not->toBeNull();
		expect($repo->listTrees())->toHaveCount(1);
		expect($repo->getTree(1))->not->toBeNull();
		expect($repo->listPlugins())->toHaveCount(1);
		expect($repo->getPlugin(\'rest\'))->not->toBeNull();

		// Token, operation, idempotency, rate limit, health, user/ACL paths.
		$tokRow = [
			\'id\'             => \'tok-1\',
			\'user_id\'        => 1,
			\'name\'           => \'bot\',
			\'token_prefix\'   => \'abcd1234\',
			\'token_hash\'     => str_repeat(\'a\', 64),
			\'scopes\'         => \'read\',
			\'cidr_allowlist\' => \'\',
			\'created_at\'     => 100,
			\'expires_at\'     => null,
			\'last_used_at\'   => null,
			\'revoked_at\'     => null,
		];
		$GLOBALS[\'__db_next\'][\'assoc\'] = [$tokRow];
		$GLOBALS[\'__db_next\'][\'row\']   = $tokRow;
		$repo->createToken($tokRow);
		expect($repo->findTokensByPrefix(\'abcd1234\'))->toHaveCount(1);
		expect($repo->findTokenById(\'tok-1\'))->not->toBeNull();
		expect($repo->listTokens(1))->toHaveCount(1);
		expect($repo->listTokens(null))->toHaveCount(1);
		$repo->touchTokenLastUsed(\'tok-1\', 200);
		$repo->revokeToken(\'tok-1\', 300);
		$repo->deleteToken(\'tok-1\');

		$opDbRow = [
			\'id\'              => \'op-1\',
			\'user_id\'         => 1,
			\'operation_type\'  => \'device.poll\',
			\'target_resource\' => \'devices/1\',
			\'done\'            => 0,
			\'cancelled\'       => 0,
			\'metadata_json\'   => \'{"targetResource":"devices/1"}\',
			\'response_json\'   => null,
			\'error_json\'      => null,
			\'created_at\'      => 100,
			\'updated_at\'      => 100,
		];
		$GLOBALS[\'__db_next\'][\'assoc\'] = [$opDbRow];
		$GLOBALS[\'__db_next\'][\'row\']   = $opDbRow;
		$opRec = [
			\'id\'              => \'op-1\',
			\'user_id\'         => 1,
			\'operation_type\'  => \'device.poll\',
			\'target_resource\' => \'devices/1\',
			\'done\'            => false,
			\'cancelled\'       => false,
			\'metadata\'        => [\'targetResource\' => \'devices/1\'],
			\'response\'        => null,
			\'error\'           => null,
			\'created_at\'      => 100,
			\'updated_at\'      => 100,
		];
		$repo->createOperation($opRec);
		expect($repo->getOperation(\'op-1\'))->not->toBeNull();
		expect($repo->listOperations(1))->toHaveCount(1);
		expect($repo->listOperations(null))->toHaveCount(1);
		$repo->updateOperation($opRec);
		$repo->deleteOperation(\'op-1\');

		$GLOBALS[\'__db_next\'][\'row\'] = [
			\'request_id\'    => \'1:uuid\',
			\'user_id\'       => 1,
			\'method\'        => \'POST\',
			\'path\'          => \'/v1/sites\',
			\'request_hash\'  => str_repeat(\'b\', 64),
			\'status_code\'   => 201,
			\'response_json\' => \'{"id":1}\',
			\'created_at\'    => 100,
			\'expires_at\'    => 999999,
		];
		$repo->saveIdempotencyRecord(\'1:uuid\', 1, \'POST\', \'/v1/sites\', str_repeat(\'b\', 64), 201, \'{"id":1}\', 100, 999999);
		expect($repo->getIdempotencyRecord(\'1:uuid\', 150))->not->toBeNull();

		expect($repo->incrementRateLimitBucket(str_repeat(\'c\', 64), 60))->toBe(1);
		$stats = $repo->getHealthStats(1000);
		expect($stats)->toHaveKey(\'active_tokens\');

		$GLOBALS[\'__db_next\'][\'row\'] = [\'id\' => 1, \'username\' => \'admin\', \'enabled\' => \'on\', \'locked\' => \'\'];
		expect($repo->getUserById(1)[\'enabled\'] ?? false)->toBeTrue();

		// Admin realm inherits Operator (api_tokens.php) and View (api_view.php); core realm 3 includes data_sources.php.
		$GLOBALS[\'__db_next\'][\'assoc\'] = [[\'file\' => \'api_admin.php\', \'realm_id\' => 3]];
		$realms                        = $repo->getUserRealms(1);
		expect($realms)->toContain(\'api_admin.php\');
		expect($realms)->toContain(\'api_tokens.php\');
		expect($realms)->toContain(\'api_view.php\');
		expect($realms)->toContain(\'host.php\');
		expect($realms)->toContain(\'data_sources.php\');

		// Plugin management is independently granted, even for settings administrators.
		$GLOBALS[\'__db_next\'][\'assoc\'] = [[\'realm_id\' => 15]];
		expect($repo->getUserRealms(2))->not->toContain(\'plugins.php\');
		$GLOBALS[\'__db_next\'][\'assoc\'] = [[\'file\' => \'plugins.php\']];
		expect($repo->getUserRealms(1))->toContain(\'plugins.php\');

		// Verify health stats SQL checks top-level JSON $.state and getUserRealms queries group realms.
		$allSql = implode("\\n", array_map(static fn (array $c): string => is_string($c[1] ?? null) ? $c[1] : \'\', $GLOBALS[\'__db_calls\']));
		expect($allSql)->toContain("JSON_EXTRACT(metadata_json, \'$.state\')");
		expect($allSql)->toContain(\'user_auth_group_realm\');

		// Operator realm inherits View (api_view.php) without escalating to Admin.
		$GLOBALS[\'__db_next\'][\'assoc\'] = [[\'file\' => \'api_tokens.php\']];
		$operatorRealms                = $repo->getUserRealms(2);
		expect($operatorRealms)->toContain(\'api_tokens.php\');
		expect($operatorRealms)->toContain(\'api_view.php\');
		expect($operatorRealms)->not->toContain(\'api_admin.php\');

		// View realm does not escalate to Operator or Admin.
		$GLOBALS[\'__db_next\'][\'assoc\'] = [[\'file\' => \'api_view.php\']];
		$viewRealms                    = $repo->getUserRealms(3);
		expect($viewRealms)->toContain(\'api_view.php\');
		expect($viewRealms)->not->toContain(\'api_tokens.php\');
		expect($viewRealms)->not->toContain(\'api_admin.php\');

		// Policy 1 with listed count 1 => denied; DB error (false) or unknown policy (0) fails closed.
		$GLOBALS[\'__db_next\'][\'cell\'] = 1;
		expect($repo->isDeviceAllowedForUser(1, 5))->toBeFalse();
		$_SESSION[\'sess_simple_perms\'] = true;
		expect($repo->isGraphAllowedForUser(1, 5))->toBeFalse();
		expect($_SESSION[\'sess_simple_perms\'])->toBeTrue();
		expect($repo->isGraphAllowedForUser(2, 7))->toBeTrue();
		expect($repo->isGraphAllowedForUser(0, 7))->toBeFalse();
		expect($repo->isTreeAllowedForUser(1, 5))->toBeFalse();

		// Enabled group grant allows access when direct user policy denies.
		$GLOBALS[\'__db_next\'][\'assoc\'] = [[\'policy\' => 2, \'listed\' => 1]];
		expect($repo->isDeviceAllowedForUser(1, 5))->toBeTrue();

		// Group query DB error fails closed.
		$GLOBALS[\'__db_next\'][\'assoc\'] = false;
		expect($repo->isDeviceAllowedForUser(1, 5))->toBeFalse();
		$GLOBALS[\'__db_next\'][\'assoc\'] = [];

		$GLOBALS[\'__db_next\'][\'cell\'] = false;
		expect($repo->isDeviceAllowedForUser(1, 5))->toBeFalse();
		$GLOBALS[\'__db_next\'][\'cell\'] = 0;
		expect($repo->isDeviceAllowedForUser(1, 5))->toBeFalse();
		$GLOBALS[\'__db_next\'][\'cell\'] = 1;

		// Schema lifecycle methods.
		$schema = new Schema(false);
		expect($schema->storedVersion())->toBe(1);
		expect($schema->isCurrent())->toBeTrue();
		expect($schema->migrate())->toBeTrue();
		expect($schema->recordedPluginVersion())->toBe(\'1\');
		$schema->recordPluginVersion(\'0.1.0\', \'Thomas\', \'https://example.com\');
		expect($schema->pluginEnabled())->toBeTrue();
		$schema->untrackTables();
		$schema->forgetVersion();

		// Verify refusal to downgrade when stored version > Schema::VERSION.
		$GLOBALS[\'__db_next\'][\'cell\'] = 99;
		expect($schema->migrate())->toBeFalse();
	';
	file_put_contents($script, $code);
	try {
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $lines, $status);
		expect($status)->toBe(0, implode("\n", $lines));
	} finally {
		@unlink($script);
	}
});
