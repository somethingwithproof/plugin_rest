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

namespace Somethingwithproof\Api\Integration;

use Somethingwithproof\Api\Http\Router;
use Somethingwithproof\Api\Extension\ResourceRegistry;
use Somethingwithproof\Api\OpenApi\OpenApiGenerator;
use Somethingwithproof\Api\Pages;
use Somethingwithproof\Api\Repository\ApiRepositoryInterface;
use Somethingwithproof\Api\Repository\CactiApiRepository;
use Somethingwithproof\Api\Settings;

/**
 * Registers read-only REST API abilities (rest-get-status, rest-list-operations,
 * rest-get-openapi) via the abilities_register hook without hard imports.
 */
final class McpAbilities {
	/**
	 * Read-only MCP tool annotations.
	 *
	 * @var array{readOnly: bool, destructive: bool, idempotent: bool}
	 */
	private const ANNOTATIONS = [
		'readOnly'    => true,
		'destructive' => false,
		'idempotent'  => true,
	];

	/**
	 * Register read-only REST API abilities onto a decoupled registrar object.
	 *
	 * @param object                             $registrar       Registrar object exposing register(string, array).
	 * @param callable(): ApiRepositoryInterface $repoFactory     Repository factory.
	 * @param callable(): Settings               $settingsFactory Settings factory.
	 * @param callable(): ResourceRegistry       $registryFactory Extension resource registry factory.
	 * @param callable(int): bool                $permissionCheck Permission callback receiving user ID.
	 * @param string                             $apiVersion      Plugin version string.
	 * @param callable(): string $pageTokenSecret Signed REST pagination key.
	 * @return void
	 */
	public static function register(
		object $registrar,
		callable $repoFactory,
		callable $settingsFactory,
		callable $registryFactory,
		callable $permissionCheck,
		string $apiVersion,
		callable $pageTokenSecret,
	): void {
		if (!method_exists($registrar, 'register')) {
			return;
		}

		$canView = $permissionCheck;
		$permissionCheck = static fn (int $userId): bool => $settingsFactory()->enabled && $canView($userId);

		$registrar->register('rest-get-status', [
			'label'        => 'Get REST API status',
			'description'  => 'Read plugin_rest health metrics, enabled status, and registered extension collections without exposing tokens.',
			'category'     => 'system',
			'input_schema' => [
				'type'                 => 'object',
				'properties'           => new \stdClass(),
				'additionalProperties' => false,
			],
			'output_schema' => [
				'type'       => 'object',
				'properties' => [
					'enabled'              => ['type' => 'boolean'],
					'version'              => ['type' => 'string'],
					'rateLimitPerMin'      => ['type' => 'integer'],
					'requireTls'           => ['type' => 'boolean'],
					'activeTokens'         => ['type' => 'integer'],
					'pendingOperations'    => ['type' => 'integer'],
					'extensionCollections' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 256],
				],
				'required'             => ['enabled', 'version', 'rateLimitPerMin', 'requireTls', 'activeTokens', 'pendingOperations', 'extensionCollections'],
				'additionalProperties' => false,
			],
			'annotations' => self::ANNOTATIONS,
			'permission'  => $permissionCheck,
			'execute'     => static function (int $userId, \stdClass $args) use ($repoFactory, $settingsFactory, $registryFactory, $apiVersion): array {
				$settings = $settingsFactory();
				$registry = $registryFactory();
				$repo     = $repoFactory();
				$stats    = $repo->getHealthStats(time());
				$realms   = $repo->getUserRealms($userId);
				$collections = [];
				foreach ($registry->all() as $descriptor) {
					if (in_array($descriptor->realmRead, $realms, true) && (isset($descriptor->handlers['list']) || isset($descriptor->handlers['get']))) {
						$collections[] = $descriptor->collection;
					}
				}

				return [
					'enabled'              => $settings->enabled,
					'version'              => $apiVersion,
					'rateLimitPerMin'      => $settings->rateLimitPerMin,
					'requireTls'           => $settings->requireTls,
					'activeTokens'         => $stats['active_tokens'],
					'pendingOperations'    => $stats['pending_operations'],
					'extensionCollections' => $collections,
				];
			},
		]);

		McpResources::register(
			static function (string $id, array $definition) use ($registrar): void {
				$registrar->register($id, $definition);
			},
			$repoFactory, $registryFactory, $permissionCheck,
			static fn (): Router => new Router($repoFactory(), $settingsFactory(), $registryFactory(), $pageTokenSecret(), $apiVersion)
		);

		$registrar->register('rest-get-openapi', [
			'label'        => 'Get REST API OpenAPI 3.1 Specification',
			'description'  => 'Generate the live OpenAPI 3.1 document including dynamically registered plugin endpoints.',
			'category'     => 'system',
			'input_schema' => [
				'type'                 => 'object',
				'properties'           => new \stdClass(),
				'additionalProperties' => false,
			],
			'output_schema' => [
				'type'       => 'object',
				'properties' => [
					'openapi'   => ['type' => 'string'],
					'pathCount' => ['type' => 'integer'],
					'paths'     => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 512],
				],
				'required'             => ['openapi', 'pathCount', 'paths'],
				'additionalProperties' => false,
			],
			'annotations' => self::ANNOTATIONS,
			'permission'  => $permissionCheck,
			'execute'     => static function (int $userId, \stdClass $args) use ($registryFactory, $apiVersion): array {
				$spec      = OpenApiGenerator::generate($registryFactory(), $apiVersion);
				$specPaths = is_array($spec['paths'] ?? null) ? array_keys($spec['paths']) : [];

				return [
					'openapi'   => is_string($spec['openapi'] ?? null) ? $spec['openapi'] : '3.1.0',
					'pathCount' => count($specPaths),
					'paths'     => array_values(array_map('strval', $specPaths)),
				];
			},
		]);
	}

	/**
	 * Default Cacti realm permission check for MCP abilities (API View or higher).
	 *
	 * @param int $userId Cacti user_auth.id.
	 * @return bool
	 */
	public static function userHasViewRealm(int $userId): bool {
		if ($userId <= 0 || !function_exists('db_fetch_assoc_prepared')) {
			return false;
		}
		$repository = new CactiApiRepository(false);
		$user = $repository->getUserById($userId);
		if ($user === null || !$user['enabled'] || $user['locked']) {
			return false;
		}
		return in_array(Pages::VIEW, $repository->getUserRealms($userId), true);
	}
}
