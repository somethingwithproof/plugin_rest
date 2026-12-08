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

use Somethingwithproof\Api\Aip\ApiException;
use Somethingwithproof\Api\Auth\Principal;
use Somethingwithproof\Api\Extension\ResourceRegistry;
use Somethingwithproof\Api\Http\Router;
use Somethingwithproof\Api\Pages;
use Somethingwithproof\Api\Repository\ApiRepositoryInterface;

/**
 * Closed MCP contracts for reading Cacti resources through their native REST handlers.
 *
 * @phpstan-type ObjectSchema array{type: string, properties: array<string, mixed>, required: list<string>, additionalProperties: bool}
 */
final class McpResources {
	/** @var array<string, array{string, string, string}> REST collection, singular/plural tool names, and read realm. */
	private const COLLECTIONS = [
		'devices'     => ['device', 'devices', 'host.php'],
		'sites'       => ['site', 'sites', 'sites.php'],
		'pollers'     => ['poller', 'pollers', 'pollers.php'],
		'graphs'      => ['graph', 'graphs', 'graphs.php'],
		'dataSources' => ['data-source', 'data-sources', 'data_sources.php'],
		'trees'       => ['tree', 'trees', 'tree.php'],
		'plugins'     => ['plugin', 'plugins', 'plugins.php'],
		'tokens'      => ['token', 'tokens', Pages::OPERATOR],
		'operations'  => ['operation', 'operations', Pages::VIEW],
	];

	/**
	 * @param callable(string, array<string, mixed>): void $register
	 * @param callable(): ApiRepositoryInterface $repoFactory
	 * @param callable(): ResourceRegistry $registryFactory
	 * @param callable(int): bool $canView
	 * @param callable(): Router $routerFactory
	 */
	public static function register(callable $register, callable $repoFactory, callable $registryFactory, callable $canView, callable $routerFactory): void {
		$resources = self::COLLECTIONS;
		$resources['extension'] = ['extension', 'extensions', ''];
		foreach ($resources as $collection => [$singular, $plural, $realm]) {
			$verbs = $collection === 'graphs' ? ['list', 'get', 'render'] : ['list', 'get'];
			foreach ($verbs as $verb) {
				$extension = $collection === 'extension';
				$list = $verb === 'list';
				$id = 'rest-' . $verb . '-' . ($list ? $plural : $singular);
				$input = [];
				$required = [];
				if ($extension) {
					$input['collection'] = ['type' => 'string', 'pattern' => '^[a-z][A-Za-z0-9]{2,63}$', 'description' => 'Installed REST extension collection, as listed by rest-get-status.'];
					$required[] = 'collection';
				}
				if (!$list) {
					$input['id'] = ['type' => 'string', 'pattern' => '^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$', 'description' => 'Resource ID as a string.'];
					$required[] = 'id';
				}
				if ($collection === 'graphs') {
					$input['device'] = ['type' => 'integer', 'minimum' => 1, 'description' => 'Optional parent device ID.'];
				}
				if ($list) {
					$input['page_size'] = ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000];
					foreach (['page_token', 'filter', 'order_by'] as $key) {
						$input[$key] = ['type' => 'string'];
					}
				}
				if ($verb === 'render') {
					$input['format'] = ['type' => 'string', 'enum' => ['png', 'svg']];
				} else {
					$input['read_mask'] = ['type' => 'string', 'description' => 'Comma-separated REST field names.'];
				}

				$item = self::rowSchema($collection);
				$outKey = $extension ? 'resources' : $collection;
				$output = $list ? self::objectSchema([
					$outKey => ['type' => 'array', 'items' => $item, 'maxItems' => 1000],
					'nextPageToken' => ['type' => 'string'], 'totalSize' => ['type' => 'integer'],
				], [$outKey, 'nextPageToken', 'totalSize']) : $item;
				if ($verb === 'render') {
					$output = self::fields(['string' => 'graph device format contentType renderUrl imageData', 'integer' => 'width height']);
					$output['required'] = array_keys($output['properties']);
				}

				$permission = static function (int $userId) use ($repoFactory, $registryFactory, $canView, $realm, $extension, $verb): bool {
					if (!$canView($userId)) {
						return false;
					}
					$repo = $repoFactory();
					$user = $repo->getUserById($userId);
					if ($user === null || !$user['enabled'] || $user['locked']) {
						return false;
					}
					$p = new Principal($userId, $user['username'], 'mcp', null, [Principal::SCOPE_READ], $repo->getUserRealms($userId));
					if (!$extension) {
						return $p->hasRealm($realm);
					}
					foreach ($registryFactory()->all() as $descriptor) {
						if (isset($descriptor->handlers[$verb]) && $p->hasRealm($descriptor->realmRead)) {
							return true;
						}
					}
					return false;
				};
				$register($id, [
					'label' => ucfirst($verb) . ' REST ' . str_replace('-', ' ', $list ? $plural : $singular),
					'description' => $verb === 'render'
						? 'Render an authorized Cacti graph and return its base64-encoded PNG or SVG image.'
						: ucfirst($verb) . ' ' . ($extension ? 'installed plugin resources as JSON' : $collection) . ' visible to the authenticated Cacti user.',
					'category' => 'inventory',
					'annotations' => ['readOnly' => true, 'destructive' => false, 'idempotent' => true],
					'input_schema' => self::objectSchema($input, $required), 'output_schema' => $output,
					'permission' => $permission,
					'execute' => static function (int $userId, \stdClass $args) use ($collection, $registryFactory, $routerFactory, $list, $verb, $id, $extension, $outKey): array {
						$actual = $extension ? (string) ($args->collection ?? '') : $collection;

						$query = [];
						foreach (['page_size', 'page_token', 'order_by', 'filter', 'read_mask'] as $key) {
							if (isset($args->$key)) {
								$query[$key] = (string) $args->$key;
							}
						}
						try {
							if ($extension && !isset($registryFactory()->get($actual)?->handlers[$verb])) {
								throw ApiException::notFound('Installed REST resource handler was not found.');
							}
							$payload = $routerFactory()->readForMcp($userId, $actual, $list ? null : (string) $args->id,
								isset($args->device) ? (int) $args->device : null, $query, $verb === 'render' ? (string) ($args->format ?? 'png') : null);
						} catch (ApiException $error) {
							if (class_exists('AbilitiesError', false)) {
								throw new \AbilitiesError($error->errorStatus->status, 'REST_RESOURCE_READ_FAILED', '', [], $error->getCode());
							}
							throw $error;
						}
						if (!$extension && $collection !== 'operations') {
							return $payload;
						}
						if (!$list) {
							return self::project($id, $payload, $extension);
						}
						$rows = $payload[$actual] ?? null;
						if (!is_array($rows)) {
							throw ApiException::internal('REST collection returned invalid data.');
						}
						unset($payload[$actual]);
						$projected = [];
						foreach ($rows as $row) {
							if (!is_array($row)) {
								throw ApiException::internal('REST resource returned invalid data.');
							}
							$record = [];
							foreach ($row as $key => $value) {
								if (!is_string($key)) {
									throw ApiException::internal('REST resource returned invalid fields.');
								}
								$record[$key] = $value;
							}
							$projected[] = self::project($id, $record, $extension);
						}
						$payload[$outKey] = $projected;
						return $payload;
					},
				]);
			}
		}
	}

	/** @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private static function project(string $ability, array $row, bool $extension): array {
		// Apply the MCP result guard to the original provider keys before serializing open-ended objects.
		if (function_exists('mcp_capability_guard_after_execute')) {
			$row = mcp_capability_guard_after_execute($ability, $row);
		}
		if ($extension) {
			return ['resourceJson' => json_encode((object) $row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
		}
		foreach (['metadata', 'response', 'error'] as $key) {
			if (array_key_exists($key, $row)) {
				$row[$key . 'Json'] = json_encode($row[$key], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
				unset($row[$key]);
			}
		}
		return $row;
	}

	/** @param array<string, mixed> $properties
	 * @param list<string> $required
	 * @return ObjectSchema
	 */
	private static function objectSchema(array $properties, array $required = []): array {
		return ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false];
	}

	/** @param array<string, string> $groups
	 * @return ObjectSchema
	 */
	private static function fields(array $groups): array {
		$fields = [];
		foreach ($groups as $type => $names) {
			foreach (explode(' ', $names) as $name) {
				$fields[$name] = ['type' => $type];
			}
		}
		return self::objectSchema($fields);
	}

	/**
	 * @return ObjectSchema
	 */
	private static function rowSchema(string $collection): array {
		$schema = match ($collection) {
			'devices' => self::fields(['string' => 'name etag description hostname location notes external_id', 'integer' => 'id poller_id site_id host_template_id snmp_version snmp_port status', 'boolean' => 'disabled', 'number' => 'availability']),
			'sites' => self::fields(['string' => 'name etag display_name city state country timezone alternate_id notes', 'integer' => 'id']),
			'pollers' => self::fields(['string' => 'name etag display_name hostname last_update', 'integer' => 'id status processes threads', 'boolean' => 'disabled', 'number' => 'total_time']),
			'graphs' => self::fields(['string' => 'name etag device title', 'integer' => 'id host_id graph_template_id height width']),
			'dataSources' => self::fields(['string' => 'name etag device display_name', 'integer' => 'id host_id data_template_id rrd_step', 'boolean' => 'active']),
			'trees' => self::fields(['string' => 'name etag display_name', 'integer' => 'id sort_type sequence', 'boolean' => 'enabled']),
			'plugins' => self::fields(['string' => 'name id etag directory display_name version author webpage', 'integer' => 'status', 'boolean' => 'enabled']),
			'operations' => self::fields(['string' => 'name id createTime updateTime metadataJson responseJson errorJson', 'boolean' => 'done']),
			'tokens' => self::fields(['string' => 'name id displayName tokenPrefix createTime', 'integer' => 'userId', 'boolean' => 'revoked']),
			default => self::fields(['string' => 'resourceJson']),
		};
		if ($collection === 'tokens') {
			foreach (['expireTime', 'lastUsedTime', 'revokeTime'] as $field) {
				$schema['properties'][$field] = ['type' => ['string', 'null']];
			}
			foreach (['scopes', 'cidrAllowlist'] as $field) {
				$schema['properties'][$field] = ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 1000];
			}
		}
		return $schema;
	}
}
