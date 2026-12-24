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
use Somethingwithproof\Api\Aip\FieldMask;
use Somethingwithproof\Api\Aip\FilterParser;
use Somethingwithproof\Api\Aip\OrderByParser;
use Somethingwithproof\Api\Aip\PageToken;
use Somethingwithproof\Api\Aip\ResourceName;
use Somethingwithproof\Api\Aip\SqlFilterCompiler;

/**
 * Unit tests for Google AIP core primitives (AIP-122, 132, 158, 160, 161, 193).
 */

it('resource name parse build and validation', function () {
		$simple = ResourceName::parse('devices/42');
		expect($simple->collection)->toBe('devices');
		expect($simple->id)->toBe('42');
		expect($simple->intId())->toBe(42);
		expect($simple->parent)->toBeNull();
		expect($simple->toString())->toBe('devices/42');

		$nested = ResourceName::parse('devices/42/graphs/7');
		expect($nested->collection)->toBe('graphs');
		expect($nested->id)->toBe('7');
		expect($nested->parent)->toBe('devices/42');
		expect($nested->toString())->toBe('devices/42/graphs/7');
		expect(ResourceName::deviceGraph(42, 7))->toBe('devices/42/graphs/7');

		expect(static function (): void {
			ResourceName::parse('devices/../etc');
		})->toThrow(ApiException::class);
	});

it('resource name rejects non integer id', function () {
		$parsed = ResourceName::parse('plugins/rest');
		expect($parsed->id)->toBe('rest');

		expect(static function () use ($parsed): void {
			$parsed->intId();
		})->toThrow(ApiException::class);
	});

it('error status canonical mappings and envelopes', function () {
		expect(ErrorStatus::HTTP_CODES[ErrorStatus::OK])->toBe(200);
		expect(ErrorStatus::HTTP_CODES[ErrorStatus::INVALID_ARGUMENT])->toBe(400);
		expect(ErrorStatus::HTTP_CODES[ErrorStatus::UNAUTHENTICATED])->toBe(401);
		expect(ErrorStatus::HTTP_CODES[ErrorStatus::PERMISSION_DENIED])->toBe(403);
		expect(ErrorStatus::HTTP_CODES[ErrorStatus::NOT_FOUND])->toBe(404);
		expect(ErrorStatus::HTTP_CODES[ErrorStatus::ALREADY_EXISTS])->toBe(409);
		expect(ErrorStatus::HTTP_CODES[ErrorStatus::ABORTED])->toBe(409);
		expect(ErrorStatus::HTTP_CODES[ErrorStatus::RESOURCE_EXHAUSTED])->toBe(429);
		expect(ErrorStatus::HTTP_CODES[ErrorStatus::CANCELLED])->toBe(499);
		expect(ErrorStatus::HTTP_CODES[ErrorStatus::INTERNAL])->toBe(500);
		expect(ErrorStatus::HTTP_CODES[ErrorStatus::UNIMPLEMENTED])->toBe(501);
		expect(ErrorStatus::HTTP_CODES[ErrorStatus::UNAVAILABLE])->toBe(503);
		expect(ErrorStatus::HTTP_CODES[ErrorStatus::DEADLINE_EXCEEDED])->toBe(504);

		$ex  = ApiException::invalidArgument('Bad field', [['field' => 'hostname', 'description' => 'Required']]);
		$env = $ex->errorStatus->toEnvelope();

		expect($env['error']['code'])->toBe(400);
		expect($env['error']['status'])->toBe('INVALID_ARGUMENT');
		expect($env['error']['details'][0]['@type'])->toBe('type.googleapis.com/google.rpc.BadRequest');

		$rl = ApiException::resourceExhausted('Slow down', 15, ['X-RateLimit-Remaining' => '0']);
		expect($rl->headers['Retry-After'])->toBe('15');
		expect($rl->errorStatus->details[0]['retryDelay'])->toBe('15s');

		$nf = ApiException::notFound('Missing', 'cacti.net/Device', 'devices/99');
		expect($nf->errorStatus->details[0]['resourceName'])->toBe('devices/99');

		$ae = ApiException::alreadyExists('Duplicate', 'cacti.net/Site', 'sites/1');
		expect($ae->errorStatus->httpCode)->toBe(409);
	});

it('page token encode decode and tamper detection', function () {
		expect(PageToken::clampPageSize(null))->toBe(50);
		expect(PageToken::clampPageSize(0))->toBe(50);
		expect(PageToken::clampPageSize('25'))->toBe(25);
		expect(PageToken::clampPageSize(5000))->toBe(1000);

		$ctx   = PageToken::contextHash('devices', 'status = 3', 'id asc');
		$token = PageToken::encode('42', $ctx, 'unit-test-secret-key-0123456789abcdef');

		$decoded = PageToken::decode($token, $ctx, 'unit-test-secret-key-0123456789abcdef');
		expect($decoded->afterId)->toBe('42');

		// Forged signature must be rejected.
		try {
			PageToken::decode($token . 'A', $ctx, 'unit-test-secret-key-0123456789abcdef');
			$this->fail('Expected tampered page_token to throw');
		} catch (ApiException $e) {
			expect($e->errorStatus->status)->toBe(ErrorStatus::INVALID_ARGUMENT);
		}

		// Context mismatch (different filter) must be rejected.
		$otherCtx = PageToken::contextHash('devices', 'status = 1', 'id asc');

		try {
			PageToken::decode($token, $otherCtx, 'unit-test-secret-key-0123456789abcdef');
			$this->fail('Expected mismatched context to throw');
		} catch (ApiException $e) {
			expect($e->errorStatus->status)->toBe(ErrorStatus::INVALID_ARGUMENT);
		}

		// Negative page_size must be rejected.
		expect(static function (): void {
			PageToken::clampPageSize(-1);
		})->toThrow(ApiException::class);
	});

it('filter parser and sql compiler', function () {
		$ast = FilterParser::parse('(status = 3 AND hostname : "10.0") OR (NOT disabled = true AND snmp_port >= 161)');
		expect($ast)->not->toBeNull();

		$compiled = SqlFilterCompiler::compile($ast, [
			'status'    => 'h.status',
			'hostname'  => 'h.hostname',
			'disabled'  => 'h.disabled',
			'snmp_port' => 'h.snmp_port',
		]);

		expect($compiled['sql'])->toBe('((h.status = ? AND h.hostname LIKE ?) OR ((NOT h.disabled = ?) AND h.snmp_port >= ?))');
		expect($compiled['params'])->toBe([3, '%10.0%', 1, 161]);

		// In-memory evaluation must match equivalent semantics.
		$rec = ['status' => 3, 'hostname' => '10.0.0.1', 'disabled' => false, 'snmp_port' => 161];
		expect(SqlFilterCompiler::matchesRecord($ast, $rec, ['status', 'hostname', 'disabled', 'snmp_port']))->toBeTrue();

		// Null comparison compiles to IS NULL / IS NOT NULL.
		$nullAst      = FilterParser::parse('notes != null');
		$nullCompiled = SqlFilterCompiler::compile($nullAst, ['notes' => 'notes']);
		expect($nullCompiled['sql'])->toBe('notes IS NOT NULL');
		expect($nullCompiled['params'])->toBe([]);

		// LIKE wildcards in filter values are escaped.
		$likeAst      = FilterParser::parse('hostname : "100%_test"');
		$likeCompiled = SqlFilterCompiler::compile($likeAst, ['hostname' => 'hostname']);
		expect($likeCompiled['params'])->toBe(['%100\\%\\_test%']);
	});

it('order by parser and sorting', function () {
		$dirs = OrderByParser::parse('hostname desc, id asc', ['hostname' => 'h.hostname', 'id' => 'h.id']);
		expect(OrderByParser::toSql($dirs, 'h.id'))->toBe('h.hostname DESC, h.id ASC');

		$sorted = OrderByParser::sortRecords(
			[
				['id' => 1, 'hostname' => 'a.local'],
				['id' => 2, 'hostname' => 'c.local'],
				['id' => 3, 'hostname' => 'b.local'],
			],
			$dirs,
			'id'
		);
		expect(array_column($sorted, 'id'))->toBe([2, 3, 1]);

		expect(static function (): void {
			OrderByParser::parse('snmp_password desc', ['hostname' => 'h.hostname', 'id' => 'h.id']);
		})->toThrow(ApiException::class);
	});

it('field mask update and read projection', function () {
		$mask = FieldMask::parse('description, hostname', 'update_mask');
		$mask->validateUpdateMask(['description', 'hostname', 'location'], 'devices');

		$extracted = $mask->extractAllowedFields([
			'id'          => 999,
			'description' => 'Updated',
			'hostname'    => '10.0.0.2',
			'status'      => 3,
		]);
		expect($extracted)->toBe(['description' => 'Updated', 'hostname' => '10.0.0.2']);

		$readMask = FieldMask::parse('name,description', 'read_mask');
		$readMask->validateReadMask(['name', 'description', 'hostname'], 'devices');
		$projected = $readMask->project(['name' => 'devices/1', 'description' => 'Core', 'hostname' => '10.0.0.1']);
		expect($projected)->toBe(['name' => 'devices/1', 'description' => 'Core']);

		// Wildcard "*" is rejected.
		expect(static function (): void {
			FieldMask::parse('*', 'update_mask');
		})->toThrow(ApiException::class);
	});

it('aip edge cases and precision invariants', function () {
		// ResourceName rejects trailing LF in ID and collection segments.
		foreach (["plugins/example\n", "plugins\n/example"] as $badNewline) {
			try {
				ResourceName::parse($badNewline);
				$this->fail('Expected trailing LF rejection for resource name.');
			} catch (ApiException $e) {
				expect($e->errorStatus->httpCode)->toBe(400);
			}
		}

		// FieldMask applies the 64-path cap to distinct paths after deduplication.
		$dedup = FieldMask::parse(implode(',', array_fill(0, 65, 'name')), 'read_mask');
		expect($dedup->paths)->toBe(['name']);
		$exactMax = FieldMask::parse(implode(',', array_map(static fn (int $i): string => 'f' . $i, range(0, 63))), 'read_mask');
		expect($exactMax->paths)->toHaveCount(64);

		// FilterParser supports exponent notation and rejects exponents without digits.
		$expAst = FilterParser::parse('total_time >= 1e3 AND ratio < -2.5E-2 AND offset = 1e+2');
		expect($expAst)->not->toBeNull();
		$expCompiled = SqlFilterCompiler::compile($expAst, ['total_time' => 'total_time', 'ratio' => 'ratio', 'offset' => 'offset']);
		expect($expCompiled['params'])->toBe([1000.0, -0.025, 100.0]);
		expect(SqlFilterCompiler::matchesRecord($expAst, ['total_time' => 1000, 'ratio' => -0.05, 'offset' => 100], ['total_time', 'ratio', 'offset']))->toBeTrue();

		foreach (['total_time >= 1e', 'total_time >= 1e+', 'total_time >= 1E-foo', 'id > 1e309', 'id < -1e309'] as $badExp) {
			try {
				FilterParser::parse($badExp);
				$this->fail('Expected malformed or non-finite exponent rejection for ' . $badExp);
			} catch (ApiException $e) {
				expect($e->errorStatus->httpCode)->toBe(400);
			}
		}

		// SqlFilterCompiler validates the full AST before short-circuiting and rejects ordered null comparisons.
		try {
			SqlFilterCompiler::matchesRecord(FilterParser::parse('id = 1 OR forbidden_col = 1'), ['id' => 1], ['id']);
			$this->fail('Expected forbidden_col rejection despite true LHS.');
		} catch (ApiException $e) {
			expect($e->errorStatus->httpCode)->toBe(400);
		}

		foreach ([
			static fn () => SqlFilterCompiler::filterRecords([], FilterParser::parse('id > null'), ['id']),
			static fn () => SqlFilterCompiler::matchesRecord(FilterParser::parse('id > null'), ['id' => 1], ['id']),
		] as $badNullOp) {
			try {
				$badNullOp();
				$this->fail('Expected ordered null comparison rejection.');
			} catch (ApiException $e) {
				expect($e->errorStatus->httpCode)->toBe(400);
			}
		}

		// OrderByParser selects lexical vs numeric comparison once per field and orders small mixed numbers cleanly.
		$textDirs   = OrderByParser::parse('label asc', ['label' => 'label']);
		$textSorted = OrderByParser::sortRecords(
			[
				['id' => 1, 'label' => '2'],
				['id' => 2, 'label' => '1x'],
				['id' => 3, 'label' => '10'],
			],
			$textDirs,
			'id'
		);
		expect(array_column($textSorted, 'label'))->toBe(['10', '1x', '2']);

		$mixedNumSorted = OrderByParser::sortRecords(
			[
				['id' => 1, 'score' => 2],
				['id' => 2, 'score' => 1.5],
				['id' => 3, 'score' => null],
			],
			OrderByParser::parse('score asc', ['score' => 'score']),
			'id'
		);
		expect(array_column($mixedNumSorted, 'id'))->toBe([3, 2, 1]);
		expect(OrderByParser::compareNumbers(1, 1.5))->toBe(-1);
		expect(OrderByParser::compareNumbers(2, 1.5))->toBe(1);

		// PageToken clamps default page_size to $max and keeps oversized cursor IDs decodable within 512 bytes.
		expect(PageToken::clampPageSize(null, 50, 10))->toBe(10);
		expect(PageToken::clampPageSize(0, 50, 10))->toBe(10);
		expect(PageToken::clampPageSize(5, 50, 10))->toBe(5);
		expect(PageToken::clampPageSize(50, 50, 10))->toBe(10);

		$longId    = str_repeat('a', 400);
		$ctx       = PageToken::contextHash('items', '', 'id asc', 'name,id');
		$secret    = 'unit-test-secret-key-0123456789abcdef';
		$longToken = PageToken::encode($longId, $ctx, $secret);
		expect(strlen($longToken))->toBeLessThanOrEqual(512);
		$decodedLong = PageToken::decode($longToken, $ctx, $secret);
		expect($decodedLong->isHashed)->toBeTrue();
		expect($decodedLong->matchesId($longId))->toBeTrue();
		expect($decodedLong->matchesId(str_repeat('a', 399)))->toBeFalse();

		// Different read_mask produces a different context hash.
		$otherMaskCtx = PageToken::contextHash('items', '', 'id asc', 'id');
		expect($otherMaskCtx)->not->toBe($ctx);
	});

it('sixty four bit integer precision invariants', function () {
		if (PHP_INT_SIZE < 8) {
			test()->markTestSkipped('Requires 64-bit PHP integers.');
		}

		// SqlFilterCompiler keeps 64-bit integer equality, ordering, and zero-padded strings exact.
		expect(SqlFilterCompiler::matchesRecord(FilterParser::parse('id = 9007199254740993'), ['id' => 9007199254740992], ['id']))->toBeFalse();
		expect(SqlFilterCompiler::matchesRecord(FilterParser::parse('id = 9007199254740992'), ['id' => '09007199254740993'], ['id']))->toBeFalse();
		expect(SqlFilterCompiler::matchesRecord(FilterParser::parse('id = 9007199254740993'), ['id' => '09007199254740993'], ['id']))->toBeTrue();
		expect(SqlFilterCompiler::matchesRecord(FilterParser::parse('id = 9007199254740993'), ['id' => 9007199254740993], ['id']))->toBeTrue();
		expect(SqlFilterCompiler::matchesRecord(FilterParser::parse('id > 9007199254740992'), ['id' => 9007199254740993], ['id']))->toBeTrue();
		expect(SqlFilterCompiler::matchesRecord(FilterParser::parse('id > 9007199254740992'), ['id' => 9007199254740992], ['id']))->toBeFalse();

		// OrderByParser keeps distinct 64-bit integer tie-breakers and mixed int/float comparisons exact.
		$bigIntSorted = OrderByParser::sortRecords(
			[
				['id' => 9007199254740993, 'group' => 'a'],
				['id' => 9007199254740992, 'group' => 'a'],
			],
			OrderByParser::parse('group asc', ['group' => 'group']),
			'id'
		);
		expect(array_column($bigIntSorted, 'id'))->toBe([9007199254740992, 9007199254740993]);

		$mixedBigSorted = OrderByParser::sortRecords(
			[
				['id' => 1, 'score' => 9007199254740993],
				['id' => 2, 'score' => 9007199254740992.0],
				['id' => 3, 'score' => 1.5],
				['id' => 4, 'score' => null],
			],
			OrderByParser::parse('score asc', ['score' => 'score']),
			'id'
		);
		expect(array_column($mixedBigSorted, 'id'))->toBe([4, 3, 2, 1]);
		expect(OrderByParser::compareNumbers(9007199254740993, 9007199254740992.0))->toBe(1);
	});
