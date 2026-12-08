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

/** Cacti graph rendering for an authenticated API principal. */
final class GraphRenderer {
	/** @var array{id:int,format:string}|null Explicit format for the current native graph call. */
	private static ?array $request = null;

	/** Return the native PNG or SVG bytes for the effective Cacti user. */
	public static function render(int $id, string $format, int $userId): string {
		global $config;
		if ($userId < 1 || $id < 1 || !in_array($format, ['png', 'svg'], true)) {
			throw ApiException::invalidArgument('Invalid graph render request.');
		}

		if ((int) $config['poller_id'] > 1 && in_array(read_config_option('storage_location'), [false, '', '0'], true)) {
			$query = ['action' => 'graph_json', 'local_graph_id' => $id, 'effective_user' => $userId,
				'rra_id' => 0, 'disable_cache' => 1, 'image_format' => $format, 'rest_render' => 1];
			$output = call_remote_data_collector(1, $config['url_path'] . 'remote_agent.php?' . http_build_query($query));
			if (is_string($output) && preg_match('/^image = BLOB_SIZE:(\d+)\r?\n/m', $output, $match, PREG_OFFSET_CAPTURE) === 1) {
				$start = $match[0][1] + strlen($match[0][0]);
				$length = (int) $match[1][0];
				$output = strlen($output) - $start >= $length ? substr($output, $start, $length) : null;
			} else {
				$output = null;
			}
		} else {
			require_once $config['library_path'] . '/rrd.php';
			require_once $config['library_path'] . '/api_graph.php';
			// Boost uses a single PNG cache key for all formats. Close the real session
			// before setting its request-local custom-graph flag, which suppresses writes.
			cacti_session_close();
			$session = $_SESSION ?? [];
			$_SESSION = array_diff_key($session, ['sess_simple_perms' => true]);
			$_SESSION['custom'] = true;
			self::$request = ['id' => $id, 'format' => $format];
			try {
				$options = ['image_format' => $format, 'disable_cache' => true];
				$meta = [];
				$output = rrdtool_function_graph($id, null, $options, false, $meta, $userId);
			} finally {
				self::$request = null;
				$_SESSION = $session;
			}
		}

		return self::validateImage($output, $format);
	}

	/** Check image contents before returning bytes to a REST or MCP client. */
	public static function validateImage(mixed $bytes, string $format): string {
		if (!is_string($bytes) || $bytes === '' || $bytes === 'GRAPH ACCESS DENIED') {
			if ($bytes === 'GRAPH ACCESS DENIED') {
				throw ApiException::permissionDenied('Cacti denied access to the graph.');
			}
			throw ApiException::unavailable('Cacti could not render the graph.');
		}
		if (strlen($bytes) > 700 * 1024) {
			throw ApiException::failedPrecondition('The rendered image exceeds 700 KiB.');
		}
		$valid = $format === 'png' ? str_starts_with($bytes, "\x89PNG\r\n\x1A\n")
			: preg_match('/^\s*(?:<\?xml[^?]*\?>\s*)?<svg\b/', $bytes) === 1;
		if (!$valid) {
			throw ApiException::unavailable('Cacti did not return the requested image format.');
		}
		return $bytes;
	}

	/** Select image format on Cacti versions which only implement the PNG override.
	 * @param array<string,mixed> $options Native graph options.
	 * @return array<string,mixed>
	 */
	public static function graphOptions(array $options): array {
		$id = is_numeric($options['graph_id'] ?? null) ? (int) $options['graph_id'] : 0;
		$format = null;
		if (self::$request !== null && self::$request['id'] === $id) {
			$format = self::$request['format'];
		} else {
			$script = is_string($_SERVER['SCRIPT_NAME'] ?? null) ? basename($_SERVER['SCRIPT_NAME']) : '';
			$remote = $script === 'remote_agent.php' && ($_GET['action'] ?? '') === 'graph_json';
			if ($remote && ($_GET['rest_render'] ?? '') === '1' && isset($_GET['disable_cache']) && is_numeric($_GET['local_graph_id'] ?? null) && (int) $_GET['local_graph_id'] === $id) {
				$format = $_GET['image_format'] ?? null;
				if (in_array($format, ['png', 'svg'], true)) {
					// Only the authenticated collector endpoint uses this marker. It exits
					// after emitting graphv. Keep the flag outside persistent session state.
					cacti_session_close();
					$_SESSION['custom'] = true;
				}
			}
		}
		if (in_array($format, ['png', 'svg'], true) && is_string($options['graph_opts'] ?? null)) {
			$options['graph_opts'] = preg_replace('/(?<=\s)--imgformat=(?:PNG|SVG)\b/', '--imgformat=' . strtoupper($format), $options['graph_opts'], 1);
		}
		return $options;
	}
}
