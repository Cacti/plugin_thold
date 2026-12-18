<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Verifies theme stylesheet coverage, legend colour uniqueness, contrast
 * rules, and dashboard trend chart rendering.
 */

uses(TestCase::class);

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
	TestCase::loadPluginSource('includes/dashboard_common.php');
	TestCase::loadPluginSourceAlways('includes/arrays.php');
});

dataset('cacti_themes', [
	'classic',
	'dark',
	'deepness',
	'emerald',
	'linklight',
	'midwinter',
	'modern',
	'paper-plane',
	'paw',
	'sunrise',
]);

describe('theme stylesheets and contrast', function (): void {
	test('every cacti theme has a stylesheet', function (string $theme): void {
		$path = dirname(__DIR__, 2) . '/css/' . $theme . '.css';

		expect(is_file($path))->toBeTrue();
	})->with('cacti_themes')->group('ui');

	test('midwinter defines high contrast pills and table scroll', function (): void {
		$css = (string) file_get_contents(dirname(__DIR__, 2) . '/css/midwinter.css');

		expect($css)
			->toContain('.thold-pill.tholdAlert')
			->toContain('.thold-pill.deviceDownFull')
			->toContain('color: #ffffff;')
			->toMatch('/div\.cactiTable:has\(\.thold-pill\)\s*\{[^}]*overflow-x:\s*auto;/s');
	})->group('ui');

	test('paper plane and sunrise style graph data and rows', function (): void {
		$css_dir     = dirname(__DIR__, 2) . '/css';
		$paper_plane = (string) file_get_contents($css_dir . '/paper-plane.css');
		$sunrise     = (string) file_get_contents($css_dir . '/sunrise.css');

		expect($paper_plane)
			->toContain('td.textArea:has(#local_graph_id)')
			->toContain('tr.tableRow:has(.thold-pill):not(.even):not(.odd)');

		expect($sunrise)
			->toContain('td.textArea:has(#local_graph_id)')
			->toMatch('/div\.cactiTable:has\(\.thold-pill\)\s*\{[^}]*overflow-x:\s*auto;/s');
	})->group('ui');

	test('shared pills stylesheet defines ack textarea and distinct legend colors', function (): void {
		$css    = (string) file_get_contents(dirname(__DIR__, 2) . '/css/pills.css');
		$colors = [];

		expect($css)->toContain('.tholdAckMessage');

		if (preg_match_all('/([^\{\}]+)\{\s*background-color:\s*(#[0-9a-fA-F]{6})\s*;/m', $css, $matches, PREG_SET_ORDER)) {
			foreach ($matches as $match) {
				foreach (explode(',', $match[1]) as $selector) {
					if (preg_match('/\.tholdLegend\s+\.([A-Za-z0-9_-]+)/', trim($selector), $sel)) {
						$colors[$sel[1]] = strtolower($match[2]);
					}
				}
			}
		}

		$host_classes = ['deviceDownFull', 'deviceErrorFull', 'deviceRecoveringFull', 'deviceUpFull', 'deviceUnknownFull', 'deviceDisabledFull', 'deviceNotMonFull'];
		$host_colors  = array_intersect_key($colors, array_flip($host_classes));
		expect(array_unique(array_values($host_colors)))->toHaveCount(7)
			->each->toMatch('/^#[0-9a-f]{6}$/');

		$log_classes = ['tholdAlertNotify', 'tholdAlert2Warn', 'tholdWarningNotify', 'tholdReTriggerEvent', 'tholdRestoralNotify', 'tholdTriggerEvent', 'tholdWarnTrigger', 'tholdRestoralEvent', 'tholdAcknowledgment'];
		$log_colors  = array_intersect_key($colors, array_flip($log_classes));
		expect(array_unique(array_values($log_colors)))->toHaveCount(9)
			->each->toMatch('/^#[0-9a-f]{6}$/');
	})->group('ui');

	test('legend classes have distinct colors per legend', function (string $theme): void {
		$css    = (string) file_get_contents(dirname(__DIR__, 2) . '/css/' . $theme . '.css');
		$colors = [];

		if (preg_match_all('/([^\{\}]+)\{\s*background-color:\s*(#[0-9a-fA-F]{6})\s*;/m', $css, $matches, PREG_SET_ORDER)) {
			foreach ($matches as $match) {
				foreach (explode(',', $match[1]) as $selector) {
					if (preg_match('/\.tholdLegend\s+\.([A-Za-z0-9_-]+)/', trim($selector), $sel)) {
						$colors[$sel[1]] = strtolower($match[2]);
					}
				}
			}
		}

		$host_classes = ['deviceDownFull', 'deviceErrorFull', 'deviceRecoveringFull', 'deviceUpFull', 'deviceUnknownFull', 'deviceDisabledFull', 'deviceNotMonFull'];

		foreach ($host_classes as $cls) {
			expect($colors)->toHaveKey($cls);
		}

		$host_colors = array_intersect_key($colors, array_flip($host_classes));
		expect(array_unique(array_values($host_colors)))->toHaveCount(7)
			->each->toMatch('/^#[0-9a-f]{6}$/');

		$log_classes = ['tholdAlertNotify', 'tholdAlert2Warn', 'tholdWarningNotify', 'tholdReTriggerEvent', 'tholdRestoralNotify', 'tholdTriggerEvent', 'tholdWarnTrigger', 'tholdRestoralEvent', 'tholdAcknowledgment'];
		$log_colors  = array_intersect_key($colors, array_flip($log_classes));
		expect(array_unique(array_values($log_colors)))->toHaveCount(9)
			->each->toMatch('/^#[0-9a-f]{6}$/');
	})->with('cacti_themes')->group('ui');
});

describe('dashboard toolbar and trend chart', function (): void {
	test('dashboard css clears toolbar and sizes trend chart', function (): void {
		$css = (string) file_get_contents(dirname(__DIR__, 2) . '/css/dashboard.css');

		expect($css)
			->toMatch('/\.tholdDashToolbar\s*\{[^}]*clear:\s*both;/s')
			->toMatch('/\.ccSpark\.tholdDashTrendChart\s*\{[^}]*height:\s*120px;/s')
			->toContain('.tholdDashTrendChart .ccSparkLine--s3');
	})->group('ui');

	test('dashboard multiline uses trend chart class', function (): void {
		$html = thold_dash_multiline([
			['values' => [1, 2, 1], 'label' => 'Alerts'],
			['values' => [0, 1, 0], 'label' => 'Warnings'],
			['values' => [1, 2, 1], 'label' => 'Restorals'],
		], 'Alerts, warnings and restorals per interval');

		expect($html)
			->toContain('<div class="ccSpark tholdDashTrendChart">')
			->toContain('ccSparkLine--s1')
			->toContain('ccSparkLine--s3');
	})->group('ui');
});
