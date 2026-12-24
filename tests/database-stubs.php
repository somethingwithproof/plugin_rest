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

// Both the setup and repository tests exercise Cacti's global DB API.
// The setup fixture only needs table existence checks and empty results.
function db_fetch_cell_prepared($sql, $params = [], $col = '', $log = true, $db_conn = false) {
	$GLOBALS['__db_calls'][] = ['cell', $sql, $params];

	return $GLOBALS['__db_next']['cell'] ?? (int) str_contains($sql, 'information_schema.TABLES');
}

function db_fetch_row_prepared($sql, $params = [], $log = true, $db_conn = false) {
	$GLOBALS['__db_calls'][] = ['row', $sql, $params];

	return $GLOBALS['__db_next']['row'] ?? [];
}

function db_fetch_assoc_prepared($sql, $params = [], $log = true, $db_conn = false) {
	$GLOBALS['__db_calls'][] = ['assoc', $sql, $params];

	return $GLOBALS['__db_next']['assoc'] ?? [];
}

function db_execute_prepared($sql, $params = [], $log = true, $db_conn = false) {
	$GLOBALS['__db_calls'][] = ['exec', $sql, $params];

	return true;
}

function api_plugin_db_table_create($plugin, $table, $data) {
	$GLOBALS['__db_calls'][] = ['create_table', $plugin, $table];

	return true;
}

function db_fetch_insert_id($db_conn = false) {
	return 42;
}

function db_affected_rows($connection = false) {
	return 1;
}

function is_graph_allowed($graph, $user) {
	return isset($_SESSION['sess_simple_perms']) || ($graph === 7 && $user === 2);
}

function api_device_save(...$args) {
	$GLOBALS['__db_calls'][] = ['save', $args];

	return 1;
}

function api_device_disable_devices($ids) {
	$GLOBALS['__db_calls'][] = ['disable', $ids];
}

function api_device_enable_devices($ids) {
	$GLOBALS['__db_calls'][] = ['enable', $ids];
}

function api_delete_graphs(&$ids, $delete_type) {
}

function api_data_source_remove_multi($ids) {
}

function remote_poller_up($poller_id) {
	return false;
}

function api_device_remove($id) {
	$GLOBALS['__db_calls'][] = ['device_remove', $id];
	$GLOBALS['__db_next']['row'] = [];
}
