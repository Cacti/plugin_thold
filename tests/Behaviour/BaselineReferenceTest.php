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
 * Feature: a Baseline threshold compares a reading with reference values taken
 * from the data source's own history.
 *
 * These scenarios follow the reference values themselves: which look-back
 * windows the administrator may pick, what rrdtool is asked for, how a reading
 * is classified against the limits derived from them, and what the debug
 * output tells the operator. How the classification becomes an alert is
 * covered by the Baseline threshold feature.
 */

uses(TestCase::class);

thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');

beforeAll(function () {
	thold_test_load_always(dirname(__DIR__, 2) . '/includes/arrays.php');
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

afterEach(function () {
	$GLOBALS['debug'] = false;
});

/**
 * A Baseline threshold row as thold_check_baseline() reads it.
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function bdd_blref_threshold(array $overrides = []) {
	return $overrides + [
		'id'                   => 1,
		'name_cache'           => 'CPU utilisation',
		'local_data_id'        => 4,
		'data_template_rrd_id' => 9,
		'data_type'            => 0,
		'cdef'                 => 0,
		'bl_type'              => 1,
		'bl_cf'                => 'AVG',
		'bl_pct_up'            => 10,
		'bl_pct_down'          => 10,
		'bl_ref_time_range'    => 3600,
	];
}

/**
 * Give data source 4 an RRD with all four consolidation functions, answering the graph command
 * with the values in print order and, when a fifth value is given, the average of the chosen CF.
 *
 * @param array<int, int|string> $values Average, maximum, minimum, last and optionally the CF average.
 * @param string                 $dsname
 *
 * @return void
 */
function bdd_blref_rrd(array $values, $dsname = 'traffic_in') {
	CactiStubs::$configOptions['storage_location'] = 1;

	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT rrd_path', '/var/lib/cacti/rra/test.rrd');
	CactiStubs::willReturnFor('rrdtool_execute', 'file_exists', true);
	CactiStubs::willReturnFor('rrdtool_execute', 'info ', implode("\n", [
		'ds[' . $dsname . '].type = "COUNTER"',
		'rra[0].cf = "AVERAGE"',
		'rra[1].cf = "MAX"',
		'rra[2].cf = "MIN"',
		'rra[3].cf = "LAST"',
		'step = 300',
	]));
	CactiStubs::willReturnFor('rrdtool_execute', 'graph x --start', implode("\n", array_merge(['0x0'], array_map('strval', $values), ['OK u:0.01 s:0.00 r:0.01'])));
}

/**
 * The limits a baseline check stored on the threshold.
 *
 * @param array<string, mixed> $thold
 *
 * @return array{low: float, high: float}
 */
function bdd_blref_limits(array $thold) {
	return ['low' => (float) $thold['thold_low'], 'high' => (float) $thold['thold_hi']];
}

describe('Feature: the administrator picks the look-back window of a baseline from the archives that exist', function () {
	test('only archives that consolidate several samples are offered, each under its length, for one data source or all', function () {
		// Given a 300 second poller and archives of one hour, one day and a length thold has no name for
		CactiStubs::$configOptions['poller_interval'] = 300;
		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM data_source_profiles', [
			['frequency' => 3600],
			['frequency' => 86400],
			['frequency' => 150000],
		]);

		// When the choices are built
		$types = get_reference_types();

		// Then the named windows are offered by their length in seconds and the unnamed one is left out
		expect(array_keys($types))->toBe([3600, 86400])
			->and($types[3600])->toBe('1 Hour')
			->and($types[86400])->toBe('1 Day');

		// And archives that keep every sample are excluded by the query itself
		expect(CactiStubs::callsTo('db_fetch_assoc')[0]['sql'])->toContain('steps > 1');

		// And naming a data source limits the archives to that data source's own
		get_reference_types(42);

		$queries = array_column(CactiStubs::callsTo('db_fetch_assoc'), 'sql');

		expect($queries[0])->not->toContain('42')
			->and($queries[1])->toContain('42');
	});
});

describe('Feature: the reference values come from rrdtool for the data source asked about', function () {
	test('the statistics of a named data source are returned and an unknown one has none', function () {
		// Given an RRD for data source 4 with one data source inside
		bdd_blref_rrd([100, 120, 80, 110]);

		// When the reference values are asked for the data source and for one that is not in the file
		$known   = thold_get_ref_values(4, 'traffic_in', 1700003600, 1700000000, '');
		$unknown = thold_get_ref_values(4, 'traffic_out', 1700003600, 1700000000, '');

		// Then the first has all four statistics and the second has none
		expect($known)->toBe(['AVG' => '100', 'MAX' => '120', 'MIN' => '80', 'LAST' => '110'])
			->and($unknown)->toBeFalse();
	});

	test('a data source with no RRD file on record has no statistics and rrdtool is not asked', function () {
		// Given a data source that has no path in the poller items
		CactiStubs::$configOptions['storage_location'] = 1;

		// When its statistics are asked for
		$stats = thold_get_rrd_statistics(4, 1700003600, 1700000000, '');

		// Then there are none and rrdtool was never run
		expect($stats)->toBeFalse()
			->and(CactiStubs::callsTo('rrdtool_execute'))->toBe([]);
	});
});

describe('Feature: reference values of a scaled data source are scaled with it', function () {
	test('the stored reference values and the limits follow the CDEF of the data source', function () {
		// Given a data source plotted through a CDEF that multiplies by 8, with reference values 100 / 120 / 80 / 110
		bdd_blref_rrd([100, 120, 80, 110]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM cdef_items', [
			['type' => 4, 'value' => 'CURRENT_DATA_SOURCE'],
			['type' => 6, 'value' => '8'],
			['type' => 2, 'value' => '3'],
		]);
		$thold = bdd_blref_threshold(['data_type' => 1, 'cdef' => 5]);

		// When a reading is checked against the baseline
		$result = thold_check_baseline(4, 'traffic_in', 700, $thold);

		// Then the reference values are stored as the graph shows them
		$stored = array_values(array_filter(CactiStubs::callsTo('db_execute_prepared'), function ($call) {
			return strpos($call['sql'], 'bl_reference_min') !== false;
		}));

		expect(array_map('floatval', $stored[0]['params']))->toBe([640.0, 960.0, 800.0, 880.0, 1.0]);

		// And the limits are ten percent either side of the scaled average, so the reading is below them
		expect(bdd_blref_limits($thold))->toEqualWithDelta(['low' => 720.0, 'high' => 880.0], 0.0001)
			->and($result)->toBe(1);
	});
});

describe('Feature: a baseline over a floating average of a consolidation function', function () {
	test('absolute deviation from the average of the chosen consolidation function is applied to that average', function () {
		// Given the plain average of 100 and an average of the MAX archive of 130 over the period
		bdd_blref_rrd([100, 120, 80, 110, 130]);
		$thold = bdd_blref_threshold(['bl_type' => 7, 'bl_cf' => 'MAX', 'bl_pct_down' => 5, 'bl_pct_up' => 15]);

		// When a reading is checked
		$result = thold_check_baseline(4, 'traffic_in', 124, $thold);

		// Then the limits are the CF average less 5 and plus 15, and the reading is below them
		expect(bdd_blref_limits($thold))->toBe(['low' => 125.0, 'high' => 145.0])
			->and($result)->toBe(1);
	});

	test('percentage deviation from the average of the chosen consolidation function is applied to that average', function () {
		// Given the plain average of 100 and an average of the MAX archive of 130 over the period
		$this->markTestSkipped('https://github.com/Cacti/plugin_thold/issues/960 includes/baseline.php:302 baseline type 5 (% Deviation Avg of CF) takes its limits from the plain average, so the chosen consolidation function is ignored');
		bdd_blref_rrd([100, 120, 80, 110, 130]);
		$thold = bdd_blref_threshold(['bl_type' => 5, 'bl_cf' => 'MAX']);

		// When a reading is checked
		$result = thold_check_baseline(4, 'traffic_in', 150, $thold);

		// Then the limits are ten percent either side of the CF average, and the reading is above them
		expect(bdd_blref_limits($thold))->toEqualWithDelta(['low' => 117.0, 'high' => 143.0], 0.0001)
			->and($result)->toBe(2);
	});
});

describe('Feature: what the operator can read about a baseline check', function () {
	test('the average of a consolidation function is only asked of rrdtool for the baseline types that use it', function () {
		// Given an RRD with all four archives that prints a fifth value only when a consolidation function average is asked for
		CactiStubs::willReturnFor('rrdtool_execute', 'graph x --start', function ($command) {
			return implode("\n", array_merge(['0x0', '100', '120', '80', '110'], strpos($command, '_cfa=') !== false ? ['130'] : [], ['OK u:0.01 s:0.00 r:0.01']));
		});
		bdd_blref_rrd([100, 120, 80, 110, 130]);

		// When a floating average baseline and a floating average of a consolidation function are checked
		$plain = bdd_blref_threshold(['bl_type' => 4]);
		$cf    = bdd_blref_threshold(['bl_type' => 7, 'bl_cf' => 'MAX']);

		thold_check_baseline(4, 'traffic_in', 100, $plain);
		thold_check_baseline(4, 'traffic_in', 100, $cf);

		// Then only the second graph command carries a consolidation function average
		$graphs = array_values(array_filter(array_column(CactiStubs::callsTo('rrdtool_execute'), 'sql'), function ($command) {
			return strpos($command, 'graph x --start') === 0;
		}));

		expect($graphs)->toHaveCount(2)
			->and($graphs[0])->not->toContain('_cfa=')
			->and($graphs[1])->toContain('_cfa=');
	});

	test('the debug output states the limits and the verdict of the check', function () {
		// Given debugging is on and a baseline of ten percent either side of an average of 100
		$GLOBALS['debug'] = true;
		bdd_blref_rrd([100, 120, 80, 110]);
		$thold = bdd_blref_threshold();

		// When a reading above the baseline is checked
		ob_start();
		thold_check_baseline(4, 'traffic_in', 111, $thold);
		$output = (string) ob_get_clean();

		// Then the operator reads the reference limits, the reading and that it is above
		expect($output)->toContain('Low bl thresh: 90')
			->and($output)->toContain('High bl thresh: 110')
			->and($output)->toContain('Cur. value: 111')
			->and($output)->toContain('FAIL: Above baseline threshold!');
	});
});
