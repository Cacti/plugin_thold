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

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

it('renders an empty baseline label for an unknown baseline type', function () {
	expect(get_bl_type('9', 'AVG'))->toBe('');
});

it('classifies percentage baseline types consistently for numeric and database values', function () {
	foreach ([0, 1, 2, 3, 4, 5, 6, 7, 9] as $type) {
		$expected = in_array($type, [0, 1, 4, 5], true);
		expect(thold_baseline_uses_percent($type))->toBe($expected)
			->and(thold_baseline_uses_percent((string) $type))->toBe($expected);
	}
});

it('prints baseline limits and deviations with the configured unit', function () {
	$row = [
		'id' => 8,
		'thold_hi' => '376',
		'thold_low' => '308',
		'bl_pct_up' => '10',
		'bl_pct_down' => '10',
		'local_data_id' => 9,
		'bl_fail_trigger' => '',
		'bl_ref_time_range' => 600,
		'rrd_step' => 300,
		'bl_type' => '4'
	];

	CactiStubs::reset();

	thold_baseline_list_cells($row, 0, 1000, false, false, '', [2 => '10 Minutes']);

	$cells = array_column(CactiStubs::callsTo('form_selectable_cell'), 'params');
	expect($cells[0][0])->toContain('10', '%')
		->and($cells[1][0])->toContain('308', '10', '%')
		->and($cells[3][0])->toBe('10 Minutes');
});

it('keeps saved baseline deviations and uses the supplied fallback for missing fields', function () {
	$fields = thold_baseline_deviation_fields(['bl_pct_up' => '12'], '5');

	expect($fields['bl_pct_up']['value'])->toBe('12')
		->and($fields['bl_pct_down']['value'])->toBe('5');
});

it('shows a percentage deviation without the data units and an absolute deviation with them', function () {
	expect(thold_format_baseline_deviation('10', '4', 0, 1000, false, false, 'ms'))->toBe('10 %')
		->and(thold_format_baseline_deviation('10', '2', 0, 1000, false, false, 'ms'))->toBe('10 ms')
		->and(thold_format_baseline_deviation('', '4', 0, 1000, false, false, 'ms'))->toBe('-');
});

it('lists a percentage deviation without the data units', function () {
	$row = [
		'id' => 8,
		'thold_hi' => '376',
		'thold_low' => '308',
		'bl_pct_up' => '10',
		'bl_pct_down' => '5',
		'local_data_id' => 9,
		'bl_fail_trigger' => '',
		'bl_ref_time_range' => 600,
		'rrd_step' => 300,
		'bl_type' => '1'
	];

	CactiStubs::reset();

	thold_baseline_list_cells($row, 0, 1000, false, false, 'ms', [2 => '10 Minutes']);

	$cells = array_column(CactiStubs::callsTo('form_selectable_cell'), 'params');
	expect($cells[0][0])->toBe('376 ms [ 10 % ]')
		->and($cells[1][0])->toBe('308 ms [ 5 % ]');
});

it('lists an absolute deviation with the data units and no percent sign', function () {
	$row = [
		'id' => 8,
		'thold_hi' => '376',
		'thold_low' => '308',
		'bl_pct_up' => '10',
		'bl_pct_down' => '5',
		'local_data_id' => 9,
		'bl_fail_trigger' => '',
		'bl_ref_time_range' => 600,
		'rrd_step' => 300,
		'bl_type' => '3'
	];

	CactiStubs::reset();

	thold_baseline_list_cells($row, 0, 1000, false, false, 'ms', [2 => '10 Minutes']);

	$cells = array_column(CactiStubs::callsTo('form_selectable_cell'), 'params');
	expect($cells[0][0])->toBe('376 ms [ 10 ms ]')
		->and($cells[1][0])->toBe('308 ms [ 5 ms ]');
});
