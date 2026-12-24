<?php
/*
 * SPDX-FileCopyrightText: 2026 Thomas Vincent
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

// CLI-only fixture for http_auth.py. Never expose temporary credentials over HTTP.
if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

use Somethingwithproof\Api\Auth\TokenService;
use Somethingwithproof\Api\Repository\CactiApiRepository;

$root = realpath((string) getenv('CACTI_PATH'));
if (!$root || !is_file($root . '/plugins/rest/setup.php')) {
	throw new RuntimeException('Set CACTI_PATH to the disposable Cacti installation.');
}
chdir($root);
require_once $root . '/include/cli_check.php';
require_once $root . '/plugins/rest/setup.php';
api_boot();

[$script, $action, $username, $run] = $argv;
if (!preg_match('/^rest-e2e-[0-9a-f]{16}$/D', $run)) {
	throw new RuntimeException('Invalid test run identifier.');
}
$user = (int) db_fetch_cell_prepared('SELECT id FROM user_auth WHERE username = ? AND realm = 0', [$username]);
if (!$user) {
	throw new RuntimeException('Provide an existing local Cacti test account.');
}
$repo = new CactiApiRepository(false);
$service = new TokenService($repo);
if ($action === 'create') {
	$tokens = [];
	foreach (['valid', 'expired', 'revoked'] as $state) {
		$time = $state === 'expired' ? time() - 7200 : time();
		$record = $service->create($user, "$run-$state", ['read', 'write', 'admin'], $time + 3600, [], $time);
		if ($state === 'revoked') {
			$service->revoke($record['resource']['id'], $user, false, time());
		}
		$tokens[$state] = $record['token'];
	}
	echo json_encode($tokens, JSON_THROW_ON_ERROR);
} elseif ($action === 'sites') {
	echo json_encode(db_fetch_assoc_prepared('SELECT name FROM sites WHERE name LIKE ? ORDER BY name', [$run . '-%']), JSON_THROW_ON_ERROR);
} elseif ($action === 'cleanup') {
	foreach (['valid', 'expired', 'revoked'] as $state) {
		db_execute_prepared('DELETE FROM plugin_api_tokens WHERE user_id = ? AND name = ?', [$user, "$run-$state"]);
	}
	// The test run prefix is random, validated above, and reserved for newly created sites.
	db_execute_prepared('DELETE FROM sites WHERE name LIKE ?', [$run . '-%']);
} else {
	throw new RuntimeException('Unknown fixture action.');
}
