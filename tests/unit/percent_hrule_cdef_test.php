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

uses(TestCase::class);

/*
 * A percentage threshold's HRULE is drawn in the data source's raw units. When
 * the graph item plots that data source through a CDEF, the rule has to go
 * through the same CDEF or it lands at the wrong height (#580).
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
	require_once __DIR__ . '/../../includes/functions.php';
});

/**
 * @param array<int, array{type: int, value: string}> $cdefItems
 *
 * @return string The graph_defs the hook produced.
 */
function thold_percent_hrule_defs(array $cdefItems, $cdefId = 7) {
	$thold = [
		'id'                   => 1,
		'local_graph_id'       => 10,
		'data_template_rrd_id' => 55,
		'name_cache'           => 'Traffic',
		'data_type'            => '2',
		'percent_ds'           => 'speed',
		'cdef'                 => 0,
		'show_units'           => 0,
		'skipscale'            => 'off',
		'thold_hrule_alert'    => 1,
		'thold_hrule_warning'  => 0,
		'thold_type'           => '0',
		'thold_hi'             => '90',
		'thold_low'            => '',
		'thold_warning_hi'     => '',
		'thold_warning_low'    => '',
	];

	CactiStubs::$matchedReturns['db_fetch_assoc_prepared'] = [
		['FROM thold_data', [$thold]],
		['FROM cdef_items', $cdefItems],
	];
	CactiStubs::$matchedReturns['db_fetch_cell_prepared'] = [
		['FROM graph_templates_item', $cdefId],
		['FROM graph_templates_graph', 1000],
		['FROM colors', 'FF0000'],
	];

	$graph = [
		'graph_id'        => 10,
		'start'           => -3600,
		'end'             => -1,
		'graph_defs'      => "DEF:a='/var/www/rra/host_traffic_10.rrd':'traffic_in':AVERAGE \\\nDEF:b='/var/www/rra/host_traffic_10.rrd':'speed':AVERAGE \\\n",
		'txt_graph_items' => '',
	];

	return thold_rrd_graph_graph_options($graph)['graph_defs'];
}

it('scales the percentage HRULE through the graph item CDEF', function () {
	$defs = thold_percent_hrule_defs([
		['type' => 4, 'value' => 'CURRENT_DATA_SOURCE'],
		['type' => 6, 'value' => '8'],
		['type' => 2, 'value' => '3'],
	]);

	expect($defs)->toContain('CDEF:th0ahi=b,90,100,/,*,8,* ');
});

it('maps every arithmetic operator code', function () {
	$defs = thold_percent_hrule_defs([
		['type' => 4, 'value' => 'CURRENT_DATA_SOURCE'],
		['type' => 6, 'value' => '1'],
		['type' => 2, 'value' => '1'],
		['type' => 6, 'value' => '2'],
		['type' => 2, 'value' => '2'],
		['type' => 6, 'value' => '3'],
		['type' => 2, 'value' => '4'],
		['type' => 6, 'value' => '4'],
		['type' => 2, 'value' => '5'],
	]);

	expect($defs)->toContain('CDEF:th0ahi=b,90,100,/,*,1,+,2,-,3,/,4,% ');
});

it('draws the raw rule when the graph item has no CDEF', function () {
	expect(thold_percent_hrule_defs([], 0))->toContain('CDEF:th0ahi=b,90,100,/,* ');
});

it('draws the raw rule when the CDEF cannot be expressed for rrdtool', function () {
	expect(thold_percent_hrule_defs([
		['type' => 4, 'value' => 'CURRENT_GRAPH_MAXIMUM_VALUE'],
		['type' => 6, 'value' => '8'],
		['type' => 2, 'value' => '3'],
	]))->toContain('CDEF:th0ahi=b,90,100,/,* ');
});

it('draws the raw rule when the CDEF never uses the data source', function () {
	expect(thold_percent_hrule_defs([
		['type' => 6, 'value' => '8'],
	]))->toContain('CDEF:th0ahi=b,90,100,/,* ');
});

it('strips whitespace around a numeric CDEF value', function (string $value) {
	$defs = thold_percent_hrule_defs([
		['type' => 4, 'value' => 'CURRENT_DATA_SOURCE'],
		['type' => 6, 'value' => $value],
		['type' => 2, 'value' => '3'],
	]);

	expect($defs)->toContain('CDEF:th0ahi=b,90,100,/,*,8,* ');
})->with([
	'trailing newline' => ["8\n"],
	'leading newline'  => ["\n8"],
	'trailing space'   => ['8 '],
	'tab and space'    => ["\t8 "],
	'form feed'        => ["8\f"],
]);

it('follows the first drawn graph item that has a CDEF', function () {
	thold_percent_hrule_defs([
		['type' => 4, 'value' => 'CURRENT_DATA_SOURCE'],
		['type' => 6, 'value' => '8'],
		['type' => 2, 'value' => '3'],
	]);

	$lookups = array_values(array_filter(CactiStubs::callsTo('db_fetch_cell_prepared'), function ($call) {
		return strpos($call['sql'], 'FROM graph_templates_item') !== false;
	}));

	expect($lookups)->not->toBeEmpty();
	expect(end($lookups)['sql'])->not->toContain('MAX(')
		->toContain('gti.cdef_id > 0')
		->toContain('ORDER BY gti.sequence, gti.id')
		->toContain('LIMIT 1');
});
