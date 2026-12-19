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

namespace Somethingwithproof\Api\Tests\Unit\Http;

use Somethingwithproof\Api\Auth\TokenService;
use Somethingwithproof\Api\Extension\ResourceRegistry;
use Somethingwithproof\Api\Http\Request;
use Somethingwithproof\Api\Http\Router;
use Somethingwithproof\Api\Repository\InMemoryApiRepository;
use Somethingwithproof\Api\Settings;

/**
 * End-to-end HTTP Router tests covering all 9 core AIP collections, nested
 * device graphs, custom methods, OpenAPI 3.1 generation, sibling extensions,
 * CORS, and YAML content negotiation.
 */

it('token and operation list queries', function () {
		$repo = InMemoryApiRepository::withDefaultFixtures();
		$tokens = new TokenService($repo);
		$admin = $tokens->create(1, 'bravo', ['read', 'write', 'admin'], null, [], 1700000000);
		$tokens->create(1, 'alpha', ['read'], null, [], 1700000000);
		$auth = ['Authorization' => 'Bearer ' . $admin['token']];
		$router = new Router($repo, new Settings(), new ResourceRegistry(), 'secret-key-0123456789abcdef01234567');
		$query = ['filter' => 'userId = 1', 'order_by' => 'displayName desc', 'read_mask' => 'displayName'];
		$list = $router->handle(new Request('GET', '/v1/tokens', $query, $auth), 1700000001);
		expect($list->statusCode)->toBe(200);
		expect(array_column($list->body['tokens'], 'displayName'))->toBe(['bravo', 'alpha']);
		$query['filter'] = 'displayName = "alpha"';
		$list = $router->handle(new Request('GET', '/v1/tokens', $query, $auth), 1700000001);
		expect($list->body['totalSize'])->toBe(1);
		foreach (['tokens', 'operations'] as $resource) {
			$response = $router->handle(new Request('GET', '/v1/' . $resource, ['order_by' => 'unknown'], $auth), 1700000001);
			expect($response->statusCode)->toBe(400);
		}
	});

it('core collections end to end', function () {
		$repo   = InMemoryApiRepository::withDefaultFixtures();
		$tokens = new TokenService($repo);
		$admin  = $tokens->create(1, 'admin-pat', ['read', 'write', 'admin'], null, [], 1700000000);
		$auth   = ['Authorization' => 'Bearer ' . $admin['token']];
		$router = new Router($repo, new Settings(), new ResourceRegistry(), 'secret-key-0123456789abcdef01234567');

		// Sites CRUD + pagination + read_mask + ETag.
		$sCreate = $router->handle(new Request('POST', '/v1/sites', [], $auth + ['Content-Type' => 'application/json'], json_encode(['display_name' => 'West DC', 'city' => 'Seattle'], JSON_THROW_ON_ERROR)), 1700000010);
		expect($sCreate->statusCode)->toBe(201);
		$siteId   = (int) ($sCreate->body['id'] ?? 0);
		$siteEtag = (string) ($sCreate->headers['ETag'] ?? '');

		$sList = $router->handle(new Request('GET', '/v1/sites', ['page_size' => '1', 'order_by' => 'id asc', 'read_mask' => 'name,id,display_name'], $auth), 1700000011);
		expect($sList->statusCode)->toBe(200);
		expect($sList->body['totalSize'])->toBe(2);
		expect($sList->body['nextPageToken'])->not->toBe('');

		// Reusing page_token with a different read_mask must fail closed (AIP-158 context binding).
		$sBadMask = $router->handle(new Request('GET', '/v1/sites', ['page_size' => '1', 'order_by' => 'id asc', 'read_mask' => 'id', 'page_token' => (string) $sList->body['nextPageToken']], $auth), 1700000012);
		expect($sBadMask->statusCode)->toBe(400);

		$sPage2 = $router->handle(new Request('GET', '/v1/sites', ['page_size' => '1', 'order_by' => 'id asc', 'read_mask' => 'name,id,display_name', 'page_token' => (string) $sList->body['nextPageToken']], $auth), 1700000012);
		expect($sPage2->statusCode)->toBe(200);
		expect($sPage2->body['nextPageToken'])->toBe('');

		$sPatch = $router->handle(new Request('PATCH', '/v1/sites/' . $siteId, ['update_mask' => 'city'], $auth + ['Content-Type' => 'application/json', 'If-Match' => $siteEtag], json_encode(['city' => 'Bellevue'], JSON_THROW_ON_ERROR)), 1700000013);
		expect($sPatch->statusCode)->toBe(200);
		expect($sPatch->body['city'])->toBe('Bellevue');

		$sDel = $router->handle(new Request('DELETE', '/v1/sites/' . $siteId, [], $auth), 1700000014);
		expect($sDel->statusCode)->toBe(204);

		// Pollers, DataSources, Trees, Plugins GET/List.
		expect($router->handle(new Request('GET', '/v1/pollers', [], $auth), 1700000015)->statusCode)->toBe(200);
		expect($router->handle(new Request('GET', '/v1/pollers/1', [], $auth), 1700000016)->statusCode)->toBe(200);
		expect($router->handle(new Request('GET', '/v1/dataSources', [], $auth), 1700000017)->statusCode)->toBe(200);
		expect($router->handle(new Request('GET', '/v1/dataSources/20', [], $auth), 1700000018)->statusCode)->toBe(200);
		expect($router->handle(new Request('GET', '/v1/trees', [], $auth), 1700000019)->statusCode)->toBe(200);
		expect($router->handle(new Request('GET', '/v1/trees/1', [], $auth), 1700000020)->statusCode)->toBe(200);
		expect($router->handle(new Request('GET', '/v1/plugins', [], $auth), 1700000021)->statusCode)->toBe(200);
		expect($router->handle(new Request('GET', '/v1/plugins/rest', [], $auth), 1700000022)->statusCode)->toBe(200);

		// Devices CRUD + custom methods :disable, :enable, :reindex, :poll.
		$dCreate = $router->handle(new Request('POST', '/v1/devices', [], $auth + ['Content-Type' => 'application/json'], json_encode(['description' => 'Edge Router', 'hostname' => '10.1.1.1'], JSON_THROW_ON_ERROR)), 1700000023);
		expect($dCreate->statusCode)->toBe(201);
		$devId = (int) ($dCreate->body['id'] ?? 0);

		$dDisable = $router->handle(new Request('POST', '/v1/devices/' . $devId . ':disable', [], $auth), 1700000024);
		expect($dDisable->statusCode)->toBe(200);
		expect($dDisable->body['disabled'])->toBeTrue();

		$dEnable = $router->handle(new Request('POST', '/v1/devices/' . $devId . ':enable', [], $auth), 1700000025);
		expect($dEnable->statusCode)->toBe(200);
		expect($dEnable->body['disabled'])->toBeFalse();

		$dPoll = $router->handle(new Request('POST', '/v1/devices/' . $devId . ':poll', [], $auth), 1700000026);
		expect($dPoll->statusCode)->toBe(202);
		$opId = (string) ($dPoll->body['id'] ?? '');
		expect($dPoll->body['done'])->toBeFalse();

		// Operations GET, List, :cancel, DELETE.
		expect($router->handle(new Request('GET', '/v1/operations/' . $opId, [], $auth), 1700000027)->statusCode)->toBe(200);
		expect($router->handle(new Request('GET', '/v1/operations', ['filter' => 'done = false'], $auth), 1700000028)->statusCode)->toBe(200);
		$opCancel = $router->handle(new Request('POST', '/v1/operations/' . $opId . ':cancel', [], $auth), 1700000029);
		expect($opCancel->statusCode)->toBe(200);
		expect($opCancel->body['done'])->toBeTrue();
		expect($router->handle(new Request('DELETE', '/v1/operations/' . $opId, [], $auth), 1700000030)->statusCode)->toBe(204);

		// Nested device graphs + :render custom method.
		$gList = $router->handle(new Request('GET', '/v1/devices/1/graphs', [], $auth), 1700000031);
		expect($gList->statusCode)->toBe(200);
		expect($gList->body['graphs'][0]['name'])->toBe('devices/1/graphs/10');

		$gGet = $router->handle(new Request('GET', '/v1/devices/1/graphs/10', [], $auth), 1700000032);
		expect($gGet->statusCode)->toBe(200);

		$gRender = $router->handle(new Request('POST', '/v1/devices/1/graphs/10:render', [], $auth + ['Content-Type' => 'application/json'], json_encode(['format' => 'svg'], JSON_THROW_ON_ERROR)), 1700000033);
		expect($gRender->statusCode)->toBe(200);
		expect($gRender->body['contentType'])->toBe('image/svg+xml');
		expect($gRender->body['renderUrl'])->toStartWith('/plugins/rest/api_view.php?');
		expect($gRender->body['renderUrl'])->toContain('image_format=svg');
		expect($gRender->body)->not->toHaveKey('imageData');
		expect($router->handle(new Request('POST', '/v1/graphs/10:render', [], $auth, '{"includeImage":"yes"}'), 1700000033)->statusCode)->toBe(400);

		// Empty JSON object "{}" is valid on :render (selects default PNG), while empty array "[]" fails 400.
		$gRenderEmptyObj = $router->handle(new Request('POST', '/v1/devices/1/graphs/10:render', [], $auth + ['Content-Type' => 'application/json'], '{}'), 1700000033);
		expect($gRenderEmptyObj->statusCode)->toBe(200);
		expect($gRenderEmptyObj->body['contentType'])->toBe('image/png');
		expect($router->handle(new Request('POST', '/v1/devices/1/graphs/10:render', [], $auth + ['Content-Type' => 'application/json'], '[]'), 1700000033)->statusCode)->toBe(400);

		// Case-insensitive Bearer scheme authenticates while preserving token bytes.
		$lowerBearer = $router->handle(new Request('GET', '/v1/sites', [], ['Authorization' => 'bearer ' . $admin['token']]), 1700000033);
		expect($lowerBearer->statusCode)->toBe(200);

		// An explicit Authorization header cannot borrow a logged-in user's session.
		expect($router->handle(new Request('GET', '/v1/sites', [], $auth, '', '127.0.0.1', true, 1))->statusCode)->toBe(400);
		expect($router->handle(new Request('GET', '/v1/sites', [], ['Authorization' => 'Bearer']))->statusCode)->toBe(401);

		// Tokens collection CRUD + :revoke.
		$tCreate = $router->handle(new Request('POST', '/v1/tokens', [], $auth + ['Content-Type' => 'application/json'], json_encode(['display_name' => 'SubToken', 'scopes' => ['read'], 'ttl_days' => 30], JSON_THROW_ON_ERROR)), 1700000034);
		expect($tCreate->statusCode)->toBe(201);
		$subTokId = (string) ($tCreate->body['id'] ?? '');
		expect((string) ($tCreate->body['plainTextToken'] ?? ''))->toStartWith('cacti_pat_');

		expect($router->handle(new Request('GET', '/v1/tokens/' . $subTokId, [], $auth), 1700000035)->statusCode)->toBe(200);
		$tRevoke = $router->handle(new Request('POST', '/v1/tokens/' . $subTokId . ':revoke', [], $auth), 1700000036);
		expect($tRevoke->statusCode)->toBe(200);
		expect($tRevoke->body['revoked'])->toBeTrue();
		expect($router->handle(new Request('DELETE', '/v1/tokens/' . $subTokId, [], $auth), 1700000037)->statusCode)->toBe(204);
	});

it('decoupled extension hook discovery routing and open api', function () {
		$repo     = InMemoryApiRepository::withDefaultFixtures();
		$repo->userRealms[1][] = 'widgets_view.php';
		$repo->userRealms[1][] = 'widgets_admin.php';

		$widgets = [
			'w1' => ['id' => 'w1', 'name' => 'mypluginWidgets/w1', 'label' => 'Alpha'],
			'w2' => ['id' => 'w2', 'name' => 'mypluginWidgets/w2', 'label' => 'Beta'],
		];

		$registry = new ResourceRegistry();
		$registry->dispatchHooks([
			[
				'name'     => 'myplugin',
				'file'     => 'setup.php',
				'function' => static function (array $registrar) use (&$widgets): array {
					$registrar[] = [
						'plugin'         => 'myplugin',
						'collection'     => 'mypluginWidgets',
						'singleton'      => 'mypluginWidget',
						'realm_read'     => 'widgets_view.php',
						'realm_write'    => 'widgets_admin.php',
						'filter_fields'  => ['id', 'label'],
						'order_fields'   => ['id', 'label'],
						'mutable_fields' => ['label'],
						'handlers'       => [
							'list'   => static fn (array $ctx): array => array_values($widgets),
							'get'    => static fn (string $id, array $ctx): ?array => $widgets[$id] ?? null,
							'create' => static function (array $body, array $ctx) use (&$widgets): array {
								$widgets['w3'] = ['id' => 'w3', 'name' => 'mypluginWidgets/w3', 'label' => (string) ($body['label'] ?? '')];

								return $widgets['w3'];
							},
							'update' => static function (string $id, array $patch, array $ctx) use (&$widgets): ?array {
								if (!isset($widgets[$id])) {
									return null;
								}
								$widgets[$id]['label'] = (string) ($patch['label'] ?? $widgets[$id]['label']);

								return $widgets[$id];
							},
							'delete' => static function (string $id, array $ctx) use (&$widgets): bool {
								if (!isset($widgets[$id])) {
									return false;
								}
								unset($widgets[$id]);

								return true;
							},
						],
					];

					return $registrar;
				},
			],
			// Faulty plugin trying to shadow core "devices" collection is isolated cleanly.
			[
				'name'     => 'badplugin',
				'file'     => 'setup.php',
				'function' => static fn (array $r): array => [[
					'plugin'     => 'badplugin',
					'collection' => 'devices',
					'realm_read' => 'bad.php',
					'handlers'   => ['list' => static fn (): array => []],
				]],
			],
		]);

		expect($registry->all())->toHaveCount(1);
		expect($registry->faults())->toHaveCount(1);

		$tokens = new TokenService($repo);
		$admin  = $tokens->create(1, 'ext-test', ['read', 'write', 'admin'], null, [], 1700000000);
		$auth   = ['Authorization' => 'Bearer ' . $admin['token']];
		$router = new Router($repo, new Settings(), $registry, 'secret-key-0123456789abcdef01234567');

		$list = $router->handle(new Request('GET', '/v1/mypluginWidgets', ['filter' => 'label = "Beta"'], $auth), 1700000010);
		expect($list->statusCode)->toBe(200);
		expect($list->body['totalSize'])->toBe(1);

		$created = $router->handle(new Request('POST', '/v1/mypluginWidgets', [], $auth + ['Content-Type' => 'application/json'], json_encode(['label' => 'Gamma'], JSON_THROW_ON_ERROR)), 1700000011);
		expect($created->statusCode)->toBe(201);

		$updated = $router->handle(new Request('PATCH', '/v1/mypluginWidgets/w3', ['update_mask' => 'label'], $auth + ['Content-Type' => 'application/json'], json_encode(['label' => 'Gamma-2'], JSON_THROW_ON_ERROR)), 1700000012);
		expect($updated->statusCode)->toBe(200);
		expect($updated->body['label'])->toBe('Gamma-2');

		$deleted = $router->handle(new Request('DELETE', '/v1/mypluginWidgets/w3', [], $auth), 1700000013);
		expect($deleted->statusCode)->toBe(204);

		// OpenAPI 3.1 spec automatically includes the dynamically registered collection.
		$openapi = $router->handle(new Request('GET', '/v1/openapi.json', [], $auth), 1700000014);
		expect($openapi->statusCode)->toBe(200);
		expect($openapi->body['openapi'])->toBe('3.1.0');
		expect($openapi->body['paths'])->toHaveKey('/v1/mypluginWidgets');
		expect($openapi->body['paths'])->toHaveKey('/v1/devices/{device}:poll');
		expect($openapi->body['servers'][0]['url'])->toBe('..');
		foreach ($openapi->body['paths'] as $template => $item) {
			preg_match_all('/\{([a-zA-Z0-9_]+)\}/', $template, $matches);
			$params = $item['parameters'] ?? [];
			expect(array_column($params, 'name'))->toBe($matches[1], $template);
			foreach ($params as $param) {
				expect($param['in'])->toBe('path');
				expect($param['required'])->toBeTrue();
			}
		}
		$spec = $openapi->body['paths'];
		$create = $spec['/v1/devices']['post']['requestBody']['content']['application/json']['schema'];
		expect($create['required'])->toBe(['description', 'hostname']);
		$patch = $spec['/v1/mypluginWidgets/{mypluginWidget}']['patch']['requestBody']['content']['application/json']['schema'];
		expect($patch['properties'])->toHaveKey('update_mask');
		expect($patch['properties'])->toHaveKey('label');
	});

it('security headers cors tls and yaml negotiation', function () {
		$repo     = InMemoryApiRepository::withDefaultFixtures();
		$tokens   = new TokenService($repo);
		$admin    = $tokens->create(1, 'cors-test', ['read'], null, [], 1700000000);
		$settings = new Settings(
			enabled: true,
			corsOrigins: ['https://ops.example.com'],
			corsAllowCredentials: true,
			requireTls: true,
			enableYamlNegotiation: true,
		);
		$router = new Router($repo, $settings, new ResourceRegistry(), 'secret-key-0123456789abcdef01234567');

		// Preflight OPTIONS emits allowlisted CORS headers including X-CSRF-Token.
		$opt = $router->handle(new Request('OPTIONS', '/v1/sites', [], ['Origin' => 'https://ops.example.com'], '', '127.0.0.1', true), 1700000010);
		expect($opt->statusCode)->toBe(204);
		expect($opt->resolvedHeaders()['Access-Control-Allow-Origin'])->toBe('https://ops.example.com');
		expect($opt->resolvedHeaders()['Access-Control-Allow-Credentials'])->toBe('true');
		expect($opt->resolvedHeaders()['Access-Control-Allow-Headers'])->toContain('X-CSRF-Token');
		expect(explode(', ', $opt->resolvedHeaders()['Access-Control-Allow-Headers']))->toContain('X-Cacti-CSRF-Token');

		// Non-allowlisted origin receives no Access-Control-Allow-Origin header.
		$optBad = $router->handle(new Request('OPTIONS', '/v1/sites', [], ['Origin' => 'https://evil.example.net'], '', '127.0.0.1', true), 1700000011);
		expect($optBad->resolvedHeaders())->not->toHaveKey('Access-Control-Allow-Origin');

		// Non-HTTPS fails with 400 FAILED_PRECONDITION when requireTls=true.
		$httpResp = $router->handle(new Request('GET', '/v1/sites', [], ['Authorization' => 'Bearer ' . $admin['token']], '', '127.0.0.1', false), 1700000012);
		expect($httpResp->statusCode)->toBe(400);

		// HTTPS + Accept: application/yaml emits YAML payload with security headers.
		$yamlResp = $router->handle(new Request('GET', '/v1/sites', [], ['Authorization' => 'Bearer ' . $admin['token'], 'Accept' => 'application/yaml'], '', '127.0.0.1', true), 1700000013);
		expect($yamlResp->statusCode)->toBe(200);
		$headers = $yamlResp->resolvedHeaders();
		expect($headers['X-Content-Type-Options'])->toBe('nosniff');
		expect($headers['Cache-Control'])->toBe('no-store');
		expect($headers['Content-Type'])->toBe('application/yaml; charset=utf-8');
		expect($yamlResp->renderBody())->toContain('totalSize: 1');

		// RFC 9110 Accept quality weights: q=0 rejects YAML, higher JSON weight selects JSON, higher YAML weight selects YAML.
		$qZeroResp = $router->handle(new Request('GET', '/v1/sites', [], ['Authorization' => 'Bearer ' . $admin['token'], 'Accept' => 'application/json, application/yaml;q=0'], '', '127.0.0.1', true), 1700000014);
		expect($qZeroResp->resolvedHeaders()['Content-Type'])->toBe('application/json; charset=utf-8');

		$qPrefYaml = $router->handle(new Request('GET', '/v1/sites', [], ['Authorization' => 'Bearer ' . $admin['token'], 'Accept' => 'application/json;q=0.5, application/yaml;q=0.9'], '', '127.0.0.1', true), 1700000015);
		expect($qPrefYaml->resolvedHeaders()['Content-Type'])->toBe('application/yaml; charset=utf-8');

		$qWildcard = $router->handle(new Request('GET', '/v1/sites', [], ['Authorization' => 'Bearer ' . $admin['token'], 'Accept' => 'application/yaml, */*'], '', '127.0.0.1', true), 1700000016);
		expect($qWildcard->resolvedHeaders()['Content-Type'])->toBe('application/yaml; charset=utf-8');

		// YAML mapping keys starting with reserved indicators (e.g. @type) are quoted for valid YAML 1.2.
		$yamlWithAtType = \Somethingwithproof\Api\Http\Response::encodeYaml([
			'metadata' => ['@type' => 'type.googleapis.com/cacti.api.v1.OperationMetadata', 'nested' => ['@key' => 'v']],
		]);
		expect($yamlWithAtType)->toContain('"@type": "type.googleapis.com/cacti.api.v1.OperationMetadata"');
		expect($yamlWithAtType)->toContain('"@key": "v"');

		// Wildcard "*" NEVER emits Access-Control-Allow-Credentials: true.
		$wildcardSettings = new Settings(corsOrigins: ['*'], corsAllowCredentials: true);
		$wildcardRouter   = new Router($repo, $wildcardSettings, new ResourceRegistry(), 'secret-key-0123456789abcdef01234567');
		$wildResp         = $wildcardRouter->handle(new Request('OPTIONS', '/v1/sites', [], ['Origin' => 'https://any.example.com']), 1700000014);
		expect($wildResp->resolvedHeaders())->not->toHaveKey('Access-Control-Allow-Origin');
		expect($wildResp->resolvedHeaders())->not->toHaveKey('Access-Control-Allow-Credentials');
	});
