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

/*
 * Feature: thresholds are drawn on the graphs they watch.
 *
 * A threshold that has a rule colour chosen puts lines on its graph at its
 * alert and warning limits, with a legend saying what each line is. These
 * scenarios read the graph definition the plugin hands back to Cacti: what
 * the operator sees on the graph, in which colour, and which thresholds are
 * left off.
 */

uses(TestCase::class);

thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');
thold_test_load(dirname(__DIR__, 2) . '/setup.php');

/**
 * A threshold row as the graph hook reads it: a Hi / Low threshold with an alert rule in colour 1.
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function bdd_overlay_thold(array $overrides = []) {
	return $overrides + [
		'id'                   => 1,
		'local_graph_id'       => 10,
		'local_data_id'        => 4,
		'data_template_rrd_id' => 55,
		'data_source_name'     => 'traffic_in',
		'name_cache'           => 'Traffic',
		'data_type'            => '0',
		'cdef'                 => 0,
		'show_units'           => 0,
		'skipscale'            => 'off',
		'thold_hrule_alert'    => 1,
		'thold_hrule_warning'  => 0,
		'thold_type'           => '0',
		'thold_hi'             => '90',
		'thold_low'            => '10',
		'thold_warning_hi'     => '',
		'thold_warning_low'    => '',
		'time_hi'              => '',
		'time_low'             => '',
		'time_warning_hi'      => '',
		'time_warning_low'     => '',
		'percent_ds'           => 'speed',
	];
}

/**
 * Draw a graph carrying the given thresholds and return what the hook hands back to Cacti.
 *
 * @param array<int, array<string, mixed>> $tholds Rows the thresholds query returns.
 * @param array<int, string>               $colors Hex colours handed out in the order they are looked up.
 *
 * @return array<string, mixed>
 */
function bdd_overlay_draw(array $tholds, array $colors = ['FF0000', 'FFA500']) {
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data', $tholds);
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM graph_templates_graph', 1000);
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM graph_templates_item', 0);

	foreach ($colors as $color) {
		CactiStubs::willReturn('db_fetch_cell_prepared', $color);
	}

	return thold_rrd_graph_graph_options([
		'graph_id'        => 10,
		'start'           => -3600,
		'end'             => -1,
		'graph_defs'      => "DEF:a='/var/www/rra/host_traffic_4.rrd':'traffic_in':AVERAGE \\\nDEF:b='/var/www/rra/host_traffic_4.rrd':'speed':AVERAGE \\\n",
		'txt_graph_items' => '',
	]);
}

describe('Feature: the alert and warning limits are drawn as lines on the graph', function () {
	test('a Hi / Low threshold draws its high and low alert limits in the alert colour', function () {
		// Given a Hi / Low threshold alerting above 90 and below 10, with its alert rule coloured
		// When its graph is drawn
		$graph = bdd_overlay_draw([bdd_overlay_thold()]);

		// Then the graph gets a line at each limit in that colour, each saying what it is
		expect($graph['txt_graph_items'])->toContain("LINE1:90#FF0000:'Alert Hi for Traffic (90.00)' \\\n")
			->and($graph['txt_graph_items'])->toContain("LINE1:10#FF0000:'Alert Low for Traffic (10.00)' \\\n")
			->and($graph['txt_graph_items'])->toContain('Threshold Alert/Warning Values');
	});

	test('warning limits get their own colour and no alert lines when only the warning rule is coloured', function () {
		// Given a threshold with warning limits 70 and 20, an alert rule left uncoloured and a coloured warning rule
		$thold = bdd_overlay_thold([
			'thold_hrule_alert'   => 0,
			'thold_hrule_warning' => 2,
			'thold_warning_hi'    => '70',
			'thold_warning_low'   => '20',
		]);

		// When its graph is drawn
		$graph = bdd_overlay_draw([$thold], ['FFA500']);

		// Then only the warning lines are drawn, in the warning colour
		expect($graph['txt_graph_items'])->toContain("LINE1:70#FFA500:'Warning Hi for Traffic (70.00)' \\\n")
			->and($graph['txt_graph_items'])->toContain("LINE1:20#FFA500:'Warning Low for Traffic (20.00)' \\\n")
			->and($graph['txt_graph_items'])->not->toContain('Alert Hi')
			->and($graph['txt_graph_items'])->not->toContain('Alert Low');
	});

	test('a Time Based threshold draws its time limits and not the Hi / Low ones', function () {
		// Given a Time Based threshold with time limits 85 and 15 and a stale Hi / Low limit of 10 left on the row
		$thold = bdd_overlay_thold(['thold_type' => '2', 'thold_hi' => '', 'time_hi' => '85', 'time_low' => '15']);

		// When its graph is drawn
		$graph = bdd_overlay_draw([$thold]);

		// Then the lines are at the time limits
		expect($graph['txt_graph_items'])->toContain("LINE1:85#FF0000:'Alert Hi for Traffic (85.00)' \\\n")
			->and($graph['txt_graph_items'])->toContain("LINE1:15#FF0000:'Alert Low for Traffic (15.00)' \\\n")
			->and($graph['txt_graph_items'])->not->toContain('LINE1:10#');
	});

	test('a limit left empty has no line and a threshold that asks for it keeps the axis from stretching', function () {
		// Given a threshold with only a high limit, set not to rescale the axis
		$thold = bdd_overlay_thold(['thold_low' => '', 'skipscale' => 'on']);

		// When its graph is drawn
		$graph = bdd_overlay_draw([$thold]);

		// Then only the high line is drawn and it carries the skip-scale flag
		expect($graph['txt_graph_items'])->toContain("LINE1:90#FF0000:'Alert Hi for Traffic (90.00)':skipscale \\\n")
			->and($graph['txt_graph_items'])->not->toContain('Alert Low');
	});
});

describe('Feature: only the thresholds that should be drawn are drawn', function () {
	test('only enabled thresholds that ask for a rule on this graph are fetched, and a baseline is never drawn', function () {
		// Given a baseline threshold on the graph that has a rule colour left on its row
		$baseline = bdd_overlay_thold(['thold_type' => '1', 'thold_hi' => '110', 'thold_low' => '90']);

		// When its graph is drawn
		$graph = bdd_overlay_draw([$baseline]);

		// Then the lines asked for are only for enabled thresholds with a rule colour, of this graph
		$query = CactiStubs::callsTo('db_fetch_assoc_prepared')[0];

		expect($query['sql'])->toMatch('/thold_enabled\s*=\s*(1|\x27on\x27|"on")/')
			->and($query['sql'])->toContain('thold_hrule_alert > 0')
			->and($query['sql'])->toContain('thold_hrule_warning > 0')
			->and($query['params'])->toBe([10]);

		// And the baseline adds nothing to the graph, not even the legend heading
		expect($graph['txt_graph_items'])->toBe('')
			->and($graph['graph_defs'])->toBe("DEF:a='/var/www/rra/host_traffic_4.rrd':'traffic_in':AVERAGE \\\nDEF:b='/var/www/rra/host_traffic_4.rrd':'speed':AVERAGE \\\n");
	});
});

describe('Feature: percentage and scaled thresholds are drawn where the operator reads them', function () {
	test('a percentage threshold draws one rule per limit of the reference data source and says it is a percentage', function () {
		// Given a percentage threshold of the speed data source with alert 90 and 10 and warning 70
		$thold = bdd_overlay_thold([
			'data_type'           => '2',
			'thold_hrule_warning' => 2,
			'thold_warning_hi'    => '70',
		]);

		// When its graph is drawn
		$graph = bdd_overlay_draw([$thold]);

		// Then each rule is computed from the speed data source, numbered in the order drawn
		expect($graph['graph_defs'])->toContain("CDEF:th0ahi=b,90,100,/,* \\\n")
			->and($graph['graph_defs'])->toContain("CDEF:th1alow=b,10,100,/,* \\\n")
			->and($graph['graph_defs'])->toContain("CDEF:th2whi=b,70,100,/,* \\\n");

		// And the legend reads as percentages in the matching colour
		expect($graph['txt_graph_items'])->toContain("LINE1:th0ahi#FF0000:'Alert Hi for Traffic (90 %)' \\\n")
			->and($graph['txt_graph_items'])->toContain("LINE1:th1alow#FF0000:'Alert Low for Traffic (10 %)' \\\n")
			->and($graph['txt_graph_items'])->toContain("LINE1:th2whi#FFA500:'Warning Hi for Traffic (70 %)' \\\n");
	});

	test('the limits of a threshold on a scaled data source are drawn at the height of the scaled graph', function () {
		// Given a threshold on a data source whose CDEF multiplies by 8, with limits 90 and 10 stored unscaled
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM cdef_items', [
			['type' => 4, 'value' => 'CURRENT_DATA_SOURCE'],
			['type' => 6, 'value' => '8'],
			['type' => 2, 'value' => '3'],
		]);
		$thold = bdd_overlay_thold(['data_type' => '1', 'cdef' => 5]);

		// When its graph is drawn
		$graph = bdd_overlay_draw([$thold]);

		// Then the lines are at 720 and 80, where the scaled series is plotted
		expect($graph['txt_graph_items'])->toContain("LINE1:720#FF0000:'Alert Hi for Traffic (720.00)' \\\n")
			->and($graph['txt_graph_items'])->toContain("LINE1:80#FF0000:'Alert Low for Traffic (80.00)' \\\n");
	});
});

describe('Feature: legend text is made safe for rrdtool', function () {
	test('a threshold name with a colon or quotes stays one quoted word in the legend', function () {
		// Given a name rrdtool would otherwise split or treat as a separator
		$name = "Core's \"uplink\": 1";

		// When it is prepared for the graph command
		$prepared = thold_prep_rrd_string('Alert Hi for ' . $name);

		// Then it is one single-quoted word with the colon and double quotes escaped
		expect($prepared)->toBe("'Alert Hi for Core'\\''s \\\"uplink\\\"\\: 1'");
	});
});
