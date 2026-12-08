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
use Somethingwithproof\Api\Aip\ErrorStatus;
use Somethingwithproof\Api\Aip\OperationManager;
use Somethingwithproof\Api\Auth\Principal;
use Somethingwithproof\Api\Pages;
use Somethingwithproof\Api\Repository\CactiApiRepository;

/** Execute requests against the collector responsible for the target device. */
final class DeviceOperations {
	/** Run one bounded batch. A per-collector lock also covers manual CLI retries. */
	public static function run(): void {
		global $config, $remote_db_cnn_id;
		$collector = (int) $config['poller_id'];
		$main = false;
		if ($collector !== 1) {
			if ($config['connection'] !== 'online' || !($remote_db_cnn_id instanceof \PDO)) {
				return;
			}
			$main = $remote_db_cnn_id;
		}
		// Scope the named lock to this Cacti installation on shared MariaDB servers.
		$key = 'rest.device.' . substr(hash('sha256', (string) db_fetch_cell_prepared('SELECT DATABASE()', [], '', true, $main)), 0, 24) . '.' . $collector;
		if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?, 0)', [$key], '', true, $main) !== 1) {
			return;
		}
		try {
			$repo = new CactiApiRepository($main);
			$operations = new OperationManager($repo);
			$now = time();
			// The primary also expires requests for retired or disconnected collectors.
			$ids = db_fetch_assoc_prepared("SELECT id FROM plugin_api_operations
				WHERE done = 0 AND operation_type IN ('device.poll','device.reindex')
				AND (JSON_VALUE(metadata_json, '$.collectorId') = ? OR (? = 1 AND created_at < ?))
				ORDER BY updated_at, id LIMIT 32", [$collector, $collector, $now - 3600], true, $main);
			if (!is_array($ids)) {
				throw ApiException::unavailable('The operation queue could not be read.');
			}
			foreach ($ids as $item) {
				$id = (string) $item['id'];
				$record = $repo->getOperation($id);
				if ($record === null || $record['done']) {
					continue;
				}
				try {
					if ($record['created_at'] < $now - 3600) {
						throw new ApiException(new ErrorStatus(ErrorStatus::DEADLINE_EXCEEDED, 'No confirmed result within one hour.'));
					}
					$metadata = $record['metadata'];
					$hostId = is_numeric($metadata['deviceId'] ?? null) ? (int) $metadata['deviceId'] : 0;
					$host = db_fetch_row_prepared('SELECT id, poller_id, status, disabled, deleted, total_polls, failed_polls FROM host WHERE id = ?', [$hostId]);
					if (!is_array($host) || $host === [] || $host['deleted'] !== '' || (int) $host['poller_id'] !== $collector || $host['disabled'] === 'on') {
						throw ApiException::failedPrecondition('The assigned collector cannot poll this device.');
					}
					$poll = $record['operation_type'] === 'device.poll';
					if (($metadata['state'] ?? '') === 'running') {
						if (!$poll) {
							throw ApiException::aborted('The worker stopped during reindex. Verify the device and submit a new request.');
						}
						if (!is_numeric($metadata['previousPolls'] ?? null) || !is_numeric($metadata['previousFailedPolls'] ?? null)) {
							throw ApiException::failedPrecondition('The previous poll counters could not be determined.');
						}
						if ((int) $host['total_polls'] <= (int) $metadata['previousPolls']) {
							db_execute_prepared('UPDATE plugin_api_operations SET updated_at = ? WHERE id = ? AND done = 0', [$now, $id], true, $main);
							continue;
						}
						if ((int) $host['failed_polls'] > (int) $metadata['previousFailedPolls']) {
							throw ApiException::unavailable('The collector reported an unsuccessful device poll.');
						}
						$operations->complete($id, ['device' => $record['target_resource'], 'totalPolls' => (int) $host['total_polls']], $now);
						continue;
					}
					self::authorize($repo, $record['user_id'], $metadata, $hostId, $now);
					$metadata['state'] = 'running';
					$metadata['startTime'] = gmdate('Y-m-d\TH:i:s\Z', $now);
					if ($poll) {
						$metadata['previousPolls'] = (int) $host['total_polls'];
						$metadata['previousFailedPolls'] = (int) $host['failed_polls'];
					}
					db_execute_prepared("UPDATE plugin_api_operations SET metadata_json = ?, updated_at = ?
						WHERE id = ? AND done = 0 AND COALESCE(JSON_VALUE(metadata_json, '$.state'), '') <> 'running'",
						[json_encode($metadata, JSON_THROW_ON_ERROR), $now, $id], true, $main);
					if ((int) db_affected_rows($main) !== 1) {
						continue;
					}
					if ($poll) {
						if ((int) db_fetch_cell_prepared('SELECT COUNT(*) FROM poller_item WHERE host_id = ? AND poller_id = ?', [$hostId, $collector]) === 0) {
							throw ApiException::failedPrecondition('The device has no poller items.');
						}
						if (!db_execute_prepared('UPDATE poller_item SET rrd_next_step = 0 WHERE host_id = ? AND poller_id = ?', [$hostId, $collector])) {
							throw ApiException::unavailable('The collector could not schedule the device.');
						}
					} else {
						$queries = db_fetch_assoc_prepared('SELECT snmp_query_id FROM host_snmp_query WHERE host_id = ? ORDER BY snmp_query_id', [$hostId]);
						if (!is_array($queries) || $queries === [] || (int) $host['status'] === HOST_DOWN) {
							throw ApiException::failedPrecondition('Reindex requires an available device with assigned data queries.');
						}
						foreach ($queries as $query) {
							if (!is_array($query) || !is_numeric($query['snmp_query_id'] ?? null)) {
								throw ApiException::failedPrecondition('Cacti returned an invalid data query assignment.');
							}
							if (!run_data_query($hostId, (int) $query['snmp_query_id'])) {
								throw ApiException::unavailable('Cacti could not reindex an assigned data query.');
							}
						}
						$operations->complete($id, ['device' => $record['target_resource'], 'queriesCompleted' => count($queries)], time());
					}
				} catch (\Throwable $error) {
					// A successful cancel or delete may win the race before the worker claims the row.
					$current = $repo->getOperation($id);
					if ($current === null || $current['done']) {
						continue;
					}
					$operations->fail($id, $error instanceof ApiException ? $error->errorStatus : new ErrorStatus(ErrorStatus::INTERNAL, 'The collector could not finish the device operation.'), time());
				}
			}
		} finally {
			db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$key], '', true, $main);
		}
	}

	/** Recheck grants and token state before the collector starts work.
	 * @param array<string,mixed> $metadata Stored operation metadata.
	 */
	private static function authorize(CactiApiRepository $repo, int $userId, array $metadata, int $hostId, int $now): void {
		$user = $repo->getUserById($userId);
		if ($user === null || !$user['enabled'] || $user['locked']) {
			throw ApiException::permissionDenied('The requesting account is unavailable.');
		}
		$realms = $repo->getUserRealms($userId);
		$method = $metadata['authMethod'] ?? '';
		if ($method === 'token' && is_string($metadata['tokenId'] ?? null)) {
			$token = $repo->findTokenById($metadata['tokenId']);
			if ($token === null || $token['user_id'] !== $userId || $token['revoked_at'] !== null || ($token['expires_at'] !== null && $token['expires_at'] <= $now)) {
				throw ApiException::permissionDenied('The originating token is no longer valid.');
			}
			$scopes = explode(',', $token['scopes']);
		} elseif ($method === 'session') {
			$scopes = [Principal::SCOPE_WRITE, Principal::SCOPE_ADMIN];
		} else {
			throw ApiException::failedPrecondition('Submit a fresh request with an authenticated principal.');
		}
		$admin = in_array(Pages::ADMIN, $realms, true) && in_array(Principal::SCOPE_ADMIN, $scopes, true);
		$principal = new Principal($userId, $user['username'], $method, null, $scopes, $realms, $admin);
		if (!$principal->hasRealm(Pages::VIEW) || !$principal->checkAccess(Principal::SCOPE_WRITE, 'host.php')->isAllowed() || (!$admin && !$repo->isDeviceAllowedForUser($userId, $hostId))) {
			throw ApiException::permissionDenied('The requesting account no longer has access to this device.');
		}
	}
}
