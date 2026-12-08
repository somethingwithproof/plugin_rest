#!/usr/bin/env php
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

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit(1);
}

chdir(dirname(__DIR__, 3));
require './include/cli_check.php';

if ((int) $config['poller_id'] !== 1 || basename(dirname(__DIR__)) !== 'rest') {
	fwrite(STDERR, "Run from plugins/rest on the primary Cacti poller.\n");
	exit(1);
}

require_once dirname(__DIR__) . '/setup.php';
if (!api_boot()) {
	fwrite(STDERR, "REST requires PHP 8.2 or newer.\n");
	exit(1);
}

if (!db_begin_transaction()) {
	fwrite(STDERR, "Could not begin the plugin directory migration.\n");
	exit(1);
}

try {
	$rows = db_fetch_assoc_prepared('SELECT directory, webpage FROM plugin_config WHERE directory IN (?, ?) FOR UPDATE', ['api', 'rest']);
	$directories = is_array($rows) ? array_column($rows, 'directory') : [];
	if ($directories !== ['api'] && $directories !== ['rest']) {
		throw new RuntimeException('Expected exactly one installed copy of the REST API plugin.');
	}
	$registered = $directories[0];
	$oldHomepage = 'https://github.com/somethingwithproof/plugin_api';
	$newHomepage = 'https://github.com/somethingwithproof/plugin_rest';
	$hook = db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_hooks WHERE name = ? AND hook = ? AND `function` = ?', [$registered, 'config_arrays', 'api_config_arrays']);
	if (!in_array($rows[0]['webpage'], [$oldHomepage, $newHomepage], true) || (string) $hook !== '1') {
		throw new RuntimeException('The existing registration does not identify this REST API plugin.');
	}
	if ($registered === 'api') {
		$occupied = db_fetch_cell_prepared('SELECT (SELECT COUNT(*) FROM plugin_hooks WHERE name = ?) + (SELECT COUNT(*) FROM plugin_realms WHERE plugin = ?) + (SELECT COUNT(*) FROM plugin_db_changes WHERE plugin = ?)', ['rest', 'rest', 'rest']);
		if ((string) $occupied !== '0') {
			throw new RuntimeException('Existing rest metadata needs reconciliation before migration.');
		}
		foreach ([
			'UPDATE plugin_hooks SET name = ? WHERE name = ?',
			'UPDATE plugin_realms SET plugin = ? WHERE plugin = ?',
			'UPDATE plugin_db_changes SET plugin = ? WHERE plugin = ?',
		] as $sql) {
			if (!db_execute_prepared($sql, ['rest', 'api'])) {
				throw new RuntimeException('Could not migrate Cacti plugin metadata.');
			}
		}
		if (!db_execute_prepared('UPDATE plugin_config SET directory = ?, webpage = ? WHERE directory = ?', ['rest', $newHomepage, 'api'])) {
			throw new RuntimeException('Could not update the plugin registration.');
		}
	}
	if (!db_commit_transaction()) {
		throw new RuntimeException('Could not commit the plugin directory migration.');
	}
} catch (Throwable $error) {
	db_rollback_transaction();
	fwrite(STDERR, $error->getMessage() . "\n");
	exit(1);
}

// Schema installation can run DDL. Finish it after the directory transaction so
// a retry can safely resume here without changing realm IDs or stored tokens.
if (!plugin_rest_upgrade() || !(new \Somethingwithproof\Api\Schema(false))->hooksRegistered()) {
	fwrite(STDERR, "Directory migrated. Correct the schema or hook registration error and rerun this command.\n");
	exit(1);
}
api_plugin_replicate_config();
echo "REST API plugin directory is rest.\n";
