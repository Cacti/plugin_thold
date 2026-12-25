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
 * thold_get_currentval() turns a raw sample into the rate a threshold is
 * compared against, per the data source type.
 */

define('thold_test_thold_get_currentval_GAUGE', 1);
define('thold_test_thold_get_currentval_COUNTER', 2);
define('thold_test_thold_get_currentval_DERIVE', 3);
define('thold_test_thold_get_currentval_ABSOLUTE', 4);

function thold_test_thold_get_currentval_threshold(array $overrides = []) {
		return $overrides + [
			'id'                   => 9,
			'thold_id'             => 9,
			'local_data_id'        => 4,
			'name'                 => 'traffic_in',
			'data_source_type_id'  => thold_test_thold_get_currentval_COUNTER,
			'rrd_step'             => 300,
			'rrd_maximum'          => 0,
			'lasttime'             => 1700000000,
			'oldvalue'             => 100,
		];

}

function thold_test_thold_get_currentval_currentValue(array $thold, $reading) {
		$reindexed      = [4 => ['traffic_in' => $reading]];
		$time_reindexed = [4 => 1700000300];
		$item           = [];
		$currenttime    = 0;
	
		return thold_get_currentval($thold, $reindexed, $time_reindexed, $item, $currenttime);

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

it('gauge returns the reading unchanged', function () {
		$thold = thold_test_thold_get_currentval_threshold(['data_source_type_id' => thold_test_thold_get_currentval_GAUGE]);

		expect(thold_test_thold_get_currentval_currentValue($thold, 42))->toBe(42);
	
});

it('absolute divides the reading by the step', function () {
		$thold = thold_test_thold_get_currentval_threshold(['data_source_type_id' => thold_test_thold_get_currentval_ABSOLUTE]);

		expect(thold_test_thold_get_currentval_currentValue($thold, 600))->toEqualWithDelta(2, 1.0e-9);
	
});

it('absolute rejects stale and out of order intervals', function () {
		foreach ([1000 + 86400, 900] as $sample_time) {
			$thold          = thold_test_thold_get_currentval_threshold(['data_source_type_id' => thold_test_thold_get_currentval_ABSOLUTE, 'lasttime' => 1000]);
			$reindexed      = [4 => ['traffic_in' => 600]];
			$time_reindexed = [4 => $sample_time];
			$item           = [];
			$currenttime    = 0;

			expect(thold_get_currentval($thold, $reindexed, $time_reindexed, $item, $currenttime))->toBe('');
		}
	
});

it('gauge remains valid across a gap', function () {
		$thold          = thold_test_thold_get_currentval_threshold(['data_source_type_id' => thold_test_thold_get_currentval_GAUGE, 'lasttime' => 1000]);
		$reindexed      = [4 => ['traffic_in' => 42]];
		$time_reindexed = [4 => 1000 + 7 * 86400];
		$item           = [];
		$currenttime    = 0;

		expect(thold_get_currentval($thold, $reindexed, $time_reindexed, $item, $currenttime))->toBe(42);
	
});

it('counter returns the delta over the step', function () {
		$thold = thold_test_thold_get_currentval_threshold(['oldvalue' => 100]);

		expect(thold_test_thold_get_currentval_currentValue($thold, 700))->toEqualWithDelta(2, 1.0e-9);
	
});

it('counter treats a previous reading of zero as real', function () {
		$thold = thold_test_thold_get_currentval_threshold(['oldvalue' => 0]);

		expect(thold_test_thold_get_currentval_currentValue($thold, 600))->toEqualWithDelta(2, 1.0e-9);
	
});

it('counter with no previous reading yields unknown', function () {
		$thold = thold_test_thold_get_currentval_threshold(['lasttime' => 0, 'oldvalue' => '']);

		expect(thold_test_thold_get_currentval_currentValue($thold, 600))->toBe('');
	
});

it('thirty two bit wrap uses the correct modulus', function () {
		$thold = thold_test_thold_get_currentval_threshold(['oldvalue' => 4294967290, 'rrd_step' => 1, 'lasttime' => 1700000299]);

		expect(thold_test_thold_get_currentval_currentValue($thold, 5))->toEqualWithDelta(11, 1.0e-9);
	
});

it('sixty four bit wrap uses the correct modulus', function () {
		$thold = thold_test_thold_get_currentval_threshold(['oldvalue' => '18446744073709551610', 'rrd_step' => 1, 'lasttime' => 1700000299]);

		expect(thold_test_thold_get_currentval_currentValue($thold, 5))->toEqualWithDelta(11, 1.0e-9);
	
});

it('sixty four bit wrap accepts scientific notation', function () {
		$thold = thold_test_thold_get_currentval_threshold(['oldvalue' => '1.8446744073709552E+19', 'rrd_step' => 1, 'lasttime' => 1700000299]);

		expect(thold_test_thold_get_currentval_currentValue($thold, 5))->toEqualWithDelta(5, 1.0e-9);
	
});

it('derive divides the delta by the step', function () {
		$thold = thold_test_thold_get_currentval_threshold(['data_source_type_id' => thold_test_thold_get_currentval_DERIVE, 'oldvalue' => 100]);

		expect(thold_test_thold_get_currentval_currentValue($thold, 700))->toEqualWithDelta(2, 1.0e-9);
	
});

it('non numeric reading yields the no value sentinel', function () {
		expect(thold_test_thold_get_currentval_currentValue(thold_test_thold_get_currentval_threshold(), 'U'))->toBe('');
	
});

it('missing data source yields the no value sentinel', function () {
		$thold          = thold_test_thold_get_currentval_threshold();
		$reindexed      = [];
		$time_reindexed = [4 => 1700000300];
		$item           = [];
		$currenttime    = 0;

		expect(thold_get_currentval($thold, $reindexed, $time_reindexed, $item, $currenttime))->toBe('');
	
});

it('lower upper combination rejects unknown inputs', function () {
		$thold = ['local_data_id' => 4, 'upper_ds' => 'upper'];

		expect(thold_calculate_lower_upper($thold, '', [4 => ['upper' => 5]]))->toBe('');
		expect(thold_calculate_lower_upper($thold, 7, [4 => ['upper' => 'U']]))->toBe('');
		expect(thold_calculate_lower_upper($thold, 7, [4 => []]))->toBe('');
		expect(thold_calculate_lower_upper($thold, 7, [4 => ['upper' => 5]]))->toEqualWithDelta((5 * 4294967296) + 7, 1.0e-9);
		expect(thold_calculate_lower_upper($thold, 7, [4 => ['upper' => 2147483648]]))->toEqualWithDelta((2147483648.0 * 4294967296) + 7, 1);
		expect(thold_calculate_lower_upper($thold, 7, [4 => ['upper' => 4294967295]]))->toEqualWithDelta((4294967295.0 * 4294967296) + 7, 1);
		expect(thold_calculate_lower_upper($thold, 7, [4 => ['upper' => -1]]))->toBe('');
		expect(thold_calculate_lower_upper($thold, 7, [4 => ['upper' => 4294967296]]))->toBe('');
	
});

it('cdef and nested expression preserve unknown values', function () {
		expect(thold_build_cdef(1, '', 4, 5))->toBe('');
		expect(thold_polling_sample_row(thold_test_thold_get_currentval_threshold(), ['traffic_in' => 700], '', 1700000300))->toBe(['sample_row' => ['id' => 9, 'tcheck' => 1, 'lastread' => '', 'lasttime' => 1700000300, 'oldvalue' => 700], 'status_row' => null]);

		$nested = thold_test_thold_get_currentval_threshold([
			'lasttime'      => 1000,
			'rrd_heartbeat' => 600,
		]);
		CactiStubs::willReturn('db_fetch_row_prepared', $nested);
		$outer          = thold_test_thold_get_currentval_threshold(['expression' => '|ds:traffic_in|', 'lastread' => 2]);
		$reindexed      = [4 => ['traffic_in' => 700]];
		$time_reindexed = [4 => 1900];

		expect(thold_calculate_expression($outer, '', $reindexed, $time_reindexed))->toBe('');
		expect(CactiStubs::$log)->toBe([]);

		CactiStubs::reset();
		CactiStubs::willReturn('db_fetch_row_prepared', $nested);
		$time_reindexed[4] = 1300;
		expect(thold_calculate_expression($outer, '', $reindexed, $time_reindexed))->toEqualWithDelta(2, 1.0e-9);

		CactiStubs::reset();
		CactiStubs::willReturn('db_fetch_row_prepared', []);
		CactiStubs::willReturn('db_fetch_row_prepared', ['data_source_type_id' => thold_test_thold_get_currentval_COUNTER]);
		CactiStubs::willReturn('db_fetch_row_prepared', ['rrd_step' => 300]);
		CactiStubs::willReturn('rrdtool_execute', '1700000000');
		CactiStubs::willReturn('rrdtool_function_fetch', [
			'data_source_names' => ['traffic_in'],
			'values'            => [['1700000000' => 2.0]],
		]);
		expect(thold_calculate_expression($outer, '', $reindexed, $time_reindexed))->toEqualWithDelta(2.0, 1.0e-9);
		expect(CactiStubs::$log)->toBe([]);

		CactiStubs::reset();
		CactiStubs::$configOptions['dsstats_enable'] = 'on';
		CactiStubs::willReturn('db_fetch_row_prepared', []);
		CactiStubs::willReturn('db_fetch_row_prepared', ['data_source_type_id' => thold_test_thold_get_currentval_COUNTER]);
		CactiStubs::willReturn('db_fetch_cell_prepared', 3.5);
		expect(thold_calculate_expression($outer, '', $reindexed, $time_reindexed))->toEqualWithDelta(3.5, 1.0e-9);
		expect(CactiStubs::callsTo('rrdtool_function_fetch'))->toBe([]);

		CactiStubs::reset();
		CactiStubs::willReturn('db_fetch_row_prepared', []);
		CactiStubs::willReturn('db_fetch_row_prepared', ['data_source_type_id' => thold_test_thold_get_currentval_GAUGE]);
		expect(thold_calculate_expression($outer, '', $reindexed, $time_reindexed))->toBe('700');
		expect(CactiStubs::callsTo('rrdtool_function_fetch'))->toBe([]);

		foreach ([
			[],
			['data_source_names' => ['traffic_out'], 'values' => [['1700000000' => 2.0]]],
		] as $missing_fetch) {
			CactiStubs::reset();
			CactiStubs::willReturn('db_fetch_row_prepared', []);
			CactiStubs::willReturn('db_fetch_row_prepared', ['data_source_type_id' => thold_test_thold_get_currentval_COUNTER]);
			CactiStubs::willReturn('db_fetch_row_prepared', ['rrd_step' => 300]);
			CactiStubs::willReturn('rrdtool_execute', '1700000000');
			CactiStubs::willReturn('rrdtool_function_fetch', $missing_fetch);
			expect(thold_calculate_expression($outer, '', $reindexed, $time_reindexed))->toBe('');
		}

		CactiStubs::reset();
		CactiStubs::willReturn('db_fetch_row_prepared', []);
		CactiStubs::willReturn('db_fetch_row_prepared', []);
		expect(thold_calculate_expression($outer, '', $reindexed, $time_reindexed))->toBe('');

		CactiStubs::reset();
		CactiStubs::willReturn('db_fetch_row_prepared', []);
		$reindexed = [];
		expect(thold_calculate_expression($outer, '', $reindexed, $time_reindexed))->toBe('');
		expect(CactiStubs::$log[0])->toContain('expression source traffic_in is unavailable');
		$log_call = CactiStubs::callsTo('cacti_log')[0];
		expect($log_call['params'][2])->toBe('THOLD');
		expect($log_call['params'][3])->toBe(POLLER_VERBOSITY_MEDIUM);
	
});

it('missed sample carries the value and timestamp together', function () {
		$thold = thold_test_thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => 100]);

		$missed = thold_sample_persistence($thold, [], 1300);
		expect($missed)->toBe(['lasttime' => 1000, 'oldvalue' => 100]);
		expect(thold_sample_persistence($thold, ['traffic_in' => 'U'], 1300))->toBe($missed);
		expect(thold_sample_persistence($thold, ['traffic_in' => 'nan'], 1300))->toBe($missed);
		expect(thold_sample_persistence($thold, ['traffic_in' => ''], 1300))->toBe($missed);
		expect(thold_sample_persistence($thold, ['traffic_in' => 700], 1600))->toBe(['lasttime' => 1600, 'oldvalue' => 700]);
		expect(thold_sample_persistence($thold, ['traffic_in' => '700'], 1600))->toBe(['lasttime' => 1600, 'oldvalue' => '700']);

		$thold['lasttime'] = $missed['lasttime'];
		$thold['oldvalue'] = $missed['oldvalue'];
		$reindexed         = [4 => ['traffic_in' => 700]];
		$time_reindexed    = [4 => 1600];
		$item              = [];
		$currenttime       = 0;

		expect(thold_get_currentval($thold, $reindexed, $time_reindexed, $item, $currenttime))->toEqualWithDelta(1, 1.0e-9);
	
});

it('stale gap reanchors a rate bearing pair and all other cases still advance', function () {
		$thold = thold_test_thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => 100, 'rrd_step' => 300]);

		// 1000 -> 1601: a 601s gap exceeds the 600s effective heartbeat (2 * 300s),
		// but the pair still re-anchors so the next poll can recover.
		expect(thold_sample_persistence($thold, ['traffic_in' => 700], 1601))->toBe(['lasttime' => 1601, 'oldvalue' => 700]);

		// Right at the heartbeat boundary, the pair still advances.
		expect(thold_sample_persistence($thold, ['traffic_in' => 700], 1600))->toBe(['lasttime' => 1600, 'oldvalue' => 700]);

		// A gauge has no baseline to protect, so the same gap still advances it.
		$gauge = thold_test_thold_get_currentval_threshold(['data_source_type_id' => thold_test_thold_get_currentval_GAUGE, 'lasttime' => 1000, 'oldvalue' => 100, 'rrd_step' => 300]);
		expect(thold_sample_persistence($gauge, ['traffic_in' => 700], 1601))->toBe(['lasttime' => 1601, 'oldvalue' => 700]);

		// No prior sample at all: the gap check does not apply.
		$firstSample = thold_test_thold_get_currentval_threshold(['lasttime' => 0, 'oldvalue' => null, 'rrd_step' => 300]);
		expect(thold_sample_persistence($firstSample, ['traffic_in' => 700], 1601))->toBe(['lasttime' => 1601, 'oldvalue' => 700]);

		// A backward clock always re-anchors, even across a heartbeat-exceeding gap.
		$backward = thold_test_thold_get_currentval_threshold(['lasttime' => 5000, 'oldvalue' => 100, 'rrd_step' => 300]);
		expect(thold_sample_persistence($backward, ['traffic_in' => 700], 1601))->toBe(['lasttime' => 1601, 'oldvalue' => 700]);
	
});

it('a second poll at a normal interval recovers after a stale gap reanchors', function () {
		$thold = thold_test_thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => 100, 'rrd_step' => 300]);

		// First (gap) poll: re-anchors instead of freezing.
		$afterGap = thold_sample_persistence($thold, ['traffic_in' => 700], 1601);
		expect($afterGap)->toBe(['lasttime' => 1601, 'oldvalue' => 700]);

		// Second poll, a normal 300s interval after the re-anchored pair.
		$recovered = thold_test_thold_get_currentval_threshold(['lasttime' => $afterGap['lasttime'], 'oldvalue' => $afterGap['oldvalue'], 'rrd_step' => 300]);

		$reindexed     = [4 => ['traffic_in' => 900]];
		$timeReindexed = [4 => 1901];
		$item          = [];
		$currenttime   = 0;

		// A COUNTER's delta is a per-second rate: (900 - 700) / (1901 - 1601).
		expect(thold_get_currentval($recovered, $reindexed, $timeReindexed, $item, $currenttime))->toEqualWithDelta(200 / 300, 1.0e-9);
	
});

it('stale gap reanchor logs only once on the transition into unavailable', function () {
		$thold = thold_test_thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => 100, 'rrd_step' => 300, 'lastread' => 50]);

		thold_sample_persistence($thold, ['traffic_in' => 700], 1601);

		expect(CactiStubs::$log)->toHaveCount(1);
		expect(CactiStubs::$log[0])->toContain('sample gap exceeded');

		CactiStubs::reset();

		// Same kind of gap, but the previous cycle already persisted the
		// rate as unavailable: no further warning.
		$stillStale = thold_test_thold_get_currentval_threshold(['lasttime' => 1601, 'oldvalue' => 700, 'rrd_step' => 300, 'lastread' => '']);

		thold_sample_persistence($stillStale, ['traffic_in' => 900], 2500);

		expect(CactiStubs::$log)->toBe([]);
	
});

it('eligibility honors a configured heartbeat and falls back for an invalid rrd step', function () {
		$withHeartbeat = thold_test_thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => 100, 'rrd_step' => 300, 'rrd_heartbeat' => 1800]);

		expect(thold_sample_persistence($withHeartbeat, ['traffic_in' => 700], 2800))->toBe(['lasttime' => 2800, 'oldvalue' => 700]);
		expect(thold_sample_persistence($withHeartbeat, ['traffic_in' => 700], 2801))->toBe(['lasttime' => 2801, 'oldvalue' => 700]);

		$invalidStep = thold_test_thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => 100, 'rrd_step' => 0]);

		expect(thold_sample_persistence($invalidStep, ['traffic_in' => 700], 1600))->toBe(['lasttime' => 1600, 'oldvalue' => 700]);
		expect(thold_sample_persistence($invalidStep, ['traffic_in' => 700], 1601))->toBe(['lasttime' => 1601, 'oldvalue' => 700]);
	
});

it('multi interval delta scales the reset guard', function ($maximum, $reading, $expected) {
		if ($maximum === '|query_ifSpeed|') {
			CactiStubs::willReturn('db_fetch_row_prepared', ['host_id' => 1, 'snmp_query_id' => 2, 'snmp_index' => 'eth0']);
			CactiStubs::willReturn('db_fetch_cell_prepared', '');
		}

		$thold          = thold_test_thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => 1000000000000, 'rrd_maximum' => $maximum]);
		$reindexed      = [4 => ['traffic_in' => $reading]];
		$time_reindexed = [4 => 1600];
		$item           = [];
		$currenttime    = 0;

		expect(thold_get_currentval($thold, $reindexed, $time_reindexed, $item, $currenttime))->toEqualWithDelta($expected, 1.0e-9);
	
})->with(function () {
		return [
			'integer zero'        => [0, 1009000000100, 1009000000100 / 600],
			'empty string'        => ['', 1009000000100, 1009000000100 / 600],
			'null maximum'        => [null, 1009000000100, 1009000000100 / 600],
			'unknown maximum'     => ['U', 1009000000100, 1009000000100 / 600],
			'unresolved if speed' => ['|query_ifSpeed|', 1009000000100, 1009000000100 / 600],
			'explicit maximum'    => [20000000, 1015000000000, 1015000000000 / 600],
		];
	
});

it('multi interval wrap uses the whole elapsed time', function () {
		$thold          = thold_test_thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => 4294967290, 'rrd_maximum' => 0]);
		$reindexed      = [4 => ['traffic_in' => 5]];
		$time_reindexed = [4 => 1600];
		$item           = [];
		$currenttime    = 0;

		expect(thold_get_currentval($thold, $reindexed, $time_reindexed, $item, $currenttime))->toEqualWithDelta(11 / 600, 1.0e-9);
	
});

it('wrap reset guard uses the effective sample interval', function () {
		CactiStubs::$configOptions['poller_interval'] = 300;
		$thold = thold_test_thold_get_currentval_threshold([
			'lasttime'   => 1700000000,
			'oldvalue'   => 1000,
			'rrd_step'   => 60,
			'rrd_maximum' => 0,
		]);

		expect(thold_test_thold_get_currentval_currentValue($thold, 999))->toEqualWithDelta(999 / 300, 1.0e-9);
	
});

it('stale counter and derive samples are discarded', function () {
		foreach ([thold_test_thold_get_currentval_COUNTER, thold_test_thold_get_currentval_DERIVE] as $type) {
			$thold          = thold_test_thold_get_currentval_threshold(['data_source_type_id' => $type, 'lasttime' => 1000, 'oldvalue' => 100]);
			$reindexed      = [4 => ['traffic_in' => 700]];
			$time_reindexed = [4 => 1000 + 7 * 86400];
			$item           = [];
			$currenttime    = 0;

			expect(thold_get_currentval($thold, $reindexed, $time_reindexed, $item, $currenttime))->toBe('');
		}
	
});

it('invalid rrd step falls back to the poller interval', function ($rrd_step) {
		CactiStubs::$configOptions['poller_interval'] = 300;
		$thold = thold_test_thold_get_currentval_threshold([
			'data_source_type_id' => thold_test_thold_get_currentval_ABSOLUTE,
			'lasttime'            => 0,
			'rrd_step'            => $rrd_step,
		]);

		expect(thold_test_thold_get_currentval_currentValue($thold, 600))->toEqualWithDelta(2, 1.0e-9);
	
})->with(function () {
		return [
			'zero'        => [0],
			'null'        => [null],
			'non-numeric' => ['invalid'],
		];
	
});

it('evaluation cadence may exceed the rrd step', function () {
		CactiStubs::$configOptions['poller_interval'] = 300;
		$thold = thold_test_thold_get_currentval_threshold(['rrd_step' => 60]);

		expect(thold_test_thold_get_currentval_currentValue($thold, 700))->toEqualWithDelta(2, 1.0e-9);
	
});

it('rrd heartbeat controls gap acceptance with a safe floor', function () {
		$accepted       = thold_test_thold_get_currentval_threshold(['lasttime' => 1000, 'rrd_heartbeat' => 1800]);
		$reindexed      = [4 => ['traffic_in' => 700]];
		$time_reindexed = [4 => 1900];
		$item           = [];
		$currenttime    = 0;

		expect(thold_get_currentval($accepted, $reindexed, $time_reindexed, $item, $currenttime))->toEqualWithDelta(600 / 900, 1.0e-9);

		$floored                  = $accepted;
		$floored['rrd_heartbeat'] = 120;
		$time_reindexed[4]        = 1300;
		expect(thold_get_currentval($floored, $reindexed, $time_reindexed, $item, $currenttime))->toEqualWithDelta(2, 1.0e-9);

		$time_reindexed[4] = 1700;
		expect(thold_get_currentval($floored, $reindexed, $time_reindexed, $item, $currenttime))->toBe('');
	
});

it('non numeric sample time uses the rrd step', function () {
		$thold          = thold_test_thold_get_currentval_threshold();
		$reindexed      = [4 => ['traffic_in' => 700]];
		$time_reindexed = [4 => 'U'];
		$item           = [];
		$currenttime    = 0;

		expect(thold_get_currentval($thold, $reindexed, $time_reindexed, $item, $currenttime))->toEqualWithDelta(2, 1.0e-9);
	
});

it('first absolute sample uses the validated poller interval', function () {
		CactiStubs::$configOptions['poller_interval'] = 300;
		$thold = thold_test_thold_get_currentval_threshold([
			'data_source_type_id' => thold_test_thold_get_currentval_ABSOLUTE,
			'lasttime'            => 0,
			'rrd_step'            => 0,
		]);

		expect(thold_test_thold_get_currentval_currentValue($thold, 600))->toEqualWithDelta(2, 1.0e-9);
	
});

it('out of order counter and derive samples are unknown', function () {
		foreach ([thold_test_thold_get_currentval_COUNTER, thold_test_thold_get_currentval_DERIVE] as $type) {
			$thold          = thold_test_thold_get_currentval_threshold(['data_source_type_id' => $type, 'lasttime' => 1700000400]);
			$reindexed      = [4 => ['traffic_in' => 700]];
			$time_reindexed = [4 => 1700000300];
			$item           = [];
			$currenttime    = 0;

			expect(thold_get_currentval($thold, $reindexed, $time_reindexed, $item, $currenttime))->toBe('');
		}

		expect(thold_sample_persistence($thold, ['traffic_in' => 700], 1700000300))->toBe(['lasttime' => 1700000300, 'oldvalue' => 700]);
		expect(thold_sample_persistence($thold, ['traffic_in' => 700], 1700000400))->toBe(['lasttime' => 1700000400, 'oldvalue' => 100]);

		CactiStubs::reset();
		expect(thold_polling_sample_row($thold, ['traffic_in' => 700], '', 1700000300))->toBe([
			'sample_row' => ['id' => 9, 'tcheck' => 1, 'lastread' => '', 'lasttime' => 1700000300, 'oldvalue' => 700],
			'status_row' => null,
		]);
		expect(CactiStubs::$log)->toHaveCount(1);
		expect(CactiStubs::$log[0])->toContain('clock moved backwards');

		CactiStubs::reset();
		expect(thold_daemon_persist_sample($thold, ['traffic_in' => 700], '', 1700000300))->toBeTrue();
		expect(CactiStubs::$log)->toHaveCount(1);
		expect(CactiStubs::$log[0])->toContain('clock moved backwards');
		$call = end(CactiStubs::$calls);
		expect($call['params'])->toBe([1, '', 1700000300, 700, 9]);

		$reanchored     = thold_test_thold_get_currentval_threshold(['lasttime' => 1700000300, 'oldvalue' => 700]);
		$reindexed      = [4 => ['traffic_in' => 1000]];
		$time_reindexed = [4 => 1700000600];
		$item           = [];
		$currenttime    = 0;
		expect(thold_get_currentval($reanchored, $reindexed, $time_reindexed, $item, $currenttime))->toEqualWithDelta(1, 1.0e-9);
	
});

it('derive with an invalid prior value is unknown', function () {
		$thold = thold_test_thold_get_currentval_threshold([
			'data_source_type_id' => thold_test_thold_get_currentval_DERIVE,
			'oldvalue'            => 'U',
		]);

		expect(thold_test_thold_get_currentval_currentValue($thold, 700))->toBe('');
	
});

it('daemon persists the pair with bound parameters', function () {
		$thold = thold_test_thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => 100]);

		expect(thold_daemon_persist_sample($thold, [], '', 1300))->toBeTrue();
		$call = end(CactiStubs::$calls);
		expect($call['sql'])->toContain('lasttime = FROM_UNIXTIME(?)');
		expect($call['params'])->toBe([1, '', 1000, 100, 9]);

		CactiStubs::reset();
		expect(thold_daemon_persist_sample($thold, ['traffic_in' => 700], 2, 1600))->toBeTrue();
		$call = end(CactiStubs::$calls);
		expect($call['params'])->toBe([1, 2, 1600, 700, 9]);
	
});

it('daemon propagates persistence failure', function () {
		CactiStubs::willReturn('db_execute_prepared', false);
		expect(thold_daemon_persist_sample(
			thold_test_thold_get_currentval_threshold(['lasttime' => 1000]),
			[],
			'',
			1300
		))->toBeFalse();

		CactiStubs::reset();
		CactiStubs::willReturn('db_execute_prepared', false);
		expect(thold_daemon_persist_sample(
			thold_test_thold_get_currentval_threshold(['lasttime' => 0]),
			[],
			'',
			1300
		))->toBeFalse();
	
});

it('never sampled threshold leaves the timestamp pair untouched', function () {
		$thold = thold_test_thold_get_currentval_threshold(['lasttime' => 0, 'oldvalue' => null]);

		expect(thold_sample_persistence($thold, ['traffic_in' => 'U'], 1300))->toBe(['lasttime' => 0, 'oldvalue' => null]);
		expect(thold_daemon_persist_sample($thold, ['traffic_in' => 'U'], '', 1300))->toBeTrue();
		$call = end(CactiStubs::$calls);
		expect($call['sql'])->not->toContain('FROM_UNIXTIME');
		expect($call['sql'])->not->toContain('oldvalue');
		expect($call['params'])->toBe([1, '', 9]);

		CactiStubs::reset();
		expect(thold_polling_sample_row($thold, ['traffic_in' => 'U'], '', 1300))->toBe(['sample_row' => null, 'status_row' => ['id' => 9, 'tcheck' => 1, 'lastread' => '']]);
		expect(CactiStubs::$calls)->toBe([]);
	
});

it('poller builds the same persisted pair', function () {
		$thold = thold_test_thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => 100]);

		expect(thold_polling_sample_row($thold, [], 2, 1300))->toBe([
			'sample_row' => ['id' => 9, 'tcheck' => 1, 'lastread' => 2, 'lasttime' => 1000, 'oldvalue' => 100],
			'status_row' => null,
		]);
		expect(thold_polling_sample_row($thold, ['traffic_in' => 700], 2, 1600))->toBe([
			'sample_row' => ['id' => 9, 'tcheck' => 1, 'lastread' => 2, 'lasttime' => 1600, 'oldvalue' => 700],
			'status_row' => null,
		]);
		expect(thold_polling_sample_row(thold_test_thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => null]), [], 2, 1300))->toBe([
			'sample_row' => ['id' => 9, 'tcheck' => 1, 'lastread' => 2, 'lasttime' => 1000, 'oldvalue' => null],
			'status_row' => null,
		]);
	
});

it('missing persistence keys fail closed', function () {
		expect(thold_sample_persistence([], ['traffic_in' => 700], 1600))->toBe(['lasttime' => 0, 'oldvalue' => null]);
		expect(thold_daemon_persist_sample([], ['traffic_in' => 700], 2, 1600))->toBeFalse();
		expect(thold_polling_sample_row([], ['traffic_in' => 700], 2, 1600))->toBe(['sample_row' => null, 'status_row' => null]);
	
});

it('unavailable sample logs only on the state transition', function () {
		$thold = thold_test_thold_get_currentval_threshold([
			'lastread'  => 12,
			'name_cache' => 'Traffic in',
		]);

		thold_polling_sample_row($thold, [], '', 1700000300);
		expect(CactiStubs::$log)->toHaveCount(1);
		$log_call = CactiStubs::callsTo('cacti_log')[0];
		expect($log_call['params'][2])->toBe('THOLD');
		expect($log_call['params'][3])->toBe(POLLER_VERBOSITY_MEDIUM);

		$thold['lastread'] = '';
		thold_polling_sample_row($thold, [], '', 1700000600);
		expect(CactiStubs::$log)->toHaveCount(1);
	
});

it('poller cleanup runs for either batch type', function () {
		thold_polling_cleanup(false);
		expect(CactiStubs::$calls)->toBe([]);

		CactiStubs::willReturn('db_affected_rows', 1);
		thold_polling_cleanup(true);
		expect(CactiStubs::$calls[0]['fn'])->toBe('db_execute_prepared');
		expect(CactiStubs::$calls[0]['sql'])->toContain('local_data_id = 0');
		expect(CactiStubs::$configOptions)->toHaveKey('time_last_change_thold');
	
});

it('gauge without a timestamp retains its reading', function () {
		$thold    = thold_test_thold_get_currentval_threshold(['data_source_type_id' => thold_test_thold_get_currentval_GAUGE]);
		$readings = [4 => ['traffic_in' => 42]];
		$times    = [];
		$item     = null;
		$time     = 1;

		expect(thold_get_currentval($thold, $readings, $times, $item, $time))->toBe(42);
		expect($time)->toBeNull();
	
});
