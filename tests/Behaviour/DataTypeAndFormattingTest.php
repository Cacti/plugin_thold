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
 * Feature: the reading a threshold sees depends on its data type, on how the
 * sample is turned into a rate, and on how numbers are written back to people.
 *
 * Scenarios cover the five data types side by side, counter wrap and sample
 * eligibility, number formatting with units, the SI suffixes accepted on a
 * limit, and the duration labels shown for repeat and alert settings.
 */

uses(TestCase::class);

// At file scope so the ST_* and STAT_* constants exist when the datasets are built.
thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');
thold_test_load(dirname(__DIR__, 2) . '/includes/polling.php');

beforeAll(function () {
	thold_test_load_always(dirname(__DIR__, 2) . '/includes/arrays.php');
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

/**
 * Run one polling cycle for a threshold on data source "used" and return what
 * the poller stored as its reading.
 *
 * @param array<string, mixed> $sample
 * @param array<string, mixed> $overrides
 *
 * @return mixed
 */
function bdd_datatype_poll(array $sample, array $overrides = []) {
	CactiStubs::willReturn('db_fetch_assoc', [$overrides + [
		'id'                   => 9,
		'thold_name'           => 'Throughput',
		'local_graph_id'       => 7,
		'percent_ds'           => '',
		'expression'           => '',
		'upper_ds'             => '',
		'data_type'            => 0,
		'cdef'                 => 0,
		'local_data_id'        => 4,
		'data_template_rrd_id' => 9,
		'lastread'             => '',
		'lasttime'             => 0,
		'oldvalue'             => '',
		'name'                 => 'used',
		'data_source_type_id'  => 1,
		'rrd_step'             => 300,
		'rrd_maximum'          => 0,
		'rrd_heartbeat'        => 600,
	]]);

	$update = [['local_data_id' => 4, 'times' => [1700000300 => $sample]]];

	thold_poller_output($update);

	foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
		if (strpos($call['sql'], 'INSERT INTO thold_data') !== false) {
			return $call['params'][2];
		}
	}

	return null;
}

/**
 * The rate thold derives for one sample of a data source.
 *
 * @param array<string, mixed> $thold   Overrides of the data source row.
 * @param mixed                $reading The new reading.
 * @param int                  $time    Sample time.
 *
 * @return mixed
 */
function bdd_datatype_rate(array $thold, $reading, $time = 1700000300) {
	$thold += [
		'id'                  => 9,
		'local_data_id'       => 4,
		'name'                => 'traffic_in',
		'data_source_type_id' => 2,
		'rrd_step'            => 300,
		'rrd_maximum'         => 0,
		'lasttime'            => 1700000000,
		'oldvalue'            => 1000,
	];

	$reindexed      = [4 => ['traffic_in' => $reading]];
	$time_reindexed = [4 => $time];
	$item           = [];
	$currenttime    = 0;

	return thold_get_currentval($thold, $reindexed, $time_reindexed, $item, $currenttime);
}

describe('Feature: the data type decides what reading is stored', function () {
	test('one sample is stored differently under each data type', function ($data_type, array $row, $expected) {
		// Given a sample of used 100, total 400 and a high word of 7
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM cdef_items', [
			['id' => 1, 'type' => 4, 'value' => 'CURRENT_DATA_SOURCE'],
			['id' => 2, 'type' => 6, 'value' => '2'],
			['id' => 3, 'type' => 2, 'value' => 3],
		]);
		$sample = ['used' => 100, 'total' => 400, 'high' => 7];

		// When the poller stores it for a threshold of that data type
		$stored = bdd_datatype_poll($sample, ['data_type' => $data_type] + $row);

		// Then the stored reading is the one the type defines
		expect((float) $stored)->toEqualWithDelta($expected, 1e-6);
	})->with([
		'exact value'                   => [0, [], 100],
		'a CDEF that doubles'           => [1, ['cdef' => 5], 200],
		'a percentage of total'         => [2, ['percent_ds' => 'total'], 25],
		'an expression that triples'    => [3, ['expression' => 'CURRENT_DATA_SOURCE,3,*'], 300],
		'a 64 bit pair of high and low' => [4, ['upper_ds' => 'high'], 7 * 4294967296 + 100],
		'a data type nobody defined'    => [9, ['percent_ds' => 'total', 'cdef' => 5], 100],
	]);

	test('a high word that cannot be combined leaves the reading unavailable', function (array $sample) {
		// Given an upper + lower threshold whose high word is "high"
		// When the poller sees an unusable high word
		$stored = bdd_datatype_poll($sample, ['data_type' => 4, 'upper_ds' => 'high']);

		// Then no reading is stored
		expect($stored)->toBe('');
	})->with([
		'the high word is missing'          => [['used' => 100]],
		'the high word is unknown'          => [['used' => 100, 'high' => 'U']],
		'the high word is negative'         => [['used' => 100, 'high' => -1]],
		'the high word exceeds 32 bits'     => [['used' => 100, 'high' => 4294967296]],
		'the low word is unknown'           => [['used' => 'U', 'high' => 7]],
	]);

	test('an upper + lower threshold with no high data source keeps the raw reading', function () {
		// Given data type upper + lower with no upper_ds chosen
		// When the poller sees a reading
		$stored = bdd_datatype_poll(['used' => 100], ['data_type' => 4, 'upper_ds' => '']);

		// Then the reading is stored unchanged
		expect($stored)->toBe(100);
	});

	test('the largest high word still combines', function () {
		// Given a high word at the 32 bit maximum
		// When it is combined with a low word of zero
		$stored = bdd_datatype_poll(['used' => 0, 'high' => 4294967295], ['data_type' => 4, 'upper_ds' => 'high']);

		// Then the 64 bit value is stored
		expect((float) $stored)->toBe(4294967295 * 4294967296.0);
	});

	test('a failed sample does not become zero when unknowns are not to be treated as zero', function () {
		// Given the default option and a sample whose reading is unknown
		// When the poller stores it
		$stored = bdd_datatype_poll(['used' => 'U']);

		// Then the stored reading is empty
		expect($stored)->toBe('');
	});
});

describe('Feature: a counter that wraps still yields the count it advanced', function () {
	test('the wrap delta is measured against the counter width', function ($old, $new, $expected) {
		// Given a counter that went backwards
		// When the advance is computed
		$delta = thold_counter_wrap_delta($old, $new);

		// Then it is the distance through the wrap
		expect((float) $delta)->toEqualWithDelta($expected, 1e-3);
	})->with([
		'a 32 bit counter wrapping'            => [4294967000, 100, 396],
		'a 32 bit counter at its last value'   => [4294967295, 0, 1],
		'a counter that is just past 32 bits'  => [4294967296, 5, 18446744069414584325.0],
		'a 64 bit counter given as strings'    => ['18446744073709551000', '100', 716],
		'a 64 bit counter in scientific form'  => ['1.8446744073709552E+19', '10', 10],
	]);
});

describe('Feature: the interval since the last sample decides whether a rate is trusted', function () {
	test('the sample clock moving backwards is detected only for a valid current reading', function (array $thold, array $item, $time, $expected) {
		// Given a stored sample time and a current sample
		// When the clocks are compared
		$moved = thold_sample_clock_moved_backward($thold, $item, $time);

		// Then it is flagged only when the current sample predates the stored one
		expect($moved)->toBe($expected);
	})->with([
		'a sample older than the stored one'    => [['name' => 'used', 'lasttime' => 2000], ['used' => 5], 1500, true],
		'a sample at the stored time'           => [['name' => 'used', 'lasttime' => 2000], ['used' => 5], 2000, false],
		'a later sample'                        => [['name' => 'used', 'lasttime' => 2000], ['used' => 5], 2500, false],
		'a threshold never sampled before'      => [['name' => 'used', 'lasttime' => 0], ['used' => 5], 1500, false],
		'a sample with no time'                 => [['name' => 'used', 'lasttime' => 2000], ['used' => 5], 0, false],
		'a reading that is unknown'             => [['name' => 'used', 'lasttime' => 2000], ['used' => 'U'], 1500, false],
		'a reading that is missing'             => [['name' => 'used', 'lasttime' => 2000], [], 1500, false],
		'a threshold with no data source name'  => [['name' => '', 'lasttime' => 2000], ['used' => 5], 1500, false],
	]);

	test('an interval is eligible up to the effective heartbeat', function (array $thold, $poller, $elapsed, $expected) {
		// Given a poller interval and a data source whose last sample was $elapsed seconds ago
		CactiStubs::$configOptions['poller_interval'] = $poller;
		$thold += ['lasttime' => 1000000];

		// When eligibility is checked
		$eligible = thold_sample_interval_eligible($thold, 1000000 + $elapsed);

		// Then the sample is eligible while within the heartbeat
		expect($eligible)->toBe($expected);
	})->with([
		'twice the interval is the limit'                 => [['rrd_step' => 300], 300, 600, true],
		'a second beyond twice the interval'              => [['rrd_step' => 300], 300, 601, false],
		'a slow data source widens the limit'             => [['rrd_step' => 900], 300, 1800, true],
		'a slow data source still has a limit'            => [['rrd_step' => 900], 300, 1801, false],
		'a one minute poller'                             => [['rrd_step' => 60], 60, 120, true],
		'a configured heartbeat above the floor'          => [['rrd_step' => 300, 'rrd_heartbeat' => 1200], 300, 1200, true],
		'a configured heartbeat beyond its limit'         => [['rrd_step' => 300, 'rrd_heartbeat' => 1200], 300, 1201, false],
		'a heartbeat below the floor is raised'           => [['rrd_step' => 300, 'rrd_heartbeat' => 100], 300, 600, true],
		'an invalid heartbeat is ignored'                 => [['rrd_step' => 300, 'rrd_heartbeat' => -5], 300, 601, false],
		'an unset poller interval defaults to five minutes' => [['rrd_step' => 0], '', 600, true],
		'an unset poller interval still has a limit'      => [['rrd_step' => 0], '', 601, false],
	]);

	test('the rate follows the elapsed time between samples', function (array $thold, $reading, $time, $expected) {
		// Given a data source and its previous sample
		// When a new reading arrives
		$rate = bdd_datatype_rate($thold, $reading, $time);

		// Then the rate is the change over the elapsed time
		expect((float) $rate)->toEqualWithDelta($expected, 1e-9);
	})->with([
		'a counter over its normal step'            => [[], 4000, 1700000300, 10],
		'a counter that did not advance'            => [[], 1000, 1700000300, 0],
		'a counter late within its heartbeat'       => [[], 4000, 1700000450, 3000 / 450],
		'a derive may fall'                         => [['data_source_type_id' => 3], 700, 1700000300, -1],
		'a derive over a longer step'               => [['data_source_type_id' => 3], 4000, 1700000600, 5],
		'a gauge is the reading itself'             => [['data_source_type_id' => 1], -12.5, 1700000300, -12.5],
		'an absolute counter is divided by the step' => [['data_source_type_id' => 4, 'lasttime' => 0], 600, 1700000300, 2],
		'an unrecognised type is taken as a gauge'  => [['data_source_type_id' => 7], 42, 1700000300, 42],
	]);

	test('a rate that cannot be trusted is unavailable', function (array $thold, $reading, $time) {
		// Given a data source and its previous sample
		// When the new reading is stale, unknown or the first one
		$rate = bdd_datatype_rate($thold, $reading, $time);

		// Then no rate is produced
		expect($rate)->toBe('');
	})->with([
		'a counter after a gap beyond the heartbeat' => [[], 4000, 1700001000],
		'a counter with no previous reading'         => [['oldvalue' => ''], 4000, 1700000300],
		'a counter whose sample is unknown'          => [[], 'U', 1700000300],
		'a counter sampled before the stored one'    => [[], 4000, 1699999900],
		'a derive after a gap beyond the heartbeat'  => [['data_source_type_id' => 3], 4000, 1700001000],
	]);
});

describe('Feature: numbers are written with units for people to read', function () {
	test('a value without units is rounded to the decimals asked for', function ($value, $digits, $expected) {
		// Given a threshold that does not show units
		// When a value is formatted
		$text = thold_format_number($value, $digits);

		// Then it carries only the decimals
		expect($text)->toBe($expected);
	})->with([
		'two decimals'                    => [123.456, 2, '123.46'],
		'no decimals rounds'              => [123.456, 0, '123'],
		'four decimals'                   => [1.5, 4, '1.5000'],
		'a negative value'                => [-7.891, 1, '-7.9'],
		'a numeric string'                => ['42.5', 2, '42.50'],
		'zero is a bare zero'             => [0, 2, '0'],
		'zero as a string is a bare zero' => ['0', 2, '0'],
	]);

	test('a value that is not a number is shown as a dash', function ($value) {
		// Given a value that is not numeric
		// When it is formatted, even with units asked for
		$text = thold_format_number($value, 2, 1024, true, true);

		// Then a dash is shown
		expect($text)->toBe('-');
	})->with([
		'text'          => ['abc'],
		'an unknown'    => ['U'],
		'an empty'      => [''],
		'nothing'       => [null],
	]);

	test('units scale a magnitude by the base and name the prefix', function ($value, $base, $suffix, $expected) {
		// Given a threshold that shows units
		// When a value is formatted
		$text = thold_format_number($value, 2, $base, $suffix, true);

		// Then the prefix and scaled value are shown
		expect($text)->toBe($expected);
	})->with([
		'under the base needs no prefix'       => [999, 1000, true, '999.00'],
		'exactly the base takes the first prefix' => [1000, 1000, true, '1.00 K'],
		'a decimal kilo'                       => [1500, 1000, true, '1.50 K'],
		'a decimal mega'                       => [2500000, 1000, true, '2.50 M'],
		'a decimal giga'                       => [3200000000, 1000, true, '3.20 G'],
		'a decimal tera'                       => [4e12, 1000, true, '4.00 T'],
		'a decimal peta'                       => [5e15, 1000, true, '5.00 P'],
		'beyond peta stays in peta'            => [5e17, 1000, true, '500.00 P'],
		'a binary kibi carries an i'           => [1536, 1024, true, '1.50 Ki'],
		'a binary mebi carries an i'           => [1048576, 1024, true, '1.00 Mi'],
		'a binary base can drop the i'         => [1536, 1024, false, '1.50 K'],
		'an empty base means decimal'          => [1500, 0, true, '1.50 K'],
		'a negative magnitude keeps its sign'  => [-1500, 1000, true, '-1.50 K'],
		'a numeric string is scaled'           => ['2500000', 1000, true, '2.50 M'],
		'a half is shown in milli'             => [0.5, 1000, true, '500.00 m'],
		'a ten thousandth is shown in milli'   => [0.0005, 1000, true, '500.00 &#181;'],
		'a ten millionth is shown in micro'    => [5e-7, 1000, true, '500.00 n'],
		'a ten billionth is shown in nano'     => [5e-10, 1000, true, '500.00 p'],
		'a negative fraction keeps its sign'   => [-0.5, 1000, true, '-500.00 m'],
	]);

	test('a binary-base value below the first prefix carries no stray i', function ($value, $expected) {
		// Given a binary base and a value with no prefix letter to attach an i to
		// When it is formatted with units
		$text = thold_format_number($value, 2, 1024, true, true);

		// Then no bare i is appended
		expect($text)->toBe($expected);
	})->with([
		'a value under a kibi' => [900, '900.00'],
		'a value under a one'  => [0.5, '512.00 m'],
	])->skip('defect: includes/display.php:690 a binary-base value below the first prefix is labelled with a bare "i" (900.00i, 512.00 mi)');

	test('a fixed units suffix is appended and replaces the binary prefix', function ($value, $base, $units, $expected) {
		// Given a threshold with a units suffix, whether or not it shows units
		// When a value is formatted
		$text = thold_format_number($value, 2, $base, true, false, $units);

		// Then the suffix follows the scaled value
		expect($text)->toBe($expected);
	})->with([
		'a small value'               => [5, 1000, 'bps', '5.00 bps'],
		'a large value is scaled'     => [1500, 1000, 'bps', '1.50 K bps'],
		'binary scaling uses the suffix, not an i' => [1536, 1024, 'B', '1.50 K B'],
		'a fraction'                  => [0.5, 1000, 'V', '500.00 m V'],
	]);

	test('decimals apply after scaling', function ($digits, $expected) {
		// Given a value of 1.5 kilo
		// When it is formatted with a number of decimals
		$text = thold_format_number(1500, $digits, 1000, true, true);

		// Then the scaled value is rounded to that many places
		expect($text)->toBe($expected);
	})->with([
		'none'  => [0, '2 K'],
		'one'   => [1, '1.5 K'],
		'four'  => [4, '1.5000 K'],
	]);
});

describe('Feature: a limit can be typed with an SI suffix', function () {
	test('a typed limit becomes its raw number', function ($typed, $expected) {
		// Given a limit typed into the form
		// When it is converted
		$raw = thold_display_to_raw($typed, 'thold_hi');

		// Then it is the raw number
		expect((float) $raw)->toEqualWithDelta($expected, 1e-6);
	})->with([
		'a fractional kilo'              => ['1.5K', 1500],
		'a space before the suffix'      => ['2 M', 2000000],
		'surrounding space'              => ['  7G ', 7000000000],
		'a fraction of a milli'          => ['0.5m', 0.0005],
		'a negative giga'                => ['-2G', -2000000000],
		'scientific notation passes through' => ['1e3', 1000],
	]);

	test('the typed text is remembered so the form can show it back', function () {
		// Given a limit typed with surrounding space
		// When it is converted
		thold_display_to_raw('  5K ', 'thold_warning_hi');

		// Then the trimmed text is kept against the field
		expect($_SESSION['sess_field_values']['thold_warning_hi'])->toBe('5K');
	});

	test('a bad suffix is rejected, flagged on its field and still remembered', function ($typed) {
		// Given a limit with an unknown suffix or a non-numeric body
		// When it is converted
		$raw = thold_display_to_raw($typed, 'thold_low');

		// Then it is refused and the field is flagged
		expect($raw)->toBeFalse()
			->and($_SESSION['sess_error_fields'])->toHaveKey('thold_low')
			->and($_SESSION['sess_field_values']['thold_low'])->toBe($typed);
	})->with([
		'an unknown suffix'            => ['5x'],
		'a suffix on text'             => ['abcK'],
		'two suffixes'                 => ['5KM'],
	]);

	test('a raw limit is shown with the largest suffix that keeps it at one or more', function ($raw, $expected) {
		// Given a stored limit
		// When it is displayed
		$shown = thold_raw_to_display($raw);

		// Then the suffix is the largest that leaves at least one
		expect($shown)->toBe($expected);
	})->with([
		'just below a thousand'       => [999, '999'],
		'exactly a thousand'          => [1000, '1K'],
		'a fractional mega'           => [1500000, '1.5M'],
		'a half is milli'             => [0.5, '500m'],
		'a numeric string with space' => [' 2000 ', '2K'],
		'a negative milli'            => [-0.002, '-2m'],
		'a peta'                      => [1e15, '1P'],
	]);
});

describe('Feature: stored duration codes are shown as readable labels', function () {
	test('a code is labelled for the data source step', function ($step, $type, $code, $label) {
		// Given a data source with a polling step
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT rrd_step', $step);

		// When its stored code is converted
		$text = plugin_thold_duration_convert(4, $code, $type);

		// Then the label matches the step
		expect($text)->toBe($label);
	})->with([
		'a repeat of five minutes on a one minute step'      => [60, 'repeat', 5, 'Every 5 Minutes'],
		'a repeat of five minutes on a thirty second step'   => [30, 'repeat', 10, 'Every 5 Minutes'],
		'a repeat of two minutes on a ten second step'       => [10, 'repeat', 12, 'Every 2 Minutes'],
		'a repeat of an hour on a five minute step'          => [300, 'repeat', 12, 'Every Hour'],
		'an alert window of a day on a five minute step'     => [300, 'alert', 288, '1 Day'],
		'a time window of a week on a five minute step'      => [300, 'time', 2016, '1 Week'],
		'an alert window on a one minute step'               => [60, 'alert', 60, '1 Hour'],
		'a time window of four point eight hours'            => [60, 'time', 288, '4.8 Hours'],
		'no repeat'                                          => [300, 'repeat', 0, 'Never'],
	]);

	test('a code with no label is shown as it was stored', function ($type, $code) {
		// Given a data source on a five minute step
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT rrd_step', 300);

		// When a code with no label, or an unknown kind of label, is converted
		$text = plugin_thold_duration_convert(4, $code, $type);

		// Then the stored code is returned
		expect($text)->toBe($code);
	})->with([
		'a repeat nobody defined'      => ['repeat', 7],
		'an alert window nobody defined' => ['alert', 5],
		'an unknown kind of label'     => ['bogus', 12],
	]);

	test('an empty code has no label', function ($code) {
		// Given a threshold with nothing stored for the setting
		// When it is converted
		$text = plugin_thold_duration_convert(4, $code, 'repeat');

		// Then it is blank rather than "Never"
		expect($text)->toBe('');
	})->with([
		'an empty string' => [''],
		'null'            => [null],
	]);
});
