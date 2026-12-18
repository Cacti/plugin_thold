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
 * Interval labels and the binary value suffix state what they mean (#947).
 *
 * Option 8 on a five minute step is 40 minutes but was labelled 45, and the
 * polling-count labels for 2 and 48 were rendered with the wrong argument.
 * A base 1024 value that was never scaled carried a bare "i" instead of a
 * prefix to attach it to.
 */

function interval_labels_and_number_format_labels($step) {
	global $config;

	CactiStubs::$configOptions['poller_interval'] = $step;

	unset($GLOBALS['step']);

	include dirname(__DIR__, 2) . '/includes/arrays.php';

	return compact('repeatarray', 'alertarray', 'timearray');
}

function interval_labels_and_number_format_prefixTiers() : array {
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
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
	TestCase::loadPluginSourceAlways('includes/arrays.php');
	TestCase::loadPluginConstants();
});

test('option eight on afive minute step is forty minutes', function (): void {
	$labels = interval_labels_and_number_format_labels(300);

	$this->assertSame('Every 40 Minutes', $labels['repeatarray'][8]);
	$this->assertSame('40 Minutes', $labels['alertarray'][8]);
	$this->assertSame('40 Minutes', $labels['timearray'][8]);
});

test('polling labels name their own count', function (): void {
	$labels = interval_labels_and_number_format_labels(120);

	$this->assertSame('Every 2 Pollings', $labels['repeatarray'][2]);
	$this->assertSame('48 Pollings', $labels['alertarray'][48]);
});

test('an unscaled binary value has no bare i', function (): void {
	$this->assertSame('900.00', thold_format_number(900, 2, 1024, true, true));
});

test('ascaled binary value keeps its prefix i', function (): void {
	$this->assertSame('1.50 Ki', thold_format_number(1536, 2, 1024, true, true));
	$this->assertSame('1.50 K', thold_format_number(1536, 2, 1024, false, true));
});

test('each prefix tier is formatted', function ($value, $base, $expected): void {
	$this->assertSame($expected, thold_format_number($value, 2, $base, true, true));
})->with(interval_labels_and_number_format_prefixTiers());

test('afixed units suffix still replaces the binary prefix', function (): void {
	$this->assertSame('900.00 bps', thold_format_number(900, 2, 1024, true, false, 'bps'));
	$this->assertSame('1.50 K bps', thold_format_number(1536, 2, 1024, true, true, 'bps'));
});

test('abaseline range is labelled in steps of its data source', function (): void {
	$timearray = interval_labels_and_number_format_labels(300)['timearray'];

	$this->assertSame('40 Minutes', thold_baseline_range_label($timearray, 2400, 300));
	$this->assertSame('40 Minutes', thold_baseline_range_label($timearray, '2400', '300'));
});

test('abaseline range without astep or label is adash', function (): void {
	$timearray = interval_labels_and_number_format_labels(300)['timearray'];

	$this->assertSame('-', thold_baseline_range_label($timearray, 2400, 0));
	$this->assertSame('-', thold_baseline_range_label($timearray, 2400, null));
	$this->assertSame('-', thold_baseline_range_label($timearray, 2400, ''));
	$this->assertSame('-', thold_baseline_range_label($timearray, 300 * 99999, 300));
});

test('reference types survive amissing poller interval', function (): void {
	CactiStubs::reset();
	CactiStubs::willReturn('db_fetch_assoc', [['frequency' => 2400]]);

	unset($GLOBALS['step']);

	$this->assertSame([2400 => '8 Pollings'], get_reference_types());
});
