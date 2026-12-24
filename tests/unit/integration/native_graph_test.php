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

namespace Somethingwithproof\Api\Tests\Unit\Integration;

use Somethingwithproof\Api\Aip\ApiException;
use Somethingwithproof\Api\Integration\GraphRenderer;

/** Graph renderer format and size boundaries. */

it('image types', function () {
		$png = "\x89PNG\r\n\x1A\nx";
		$svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"/>';
		expect(GraphRenderer::validateImage($svg, 'svg'))->toBe($svg);
		expect(GraphRenderer::validateImage($png, 'png'))->toBe($png);
		foreach ([[$png, 'svg'], [$svg, 'png'], ['', 'png'], [str_repeat('x', 716801), 'svg']] as [$bytes, $format]) {
			try {
				GraphRenderer::validateImage($bytes, $format);
				$this->fail('An invalid image was accepted.');
			} catch (ApiException $e) {
				expect(['UNAVAILABLE', 'FAILED_PRECONDITION'])->toContain($e->errorStatus->status);
			}
		}
	});
