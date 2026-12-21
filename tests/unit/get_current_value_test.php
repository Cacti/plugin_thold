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
 * get_current_value() reads one data source's latest value out of the RRD.
 *
 * Its contract on failure is to return 0. Returning some other data source's
 * value instead is worse than returning nothing, because the caller compares
 * whatever it gets against the threshold bounds.
 */

function thold_test_get_current_value_rrdReturns(array $fetch) {
		CactiStubs::willReturn('rrdtool_function_fetch', $fetch);

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

beforeEach(function () {
		CactiStubs::willReturn('db_fetch_row_prepared', ['rrd_step' => 300]);

		// thold_rrd_last() returns whatever `rrdtool last` printed.
		CactiStubs::willReturn('rrdtool_execute', '1700000000');
	
});

it('the requested data source value is returned', function () {
		thold_test_get_current_value_rrdReturns([
			'data_source_names' => ['traffic_in', 'traffic_out'],
			'values'            => [['1700000000' => 10.0], ['1700000000' => 20.0]],
		]);

		expect(get_current_value(4, 'traffic_out'))->toBe(20.0);
	
});

it('unknown data source returns zero rather than the first one', function () {
		thold_test_get_current_value_rrdReturns([
			'data_source_names' => ['traffic_in', 'traffic_out'],
			'values'            => [['1700000000' => 10.0], ['1700000000' => 20.0]],
		]);

		expect(get_current_value(4, 'upper_limit'))->toBe(0);
	
});

it('first data source is still reachable by name', function () {
		thold_test_get_current_value_rrdReturns([
			'data_source_names' => ['traffic_in', 'traffic_out'],
			'values'            => [['1700000000' => 10.0], ['1700000000' => 20.0]],
		]);

		expect(get_current_value(4, 'traffic_in'))->toBe(10.0);
	
});

it('missing data source names returns zero', function () {
		thold_test_get_current_value_rrdReturns([]);

		expect(get_current_value(4, 'traffic_in'))->toBe(0);

		CactiStubs::reset();
		CactiStubs::willReturn('db_fetch_row_prepared', ['rrd_step' => 300]);
		CactiStubs::willReturn('rrdtool_execute', '1700000000');
		thold_test_get_current_value_rrdReturns([]);
		expect(get_current_value(4, 'traffic_in', 0, ''))->toBe('');
	
});

it('missing values returns zero', function () {
		thold_test_get_current_value_rrdReturns(['data_source_names' => ['traffic_in']]);

		expect(get_current_value(4, 'traffic_in'))->toBe(0);

		CactiStubs::reset();
		CactiStubs::willReturn('db_fetch_row_prepared', ['rrd_step' => 300]);
		CactiStubs::willReturn('rrdtool_execute', '1700000000');
		thold_test_get_current_value_rrdReturns(['data_source_names' => ['traffic_out'], 'values' => [['1700000000' => 20.0]]]);
		expect(get_current_value(4, 'traffic_in', 0, ''))->toBe('');
	
});

it('empty value series returns zero', function () {
		thold_test_get_current_value_rrdReturns([
			'data_source_names' => ['traffic_in'],
			'values'            => [[]],
		]);

		expect(get_current_value(4, 'traffic_in'))->toBe(0);
	
});

it('unreadable rrd returns zero rather than throwing', function () {
		CactiStubs::reset();
		CactiStubs::willReturn('db_fetch_row_prepared', ['rrd_step' => 300]);
		CactiStubs::willReturn('rrdtool_execute', '');
		thold_test_get_current_value_rrdReturns([]);

		expect(get_current_value(4, 'traffic_in'))->toBe(0);
	
});

it('value is rounded to four decimals', function () {
		thold_test_get_current_value_rrdReturns([
			'data_source_names' => ['traffic_in'],
			'values'            => [['1700000000' => 1.23456789]],
		]);

		expect(get_current_value(4, 'traffic_in'))->toBe(1.2346);
	
});

it('non numeric stored value returns the missing value', function () {
		thold_test_get_current_value_rrdReturns([
			'data_source_names' => ['traffic_in'],
			'values'            => [['1700000000' => 'U']],
		]);

		expect(get_current_value(4, 'traffic_in'))->toBe(0);

		CactiStubs::reset();
		CactiStubs::willReturn('db_fetch_row_prepared', ['rrd_step' => 300]);
		CactiStubs::willReturn('rrdtool_execute', '1700000000');
		thold_test_get_current_value_rrdReturns(['data_source_names' => ['traffic_in'], 'values' => [['1700000000' => 'U']]]);
		expect(get_current_value(4, 'traffic_in', 0, ''))->toBe('');
	
});
