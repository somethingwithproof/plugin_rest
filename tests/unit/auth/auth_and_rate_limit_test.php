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

namespace Somethingwithproof\Api\Tests\Unit\Auth;

use Somethingwithproof\Api\Aip\ApiException;
use Somethingwithproof\Api\Aip\ErrorStatus;
use Somethingwithproof\Api\Auth\AccessResult;
use Somethingwithproof\Api\Auth\Principal;
use Somethingwithproof\Api\Auth\RateLimiter;
use Somethingwithproof\Api\Auth\TokenService;
use Somethingwithproof\Api\Extension\ResourceRegistry;
use Somethingwithproof\Api\Http\Request;
use Somethingwithproof\Api\Http\Router;
use Somethingwithproof\Api\Pages;
use Somethingwithproof\Api\Repository\InMemoryApiRepository;
use Somethingwithproof\Api\Settings;

/**
 * Unit tests for Drupal-style AccessResult, Application Passwords TokenService,
 * and fixed-window RateLimiter.
 */

it('access result composition', function () {
		$a = AccessResult::allowed();
		$f = AccessResult::forbidden('Explicit deny');
		$n = AccessResult::neutral('No opinion');

		expect($a->andIf($a)->isAllowed())->toBeTrue();
		expect($a->andIf($n)->isNeutral())->toBeTrue();
		expect($a->andIf($f)->isForbidden())->toBeTrue();
		expect($f->andIf($a)->isForbidden())->toBeTrue();

		expect($n->orIf($a)->isAllowed())->toBeTrue();
		expect($a->orIf($f)->isForbidden())->toBeTrue();
		expect($f->orIf($a)->isForbidden())->toBeTrue();
		expect($n->orIf($n)->isNeutral())->toBeTrue();
		expect($a->orIf($f)->reason())->toBe('Explicit deny');

		expect(AccessResult::allowedIf(true)->isAllowed())->toBeTrue();
		expect(AccessResult::allowedIf(false)->isNeutral())->toBeTrue();
		expect(AccessResult::forbiddenIf(true, 'Blocked')->isForbidden())->toBeTrue();
		expect(AccessResult::forbiddenIf(false)->isNeutral())->toBeTrue();
	});

it('token service lifecycle and security controls', function () {
		$repo    = InMemoryApiRepository::withDefaultFixtures();
		$service = new TokenService($repo);
		$now     = 1700000000;

		$created = $service->create(
			1,
			'CI Automation',
			['read', 'write'],
			$now + 3600,
			['10.0.0.0/8', '2001:db8::/32'],
			$now
		);

		$rawToken = $created['token'];
		$tokenId  = (string) $created['resource']['id'];
		expect($rawToken)->toMatch(TokenService::TOKEN_PATTERN);

		// Raw token must never be stored in plaintext; only SHA-256 hash is stored.
		$stored = $repo->findTokenById($tokenId);
		expect($stored)->not->toBeNull();
		expect($stored['token_hash'])->toBe(hash('sha256', $rawToken));
		expect($created['resource'])->not->toHaveKey('token_hash');

		// Valid IPv4 and IPv6 clients authenticate and update last_used_at.
		$p1 = $service->authenticate($rawToken, '10.24.1.5', $now + 10);
		expect($p1->userId)->toBe(1);
		expect($p1->hasScope(Principal::SCOPE_WRITE))->toBeTrue();
		expect($p1->hasScope(Principal::SCOPE_READ))->toBeTrue();
		expect($p1->hasScope(Principal::SCOPE_ADMIN))->toBeFalse();
		expect($repo->findTokenById($tokenId)['last_used_at'] ?? null)->toBe($now + 10);

		$p2 = $service->authenticate($rawToken, '2001:db8::1', $now + 20);
		expect($p2->userId)->toBe(1);

		// Outside CIDR allowlist fails with 403 PERMISSION_DENIED.
		try {
			$service->authenticate($rawToken, '192.168.1.50', $now + 30);
			$this->fail('Expected CIDR rejection');
		} catch (ApiException $e) {
			expect($e->errorStatus->httpCode)->toBe(403);
		}

		// Expired token fails with 401 UNAUTHENTICATED.
		try {
			$service->authenticate($rawToken, '10.0.0.1', $now + 7200);
			$this->fail('Expected expiry rejection');
		} catch (ApiException $e) {
			expect($e->errorStatus->httpCode)->toBe(401);
		}

		// Revoked token fails with 401 UNAUTHENTICATED.
		$service->revoke($tokenId, 1, false, $now + 50);

		try {
			$service->authenticate($rawToken, '10.0.0.1', $now + 60);
			$this->fail('Expected revoked token rejection');
		} catch (ApiException $e) {
			expect($e->errorStatus->httpCode)->toBe(401);
		}

		// Disabled Cacti user cannot authenticate even with an otherwise active token.
		$disabledTok = $service->create(3, 'Disabled User Token', ['read'], null, [], $now);

		try {
			$service->authenticate($disabledTok['token'], '127.0.0.1', $now + 1);
			$this->fail('Expected disabled account rejection');
		} catch (ApiException $e) {
			expect($e->errorStatus->httpCode)->toBe(401);
		}
	});

it('rate limiter window enforcement', function () {
		$repo    = new InMemoryApiRepository();
		$limiter = new RateLimiter($repo);
		$now     = 1700000015;

		$h1 = $limiter->consume('token:abc', 2, $now);
		expect($h1['X-RateLimit-Limit'])->toBe('2');
		expect($h1['X-RateLimit-Remaining'])->toBe('1');

		$h2 = $limiter->consume('token:abc', 2, $now + 5);
		expect($h2['X-RateLimit-Remaining'])->toBe('0');

		try {
			$limiter->consume('token:abc', 2, $now + 10);
			$this->fail('Expected 429 RESOURCE_EXHAUSTED');
		} catch (ApiException $e) {
			expect($e->errorStatus->httpCode)->toBe(429);
			expect($e->errorStatus->status)->toBe(ErrorStatus::RESOURCE_EXHAUSTED);
			expect($e->headers)->toHaveKey('Retry-After');
		}

		// Next 60-second window resets the counter cleanly.
		$hNext = $limiter->consume('token:abc', 2, $now + 65);
		expect($hNext['X-RateLimit-Remaining'])->toBe('1');
	});

it('three tier realm inheritance allows admin read token on operations', function () {
		$repo                = InMemoryApiRepository::withDefaultFixtures();
		$repo->userRealms[1] = [Pages::ADMIN];
		$repo->userRealms[2] = [Pages::OPERATOR];

		$tokens = new TokenService($repo);
		$now    = 1700000000;

		// Read-only token for admin user who holds only api_admin.php (not explicit api_view.php).
		$adminRead = $tokens->create(1, 'admin-read-only', ['read'], null, [], $now);
		$opRead    = $tokens->create(2, 'operator-read-only', ['read'], null, [], $now);

		$router = new Router($repo, new Settings(), new ResourceRegistry(), 'secret-key-0123456789abcdef01234567');

		$adminResp = $router->handle(
			new Request('GET', '/v1/operations', [], ['Authorization' => 'Bearer ' . $adminRead['token']]),
			$now + 1
		);
		expect($adminResp->statusCode)->toBe(200);

		$opResp = $router->handle(
			new Request('GET', '/v1/operations', [], ['Authorization' => 'Bearer ' . $opRead['token']]),
			$now + 2
		);
		expect($opResp->statusCode)->toBe(200);

		$pAdmin = $tokens->authenticate($adminRead['token'], '127.0.0.1', $now + 3);
		expect($pAdmin->hasRealm(Pages::ADMIN))->toBeTrue();
		expect($pAdmin->hasRealm(Pages::OPERATOR))->toBeTrue();
		expect($pAdmin->hasRealm(Pages::VIEW))->toBeTrue();

		$pOperator = $tokens->authenticate($opRead['token'], '127.0.0.1', $now + 4);
		expect($pOperator->hasRealm(Pages::ADMIN))->toBeFalse();
		expect($pOperator->hasRealm(Pages::OPERATOR))->toBeTrue();
		expect($pOperator->hasRealm(Pages::VIEW))->toBeTrue();
	});
