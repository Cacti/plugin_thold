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
 * Interval labels and the binary value suffix state what they mean (#947).
 *
 * Option 8 on a five minute step is 40 minutes but was labelled 45, and the
 * polling-count labels for 2 and 48 were rendered with the wrong argument.
 * A base 1024 value that was never scaled carried a bare "i" instead of a
 * prefix to attach it to.
 */

function thold_test_interval_labels_and_number_format_labels($step) {
		global $config;
	
		CactiStubs::$configOptions['poller_interval'] = $step;
	
		unset($GLOBALS['step']);
	
		include dirname(__DIR__, 2) . '/includes/arrays.php';
	
		return compact('repeatarray', 'alertarray', 'timearray');

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
		thold_load_source_always('includes/arrays.php');
		thold_load_constants();
	
});

it('option eight on a five minute step is forty minutes', function () {
		$labels = thold_test_interval_labels_and_number_format_labels(300);

		expect($labels['repeatarray'][8])->toBe('Every 40 Minutes');
		expect($labels['alertarray'][8])->toBe('40 Minutes');
		expect($labels['timearray'][8])->toBe('40 Minutes');
	
});

it('polling labels name their own count', function () {
		$labels = thold_test_interval_labels_and_number_format_labels(120);

		expect($labels['repeatarray'][2])->toBe('Every 2 Pollings');
		expect($labels['alertarray'][48])->toBe('48 Pollings');
	
});

it('an unscaled binary value has no bare i', function () {
		expect(thold_format_number(900, 2, 1024, true, true))->toBe('900.00');
	
});

it('a scaled binary value keeps its prefix i', function () {
		expect(thold_format_number(1536, 2, 1024, true, true))->toBe('1.50 Ki');
		expect(thold_format_number(1536, 2, 1024, false, true))->toBe('1.50 K');
	
});

it('each prefix tier is formatted', function ($value, $base, $expected) {
		expect(thold_format_number($value, 2, $base, true, true))->toBe($expected);
	
})->with(function () {
		return [
			'kibi'  => [1024, 1024, '1.00 Ki'],
			'mebi'  => [1024 ** 2, 1024, '1.00 Mi'],
			'gibi'  => [1024 ** 3, 1024, '1.00 Gi'],
			'tebi'  => [1024 ** 4, 1024, '1.00 Ti'],
			'pebi'  => [1024 ** 5, 1024, '1.00 Pi'],
			'kilo'  => [1000, 1000, '1.00 K'],
			'peta'  => [1000 ** 5, 1000, '1.00 P'],
			'milli' => [0.5, 1000, '500.00 m'],
			'micro' => [0.0005, 1000, '500.00 &#181;'],
			'nano'  => [5e-7, 1000, '500.00 n'],
			'pico'  => [5e-10, 1000, '500.00 p'],
		];
	
});

it('a fixed units suffix still replaces the binary prefix', function () {
		expect(thold_format_number(900, 2, 1024, true, false, 'bps'))->toBe('900.00 bps');
		expect(thold_format_number(1536, 2, 1024, true, true, 'bps'))->toBe('1.50 K bps');
	
});

it('a baseline range is labelled in steps of its data source', function () {
		$timearray = thold_test_interval_labels_and_number_format_labels(300)['timearray'];

		expect(thold_baseline_range_label($timearray, 2400, 300))->toBe('40 Minutes');
		expect(thold_baseline_range_label($timearray, '2400', '300'))->toBe('40 Minutes');
	
});

it('a baseline range without a step or label is a dash', function () {
		$timearray = thold_test_interval_labels_and_number_format_labels(300)['timearray'];

		expect(thold_baseline_range_label($timearray, 2400, 0))->toBe('-');
		expect(thold_baseline_range_label($timearray, 2400, null))->toBe('-');
		expect(thold_baseline_range_label($timearray, 2400, ''))->toBe('-');
		expect(thold_baseline_range_label($timearray, 300 * 99999, 300))->toBe('-');
	
});

it('reference types survive a missing poller interval', function () {
		CactiStubs::reset();
		CactiStubs::willReturn('db_fetch_assoc', [['frequency' => 2400]]);

		unset($GLOBALS['step']);

		expect(get_reference_types())->toBe([2400 => '8 Pollings']);
	
});
