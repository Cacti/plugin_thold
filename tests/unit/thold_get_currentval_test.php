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

/**
 * thold_get_currentval() turns a raw sample into the rate a threshold is
 * compared against, per the data source type.
 */

if (!defined('THOLD_GET_CURRENTVAL_GAUGE')) {
	define('THOLD_GET_CURRENTVAL_GAUGE', 1);
}
if (!defined('THOLD_GET_CURRENTVAL_COUNTER')) {
	define('THOLD_GET_CURRENTVAL_COUNTER', 2);
}
if (!defined('THOLD_GET_CURRENTVAL_DERIVE')) {
	define('THOLD_GET_CURRENTVAL_DERIVE', 3);
}
if (!defined('THOLD_GET_CURRENTVAL_ABSOLUTE')) {
	define('THOLD_GET_CURRENTVAL_ABSOLUTE', 4);
}

function thold_get_currentval_threshold(array $overrides = []) {
	return $overrides + [
		'id'                   => 9,
		'thold_id'             => 9,
		'local_data_id'        => 4,
		'name'                 => 'traffic_in',
		'data_source_type_id'  => THOLD_GET_CURRENTVAL_COUNTER,
		'rrd_step'             => 300,
		'rrd_maximum'          => 0,
		'lasttime'             => 1700000000,
		'oldvalue'             => 100,
	];
}

function thold_get_currentval_currentValue(array $thold, $reading) {
	$reindexed      = [4 => ['traffic_in' => $reading]];
	$time_reindexed = [4 => 1700000300];
	$item           = [];
	$currenttime    = 0;

	return thold_get_currentval($thold, $reindexed, $time_reindexed, $item, $currenttime);
}

function thold_get_currentval_emptyMaximumProvider() {
	return [
		'integer zero'        => [0, 1009000000100, 1009000000100 / 600],
		'empty string'        => ['', 1009000000100, 1009000000100 / 600],
		'null maximum'        => [null, 1009000000100, 1009000000100 / 600],
		'unknown maximum'     => ['U', 1009000000100, 1009000000100 / 600],
		'unresolved if speed' => ['|query_ifSpeed|', 1009000000100, 1009000000100 / 600],
		'explicit maximum'    => [20000000, 1015000000000, 1015000000000 / 600],
	];
}

function thold_get_currentval_invalidRrdStepProvider() {
	return [
		'zero'        => [0],
		'null'        => [null],
		'non-numeric' => ['invalid'],
	];
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

test('gauge returns the reading unchanged', function (): void {
	$thold = thold_get_currentval_threshold(['data_source_type_id' => THOLD_GET_CURRENTVAL_GAUGE]);

	$this->assertSame(42, thold_get_currentval_currentValue($thold, 42));
});

test('absolute divides the reading by the step', function (): void {
	$thold = thold_get_currentval_threshold(['data_source_type_id' => THOLD_GET_CURRENTVAL_ABSOLUTE]);

	$this->assertEqualsWithDelta(2, thold_get_currentval_currentValue($thold, 600), 1.0e-9);
});

test('absolute rejects stale and out of order intervals', function (): void {
	foreach ([1000 + 86400, 900] as $sample_time) {
		$thold          = thold_get_currentval_threshold(['data_source_type_id' => THOLD_GET_CURRENTVAL_ABSOLUTE, 'lasttime' => 1000]);
		$reindexed      = [4 => ['traffic_in' => 600]];
		$time_reindexed = [4 => $sample_time];
		$item           = [];
		$currenttime    = 0;

		$this->assertSame('', thold_get_currentval($thold, $reindexed, $time_reindexed, $item, $currenttime));
	}
});

test('gauge remains valid across agap', function (): void {
	$thold          = thold_get_currentval_threshold(['data_source_type_id' => THOLD_GET_CURRENTVAL_GAUGE, 'lasttime' => 1000]);
	$reindexed      = [4 => ['traffic_in' => 42]];
	$time_reindexed = [4 => 1000 + 7 * 86400];
	$item           = [];
	$currenttime    = 0;

	$this->assertSame(42, thold_get_currentval($thold, $reindexed, $time_reindexed, $item, $currenttime));
});

test('counter returns the delta over the step', function (): void {
	$thold = thold_get_currentval_threshold(['oldvalue' => 100]);

	$this->assertEqualsWithDelta(2, thold_get_currentval_currentValue($thold, 700), 1.0e-9);
});

test('counter treats aprevious reading of zero as real', function (): void {
	$thold = thold_get_currentval_threshold(['oldvalue' => 0]);

	$this->assertEqualsWithDelta(2, thold_get_currentval_currentValue($thold, 600), 1.0e-9);
});

test('counter with no previous reading yields unknown', function (): void {
	$thold = thold_get_currentval_threshold(['lasttime' => 0, 'oldvalue' => '']);

	$this->assertSame('', thold_get_currentval_currentValue($thold, 600));
});

test('thirty two bit wrap uses the correct modulus', function (): void {
	$thold = thold_get_currentval_threshold(['oldvalue' => 4294967290, 'rrd_step' => 1, 'lasttime' => 1700000299]);

	$this->assertEqualsWithDelta(11, thold_get_currentval_currentValue($thold, 5), 1.0e-9);
});

test('sixty four bit wrap uses the correct modulus', function (): void {
	$thold = thold_get_currentval_threshold(['oldvalue' => '18446744073709551610', 'rrd_step' => 1, 'lasttime' => 1700000299]);

	$this->assertEqualsWithDelta(11, thold_get_currentval_currentValue($thold, 5), 1.0e-9);
});

test('sixty four bit wrap accepts scientific notation', function (): void {
	$thold = thold_get_currentval_threshold(['oldvalue' => '1.8446744073709552E+19', 'rrd_step' => 1, 'lasttime' => 1700000299]);

	$this->assertEqualsWithDelta(5, thold_get_currentval_currentValue($thold, 5), 1.0e-9);
});

test('derive divides the delta by the step', function (): void {
	$thold = thold_get_currentval_threshold(['data_source_type_id' => THOLD_GET_CURRENTVAL_DERIVE, 'oldvalue' => 100]);

	$this->assertEqualsWithDelta(2, thold_get_currentval_currentValue($thold, 700), 1.0e-9);
});

test('non numeric reading yields the no value sentinel', function (): void {
	$this->assertSame('', thold_get_currentval_currentValue(thold_get_currentval_threshold(), 'U'));
});

test('missing data source yields the no value sentinel', function (): void {
	$thold          = thold_get_currentval_threshold();
	$reindexed      = [];
	$time_reindexed = [4 => 1700000300];
	$item           = [];
	$currenttime    = 0;

	$this->assertSame('', thold_get_currentval($thold, $reindexed, $time_reindexed, $item, $currenttime));
});

test('lower upper combination rejects unknown inputs', function (): void {
	$thold = ['local_data_id' => 4, 'upper_ds' => 'upper'];

	$this->assertSame('', thold_calculate_lower_upper($thold, '', [4 => ['upper' => 5]]));
	$this->assertSame('', thold_calculate_lower_upper($thold, 7, [4 => ['upper' => 'U']]));
	$this->assertSame('', thold_calculate_lower_upper($thold, 7, [4 => []]));
	$this->assertEqualsWithDelta((5 * 4294967296) + 7, thold_calculate_lower_upper($thold, 7, [4 => ['upper' => 5]]), 1.0e-9);
	$this->assertEqualsWithDelta((2147483648.0 * 4294967296) + 7, thold_calculate_lower_upper($thold, 7, [4 => ['upper' => 2147483648]]), 1);
	$this->assertEqualsWithDelta((4294967295.0 * 4294967296) + 7, thold_calculate_lower_upper($thold, 7, [4 => ['upper' => 4294967295]]), 1);
	$this->assertSame('', thold_calculate_lower_upper($thold, 7, [4 => ['upper' => -1]]));
	$this->assertSame('', thold_calculate_lower_upper($thold, 7, [4 => ['upper' => 4294967296]]));
});

test('cdef and nested expression preserve unknown values', function (): void {
	$this->assertSame('', thold_build_cdef(1, '', 4, 5));
	$this->assertSame(
		['sample_row' => ['id' => 9, 'tcheck' => 1, 'lastread' => '', 'lasttime' => 1700000300, 'oldvalue' => 700], 'status_row' => null],
		thold_polling_sample_row(thold_get_currentval_threshold(), ['traffic_in' => 700], '', 1700000300)
	);

	$nested = thold_get_currentval_threshold([
		'lasttime'      => 1000,
		'rrd_heartbeat' => 600,
	]);
	CactiStubs::willReturn('db_fetch_row_prepared', $nested);
	$outer          = thold_get_currentval_threshold(['expression' => '|ds:traffic_in|', 'lastread' => 2]);
	$reindexed      = [4 => ['traffic_in' => 700]];
	$time_reindexed = [4 => 1900];

	$this->assertSame('', thold_calculate_expression($outer, '', $reindexed, $time_reindexed));
	$this->assertSame([], CactiStubs::$log);

	CactiStubs::reset();
	CactiStubs::willReturn('db_fetch_row_prepared', $nested);
	$time_reindexed[4] = 1300;
	$this->assertEqualsWithDelta(2, thold_calculate_expression($outer, '', $reindexed, $time_reindexed), 1.0e-9);

	CactiStubs::reset();
	CactiStubs::willReturn('db_fetch_row_prepared', []);
	CactiStubs::willReturn('db_fetch_row_prepared', ['data_source_type_id' => THOLD_GET_CURRENTVAL_COUNTER]);
	CactiStubs::willReturn('db_fetch_row_prepared', ['rrd_step' => 300]);
	CactiStubs::willReturn('rrdtool_execute', '1700000000');
	CactiStubs::willReturn('rrdtool_function_fetch', [
		'data_source_names' => ['traffic_in'],
		'values'            => [['1700000000' => 2.0]],
	]);
	$this->assertEqualsWithDelta(2.0, thold_calculate_expression($outer, '', $reindexed, $time_reindexed), 1.0e-9);
	$this->assertSame([], CactiStubs::$log);

	CactiStubs::reset();
	CactiStubs::$configOptions['dsstats_enable'] = 'on';
	CactiStubs::willReturn('db_fetch_row_prepared', []);
	CactiStubs::willReturn('db_fetch_row_prepared', ['data_source_type_id' => THOLD_GET_CURRENTVAL_COUNTER]);
	CactiStubs::willReturn('db_fetch_cell_prepared', 3.5);
	$this->assertEqualsWithDelta(3.5, thold_calculate_expression($outer, '', $reindexed, $time_reindexed), 1.0e-9);
	$this->assertSame([], CactiStubs::callsTo('rrdtool_function_fetch'));

	CactiStubs::reset();
	CactiStubs::willReturn('db_fetch_row_prepared', []);
	CactiStubs::willReturn('db_fetch_row_prepared', ['data_source_type_id' => THOLD_GET_CURRENTVAL_GAUGE]);
	$this->assertSame('700', thold_calculate_expression($outer, '', $reindexed, $time_reindexed));
	$this->assertSame([], CactiStubs::callsTo('rrdtool_function_fetch'));

	foreach ([
		[],
		['data_source_names' => ['traffic_out'], 'values' => [['1700000000' => 2.0]]],
	] as $missing_fetch) {
		CactiStubs::reset();
		CactiStubs::willReturn('db_fetch_row_prepared', []);
		CactiStubs::willReturn('db_fetch_row_prepared', ['data_source_type_id' => THOLD_GET_CURRENTVAL_COUNTER]);
		CactiStubs::willReturn('db_fetch_row_prepared', ['rrd_step' => 300]);
		CactiStubs::willReturn('rrdtool_execute', '1700000000');
		CactiStubs::willReturn('rrdtool_function_fetch', $missing_fetch);
		$this->assertSame('', thold_calculate_expression($outer, '', $reindexed, $time_reindexed));
	}

	CactiStubs::reset();
	CactiStubs::willReturn('db_fetch_row_prepared', []);
	CactiStubs::willReturn('db_fetch_row_prepared', []);
	$this->assertSame('', thold_calculate_expression($outer, '', $reindexed, $time_reindexed));

	CactiStubs::reset();
	CactiStubs::willReturn('db_fetch_row_prepared', []);
	$reindexed = [];
	$this->assertSame('', thold_calculate_expression($outer, '', $reindexed, $time_reindexed));
	$this->assertStringContainsString('expression source traffic_in is unavailable', CactiStubs::$log[0]);
	$log_call = CactiStubs::callsTo('cacti_log')[0];
	$this->assertSame('THOLD', $log_call['params'][2]);
	$this->assertSame(POLLER_VERBOSITY_MEDIUM, $log_call['params'][3]);
});

test('missed sample carries the value and timestamp together', function (): void {
	$thold = thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => 100]);

	$missed = thold_sample_persistence($thold, [], 1300);
	$this->assertSame(['lasttime' => 1000, 'oldvalue' => 100], $missed);
	$this->assertSame($missed, thold_sample_persistence($thold, ['traffic_in' => 'U'], 1300));
	$this->assertSame($missed, thold_sample_persistence($thold, ['traffic_in' => 'nan'], 1300));
	$this->assertSame($missed, thold_sample_persistence($thold, ['traffic_in' => ''], 1300));
	$this->assertSame(
		['lasttime' => 1600, 'oldvalue' => 700],
		thold_sample_persistence($thold, ['traffic_in' => 700], 1600)
	);
	$this->assertSame(
		['lasttime' => 1600, 'oldvalue' => '700'],
		thold_sample_persistence($thold, ['traffic_in' => '700'], 1600)
	);

	$thold['lasttime'] = $missed['lasttime'];
	$thold['oldvalue'] = $missed['oldvalue'];
	$reindexed         = [4 => ['traffic_in' => 700]];
	$time_reindexed    = [4 => 1600];
	$item              = [];
	$currenttime       = 0;

	$this->assertEqualsWithDelta(
		1,
		thold_get_currentval($thold, $reindexed, $time_reindexed, $item, $currenttime),
		1.0e-9
	);
});

test('stale gap reanchors arate bearing pair and all other cases still advance', function (): void {
	$thold = thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => 100, 'rrd_step' => 300]);

	// 1000 -> 1601: a 601s gap exceeds the 600s effective heartbeat (2 * 300s),
	// but the pair still re-anchors so the next poll can recover.
	$this->assertSame(
		['lasttime' => 1601, 'oldvalue' => 700],
		thold_sample_persistence($thold, ['traffic_in' => 700], 1601)
	);

	// Right at the heartbeat boundary, the pair still advances.
	$this->assertSame(
		['lasttime' => 1600, 'oldvalue' => 700],
		thold_sample_persistence($thold, ['traffic_in' => 700], 1600)
	);

	// A gauge has no baseline to protect, so the same gap still advances it.
	$gauge = thold_get_currentval_threshold(['data_source_type_id' => THOLD_GET_CURRENTVAL_GAUGE, 'lasttime' => 1000, 'oldvalue' => 100, 'rrd_step' => 300]);
	$this->assertSame(
		['lasttime' => 1601, 'oldvalue' => 700],
		thold_sample_persistence($gauge, ['traffic_in' => 700], 1601)
	);

	// No prior sample at all: the gap check does not apply.
	$firstSample = thold_get_currentval_threshold(['lasttime' => 0, 'oldvalue' => null, 'rrd_step' => 300]);
	$this->assertSame(
		['lasttime' => 1601, 'oldvalue' => 700],
		thold_sample_persistence($firstSample, ['traffic_in' => 700], 1601)
	);

	// A backward clock always re-anchors, even across a heartbeat-exceeding gap.
	$backward = thold_get_currentval_threshold(['lasttime' => 5000, 'oldvalue' => 100, 'rrd_step' => 300]);
	$this->assertSame(
		['lasttime' => 1601, 'oldvalue' => 700],
		thold_sample_persistence($backward, ['traffic_in' => 700], 1601)
	);
});

test('asecond poll at anormal interval recovers after astale gap reanchors', function (): void {
	$thold = thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => 100, 'rrd_step' => 300]);

	// First (gap) poll: re-anchors instead of freezing.
	$afterGap = thold_sample_persistence($thold, ['traffic_in' => 700], 1601);
	$this->assertSame(['lasttime' => 1601, 'oldvalue' => 700], $afterGap);

	// Second poll, a normal 300s interval after the re-anchored pair.
	$recovered = thold_get_currentval_threshold(['lasttime' => $afterGap['lasttime'], 'oldvalue' => $afterGap['oldvalue'], 'rrd_step' => 300]);

	$reindexed     = [4 => ['traffic_in' => 900]];
	$timeReindexed = [4 => 1901];
	$item          = [];
	$currenttime   = 0;

	// A COUNTER's delta is a per-second rate: (900 - 700) / (1901 - 1601).
	$this->assertEqualsWithDelta(
		200 / 300,
		thold_get_currentval($recovered, $reindexed, $timeReindexed, $item, $currenttime),
		1.0e-9
	);
});

test('stale gap reanchor logs only once on the transition into unavailable', function (): void {
	$thold = thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => 100, 'rrd_step' => 300, 'lastread' => 50]);

	thold_sample_persistence($thold, ['traffic_in' => 700], 1601);

	$this->assertCount(1, CactiStubs::$log);
	$this->assertStringContainsString('sample gap exceeded', CactiStubs::$log[0]);

	CactiStubs::reset();

	// Same kind of gap, but the previous cycle already persisted the
	// rate as unavailable: no further warning.
	$stillStale = thold_get_currentval_threshold(['lasttime' => 1601, 'oldvalue' => 700, 'rrd_step' => 300, 'lastread' => '']);

	thold_sample_persistence($stillStale, ['traffic_in' => 900], 2500);

	$this->assertSame([], CactiStubs::$log);
});

test('eligibility honors aconfigured heartbeat and falls back for an invalid rrd step', function (): void {
	$withHeartbeat = thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => 100, 'rrd_step' => 300, 'rrd_heartbeat' => 1800]);

	$this->assertSame(
		['lasttime' => 2800, 'oldvalue' => 700],
		thold_sample_persistence($withHeartbeat, ['traffic_in' => 700], 2800)
	);
	$this->assertSame(
		['lasttime' => 2801, 'oldvalue' => 700],
		thold_sample_persistence($withHeartbeat, ['traffic_in' => 700], 2801)
	);

	$invalidStep = thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => 100, 'rrd_step' => 0]);

	$this->assertSame(
		['lasttime' => 1600, 'oldvalue' => 700],
		thold_sample_persistence($invalidStep, ['traffic_in' => 700], 1600)
	);
	$this->assertSame(
		['lasttime' => 1601, 'oldvalue' => 700],
		thold_sample_persistence($invalidStep, ['traffic_in' => 700], 1601)
	);
});

test('multi interval delta scales the reset guard', function ($maximum, $reading, $expected): void {
	if ($maximum === '|query_ifSpeed|') {
		CactiStubs::willReturn('db_fetch_row_prepared', ['host_id' => 1, 'snmp_query_id' => 2, 'snmp_index' => 'eth0']);
		CactiStubs::willReturn('db_fetch_cell_prepared', '');
	}

	$thold          = thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => 1000000000000, 'rrd_maximum' => $maximum]);
	$reindexed      = [4 => ['traffic_in' => $reading]];
	$time_reindexed = [4 => 1600];
	$item           = [];
	$currenttime    = 0;

	$this->assertEqualsWithDelta($expected, thold_get_currentval($thold, $reindexed, $time_reindexed, $item, $currenttime), 1.0e-9);
})->with(thold_get_currentval_emptyMaximumProvider());

test('multi interval wrap uses the whole elapsed time', function (): void {
	$thold          = thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => 4294967290, 'rrd_maximum' => 0]);
	$reindexed      = [4 => ['traffic_in' => 5]];
	$time_reindexed = [4 => 1600];
	$item           = [];
	$currenttime    = 0;

	$this->assertEqualsWithDelta(
		11 / 600,
		thold_get_currentval($thold, $reindexed, $time_reindexed, $item, $currenttime),
		1.0e-9
	);
});

test('wrap reset guard uses the effective sample interval', function (): void {
	CactiStubs::$configOptions['poller_interval'] = 300;
	$thold = thold_get_currentval_threshold([
		'lasttime'   => 1700000000,
		'oldvalue'   => 1000,
		'rrd_step'   => 60,
		'rrd_maximum' => 0,
	]);

	$this->assertEqualsWithDelta(999 / 300, thold_get_currentval_currentValue($thold, 999), 1.0e-9);
});

test('stale counter and derive samples are discarded', function (): void {
	foreach ([THOLD_GET_CURRENTVAL_COUNTER, THOLD_GET_CURRENTVAL_DERIVE] as $type) {
		$thold          = thold_get_currentval_threshold(['data_source_type_id' => $type, 'lasttime' => 1000, 'oldvalue' => 100]);
		$reindexed      = [4 => ['traffic_in' => 700]];
		$time_reindexed = [4 => 1000 + 7 * 86400];
		$item           = [];
		$currenttime    = 0;

		$this->assertSame('', thold_get_currentval($thold, $reindexed, $time_reindexed, $item, $currenttime));
	}
});

test('invalid rrd step falls back to the poller interval', function ($rrd_step): void {
	CactiStubs::$configOptions['poller_interval'] = 300;
	$thold = thold_get_currentval_threshold([
		'data_source_type_id' => THOLD_GET_CURRENTVAL_ABSOLUTE,
		'lasttime'            => 0,
		'rrd_step'            => $rrd_step,
	]);

	$this->assertEqualsWithDelta(2, thold_get_currentval_currentValue($thold, 600), 1.0e-9);
})->with(thold_get_currentval_invalidRrdStepProvider());

test('evaluation cadence may exceed the rrd step', function (): void {
	CactiStubs::$configOptions['poller_interval'] = 300;
	$thold = thold_get_currentval_threshold(['rrd_step' => 60]);

	$this->assertEqualsWithDelta(2, thold_get_currentval_currentValue($thold, 700), 1.0e-9);
});

test('rrd heartbeat controls gap acceptance with asafe floor', function (): void {
	$accepted       = thold_get_currentval_threshold(['lasttime' => 1000, 'rrd_heartbeat' => 1800]);
	$reindexed      = [4 => ['traffic_in' => 700]];
	$time_reindexed = [4 => 1900];
	$item           = [];
	$currenttime    = 0;

	$this->assertEqualsWithDelta(
		600 / 900,
		thold_get_currentval($accepted, $reindexed, $time_reindexed, $item, $currenttime),
		1.0e-9
	);

	$floored                  = $accepted;
	$floored['rrd_heartbeat'] = 120;
	$time_reindexed[4]        = 1300;
	$this->assertEqualsWithDelta(
		2,
		thold_get_currentval($floored, $reindexed, $time_reindexed, $item, $currenttime),
		1.0e-9
	);

	$time_reindexed[4] = 1700;
	$this->assertSame('', thold_get_currentval($floored, $reindexed, $time_reindexed, $item, $currenttime));
});

test('non numeric sample time uses the rrd step', function (): void {
	$thold          = thold_get_currentval_threshold();
	$reindexed      = [4 => ['traffic_in' => 700]];
	$time_reindexed = [4 => 'U'];
	$item           = [];
	$currenttime    = 0;

	$this->assertEqualsWithDelta(2, thold_get_currentval($thold, $reindexed, $time_reindexed, $item, $currenttime), 1.0e-9);
});

test('first absolute sample uses the validated poller interval', function (): void {
	CactiStubs::$configOptions['poller_interval'] = 300;
	$thold = thold_get_currentval_threshold([
		'data_source_type_id' => THOLD_GET_CURRENTVAL_ABSOLUTE,
		'lasttime'            => 0,
		'rrd_step'            => 0,
	]);

	$this->assertEqualsWithDelta(2, thold_get_currentval_currentValue($thold, 600), 1.0e-9);
});

test('out of order counter and derive samples are unknown', function (): void {
	foreach ([THOLD_GET_CURRENTVAL_COUNTER, THOLD_GET_CURRENTVAL_DERIVE] as $type) {
		$thold          = thold_get_currentval_threshold(['data_source_type_id' => $type, 'lasttime' => 1700000400]);
		$reindexed      = [4 => ['traffic_in' => 700]];
		$time_reindexed = [4 => 1700000300];
		$item           = [];
		$currenttime    = 0;

		$this->assertSame('', thold_get_currentval($thold, $reindexed, $time_reindexed, $item, $currenttime));
	}

	$this->assertSame(
		['lasttime' => 1700000300, 'oldvalue' => 700],
		thold_sample_persistence($thold, ['traffic_in' => 700], 1700000300)
	);
	$this->assertSame(
		['lasttime' => 1700000400, 'oldvalue' => 100],
		thold_sample_persistence($thold, ['traffic_in' => 700], 1700000400)
	);

	CactiStubs::reset();
	$this->assertSame([
		'sample_row' => ['id' => 9, 'tcheck' => 1, 'lastread' => '', 'lasttime' => 1700000300, 'oldvalue' => 700],
		'status_row' => null,
	], thold_polling_sample_row($thold, ['traffic_in' => 700], '', 1700000300));
	$this->assertCount(1, CactiStubs::$log);
	$this->assertStringContainsString('clock moved backwards', CactiStubs::$log[0]);

	CactiStubs::reset();
	$this->assertTrue(thold_daemon_persist_sample($thold, ['traffic_in' => 700], '', 1700000300));
	$this->assertCount(1, CactiStubs::$log);
	$this->assertStringContainsString('clock moved backwards', CactiStubs::$log[0]);
	$call = end(CactiStubs::$calls);
	$this->assertSame([1, '', 1700000300, 700, 9], $call['params']);

	$reanchored     = thold_get_currentval_threshold(['lasttime' => 1700000300, 'oldvalue' => 700]);
	$reindexed      = [4 => ['traffic_in' => 1000]];
	$time_reindexed = [4 => 1700000600];
	$item           = [];
	$currenttime    = 0;
	$this->assertEqualsWithDelta(
		1,
		thold_get_currentval($reanchored, $reindexed, $time_reindexed, $item, $currenttime),
		1.0e-9
	);
});

test('derive with an invalid prior value is unknown', function (): void {
	$thold = thold_get_currentval_threshold([
		'data_source_type_id' => THOLD_GET_CURRENTVAL_DERIVE,
		'oldvalue'            => 'U',
	]);

	$this->assertSame('', thold_get_currentval_currentValue($thold, 700));
});

test('daemon persists the pair with bound parameters', function (): void {
	$thold = thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => 100]);

	$this->assertTrue(thold_daemon_persist_sample($thold, [], '', 1300));
	$call = end(CactiStubs::$calls);
	$this->assertStringContainsString('lasttime = FROM_UNIXTIME(?)', $call['sql']);
	$this->assertSame([1, '', 1000, 100, 9], $call['params']);

	CactiStubs::reset();
	$this->assertTrue(thold_daemon_persist_sample($thold, ['traffic_in' => 700], 2, 1600));
	$call = end(CactiStubs::$calls);
	$this->assertSame([1, 2, 1600, 700, 9], $call['params']);
});

test('daemon propagates persistence failure', function (): void {
	CactiStubs::willReturn('db_execute_prepared', false);
	$this->assertFalse(thold_daemon_persist_sample(
		thold_get_currentval_threshold(['lasttime' => 1000]),
		[],
		'',
		1300
	));

	CactiStubs::reset();
	CactiStubs::willReturn('db_execute_prepared', false);
	$this->assertFalse(thold_daemon_persist_sample(
		thold_get_currentval_threshold(['lasttime' => 0]),
		[],
		'',
		1300
	));
});

test('never sampled threshold leaves the timestamp pair untouched', function (): void {
	$thold = thold_get_currentval_threshold(['lasttime' => 0, 'oldvalue' => null]);

	$this->assertSame(
		['lasttime' => 0, 'oldvalue' => null],
		thold_sample_persistence($thold, ['traffic_in' => 'U'], 1300)
	);
	$this->assertTrue(thold_daemon_persist_sample($thold, ['traffic_in' => 'U'], '', 1300));
	$call = end(CactiStubs::$calls);
	$this->assertStringNotContainsString('FROM_UNIXTIME', $call['sql']);
	$this->assertStringNotContainsString('oldvalue', $call['sql']);
	$this->assertSame([1, '', 9], $call['params']);

	CactiStubs::reset();
	$this->assertSame(
		['sample_row' => null, 'status_row' => ['id' => 9, 'tcheck' => 1, 'lastread' => '']],
		thold_polling_sample_row($thold, ['traffic_in' => 'U'], '', 1300)
	);
	$this->assertSame([], CactiStubs::$calls);
});

test('poller builds the same persisted pair', function (): void {
	$thold = thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => 100]);

	$this->assertSame([
		'sample_row' => ['id' => 9, 'tcheck' => 1, 'lastread' => 2, 'lasttime' => 1000, 'oldvalue' => 100],
		'status_row' => null,
	], thold_polling_sample_row($thold, [], 2, 1300));
	$this->assertSame([
		'sample_row' => ['id' => 9, 'tcheck' => 1, 'lastread' => 2, 'lasttime' => 1600, 'oldvalue' => 700],
		'status_row' => null,
	], thold_polling_sample_row($thold, ['traffic_in' => 700], 2, 1600));
	$this->assertSame([
		'sample_row' => ['id' => 9, 'tcheck' => 1, 'lastread' => 2, 'lasttime' => 1000, 'oldvalue' => null],
		'status_row' => null,
	], thold_polling_sample_row(thold_get_currentval_threshold(['lasttime' => 1000, 'oldvalue' => null]), [], 2, 1300));
});

test('missing persistence keys fail closed', function (): void {
	$this->assertSame(
		['lasttime' => 0, 'oldvalue' => null],
		thold_sample_persistence([], ['traffic_in' => 700], 1600)
	);
	$this->assertFalse(thold_daemon_persist_sample([], ['traffic_in' => 700], 2, 1600));
	$this->assertSame(
		['sample_row' => null, 'status_row' => null],
		thold_polling_sample_row([], ['traffic_in' => 700], 2, 1600)
	);
});

test('unavailable sample logs only on the state transition', function (): void {
	$thold = thold_get_currentval_threshold([
		'lastread'  => 12,
		'name_cache' => 'Traffic in',
	]);

	thold_polling_sample_row($thold, [], '', 1700000300);
	$this->assertCount(1, CactiStubs::$log);
	$log_call = CactiStubs::callsTo('cacti_log')[0];
	$this->assertSame('THOLD', $log_call['params'][2]);
	$this->assertSame(POLLER_VERBOSITY_MEDIUM, $log_call['params'][3]);

	$thold['lastread'] = '';
	thold_polling_sample_row($thold, [], '', 1700000600);
	$this->assertCount(1, CactiStubs::$log);
});

test('poller cleanup runs for either batch type', function (): void {
	thold_polling_cleanup(false);
	$this->assertSame([], CactiStubs::$calls);

	CactiStubs::willReturn('db_affected_rows', 1);
	thold_polling_cleanup(true);
	$this->assertSame('db_execute_prepared', CactiStubs::$calls[0]['fn']);
	$this->assertStringContainsString('local_data_id = 0', CactiStubs::$calls[0]['sql']);
	$this->assertArrayHasKey('time_last_change_thold', CactiStubs::$configOptions);
});

test('gauge without atimestamp retains its reading', function (): void {
	$thold    = thold_get_currentval_threshold(['data_source_type_id' => THOLD_GET_CURRENTVAL_GAUGE]);
	$readings = [4 => ['traffic_in' => 42]];
	$times    = [];
	$item     = null;
	$time     = 1;

	$this->assertSame(42, thold_get_currentval($thold, $readings, $times, $item, $time));
	$this->assertNull($time);
});
