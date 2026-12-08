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

use PHPUnit\Framework\TestCase;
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
final class MariaDbIntegrationTest extends TestCase {
	/** Graph visibility follows Cacti's device policy for the explicit API caller. */
	public function testGraphReadsHonorDevicePolicy(): void {
		$repo = new CactiApiRepository(false);
		$graph = db_fetch_row_prepared('SELECT id, host_id FROM graph_local WHERE host_id > 0 ORDER BY id LIMIT 1');
		$this->assertIsArray($graph);
		$this->assertArrayHasKey('id', $graph);
		$previousMethod = read_config_option('graph_auth_method');
		$userName = 'rest-policy-' . bin2hex(random_bytes(5));
		db_execute_prepared("INSERT INTO user_auth (username, enabled, policy_graphs, policy_hosts, policy_graph_templates)
			VALUES (?, 'on', 2, 2, 2)", [$userName]);
		$userId = (int) db_fetch_insert_id(false);
		try {
			set_config_option('graph_auth_method', '3');
			db_execute_prepared('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (?, ?, 3)', [$userId, $graph['host_id']]);
			$this->assertTrue($repo->isGraphAllowedForUser($userId, (int) $graph['id']));
			db_execute_prepared('DELETE FROM user_auth_perms WHERE user_id = ?', [$userId]);
			$_SESSION['sess_simple_perms'] = true;
			$this->assertFalse($repo->isGraphAllowedForUser($userId, (int) $graph['id']));
			$this->assertTrue($_SESSION['sess_simple_perms']);
		} finally {
			unset($_SESSION['sess_simple_perms']);
			set_config_option('graph_auth_method', $previousMethod);
			db_execute_prepared('DELETE FROM user_auth_perms WHERE user_id = ?', [$userId]);
			db_execute_prepared('DELETE FROM user_auth WHERE id = ?', [$userId]);
		}
	}

	/**
	 * Verify schema, hooks, realms, and full REST API workflows against live MariaDB.
	 *
	 * @return void
	 */
	public function testSchemaHooksRealmsAndEndToEndApiFlow(): void {
		$schema = new Schema(false);
		$this->assertTrue($schema->isCurrent());
		$this->assertTrue($schema->hooksRegistered());

		$realmCount = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_realms WHERE plugin = ?', ['rest']);
		$this->assertSame(count(Pages::realms()), $realmCount);

		foreach (array_keys(Schema::tables()) as $table) {
			$exists = (int) db_fetch_cell_prepared(
				'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
				[$table]
			);
			$this->assertSame(1, $exists, sprintf('Expected table %s to exist in MariaDB', $table));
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
		$this->assertSame(200, $specResp->statusCode);
		$this->assertSame('3.1.0', $specResp->body['openapi'] ?? null);

		// Create a site with AIP-155 request_id idempotency key and replay it twice.
		$reqId = \Somethingwithproof\Api\Aip\OperationManager::generateUuidV4();
		$siteName = 'CI Integration Site ' . $reqId;
		$payload = json_encode(['display_name' => $siteName, 'city' => 'San Jose', 'country' => 'US'], JSON_THROW_ON_ERROR);

		$create1 = $router->handle(new Request('POST', '/v1/sites', ['request_id' => $reqId], $auth, $payload));
		$this->assertSame(201, $create1->statusCode);
		$siteId   = (int) ($create1->body['id'] ?? 0);
		$siteEtag = (string) ($create1->headers['ETag'] ?? '');
		$this->assertGreaterThan(0, $siteId);

		$create2 = $router->handle(new Request('POST', '/v1/sites', ['request_id' => $reqId], $auth, $payload));
		$this->assertSame(201, $create2->statusCode);
		$this->assertSame('true', $create2->headers['X-Idempotent-Replay'] ?? null);
		$this->assertSame($siteId, $create2->body['id'] ?? 0);

		$siteDbCount = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM sites WHERE name = ?', [$siteName]);
		$this->assertSame(1, $siteDbCount);

		// Stale ETag update fails with 409 ABORTED; matching ETag succeeds.
		$stalePatch = $router->handle(new Request(
			'PATCH',
			'/v1/sites/' . $siteId,
			['update_mask' => 'city'],
			$auth + ['If-Match' => '"stale00000000"'],
			json_encode(['city' => 'Oakland'], JSON_THROW_ON_ERROR)
		));
		$this->assertSame(409, $stalePatch->statusCode);
		$this->assertSame(ErrorStatus::ABORTED, $stalePatch->body['error']['status'] ?? null);

		$goodPatch = $router->handle(new Request(
			'PATCH',
			'/v1/sites/' . $siteId,
			['update_mask' => 'city'],
			$auth + ['If-Match' => $siteEtag],
			json_encode(['city' => 'Oakland'], JSON_THROW_ON_ERROR)
		));
		$this->assertSame(200, $goodPatch->statusCode);
		$this->assertSame('Oakland', $goodPatch->body['city'] ?? null);

		// Create a device, queue an AIP-151 :poll LRO, and cancel it in MariaDB.
		$devCreate = $router->handle(new Request(
			'POST',
			'/v1/devices',
			[],
			$auth,
			json_encode(['description' => 'CI Switch', 'hostname' => '127.0.0.1', 'site_id' => $siteId], JSON_THROW_ON_ERROR)
		));
		$this->assertSame(201, $devCreate->statusCode);
		$devId = (int) ($devCreate->body['id'] ?? 0);

		$pollOp = $router->handle(new Request('POST', '/v1/devices/' . $devId . ':poll', [], $auth));
		$this->assertSame(202, $pollOp->statusCode);
		$opId = (string) ($pollOp->body['id'] ?? '');

		$cancelOp = $router->handle(new Request('POST', '/v1/operations/' . $opId . ':cancel', [], $auth));
		$this->assertSame(200, $cancelOp->statusCode);
		$this->assertTrue($cancelOp->body['done'] ?? false);

		// A cancelled job is never dispatched. An unconfigured device reaches a terminal error.
		$noQueries = $router->handle(new Request('POST', '/v1/devices/' . $devId . ':reindex', [], $auth));
		$this->assertSame(202, $noQueries->statusCode);
		\Somethingwithproof\Api\Integration\DeviceOperations::run();
		$this->assertSame('CANCELLED', $repo->getOperation($opId)['error']['status']);
		$finished = $repo->getOperation($noQueries->body['id']);
		$this->assertTrue($finished['done']);
		$this->assertSame('FAILED_PRECONDITION', $finished['error']['status']);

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
		$this->assertSame($beforeNested['operations_pending'] + 1, $nestedStats['operations_pending']);
		$this->assertSame($beforeNested['operations_running'], $nestedStats['operations_running']);
		$repo->deleteOperation($nestedOpId);

		// Verify 3-tier realm inheritance: a read-only token for admin user 1 (granted default api_admin.php)
		// receives HTTP 200 on GET /v1/operations instead of 403.
		$readOnly = $tokens->create(1, 'ci-readonly-pat', ['read'], time() + 3600, [], time());
		$readAuth = ['Authorization' => 'Bearer ' . $readOnly['token']];
		$opsResp  = $router->handle(new Request('GET', '/v1/operations', [], $readAuth));
		$this->assertSame(200, $opsResp->statusCode);
		$tokens->revoke((string) $readOnly['resource']['id'], 1, true, time());

		// Verify self-graphing script-server telemetry and redacted doctor hooks on live MariaDB.
		$called_by_script_server = true;
		require_once dirname(__DIR__, 2) . '/scripts/ss_api_stats.php';
		$metricsLine = ss_api_stats();
		$this->assertMatchesRegularExpression('/(?:^| )active_tokens:' . ($before['active_tokens'] + 1) . '(?: |$)/', $metricsLine);
		$this->assertMatchesRegularExpression('/(?:^| )idempotency_keys:' . ($before['idempotency_keys'] + 1) . '(?: |$)/', $metricsLine);
		$this->assertStringContainsString('registered_collections:', $metricsLine);
		$this->assertStringNotContainsString('cacti_pat_', $metricsLine);

		$checks = api_doctor_register_checks(['mode' => 'run', 'plugin' => 'rest']);
		$this->assertCount(4, $checks);
		$this->assertSame('api.token_hygiene', $checks[0]['id']);
		$this->assertSame('rest', $checks[0]['plugin']);
		$this->assertContains($checks[0]['status'], ['ok', 'warn', 'fail', 'info']);

		$debugInfo = api_doctor_register_debug_info(['plugin' => 'rest']);
		$this->assertCount(1, $debugInfo);
		$this->assertSame('api.overview', $debugInfo[0]['id']);
		$this->assertSame('rest', $debugInfo[0]['plugin']);
		$this->assertTrue($debugInfo[0]['fields']['redacted']['value'] ?? false);
		$this->assertSame($before['active_tokens'] + 1, $debugInfo[0]['fields']['active_tokens']['value'] ?? 0);
		$debugJson = json_encode($debugInfo, JSON_THROW_ON_ERROR);
		$this->assertStringNotContainsString($issued['token'], $debugJson);

		// Clean up created records and revoke token; verify revoked token returns 401.
		db_execute_prepared('INSERT INTO host_graph (host_id, graph_template_id) VALUES (?, ?)', [$devId, 999999]);
		$this->assertSame(204, $router->handle(new Request('DELETE', '/v1/devices/' . $devId, [], $auth))->statusCode);
		$this->assertNull($repo->getDevice((int) $devId));
		$this->assertSame(0, (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM host_graph WHERE host_id = ?', [$devId]));
		// An offline remote collector keeps a tombstone until Cacti can replicate the deletion.
		$remote = $repo->createDevice(['description' => 'offline-collector fixture', 'hostname' => 'remote.invalid', 'poller_id' => 999999]);
		$this->assertNotNull($remote);
		$remoteId = (int) $remote['id'];
		try {
			db_execute_prepared('INSERT INTO host_graph (host_id, graph_template_id) VALUES (?, ?)', [$remoteId, 999999]);
			$this->assertSame(204, $router->handle(new Request('DELETE', '/v1/devices/' . $remoteId, [], $auth))->statusCode);
			$this->assertNull($repo->getDevice($remoteId));
			$this->assertSame('on', db_fetch_cell_prepared('SELECT deleted FROM host WHERE id = ?', [$remoteId]));
			$this->assertSame(0, (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM host_graph WHERE host_id = ?', [$remoteId]));
		} finally {
			db_execute_prepared('DELETE FROM host WHERE id = ?', [$remoteId]);
		}
		$this->assertSame(204, $router->handle(new Request('DELETE', '/v1/sites/' . $siteId, [], $auth))->statusCode);
		$this->assertSame(200, $router->handle(new Request('POST', '/v1/tokens/' . $tokenId . ':revoke', [], $auth))->statusCode);
		$this->assertSame(401, $router->handle(new Request('GET', '/v1/sites', [], $auth))->statusCode);
	}
}
