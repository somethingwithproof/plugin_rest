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

namespace Somethingwithproof\Api\Tests\Unit\Aip;

use Somethingwithproof\Api\Aip\ApiException;
use Somethingwithproof\Api\Aip\ErrorStatus;
use Somethingwithproof\Api\Aip\Etag;
use Somethingwithproof\Api\Aip\IdempotencyStore;
use Somethingwithproof\Api\Aip\OperationManager;
use Somethingwithproof\Api\Auth\TokenService;
use Somethingwithproof\Api\Extension\ResourceRegistry;
use Somethingwithproof\Api\Http\Request;
use Somethingwithproof\Api\Http\Router;
use Somethingwithproof\Api\Repository\InMemoryApiRepository;
use Somethingwithproof\Api\Settings;

/**
 * Regression tests for deterministic replay, non-duplicate mutations,
 * optimistic concurrency, and Long-Running Operation state transitions
 * grounded in Helland (ACM Queue 2012, "Idempotence Is Not a Medical Condition")
 * and Fielding (2000).
 */

it('overlapping and interrupted requests share one reservation', function () {
		$repository = InMemoryApiRepository::withDefaultFixtures();
		$store = new IdempotencyStore($repository, 30);
		$id = 'e27f51d4-17d9-425b-8840-1ef80db9cdac';
		$hash = str_repeat('b', 64);
		$store->reserve($id, 1, 'POST', '/v1/sites', $hash, 100);
		foreach (['reserve', 'lookup'] as $attempt) {
			try {
				$store->$attempt($id, 1, 'POST', '/v1/sites', $hash, 101);
				$this->fail('An unfinished request must retain its claim.');
			} catch (ApiException $error) {
				expect($error->errorStatus->httpCode)->toBe(409);
			}
		}
		$store->record($id, 1, 'POST', '/v1/sites', $hash, 201, ['id' => 7], 100, reserved: true);
		expect($store->lookup($id, 1, 'POST', '/v1/sites', $hash, 102)['body'])->toBe(['id' => 7]);
		$store->reserve($id, 1, 'POST', '/v1/sites', $hash, 131);
		expect(static function () use ($store, $id, $hash): void {
			$store->record($id, 1, 'POST', '/v1/sites', $hash, 201, ['id' => 8], 100, reserved: true);
		})->toThrow(ApiException::class);
	});

it('etag determinism and lost update prevention', function () {
		$tag1 = Etag::compute(['b' => 2, 'a' => 1, 'nested' => ['y' => true, 'x' => false]]);
		$tag2 = Etag::compute(['a' => 1, 'b' => 2, 'nested' => ['x' => false, 'y' => true], 'etag' => 'ignored']);
		expect($tag2)->toBe($tag1);

		expect(Etag::matches($tag1, $tag2))->toBeTrue();
		expect(Etag::matches($tag1, 'W/' . $tag2))->toBeTrue();
		expect(Etag::matches($tag1, '"other", ' . $tag2))->toBeTrue();
		expect(Etag::matches($tag1, '*'))->toBeTrue();
		expect(Etag::matches($tag1, '"stale-etag"'))->toBeFalse();
		expect(Etag::matches('"abc"', '"abc,other"'))->toBeFalse();

		// HTTP If-Match enforces RFC 9110 strong comparison and complete entity-tag splitting.
		expect(Etag::matchesIfMatch($tag1, $tag2))->toBeTrue();
		expect(Etag::matchesIfMatch($tag1, '*'))->toBeTrue();
		expect(Etag::matchesIfMatch($tag1, '"other", ' . $tag2))->toBeTrue();
		expect(Etag::matchesIfMatch($tag1, 'W/' . $tag2))->toBeFalse();
		expect(Etag::matchesIfMatch('"abc"', '"abc,other"'))->toBeFalse();
		expect(Etag::matchesIfMatch('"abc"', '"abc"trailing, "other"'))->toBeFalse();
		expect(Etag::matchesIfMatch('"abc"', '"unterminated'))->toBeFalse();
		expect(Etag::matchesIfMatch('"abc"', 'unquoted, "abc"'))->toBeTrue();
		expect(Etag::matchesIfMatch('"abc"', str_repeat('"a,b,c",', 10) . '"abc"'))->toBeTrue();
		expect(Etag::matchesIfMatch('"abc"', str_repeat('"nope",', 32) . '"abc"'))->toBeFalse();

		// Weak If-Match header must fail assertMatch with 409 ABORTED while weak body etag still works.
		Etag::assertMatch($tag1, null, 'W/' . $tag2, 'devices/1');

		try {
			Etag::assertMatch($tag1, 'W/' . $tag2, null, 'devices/1');
			$this->fail('Expected weak If-Match header to throw 409 ABORTED');
		} catch (ApiException $e) {
			expect($e->errorStatus->httpCode)->toBe(409);
			expect($e->errorStatus->status)->toBe(ErrorStatus::ABORTED);
		}

		// Concurrent modification check must reject stale ETag with 409 ABORTED.
		try {
			Etag::assertMatch($tag1, '"stale-etag"', null, 'devices/1');
			$this->fail('Expected stale ETag to throw 409 ABORTED');
		} catch (ApiException $e) {
			expect($e->errorStatus->httpCode)->toBe(409);
			expect($e->errorStatus->status)->toBe(ErrorStatus::ABORTED);
		}
	});

it('idempotency deterministic replay and zero duplicate mutations', function () {
		$repo     = InMemoryApiRepository::withDefaultFixtures();
		$tokens   = new TokenService($repo);
		$issued   = $tokens->create(1, 'idempotency-test', ['read', 'write', 'admin'], null, [], 1700000000);
		$router   = new Router($repo, new Settings(), new ResourceRegistry(), 'secret-key-0123456789abcdef01234567');
		$reqId    = '550e8400-e29b-41d4-a716-446655440000';
		$payload1 = json_encode(['display_name' => 'Edge Site', 'city' => 'Austin'], JSON_THROW_ON_ERROR);
		$payload2 = json_encode(['city' => 'Austin', 'display_name' => 'Edge Site'], JSON_THROW_ON_ERROR);

		$initialCount = count($repo->sites);

		// First execution commits the site.
		$r1 = $router->handle(new Request(
			method: 'POST',
			path: '/v1/sites',
			query: ['request_id' => $reqId],
			headers: ['Authorization' => 'Bearer ' . $issued['token'], 'Content-Type' => 'application/json'],
			rawBody: $payload1
		), 1700000100);

		expect($r1->statusCode)->toBe(201);
		expect(count($repo->sites))->toBe($initialCount + 1);

		// Second and third retries with equivalent JSON (even with reordered keys) replay identically without creating duplicates.
		$r2 = $router->handle(new Request(
			method: 'POST',
			path: '/v1/sites',
			headers: [
				'Authorization'   => 'Bearer ' . $issued['token'],
				'Content-Type'    => 'application/json',
				'Idempotency-Key' => $reqId,
			],
			rawBody: $payload2
		), 1700000200);

		expect($r2->statusCode)->toBe(201);
		expect($r2->headers['X-Idempotent-Replay'] ?? null)->toBe('true');
		expect($r2->body)->toBe($r1->body);
		expect(count($repo->sites))->toBe($initialCount + 1);

		// Reusing the same request_id with a different payload must fail closed with 409 ABORTED.
		$r3 = $router->handle(new Request(
			method: 'POST',
			path: '/v1/sites',
			query: ['request_id' => $reqId],
			headers: ['Authorization' => 'Bearer ' . $issued['token'], 'Content-Type' => 'application/json'],
			rawBody: json_encode(['display_name' => 'Different Site', 'city' => 'Dallas'], JSON_THROW_ON_ERROR)
		), 1700000300);

		expect($r3->statusCode)->toBe(409);
		expect($r3->body['error']['status'] ?? null)->toBe(ErrorStatus::ABORTED);
		expect(count($repo->sites))->toBe($initialCount + 1);
	});

it('idempotency deep payload round trip', function () {
		$repo  = new InMemoryApiRepository();
		$store = new IdempotencyStore($repo);
		$reqId = '660e8400-e29b-41d4-a716-446655440000';
		$hash  = IdempotencyStore::fingerprint(1, 'POST', '/v1/sites', ['display_name' => 'Deep']);

		$nested = ['leaf' => 'ok'];

		for ($i = 0; $i < 40; $i++) {
			$nested = ['level' => $nested];
		}

		$store->record($reqId, 1, 'POST', '/v1/sites', $hash, 201, $nested, 1700000000);
		$replayed = $store->lookup($reqId, 1, 'POST', '/v1/sites', $hash, 1700000010);
		expect($replayed)->not->toBeNull();
		expect($replayed['status_code'])->toBe(201);
		expect($replayed['body'])->toBe($nested);
	});

it('idempotency rejects non uuid v4', function () {
		expect(static function (): void {
			IdempotencyStore::validateRequestId('not-a-uuid-v4');
		})->toThrow(ApiException::class);
	});

it('operation manager lifecycle and idempotent cancel', function () {
		$repo = InMemoryApiRepository::withDefaultFixtures();
		$ops  = new OperationManager($repo);

		$created = $ops->create(1, 'device.poll', 'devices/1', ['deviceId' => 1], 1700000000);
		$opId    = (string) $created['id'];
		expect($created['done'])->toBeFalse();
		expect($created['name'])->toBe('operations/' . $opId);

		// Non-owner non-admin cannot inspect another user's operation.
		try {
			$ops->get($opId, 2, false);
			$this->fail('Expected 403 PERMISSION_DENIED for foreign user');
		} catch (ApiException $e) {
			expect($e->errorStatus->httpCode)->toBe(403);
		}

		// Cancel transitions to done=true with CANCELLED status; repeated cancel is idempotent.
		$c1 = $ops->cancel($opId, 1, false, 1700000010);
		$c2 = $ops->cancel($opId, 1, false, 1700000020);
		expect($c1['done'])->toBeTrue();
		expect($c1['error']['status'] ?? null)->toBe(ErrorStatus::CANCELLED);
		expect($c2)->toBe($c1);

		// Completed operation cannot be cancelled after completion.
		$op2       = $ops->create(1, 'device.reindex', 'devices/1', [], 1700000030);
		$completed = $ops->complete((string) $op2['id'], ['reindexed' => true], 1700000040);
		expect($completed['done'])->toBeTrue();
		expect($completed['response'])->toBe(['reindexed' => true]);

		try {
			$ops->cancel((string) $op2['id'], 1, true, 1700000050);
			$this->fail('Expected FAILED_PRECONDITION cancelling completed operation');
		} catch (ApiException $e) {
			expect($e->errorStatus->status)->toBe(ErrorStatus::FAILED_PRECONDITION);
		}

		// Failed operation records canonical google.rpc.Status error.
		$op3    = $ops->create(1, 'device.poll', 'devices/1', [], 1700000060);
		$failed = $ops->fail((string) $op3['id'], new ErrorStatus(ErrorStatus::DEADLINE_EXCEEDED, 'SNMP timeout'), 1700000070);
		expect($failed['done'])->toBeTrue();
		expect($failed['error']['status'] ?? null)->toBe(ErrorStatus::DEADLINE_EXCEEDED);

		$ops->delete($opId, 1, false);
		expect($repo->getOperation($opId))->toBeNull();
	});
