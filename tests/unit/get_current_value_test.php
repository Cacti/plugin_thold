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
 * get_current_value() reads one data source's latest value out of the RRD.
 *
 * Its contract on failure is to return 0. Returning some other data source's
 * value instead is worse than returning nothing, because the caller compares
 * whatever it gets against the threshold bounds.
 */

function get_current_value_rrdReturns(array $fetch) {
	CactiStubs::willReturn('rrdtool_function_fetch', $fetch);
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

beforeEach(function (): void {
CactiStubs::willReturn('db_fetch_row_prepared', ['rrd_step' => 300]);

	// thold_rrd_last() returns whatever `rrdtool last` printed.
	CactiStubs::willReturn('rrdtool_execute', '1700000000');
});

test('the requested data source value is returned', function (): void {
	get_current_value_rrdReturns([
		'data_source_names' => ['traffic_in', 'traffic_out'],
		'values'            => [['1700000000' => 10.0], ['1700000000' => 20.0]],
	]);

	$this->assertSame(20.0, get_current_value(4, 'traffic_out'));
});

test('unknown data source returns zero rather than the first one', function (): void {
	get_current_value_rrdReturns([
		'data_source_names' => ['traffic_in', 'traffic_out'],
		'values'            => [['1700000000' => 10.0], ['1700000000' => 20.0]],
	]);

	$this->assertSame(0, get_current_value(4, 'upper_limit'));
});

test('first data source is still reachable by name', function (): void {
	get_current_value_rrdReturns([
		'data_source_names' => ['traffic_in', 'traffic_out'],
		'values'            => [['1700000000' => 10.0], ['1700000000' => 20.0]],
	]);

	$this->assertSame(10.0, get_current_value(4, 'traffic_in'));
});

test('missing data source names returns zero', function (): void {
	get_current_value_rrdReturns([]);

	$this->assertSame(0, get_current_value(4, 'traffic_in'));

	CactiStubs::reset();
	CactiStubs::willReturn('db_fetch_row_prepared', ['rrd_step' => 300]);
	CactiStubs::willReturn('rrdtool_execute', '1700000000');
	get_current_value_rrdReturns([]);
	$this->assertSame('', get_current_value(4, 'traffic_in', 0, ''));
});

test('missing values returns zero', function (): void {
	get_current_value_rrdReturns(['data_source_names' => ['traffic_in']]);

	$this->assertSame(0, get_current_value(4, 'traffic_in'));

	CactiStubs::reset();
	CactiStubs::willReturn('db_fetch_row_prepared', ['rrd_step' => 300]);
	CactiStubs::willReturn('rrdtool_execute', '1700000000');
	get_current_value_rrdReturns(['data_source_names' => ['traffic_out'], 'values' => [['1700000000' => 20.0]]]);
	$this->assertSame('', get_current_value(4, 'traffic_in', 0, ''));
});

test('empty value series returns zero', function (): void {
	get_current_value_rrdReturns([
		'data_source_names' => ['traffic_in'],
		'values'            => [[]],
	]);

	$this->assertSame(0, get_current_value(4, 'traffic_in'));
});

test('unreadable rrd returns zero rather than throwing', function (): void {
	CactiStubs::reset();
	CactiStubs::willReturn('db_fetch_row_prepared', ['rrd_step' => 300]);
	CactiStubs::willReturn('rrdtool_execute', '');
	get_current_value_rrdReturns([]);

	$this->assertSame(0, get_current_value(4, 'traffic_in'));
});

test('value is rounded to four decimals', function (): void {
	get_current_value_rrdReturns([
		'data_source_names' => ['traffic_in'],
		'values'            => [['1700000000' => 1.23456789]],
	]);

	$this->assertSame(1.2346, get_current_value(4, 'traffic_in'));
});

test('non numeric stored value returns the missing value', function (): void {
	get_current_value_rrdReturns([
		'data_source_names' => ['traffic_in'],
		'values'            => [['1700000000' => 'U']],
	]);

	$this->assertSame(0, get_current_value(4, 'traffic_in'));

	CactiStubs::reset();
	CactiStubs::willReturn('db_fetch_row_prepared', ['rrd_step' => 300]);
	CactiStubs::willReturn('rrdtool_execute', '1700000000');
	get_current_value_rrdReturns(['data_source_names' => ['traffic_in'], 'values' => [['1700000000' => 'U']]]);
	$this->assertSame('', get_current_value(4, 'traffic_in', 0, ''));
});
