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

namespace Somethingwithproof\Api\Tests\Security;

use Somethingwithproof\Api\Aip\ErrorStatus;
use Somethingwithproof\Api\Auth\TokenService;
use Somethingwithproof\Api\Extension\ResourceRegistry;
use Somethingwithproof\Api\Http\Request;
use Somethingwithproof\Api\Http\Router;
use Somethingwithproof\Api\Repository\InMemoryApiRepository;
use Somethingwithproof\Api\Settings;

/**
 * Adversarial security test suite covering SQL injection in AIP-160/132,
 * mass assignment bypassing update_mask, optimistic concurrency conflicts,
 * idempotency tampering, privilege escalation, IDOR across Cacti realms and
 * object ACLs, session CSRF enforcement, oversized payloads, and rate limits.
 */

it('sql injection in filter and order by blocked', function () {
		$repo   = InMemoryApiRepository::withDefaultFixtures();
		$admin  = (new TokenService($repo))->create(1, 'sec', ['read', 'write', 'admin'], null, [], 1700000000);
		$auth   = ['Authorization' => 'Bearer ' . $admin['token']];
		$router = new Router($repo, new Settings(), new ResourceRegistry(), 'secret-key-0123456789abcdef01234567');

		$payloads = [
			'hostname = "10.0.0.1"; DROP TABLE host; --',
			'snmp_community = "public"',
			'snmp_password : "secret"',
			'1 = 1 OR description = "x"',
			str_repeat('(', 25) . 'id = 1' . str_repeat(')', 25),
		];

		foreach ($payloads as $filter) {
			$resp = $router->handle(new Request('GET', '/v1/devices', ['filter' => $filter], $auth), 1700000010);
			expect($resp->statusCode)->toBe(400, 'Filter payload must fail closed: ' . $filter);
			expect($resp->body['error']['status'] ?? null)->toBe(ErrorStatus::INVALID_ARGUMENT);
		}

		$orderResp = $router->handle(new Request('GET', '/v1/devices', ['order_by' => 'id; DROP TABLE host'], $auth), 1700000011);
		expect($orderResp->statusCode)->toBe(400);
	});

it('mass assignment bypassing update mask blocked', function () {
		$repo   = InMemoryApiRepository::withDefaultFixtures();
		$admin  = (new TokenService($repo))->create(1, 'sec', ['read', 'write', 'admin'], null, [], 1700000000);
		$auth   = ['Authorization' => 'Bearer ' . $admin['token'], 'Content-Type' => 'application/json'];
		$router = new Router($repo, new Settings(), new ResourceRegistry(), 'secret-key-0123456789abcdef01234567');

		// Immutable field in update_mask fails with 400 INVALID_ARGUMENT + BadRequest fieldViolations.
		$immResp = $router->handle(new Request(
			'PATCH',
			'/v1/devices/1',
			['update_mask' => 'id,status'],
			$auth,
			json_encode(['id' => 999, 'status' => 99], JSON_THROW_ON_ERROR)
		), 1700000010);
		expect($immResp->statusCode)->toBe(400);
		expect($immResp->body['error']['status'] ?? null)->toBe(ErrorStatus::INVALID_ARGUMENT);

		// Extra fields not listed in update_mask must be silently dropped (not mutated).
		$patchResp = $router->handle(new Request(
			'PATCH',
			'/v1/devices/1',
			['update_mask' => 'location'],
			$auth,
			json_encode(['location' => 'Rack B2', 'hostname' => 'evil.attacker.net', 'poller_id' => 99], JSON_THROW_ON_ERROR)
		), 1700000011);
		expect($patchResp->statusCode)->toBe(200);
		expect($patchResp->body['location'])->toBe('Rack B2');
		expect($patchResp->body['hostname'])->toBe('10.0.0.1');
		expect($patchResp->body['poller_id'])->toBe(1);
	});

it('stale etag returns409 aborted', function () {
		$repo   = InMemoryApiRepository::withDefaultFixtures();
		$admin  = (new TokenService($repo))->create(1, 'sec', ['read', 'write', 'admin'], null, [], 1700000000);
		$auth   = ['Authorization' => 'Bearer ' . $admin['token'], 'Content-Type' => 'application/json'];
		$router = new Router($repo, new Settings(), new ResourceRegistry(), 'secret-key-0123456789abcdef01234567');

		$patch = $router->handle(new Request(
			'PATCH',
			'/v1/devices/1',
			['update_mask' => 'location'],
			$auth + ['If-Match' => '"stale000000000000"'],
			json_encode(['location' => 'Rack Z'], JSON_THROW_ON_ERROR)
		), 1700000010);
		expect($patch->statusCode)->toBe(409);
		expect($patch->body['error']['status'] ?? null)->toBe(ErrorStatus::ABORTED);

		$del = $router->handle(new Request('DELETE', '/v1/devices/1', [], $auth + ['If-Match' => '"stale000000000000"']), 1700000011);
		expect($del->statusCode)->toBe(409);
		expect($repo->getDevice(1))->not->toBeNull();
	});

it('rbac object acl idor and privilege escalation blocked', function () {
		$repo                   = InMemoryApiRepository::withDefaultFixtures();
		$repo->deniedDevices[2] = [1];
		$repo->deniedGraphs[2]  = [10];
		$repo->deniedTrees[2]   = [1];

		$tokens = new TokenService($repo);
		$admin  = $tokens->create(1, 'admin-secret', ['read', 'write', 'admin'], null, [], 1700000000);
		$viewer = $tokens->create(2, 'viewer-read', ['read'], null, [], 1700000000);
		$vWrite = $tokens->create(2, 'viewer-write', ['read', 'write'], null, [], 1700000000);
		$router = new Router($repo, new Settings(), new ResourceRegistry(), 'secret-key-0123456789abcdef01234567');

		// User 2 lacks sites.php realm -> 403 PERMISSION_DENIED.
		$sitesResp = $router->handle(new Request('GET', '/v1/sites', [], ['Authorization' => 'Bearer ' . $viewer['token']]), 1700000010);
		expect($sitesResp->statusCode)->toBe(403);

		// User 2 has host.php realm, but object ACL denies device 1 -> hidden in list, 403 on direct get.
		$devList = $router->handle(new Request('GET', '/v1/devices', [], ['Authorization' => 'Bearer ' . $viewer['token']]), 1700000011);
		expect($devList->statusCode)->toBe(200);
		expect($devList->body['totalSize'])->toBe(0);

		$devGet = $router->handle(new Request('GET', '/v1/devices/1', [], ['Authorization' => 'Bearer ' . $viewer['token']]), 1700000012);
		expect($devGet->statusCode)->toBe(403);

		// User 2 cannot access denied graph or tree directly.
		expect($router->handle(new Request('GET', '/v1/graphs/10', [], ['Authorization' => 'Bearer ' . $viewer['token']]), 1700000013)->statusCode)->toBe(403);
		expect($router->handle(new Request('GET', '/v1/trees/1', [], ['Authorization' => 'Bearer ' . $viewer['token']]), 1700000014)->statusCode)->toBe(403);

		// User 2 with data_sources.php realm cannot read data sources belonging to a denied device (IDOR blocked).
		$repo->userRealms[2][] = 'data_sources.php';
		$dsList                = $router->handle(new Request('GET', '/v1/dataSources', [], ['Authorization' => 'Bearer ' . $viewer['token']]), 1700000014);
		expect($dsList->statusCode)->toBe(200);
		expect($dsList->body['totalSize'])->toBe(0);
		expect($router->handle(new Request('GET', '/v1/dataSources/20', [], ['Authorization' => 'Bearer ' . $viewer['token']]), 1700000014)->statusCode)->toBe(403);

		// User 2 cannot view or revoke User 1's token (IDOR blocked).
		$adminTokenId = (string) $admin['resource']['id'];
		expect($router->handle(new Request('GET', '/v1/tokens/' . $adminTokenId, [], ['Authorization' => 'Bearer ' . $vWrite['token']]), 1700000015)->statusCode)->toBe(403);
		expect($router->handle(new Request('POST', '/v1/tokens/' . $adminTokenId . ':revoke', [], ['Authorization' => 'Bearer ' . $vWrite['token']]), 1700000016)->statusCode)->toBe(403);

		// User 2 with write scope cannot mint an admin-scoped token (privilege escalation blocked).
		$esc = $router->handle(new Request(
			'POST',
			'/v1/tokens',
			[],
			['Authorization' => 'Bearer ' . $vWrite['token'], 'Content-Type' => 'application/json'],
			json_encode(['display_name' => 'Escalate', 'scopes' => ['admin']], JSON_THROW_ON_ERROR)
		), 1700000017);
		expect($esc->statusCode)->toBe(403);

		// Read-only token cannot perform write mutations.
		$roWrite = $router->handle(new Request(
			'POST',
			'/v1/devices',
			[],
			['Authorization' => 'Bearer ' . $viewer['token'], 'Content-Type' => 'application/json'],
			json_encode(['description' => 'Unauthorized', 'hostname' => '10.9.9.9'], JSON_THROW_ON_ERROR)
		), 1700000018);
		expect($roWrite->statusCode)->toBe(403);
	});

it('session csrf body limits content type and brute force rate limit', function () {
		$repo     = InMemoryApiRepository::withDefaultFixtures();
		$settings = new Settings(rateLimitPerMin: 2, maxBodyBytes: 128);
		$router   = new Router(
			$repo,
			$settings,
			new ResourceRegistry(),
			'secret-key-0123456789abcdef01234567',
			'0.1.0',
			static fn (string $token): bool => hash_equals('valid-csrf-token', $token)
		);

		// Session-authenticated write without CSRF token fails with 403.
		$noCsrf = $router->handle(new Request(
			method: 'POST',
			path: '/v1/sites',
			headers: ['Content-Type' => 'application/json'],
			rawBody: json_encode(['display_name' => 'CSRF Site'], JSON_THROW_ON_ERROR),
			sessionUserId: 1
		), 1700000010);
		expect($noCsrf->statusCode)->toBe(403);

		// Session-authenticated write with wrong Content-Type fails with 400.
		$badCt = $router->handle(new Request(
			method: 'POST',
			path: '/v1/sites',
			headers: ['Content-Type' => 'text/plain', 'X-CSRF-Token' => 'valid-csrf-token'],
			rawBody: '{"display_name":"Text"}',
			sessionUserId: 1
		), 1700000011);
		expect($badCt->statusCode)->toBe(400);

		// Oversized body (> 128 bytes) fails with 400.
		$tooBig = $router->handle(new Request(
			method: 'POST',
			path: '/v1/sites',
			headers: ['Content-Type' => 'application/json', 'X-CSRF-Token' => 'valid-csrf-token'],
			rawBody: json_encode(['display_name' => str_repeat('A', 200)], JSON_THROW_ON_ERROR),
			sessionUserId: 1
		), 1700000012);
		expect($tooBig->statusCode)->toBe(400);

		// Repeated invalid bearer tokens from the same IP trigger 429 RESOURCE_EXHAUSTED.
		$badTok = 'cacti_pat_deadbeef_' . str_repeat('0', 48);
		expect($router->handle(new Request('GET', '/v1/sites', [], ['Authorization' => 'Bearer ' . $badTok], '', '203.0.113.10'), 1700000020)->statusCode)->toBe(401);
		expect($router->handle(new Request('GET', '/v1/sites', [], ['Authorization' => 'Bearer ' . $badTok], '', '203.0.113.10'), 1700000021)->statusCode)->toBe(401);
		$rlResp = $router->handle(new Request('GET', '/v1/sites', [], ['Authorization' => 'Bearer ' . $badTok], '', '203.0.113.10'), 1700000022);
		expect($rlResp->statusCode)->toBe(429);
		expect($rlResp->resolvedHeaders())->toHaveKey('Retry-After');
	});

it('idempotency secret redaction replay auth and query binding', function () {
		$repo      = InMemoryApiRepository::withDefaultFixtures();
		$tokens    = new TokenService($repo);
		$writeTok  = $tokens->create(1, 'writer', ['read', 'write', 'admin'], null, [], 1700000000);
		$readTok   = $tokens->create(1, 'reader', ['read'], null, [], 1700000000);
		$router    = new Router($repo, new Settings(), new ResourceRegistry(), 'secret-key-0123456789abcdef01234567');
		$writeAuth = ['Authorization' => 'Bearer ' . $writeTok['token'], 'Content-Type' => 'application/json'];
		$readAuth  = ['Authorization' => 'Bearer ' . $readTok['token'], 'Content-Type' => 'application/json'];

		// Keyed POST /v1/tokens returns plainTextToken once, never stores it in idempotency table.
		$tokReqId   = '880e8400-e29b-41d4-a716-446655440001';
		$tokPayload = json_encode(['display_name' => 'IdemToken', 'scopes' => ['read']], JSON_THROW_ON_ERROR);
		$t1         = $router->handle(new Request('POST', '/v1/tokens', ['request_id' => $tokReqId], $writeAuth, $tokPayload), 1700000010);
		expect($t1->statusCode)->toBe(201);
		$plain = (string) ($t1->body['plainTextToken'] ?? '');
		expect($plain)->toStartWith('cacti_pat_');

		$cachedRec = $repo->getIdempotencyRecord('1:' . $tokReqId, 1700000011);
		expect($cachedRec)->not->toBeNull();
		expect($cachedRec['response_json'])->not->toContain($plain);
		expect($cachedRec['response_json'])->not->toContain('plainTextToken');

		// Replay returns 201 without creating a duplicate token and without exposing plaintext secret.
		$tokenCountBefore = count($repo->tokens);
		$t2               = $router->handle(new Request('POST', '/v1/tokens', ['request_id' => $tokReqId], $writeAuth, $tokPayload), 1700000012);
		expect($t2->statusCode)->toBe(201);
		expect($t2->headers['X-Idempotent-Replay'] ?? null)->toBe('true');
		expect($t2->body ?? [])->not->toHaveKey('plainTextToken');
		expect(count($repo->tokens))->toBe($tokenCountBefore);

		// Read-only token for the same user cannot replay a cached write response.
		$siteReqId   = '880e8400-e29b-41d4-a716-446655440002';
		$sitePayload = json_encode(['display_name' => 'Protected Site'], JSON_THROW_ON_ERROR);
		$s1          = $router->handle(new Request('POST', '/v1/sites', ['request_id' => $siteReqId], $writeAuth, $sitePayload), 1700000020);
		expect($s1->statusCode)->toBe(201);

		$sReplayRo = $router->handle(new Request('POST', '/v1/sites', ['request_id' => $siteReqId], $readAuth, $sitePayload), 1700000021);
		expect($sReplayRo->statusCode)->toBe(403);
		expect($sReplayRo->body['error']['status'] ?? null)->toBe(ErrorStatus::PERMISSION_DENIED);

		// Changing update_mask query param with the same request_id and body fails closed with 409 ABORTED.
		$patchReqId   = '880e8400-e29b-41d4-a716-446655440003';
		$patchPayload = json_encode(['city' => 'Austin', 'country' => 'US'], JSON_THROW_ON_ERROR);
		$p1           = $router->handle(new Request('PATCH', '/v1/sites/1', ['request_id' => $patchReqId, 'update_mask' => 'city'], $writeAuth, $patchPayload), 1700000030);
		expect($p1->statusCode)->toBe(200);

		$p2 = $router->handle(new Request('PATCH', '/v1/sites/1', ['request_id' => $patchReqId, 'update_mask' => 'country'], $writeAuth, $patchPayload), 1700000031);
		expect($p2->statusCode)->toBe(409);
		expect($p2->body['error']['status'] ?? null)->toBe(ErrorStatus::ABORTED);

		// Malformed CIDR suffix must never degrade to /0 wildcard match.
		expect(TokenService::ipMatchesAnyCidr('192.168.1.1', ['10.0.0.1/abc']))->toBeFalse();
	});

it('idempotency if match204 ownership scopes and disabled extension replay', function () {
		$repo       = InMemoryApiRepository::withDefaultFixtures();
		$repo->userRealms[1][] = 'ext_view.php';
		$repo->userRealms[1][] = 'ext_write.php';
		$tokens     = new TokenService($repo);
		$adminTok   = $tokens->create(1, 'admin', ['read', 'write', 'admin'], null, [], 1700000000);
		$writeOnly  = $tokens->create(1, 'write-only', ['read', 'write'], null, [], 1700000000);
		$user2Tok   = $tokens->create(2, 'user2-owned', ['read'], null, [], 1700000000);
		$adminAuth  = ['Authorization' => 'Bearer ' . $adminTok['token'], 'Content-Type' => 'application/json'];
		$writeAuth  = ['Authorization' => 'Bearer ' . $writeOnly['token'], 'Content-Type' => 'application/json'];

		$extCalls = 0;
		$registry = new ResourceRegistry();
		$registry->dispatchHooks([
			[
				'name'     => 'extmod',
				'file'     => 'setup.php',
				'function' => static function () use (&$extCalls): array {
					return [[
						'plugin'      => 'extmod',
						'collection'  => 'extmodItems',
						'singleton'   => 'extmodItem',
						'realm_read'  => 'ext_view.php',
						'realm_write' => 'ext_write.php',
						'handlers'    => [
							'list'   => static fn (): array => [],
							'create' => static function (array $body) use (&$extCalls): array {
								$extCalls++;

								if (($body['mode'] ?? '') === 'deep') {
									$node = ['leaf' => 'ok'];

									for ($i = 0; $i < 66; $i++) {
										$node = ['lvl' => $node];
									}

									return $node;
								}

								if (($body['mode'] ?? '') === 'badfloat') {
									return ['value' => INF];
								}

								return ['id' => 'ext-1', 'name' => 'extmodItems/ext-1'];
							},
						],
					]];
				},
			],
		]);

		$router = new Router($repo, new Settings(), $registry, 'secret-key-0123456789abcdef01234567');

		// 1. If-Match is bound into fingerprint: identical retry replays 200; changed If-Match conflicts 409.
		$siteGet  = $router->handle(new Request('GET', '/v1/sites/1', [], $adminAuth), 1700000010);
		$siteEtag = (string) ($siteGet->headers['ETag'] ?? '');
		$imReqId  = '990e8400-e29b-41d4-a716-446655440001';
		$imBody   = json_encode(['city' => 'Denver'], JSON_THROW_ON_ERROR);

		$im1 = $router->handle(new Request('PATCH', '/v1/sites/1', ['request_id' => $imReqId, 'update_mask' => 'city'], $adminAuth + ['If-Match' => $siteEtag], $imBody), 1700000011);
		expect($im1->statusCode)->toBe(200);

		$im2 = $router->handle(new Request('PATCH', '/v1/sites/1', ['request_id' => $imReqId, 'update_mask' => 'city'], $adminAuth + ['If-Match' => $siteEtag], $imBody), 1700000012);
		expect($im2->statusCode)->toBe(200);
		expect($im2->headers['X-Idempotent-Replay'] ?? null)->toBe('true');

		$imBad = $router->handle(new Request('PATCH', '/v1/sites/1', ['request_id' => $imReqId, 'update_mask' => 'city'], $adminAuth + ['If-Match' => '"different"'], $imBody), 1700000013);
		expect($imBad->statusCode)->toBe(409);

		// 2. Keyed 204 DELETE replays with null body, empty renderBody, and no Content-Type header.
		$sNew    = $router->handle(new Request('POST', '/v1/sites', [], $adminAuth, json_encode(['display_name' => 'TempDel'], JSON_THROW_ON_ERROR)), 1700000014);
		$delId   = (int) ($sNew->body['id'] ?? 0);
		$delKey  = '990e8400-e29b-41d4-a716-446655440002';
		$del1    = $router->handle(new Request('DELETE', '/v1/sites/' . $delId, ['request_id' => $delKey], $adminAuth), 1700000015);
		expect($del1->statusCode)->toBe(204);
		$del2    = $router->handle(new Request('DELETE', '/v1/sites/' . $delId, ['request_id' => $delKey], $adminAuth), 1700000016);
		expect($del2->statusCode)->toBe(204);
		expect($del2->body)->toBeNull();
		expect($del2->renderBody())->toBe('');
		expect($del2->headers['X-Idempotent-Replay'] ?? null)->toBe('true');
		expect($del2->resolvedHeaders())->not->toHaveKey('Content-Type');

		// 3. Token create with admin scope cannot be replayed by a write-only token of the same user.
		$adminCreateKey  = '990e8400-e29b-41d4-a716-446655440003';
		$adminCreateBody = json_encode(['display_name' => 'SubAdmin', 'scopes' => ['admin']], JSON_THROW_ON_ERROR);
		expect($router->handle(new Request('POST', '/v1/tokens', ['request_id' => $adminCreateKey], $adminAuth, $adminCreateBody), 1700000020)->statusCode)->toBe(201);
		expect($router->handle(new Request('POST', '/v1/tokens', ['request_id' => $adminCreateKey], $writeAuth, $adminCreateBody), 1700000021)->statusCode)->toBe(403);

		// 4. Admin deleting user 2's token cannot replay the DELETE using a non-admin token after losing admin scope.
		$u2TokId    = (string) $user2Tok['resource']['id'];
		$delU2Key   = '990e8400-e29b-41d4-a716-446655440004';
		expect($router->handle(new Request('DELETE', '/v1/tokens/' . $u2TokId, ['request_id' => $delU2Key], $adminAuth), 1700000025)->statusCode)->toBe(204);
		expect($router->handle(new Request('DELETE', '/v1/tokens/' . $u2TokId, ['request_id' => $delU2Key], $writeAuth), 1700000026)->statusCode)->toBe(403);

		// 5. Extension returning 66-level nested JSON commits and replays cleanly without failing depth limits.
		$deepKey  = '990e8400-e29b-41d4-a716-446655440005';
		$deepBody = json_encode(['mode' => 'deep'], JSON_THROW_ON_ERROR);
		$d1       = $router->handle(new Request('POST', '/v1/extmodItems', ['request_id' => $deepKey], $adminAuth, $deepBody), 1700000030);
		expect($d1->statusCode)->toBe(201);
		$callsAfterDeep = $extCalls;
		$d2       = $router->handle(new Request('POST', '/v1/extmodItems', ['request_id' => $deepKey], $adminAuth, $deepBody), 1700000031);
		expect($d2->statusCode)->toBe(201);
		expect($d2->headers['X-Idempotent-Replay'] ?? null)->toBe('true');
		expect($extCalls)->toBe($callsAfterDeep);

		// 6. Extension returning non-finite float records fallback sentinel so retry never re-executes committed handler.
		$badFloatKey  = '990e8400-e29b-41d4-a716-446655440006';
		$badFloatBody = json_encode(['mode' => 'badfloat'], JSON_THROW_ON_ERROR);
		$bf1          = $router->handle(new Request('POST', '/v1/extmodItems', ['request_id' => $badFloatKey], $adminAuth, $badFloatBody), 1700000032);
		expect($bf1->statusCode)->toBe(500);
		$callsAfterBad = $extCalls;
		$bf2          = $router->handle(new Request('POST', '/v1/extmodItems', ['request_id' => $badFloatKey], $adminAuth, $badFloatBody), 1700000033);
		expect($bf2->statusCode)->toBe(500);
		expect($extCalls)->toBe($callsAfterBad);

		// 7. Replay fails closed (404) after the extension plugin is disabled/unregistered.
		$extKey        = '990e8400-e29b-41d4-a716-446655440007';
		$extBody       = json_encode(['mode' => 'ok'], JSON_THROW_ON_ERROR);
		expect($router->handle(new Request('POST', '/v1/extmodItems', ['request_id' => $extKey], $adminAuth, $extBody), 1700000034)->statusCode)->toBe(201);
		$disabledExtRouter = new Router($repo, new Settings(), new ResourceRegistry(), 'secret-key-0123456789abcdef01234567');
		expect($disabledExtRouter->handle(new Request('POST', '/v1/extmodItems', ['request_id' => $extKey], $adminAuth, $extBody), 1700000035)->statusCode)->toBe(404);
	});
