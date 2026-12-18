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
 * Verifies baseline percentage formatting, stale device-count cache guard,
 * graph-side acknowledge prompt rendering, and removal of invalid inline styles
 * and typos.
 */

uses(TestCase::class);

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
	TestCase::loadPluginSource('includes/baseline.php');
	TestCase::loadPluginSource('includes/display.php');
	TestCase::loadPluginSource('includes/queries.php');
	TestCase::loadPluginSource('includes/threshold_api.php');
	TestCase::loadPluginSource('tests/Fixtures/optional-core-functions.php');
	TestCase::loadPluginSourceAlways('includes/arrays.php');

	foreach (['get_simple_device_perms', 'get_policies', 'get_policy_where', 'general_header', 'thold_tabs', 'top_header', 'form_start', 'form_end', 'plugin_thold_csp_nonce', 'load_current_session_value'] as $fn) {
		if (!function_exists($fn)) {
			eval('function ' . $fn . '(...$args) { CactiStubs::record(' . var_export($fn, true) . ', "", $args); return CactiStubs::nextReturn(' . var_export($fn, true) . ', true); }');
		}
	}
});

describe('baseline percent formatting', function (): void {
	test('baseline is percent matches percentage types only', function (int $bl_type, bool $expected): void {
		expect(thold_baseline_is_percent($bl_type))->toBe($expected);
	})->with([
		'TIP % min/max'   => [0, true],
		'TIP % CF'        => [1, true],
		'TIP abs min/max' => [2, false],
		'TIP abs CF'      => [3, false],
		'AOT % avg'       => [4, true],
		'AOT % avg CF'    => [5, true],
		'AOT abs avg'     => [6, false],
		'AOT abs avg CF'  => [7, false],
	])->group('ui', 'baseline');

	test('format baseline bound adds percent for percentage types only', function (int $bl_type, string $expected): void {
		$out = thold_format_baseline_bound($bl_type, 100, 20, 2, 1024, true, false, '');

		expect($out)->toBe($expected);
	})->with([
		'TIP % min/max'   => [0, '100.00 [ 20.00 % ]'],
		'TIP % CF'        => [1, '100.00 [ 20.00 % ]'],
		'TIP abs min/max' => [2, '100.00 [ 20.00 ]'],
		'TIP abs CF'      => [3, '100.00 [ 20.00 ]'],
		'AOT % avg'       => [4, '100.00 [ 20.00 % ]'],
		'AOT % avg CF'    => [5, '100.00 [ 20.00 % ]'],
		'AOT abs avg'     => [6, '100.00 [ 20.00 ]'],
		'AOT abs avg CF'  => [7, '100.00 [ 20.00 ]'],
	])->group('ui', 'baseline');

	test('format baseline bound returns empty fallback when bound is missing', function (): void {
		expect(thold_format_baseline_bound(0, '', 20, 2, 1024, true, false, ''))->toBe('-')
			->and(thold_format_baseline_bound(0, '', 20, 2, 1024, true, false, '', 'N/A'))->toBe('N/A');
	})->group('ui', 'baseline');
});

describe('device count cache and acknowledge prompt', function (): void {
	test('thold get allowed devices refetches count when cache is stale zero', function (): void {
		$_SESSION['sess_user_id'] = 1;

		CactiStubs::willReturn('read_config_option', 0);
		CactiStubs::willReturn('get_simple_device_perms', true);
		CactiStubs::willReturn('read_user_setting', '');
		CactiStubs::willReturn('read_config_option', 1);
		CactiStubs::willReturn('read_config_option', 300);
		CactiStubs::willReturn('get_policies', []);
		CactiStubs::willReturn('db_column_exists', true);
		CactiStubs::willReturn('db_fetch_assoc', [
			['id' => 42, 'description' => 'Down Host'],
		]);
		CactiStubs::willReturn('get_total_row_data', 0);
		CactiStubs::willReturn('db_fetch_cell', 1);

		$total_rows = 0;
		$hosts      = thold_get_allowed_devices('', 'description', '0,30', $total_rows, 1, 0);

		expect($hosts)->toHaveCount(1)
			->and($total_rows)->toBe(1);
	})->group('ui');

	test('thold get allowed devices joins graph counts when host lacks graphs column', function (): void {
		$_SESSION['sess_user_id'] = 1;

		CactiStubs::willReturn('read_config_option', 0);
		CactiStubs::willReturn('get_simple_device_perms', true);
		CactiStubs::willReturn('read_user_setting', '');
		CactiStubs::willReturn('read_config_option', 1);
		CactiStubs::willReturn('read_config_option', 300);
		CactiStubs::willReturn('get_policies', []);
		CactiStubs::willReturn('db_column_exists', false);
		CactiStubs::willReturn('db_fetch_assoc', []);
		CactiStubs::willReturn('get_total_row_data', 0);

		$total_rows = 0;
		thold_get_allowed_devices('', 'description', '0,30', $total_rows, 1, 0);

		$queries = CactiStubs::callsTo('db_fetch_assoc');
		expect($queries)->toHaveCount(1)
			->and($queries[0]['sql'])->toContain('COUNT(*) AS graphs FROM graph_local')
			->and($queries[0]['sql'])->toContain('COUNT(*) AS data_sources FROM data_local');
	})->group('ui');

	test('thold render state pill maps state codes and escapes display text', function (): void {
		$states = [
			'red'     => ['class' => 'tholdAlert', 'display' => 'Alert'],
			'warning' => ['class' => 'tholdWarning', 'display' => '<Warn>'],
		];

		expect(thold_render_state_pill('red', $states))
			->toBe("<span class='thold-pill tholdAlert' data-state='101' tabindex='0' role='button'>Alert</span>")
			->and(thold_render_state_pill('warning', $states))
			->toBe("<span class='thold-pill tholdWarning' data-state='103' tabindex='0' role='button'>&lt;Warn&gt;</span>");
	})->group('ui');

	test('ack prompt uses graph header and lists escaped threshold', function (): void {
		CactiStubs::willReturn('api_user_realm_auth', true);
		CactiStubs::willReturn('db_fetch_row_prepared', [
			'id'             => 7,
			'host_id'        => 3,
			'local_graph_id' => 9,
			'local_data_id'  => 5,
		]);
		CactiStubs::willReturn('is_graph_allowed', true);
		CactiStubs::willReturn('db_fetch_row_prepared', [
			'id'          => 7,
			'name_cache'  => 'CPU <script>alert(1)</script>',
			'name'        => 'CPU',
			'description' => 'core-router',
		]);

		ob_start();
		thold_threshold_ack_prompt(7);
		$html = (string) ob_get_clean();

		expect(CactiStubs::callsTo('general_header'))->not->toBeEmpty()
			->and(CactiStubs::callsTo('top_header'))->toBeEmpty()
			->and($html)
			->toContain("<div class='tabs'>")
			->toContain('<ul><li>core-router - CPU &lt;script&gt;alert(1)&lt;/script&gt;</li></ul>')
			->not->toContain('<script>alert(1)</script>');
	})->group('ui');

	test('no invalid warning color font tags or known typos remain', function (): void {
		$root = dirname(__DIR__, 2);

		expect((string) file_get_contents($root . '/thold.php'))
			->not->toContain("case THOLD_SEVERITY_WARNING:\n\t\t\t\t\t\t\t\$color = 'warning';")
			->not->toContain('Percentable');

		expect((string) file_get_contents($root . '/thold_graph.php'))
			->not->toContain('Ascknowledged');

		expect((string) file_get_contents($root . '/thold_templates.php'))
			->not->toContain('Percentable');

		expect((string) file_get_contents($root . '/includes/settings.php'))
			->not->toContain('repipients');

		expect((string) file_get_contents($root . '/includes/webapi.php'))
			->not->toContain('<font color=');
	})->group('ui');
});
