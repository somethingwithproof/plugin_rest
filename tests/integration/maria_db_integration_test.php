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

namespace Somethingwithproof\Api\Tests\Integration;

use Somethingwithproof\Api\Aip\ErrorStatus;
use Somethingwithproof\Api\Auth\TokenService;
use Somethingwithproof\Api\Http\Request;
use Somethingwithproof\Api\Pages;
use Somethingwithproof\Api\Repository\CactiApiRepository;
use Somethingwithproof\Api\Schema;

/**
 * Live MariaDB 11.8 + Cacti 1.2 integration tests verifying schema installation,
 * hook/realm registration, Application Passwords, AIP-154 ETags, AIP-155
 * idempotent replay, AIP-151 Long-Running Operations, and OpenAPI 3.1.
 */

it('graph reads honor device policy', function () {
		$repo = new CactiApiRepository(false);
		$graph = db_fetch_row_prepared('SELECT id, host_id FROM graph_local WHERE host_id > 0 ORDER BY id LIMIT 1');
		expect($graph)->toBeArray();
		expect($graph)->toHaveKey('id');
		$previousMethod = read_config_option('graph_auth_method');
		$userName = 'rest-policy-' . bin2hex(random_bytes(5));
		db_execute_prepared("INSERT INTO user_auth (username, enabled, policy_graphs, policy_hosts, policy_graph_templates)
			VALUES (?, 'on', 2, 2, 2)", [$userName]);
		$userId = (int) db_fetch_insert_id(false);
		try {
			set_config_option('graph_auth_method', '3');
			db_execute_prepared('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (?, ?, 3)', [$userId, $graph['host_id']]);
			expect($repo->isGraphAllowedForUser($userId, (int) $graph['id']))->toBeTrue();
			db_execute_prepared('DELETE FROM user_auth_perms WHERE user_id = ?', [$userId]);
			$_SESSION['sess_simple_perms'] = true;
			expect($repo->isGraphAllowedForUser($userId, (int) $graph['id']))->toBeFalse();
			expect($_SESSION['sess_simple_perms'])->toBeTrue();
		} finally {
			unset($_SESSION['sess_simple_perms']);
			set_config_option('graph_auth_method', $previousMethod);
			db_execute_prepared('DELETE FROM user_auth_perms WHERE user_id = ?', [$userId]);
			db_execute_prepared('DELETE FROM user_auth WHERE id = ?', [$userId]);
		}
	});

it('schema hooks realms and end to end api flow', function () {
		$schema = new Schema(false);
		expect($schema->isCurrent())->toBeTrue();
		expect($schema->hooksRegistered())->toBeTrue();

		$realmCount = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_realms WHERE plugin = ?', ['rest']);
		expect($realmCount)->toBe(count(Pages::realms()));

		foreach (array_keys(Schema::tables()) as $table) {
			$exists = (int) db_fetch_cell_prepared(
				'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
				[$table]
			);
			expect($exists)->toBe(1, sprintf('Expected table %s to exist in MariaDB', $table));
		}

		// Issue an Application Password for Cacti admin user (id=1).
		$repo    = new CactiApiRepository(false);
		$tokens  = new TokenService($repo);
		$before = $repo->getHealthStats(time());
		$issued  = $tokens->create(1, 'ci-integration-pat', ['read', 'write', 'admin'], time() + 3600, [], time());
		$tokenId = (string) $issued['resource']['id'];
		$auth    = ['Authorization' => 'Bearer ' . $issued['token'], 'Content-Type' => 'application/json'];
		$router  = api_router();

		// OpenAPI 3.1 discovery works over live router.
		$specResp = $router->handle(new Request('GET', '/v1/openapi.json', [], $auth));
		expect($specResp->statusCode)->toBe(200);
		expect($specResp->body['openapi'] ?? null)->toBe('3.1.0');

		// Create a site with AIP-155 request_id idempotency key and replay it twice.
		$reqId = \Somethingwithproof\Api\Aip\OperationManager::generateUuidV4();
		$siteName = 'CI Integration Site ' . $reqId;
		$payload = json_encode(['display_name' => $siteName, 'city' => 'San Jose', 'country' => 'US'], JSON_THROW_ON_ERROR);

		$create1 = $router->handle(new Request('POST', '/v1/sites', ['request_id' => $reqId], $auth, $payload));
		expect($create1->statusCode)->toBe(201);
		$siteId   = (int) ($create1->body['id'] ?? 0);
		$siteEtag = (string) ($create1->headers['ETag'] ?? '');
		expect($siteId)->toBeGreaterThan(0);

		$create2 = $router->handle(new Request('POST', '/v1/sites', ['request_id' => $reqId], $auth, $payload));
		expect($create2->statusCode)->toBe(201);
		expect($create2->headers['X-Idempotent-Replay'] ?? null)->toBe('true');
		expect($create2->body['id'] ?? 0)->toBe($siteId);

		$siteDbCount = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM sites WHERE name = ?', [$siteName]);
		expect($siteDbCount)->toBe(1);

		// Stale ETag update fails with 409 ABORTED; matching ETag succeeds.
		$stalePatch = $router->handle(new Request(
			'PATCH',
			'/v1/sites/' . $siteId,
			['update_mask' => 'city'],
			$auth + ['If-Match' => '"stale00000000"'],
			json_encode(['city' => 'Oakland'], JSON_THROW_ON_ERROR)
		));
		expect($stalePatch->statusCode)->toBe(409);
		expect($stalePatch->body['error']['status'] ?? null)->toBe(ErrorStatus::ABORTED);

		$goodPatch = $router->handle(new Request(
			'PATCH',
			'/v1/sites/' . $siteId,
			['update_mask' => 'city'],
			$auth + ['If-Match' => $siteEtag],
			json_encode(['city' => 'Oakland'], JSON_THROW_ON_ERROR)
		));
		expect($goodPatch->statusCode)->toBe(200);
		expect($goodPatch->body['city'] ?? null)->toBe('Oakland');

		// Create a device, queue an AIP-151 :poll LRO, and cancel it in MariaDB.
		$devCreate = $router->handle(new Request(
			'POST',
			'/v1/devices',
			[],
			$auth,
			json_encode(['description' => 'CI Switch', 'hostname' => '127.0.0.1', 'site_id' => $siteId], JSON_THROW_ON_ERROR)
		));
		expect($devCreate->statusCode)->toBe(201);
		$devId = (int) ($devCreate->body['id'] ?? 0);

		$pollOp = $router->handle(new Request('POST', '/v1/devices/' . $devId . ':poll', [], $auth));
		expect($pollOp->statusCode)->toBe(202);
		$opId = (string) ($pollOp->body['id'] ?? '');

		$cancelOp = $router->handle(new Request('POST', '/v1/operations/' . $opId . ':cancel', [], $auth));
		expect($cancelOp->statusCode)->toBe(200);
		expect($cancelOp->body['done'] ?? false)->toBeTrue();

		// A cancelled job is never dispatched. An unconfigured device reaches a terminal error.
		$noQueries = $router->handle(new Request('POST', '/v1/devices/' . $devId . ':reindex', [], $auth));
		expect($noQueries->statusCode)->toBe(202);
		\Somethingwithproof\Api\Integration\DeviceOperations::run();
		expect($repo->getOperation($opId)['error']['status'])->toBe('CANCELLED');
		$finished = $repo->getOperation($noQueries->body['id']);
		expect($finished['done'])->toBeTrue();
		expect($finished['error']['status'])->toBe('FAILED_PRECONDITION');

		// Verify top-level JSON state matching in MariaDB: nested {"job":{"state":"running"}} counts as pending, not running.
		$beforeNested = $repo->getHealthStats(time());
		$nestedOpId = \Somethingwithproof\Api\Aip\OperationManager::generateUuidV4();
		$opNow      = time();
		$repo->createOperation([
			'id'              => $nestedOpId,
			'user_id'         => 1,
			'operation_type'  => 'device.poll',
			'target_resource' => 'devices/' . $devId,
			'done'            => false,
			'cancelled'       => false,
			'metadata'        => ['job' => ['state' => 'running']],
			'response'        => null,
			'error'           => null,
			'created_at'      => $opNow,
			'updated_at'      => $opNow,
		]);
		$nestedStats = $repo->getHealthStats($opNow);
		expect($nestedStats['operations_pending'])->toBe($beforeNested['operations_pending'] + 1);
		expect($nestedStats['operations_running'])->toBe($beforeNested['operations_running']);
		$repo->deleteOperation($nestedOpId);

		// Verify 3-tier realm inheritance: a read-only token for admin user 1 (granted default api_admin.php)
		// receives HTTP 200 on GET /v1/operations instead of 403.
		$readOnly = $tokens->create(1, 'ci-readonly-pat', ['read'], time() + 3600, [], time());
		$readAuth = ['Authorization' => 'Bearer ' . $readOnly['token']];
		$opsResp  = $router->handle(new Request('GET', '/v1/operations', [], $readAuth));
		expect($opsResp->statusCode)->toBe(200);
		$tokens->revoke((string) $readOnly['resource']['id'], 1, true, time());

		// Verify self-graphing script-server telemetry and redacted doctor hooks on live MariaDB.
		$called_by_script_server = true;
		require_once dirname(__DIR__, 2) . '/scripts/ss_api_stats.php';
		$metricsLine = ss_api_stats();
		expect($metricsLine)->toMatch('/(?:^| )active_tokens:' . ($before['active_tokens'] + 1) . '(?: |$)/');
		expect($metricsLine)->toMatch('/(?:^| )idempotency_keys:' . ($before['idempotency_keys'] + 1) . '(?: |$)/');
		expect($metricsLine)->toContain('registered_collections:');
		expect($metricsLine)->not->toContain('cacti_pat_');

		$checks = api_doctor_register_checks(['mode' => 'run', 'plugin' => 'rest']);
		expect($checks)->toHaveCount(4);
		expect($checks[0]['id'])->toBe('api.token_hygiene');
		expect($checks[0]['plugin'])->toBe('rest');
		expect(['ok', 'warn', 'fail', 'info'])->toContain($checks[0]['status']);

		$debugInfo = api_doctor_register_debug_info(['plugin' => 'rest']);
		expect($debugInfo)->toHaveCount(1);
		expect($debugInfo[0]['id'])->toBe('api.overview');
		expect($debugInfo[0]['plugin'])->toBe('rest');
		expect($debugInfo[0]['fields']['redacted']['value'] ?? false)->toBeTrue();
		expect($debugInfo[0]['fields']['active_tokens']['value'] ?? 0)->toBe($before['active_tokens'] + 1);
		$debugJson = json_encode($debugInfo, JSON_THROW_ON_ERROR);
		expect($debugJson)->not->toContain($issued['token']);

		// Clean up created records and revoke token; verify revoked token returns 401.
		db_execute_prepared('INSERT INTO host_graph (host_id, graph_template_id) VALUES (?, ?)', [$devId, 999999]);
		expect($router->handle(new Request('DELETE', '/v1/devices/' . $devId, [], $auth))->statusCode)->toBe(204);
		expect($repo->getDevice((int) $devId))->toBeNull();
		expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM host_graph WHERE host_id = ?', [$devId]))->toBe(0);
		// An offline remote collector keeps a tombstone until Cacti can replicate the deletion.
		$remote = $repo->createDevice(['description' => 'offline-collector fixture', 'hostname' => 'remote.invalid', 'poller_id' => 999999]);
		expect($remote)->not->toBeNull();
		$remoteId = (int) $remote['id'];
		try {
			db_execute_prepared('INSERT INTO host_graph (host_id, graph_template_id) VALUES (?, ?)', [$remoteId, 999999]);
			expect($router->handle(new Request('DELETE', '/v1/devices/' . $remoteId, [], $auth))->statusCode)->toBe(204);
			expect($repo->getDevice($remoteId))->toBeNull();
			expect(db_fetch_cell_prepared('SELECT deleted FROM host WHERE id = ?', [$remoteId]))->toBe('on');
			expect((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM host_graph WHERE host_id = ?', [$remoteId]))->toBe(0);
		} finally {
			db_execute_prepared('DELETE FROM host WHERE id = ?', [$remoteId]);
		}
		expect($router->handle(new Request('DELETE', '/v1/sites/' . $siteId, [], $auth))->statusCode)->toBe(204);
		expect($router->handle(new Request('POST', '/v1/tokens/' . $tokenId . ':revoke', [], $auth))->statusCode)->toBe(200);
		expect($router->handle(new Request('GET', '/v1/sites', [], $auth))->statusCode)->toBe(401);
	});
