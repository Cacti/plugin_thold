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
 * Feature: a threshold's current value can be rewritten by a CDEF or an RPN
 * expression before it is compared with the limits.
 *
 * Expressions are evaluated by thold_calculate_expression() and its RPN
 * operator families; CDEFs are evaluated by thold_build_cdef() and also rescale
 * the limits through thold_modify_values_by_cdef(). Anything that cannot be
 * evaluated must come out as an unavailable reading ('') rather than a zero.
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
 * Evaluate an RPN expression the way the poller does.
 *
 * @param string               $expression
 * @param mixed                $currentval The threshold's own resolved reading.
 * @param array<string, mixed> $sample     Readings of the data source's siblings in the same cycle.
 *
 * @return mixed
 */
function bdd_exprcdef_eval($expression, $currentval = 0, array $sample = []) {
	$thold = [
		'id'             => 1,
		'name'           => 'CPU',
		'lastread'       => 5,
		'local_data_id'  => 4,
		'local_graph_id' => 7,
		'expression'     => $expression,
	];

	$reindexed      = [4 => $sample];
	$time_reindexed = [4 => 1700000300];

	return thold_calculate_expression($thold, $currentval, $reindexed, $time_reindexed);
}

/**
 * Program the CDEF the threshold's graph item uses.
 *
 * Each item is [type, value]: type 4 is a special data source, 6 a constant,
 * 2 an operator coded 1 add, 2 subtract, 3 multiply, 4 divide, 5 modulo.
 *
 * @param array<int, array{0: int, 1: mixed}> $items
 *
 * @return void
 */
function bdd_exprcdef_cdef(array $items) {
	$rows = [];

	foreach ($items as $position => [$type, $value]) {
		$rows[] = ['id' => $position + 1, 'type' => $type, 'value' => $value];
	}

	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM cdef_items', $rows);
}

/**
 * The rrd the get_current_value() lookups read: one fetch result that carries
 * every data source name the scenarios ask for.
 *
 * @param array<string, float|int> $values
 *
 * @return void
 */
function bdd_exprcdef_rrd(array $values) {
	CactiStubs::willAlwaysReturn('rrdtool_execute', '1700000000');
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM data_template_data', ['rrd_step' => 300]);
	CactiStubs::willAlwaysReturn('rrdtool_function_fetch', [
		'data_source_names' => array_keys($values),
		'values'            => array_map(function ($value) {
			return ['1700000000' => $value];
		}, array_values($values)),
	]);
}

/**
 * Run one polling cycle for a threshold on data source "used" and return what
 * the poller stored as its reading.
 *
 * @param array<string, mixed> $sample
 * @param array<string, mixed> $overrides
 *
 * @return mixed
 */
function bdd_exprcdef_poll(array $sample, array $overrides = []) {
	CactiStubs::willReturn('db_fetch_assoc_prepared', [$overrides + [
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
 * A threshold row as thold_modify_values_by_cdef() sees it.
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function bdd_exprcdef_bounds(array $overrides = []) {
	return $overrides + [
		'data_type'            => 1,
		'cdef'                 => 5,
		'thold_type'           => 0,
		'thold_hi'             => 100,
		'thold_low'            => 10,
		'thold_warning_hi'     => 80,
		'thold_warning_low'    => 20,
		'time_hi'              => 100,
		'time_low'             => 10,
		'time_warning_hi'      => 80,
		'time_warning_low'     => 20,
		'lastread'             => 50,
		'local_data_id'        => 4,
		'local_graph_id'       => 7,
		'data_template_rrd_id' => 9,
		'data_source_name'     => 'traffic_in',
	];
}

describe('Feature: an RPN expression reduces to the reading a threshold is compared with', function () {
	test('arithmetic and functions evaluate on the stack', function ($expression, $expected) {
		// Given an expression
		// When it is evaluated
		$result = bdd_exprcdef_eval($expression);

		// Then it reduces to the arithmetic result
		expect((float) $result)->toEqualWithDelta($expected, 1e-9);
	})->with([
		'modulo of integers'                    => ['10,4,%', 2],
		'a square root'                         => ['9,SQRT', 3],
		'absolute value of a negative'          => ['-7,ABS', 7],
		'a floor'                               => ['2.9,FLOOR', 2],
		'a ceiling'                             => ['2.1,CEIL', 3],
		'degrees to radians'                    => ['180,DEG2RAD', M_PI],
		'log undoes exp'                        => ['1,EXP,LOG', 1],
		'an unknown is skipped by ADDNAN'       => ['UNKN,5,ADDNAN', 5],
		'operands apply in stack order'         => ['1,2,3,-,-', 2],
		'operator names are case insensitive'   => ['9,sqrt', 3],
		'whitespace around tokens is ignored'   => [' 2 , 3 ,+ ', 5],
	]);

	test('comparisons and boolean operators leave 1 for true and 0 for false', function ($expression, $expected) {
		// Given a comparison or boolean expression
		// When it is evaluated
		$result = bdd_exprcdef_eval($expression);

		// Then it reduces to 1 or 0
		expect((int) $result)->toBe($expected);
	})->with([
		'less than'                                  => ['3,5,LT', 1],
		'less or equal when it is greater'           => ['6,5,LE', 0],
		'greater or equal when equal'                => ['5,5,GE', 1],
		'numeric strings compare as numbers'         => ['5,5.0,EQ', 1],
		'not equal'                                  => ['1,2,NE', 1],
		'a comparison with an unknown is false'      => ['UNKN,5,GT', 0],
		'a comparison with infinity is false'        => ['INF,5,GT', 0],
		'and of two positives'                       => ['1,1,AND', 1],
		'and with a zero'                            => ['1,0,AND', 0],
		'or with one positive'                       => ['0,1,OR', 1],
		'or of two zeros'                            => ['0,0,OR', 0],
		'an unknown is detected'                     => ['UNKN,UN', 1],
		'a number is not unknown'                    => ['4,UN', 0],
		'infinity is detected'                       => ['INF,ISINF', 1],
		'negative infinity is detected'              => ['NEGINF,ISINF', 1],
		'a finite number is not infinite'            => ['5,ISINF', 0],
	]);

	test('selection and stack operators choose among values', function ($expression, $expected) {
		// Given an expression that picks, reorders or aggregates values
		// When it is evaluated
		$result = bdd_exprcdef_eval($expression);

		// Then it reduces to the chosen value
		expect((float) $result)->toEqualWithDelta($expected, 1e-9);
	})->with([
		'the larger of two'                    => ['3,9,MAX', 9],
		'the smaller of two'                   => ['3,9,MIN', 3],
		'a value inside LIMIT passes'          => ['5,1,10,LIMIT', 5],
		'IF takes the first branch when true'  => ['1,10,20,IF', 10],
		'IF takes the second branch when zero' => ['0,10,20,IF', 20],
		'DUP squares a value'                  => ['4,DUP,*', 16],
		'POP discards the top'                 => ['1,2,POP', 1],
		'EXC reverses a division'              => ['10,2,EXC,/', 0.2],
		'the mean of a span'                   => ['1,2,6,3,AVG', 3],
		'the mean skips unknown samples'       => ['4,UNKN,8,3,AVG', 6],
		'SORT leaves the largest on top'       => ['3,1,2,3,SORT,POP,POP', 1],
		'REV leaves the first pushed on top'   => ['1,2,3,3,REV,POP,POP', 3],
	]);

	test('special values reduce to their symbol', function ($expression, $expected) {
		// Given an expression that ends on a special value
		// When it is evaluated
		$result = bdd_exprcdef_eval($expression);

		// Then the symbol is the result
		expect($result)->toBe($expected);
	})->with([
		'unknown'                              => ['UNKN', 'U'],
		'infinity'                             => ['INF', 'INF'],
		'negative infinity'                    => ['NEGINF', 'NEGINF'],
		'infinity wins a MAX'                  => ['INF,3,MAX', 'INF'],
		'unknown wins a MIN'                   => ['UNKN,3,MIN', 'U'],
		'a value outside LIMIT becomes unknown' => ['50,1,10,LIMIT', 'U'],
		'an unknown bound makes LIMIT unknown'  => ['5,UNKN,10,LIMIT', 'U'],
		'a mean of only unknowns is unknown'   => ['UNKN,UNKN,2,AVG', 'U'],
		'a mean with infinity is infinite'     => ['INF,3,2,AVG', 'INF'],
	]);

	test('the NOW operator pushes the current time', function () {
		// Given a clock window around the evaluation
		$before = time();

		// When NOW is evaluated
		$result = (int) bdd_exprcdef_eval('NOW,0,+');

		// Then it is the current Unix time
		expect($result)->toBeGreaterThanOrEqual($before)->and($result)->toBeLessThanOrEqual(time());
	});

	test('the threshold own reading is available as CURRENT_DATA_SOURCE', function () {
		// Given a threshold whose resolved reading is 21
		// When the expression doubles it
		$result = bdd_exprcdef_eval('CURRENT_DATA_SOURCE,2,*', 21);

		// Then the doubled reading is the result
		expect((float) $result)->toBe(42.0);
	});

	test('an expression that cannot be evaluated is unavailable, never zero', function ($expression) {
		// Given an expression that is malformed or undefined
		// When it is evaluated
		$result = bdd_exprcdef_eval($expression);

		// Then the unavailable sentinel comes back and the error flag is raised
		expect($result)->toBe('')
			->and($GLOBALS['rpn_error'])->toBeTrue();
	})->with([
		'an empty expression'                  => [''],
		'an operator with nothing to apply to' => ['+'],
		'an operator short of operands'        => ['5,+'],
		'the root of an unknown'               => ['UNKN,SQRT'],
		'the log of zero'                      => ['0,LOG'],
		'a modulo by a fraction that truncates to zero' => ['5,0.5,%'],
		'a stack operator on an empty stack'   => ['DUP'],
		'a set count that is not a whole number' => ['1,2,1.5,AVG'],
	]);
});

describe('Feature: a failed expression is reported and does not leak into the next one', function () {
	test('the error flag is raised for a failure and cleared by the next evaluation', function () {
		// Given an expression that failed
		bdd_exprcdef_eval('1,0,/');
		$latched = $GLOBALS['rpn_error'];

		// When a valid expression is evaluated afterwards
		$result = bdd_exprcdef_eval('2,3,+');

		// Then the failure had been latched, and the new result is clean
		expect($latched)->toBeTrue()
			->and((float) $result)->toBe(5.0)
			->and($GLOBALS['rpn_error'])->toBeFalse();
	});

	test('evaluation stops at the first bad token and logs once', function () {
		// Given an expression with an unsupported token followed by a division by zero
		// When it is evaluated
		bdd_exprcdef_eval('BOGUS,1,0,/');

		// Then only the unsupported token is reported
		$invalid = array_filter(CactiStubs::$log, function ($line) {
			return strpos($line, 'RPN Expression is invalid') !== false;
		});

		expect($invalid)->toHaveCount(1)
			->and(array_filter(CactiStubs::$log, function ($line) {
				return strpos($line, 'can not be "0"') !== false;
			}))->toBeEmpty();
	});

	test('the log line names the threshold, its reading and the expression', function () {
		// Given a threshold named CPU reading 7
		// When its expression fails
		bdd_exprcdef_eval('1,0,/', 7);

		// Then the log line carries all three
		$line = implode("\n", CactiStubs::$log);

		expect($line)->toContain("THold:'CPU'")
			->and($line)->toContain("Value:'7'")
			->and($line)->toContain("Expression:'1,0,/'");
	});
});

describe('Feature: an expression can read the other data sources of its graph', function () {
	test('a sibling gauge in the same cycle supplies its reading', function () {
		// Given a sibling data source of type gauge with no threshold of its own
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT data_source_type_id', ['data_source_type_id' => 1]);

		// When the expression divides by it
		$result = bdd_exprcdef_eval('100,|ds:total|,/', 0, ['total' => 400]);

		// Then the cycle's reading is used
		expect((float) $result)->toBe(0.25);
	});

	test('a sibling counter is read from the rrd as its latest rate', function () {
		// Given a sibling data source of type counter
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT data_source_type_id', ['data_source_type_id' => 2]);
		bdd_exprcdef_rrd(['total' => 250.00006]);

		// When the expression reads it
		$result = bdd_exprcdef_eval('|ds:total|,2,*', 0, ['total' => 123456789]);

		// Then the rrd value rounded to four places is used, not the raw counter
		expect((float) $result)->toEqualWithDelta(500.0002, 1e-9);
	});

	test('a sibling counter prefers the hourly statistics when they are enabled', function () {
		// Given statistics enabled and an hourly average of 80
		CactiStubs::$configOptions['dsstats_enable'] = 'on';
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT data_source_type_id', ['data_source_type_id' => 2]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'data_source_stats_hourly_last', 80);

		// When the expression reads the sibling
		$result = bdd_exprcdef_eval('|ds:total|', 0, ['total' => 123456789]);

		// Then the hourly figure is used
		expect((float) $result)->toBe(80.0);
	});

	test('the statistics placeholder for no data falls back to the rrd', function () {
		// Given statistics that hold the not-yet-calculated sentinel
		CactiStubs::$configOptions['dsstats_enable'] = 'on';
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT data_source_type_id', ['data_source_type_id' => 3]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'data_source_stats_hourly_last', -90909090909);
		bdd_exprcdef_rrd(['total' => 12.5]);

		// When the expression reads the sibling
		$result = bdd_exprcdef_eval('|ds:total|', 0, ['total' => 99]);

		// Then the rrd value is used rather than the sentinel
		expect((float) $result)->toBe(12.5);
	});

	test('a sibling with its own threshold is read through its own rate calculation', function () {
		// Given a sibling counter that has a threshold and advanced 3000 over 300 seconds
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_data AS td', [
			'id'                   => 12,
			'name'                 => 'total',
			'local_data_id'        => 4,
			'data_source_type_id'  => 2,
			'lasttime'             => 1700000000,
			'oldvalue'             => 1000,
			'rrd_step'             => 300,
			'rrd_maximum'          => 0,
			'rrd_heartbeat'        => 600,
		]);

		// When the expression reads it
		$result = bdd_exprcdef_eval('|ds:total|', 0, ['total' => 4000]);

		// Then the per-second rate is used
		expect((float) $result)->toBe(10.0);
	});

	test('a sibling that produced no reading makes the expression unavailable', function ($sample) {
		// Given a sibling that is absent or unknown this cycle
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT data_source_type_id', ['data_source_type_id' => 1]);

		// When the expression reads it
		$result = bdd_exprcdef_eval('|ds:total|,2,*', 0, $sample);

		// Then the expression is unavailable
		expect($result)->toBe('');
	})->with([
		'the sibling is not in the poll'  => [[]],
		'the sibling reads unknown'       => [['total' => 'U']],
	]);

	test('a sibling that is not a data source of the graph makes the expression unavailable', function () {
		// Given a name that matches no data source row
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT data_source_type_id', []);

		// When the expression reads it
		$result = bdd_exprcdef_eval('|ds:nosuch|', 0, ['nosuch' => 5]);

		// Then the expression is unavailable
		expect($result)->toBe('');
	});

	test('an unavailable sibling on a threshold that had a reading is logged', function () {
		// Given a threshold that previously read 5 and a sibling that vanished
		// When its expression is evaluated
		bdd_exprcdef_eval('|ds:total|', 0, []);

		// Then the log names the missing source
		expect(implode("\n", CactiStubs::$log))->toContain('expression source total is unavailable');
	});

	test('the sum of every data source of the data set can be read', function () {
		// Given a data set with two data sources reading 10 and 20
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM data_template_rrd', [
			['data_source_name' => 'in'],
			['data_source_name' => 'out'],
		]);
		bdd_exprcdef_rrd(['in' => 10, 'out' => 20]);

		// When the expression reads ALL_DATA_SOURCES_NODUPS
		$result = bdd_exprcdef_eval('ALL_DATA_SOURCES_NODUPS');

		// Then it is the total
		expect((float) $result)->toBe(30.0);
	});

	test('a query token on a graph that no longer exists evaluates as zero and is logged', function () {
		// Given a threshold whose graph row is gone
		// When its expression uses a query value
		$result = bdd_exprcdef_eval('|query_ifSpeed|,8,*');

		// Then the token counts as zero and the loss is logged
		expect((float) $result)->toBe(0.0)
			->and(implode("\n", CactiStubs::$log))->toContain("Query Replacement for '|query_ifSpeed|' Does Not Exist");
	});
});

describe('Feature: the poller stores the value of an expression as the reading', function () {
	test('an expression threshold stores the expression result', function ($expression, $sample, $expected) {
		// Given a threshold of data type expression
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT data_source_type_id', ['data_source_type_id' => 1]);

		// When the poller sees the sample
		$stored = bdd_exprcdef_poll($sample, ['data_type' => 3, 'expression' => $expression]);

		// Then the result is stored in place of the raw reading
		expect((float) $stored)->toEqualWithDelta($expected, 1e-9);
	})->with([
		'the reading scaled by a constant'    => ['CURRENT_DATA_SOURCE,8,*', ['used' => 5], 40],
		'two data sources as a percentage'    => ['|ds:used|,|ds:total|,/,100,*', ['used' => 30, 'total' => 120], 25],
		'the larger of two data sources'      => ['|ds:used|,|ds:total|,MAX', ['used' => 30, 'total' => 120], 120],
	]);

	test('an expression that fails stores an unavailable reading even when unknowns count as zero', function ($expression) {
		// Given the option that treats unknown values as zero
		CactiStubs::$configOptions['thold_consider_unknown_zero'] = 'on';

		// When the poller evaluates an expression that fails or is unknown
		$stored = bdd_exprcdef_poll(['used' => 5], ['data_type' => 3, 'expression' => $expression]);

		// Then no number is stored: a fabricated zero would alert or restore falsely
		expect($stored)->toBe('');
	})->with([
		'a division by zero'     => ['CURRENT_DATA_SOURCE,0,/'],
		'an unknown result'      => ['UNKN'],
		'an infinite result'     => ['INF'],
		'an unsupported token'   => ['BOGUS'],
	]);

	test('a threshold of expression type with no expression keeps the raw reading', function () {
		// Given a data type of expression whose expression was left empty
		// When the poller sees a reading
		$stored = bdd_exprcdef_poll(['used' => 5], ['data_type' => 3, 'expression' => '']);

		// Then the reading is stored unchanged
		expect($stored)->toBe(5);
	});
});

describe('Feature: a CDEF rewrites the reading the poller stores', function () {
	test('the CDEF is applied to the reading', function (array $items, $reading, $expected) {
		// Given a threshold of data type CDEF and the CDEF's items
		bdd_exprcdef_cdef($items);

		// When the poller sees a reading
		$stored = bdd_exprcdef_poll(['used' => $reading], ['data_type' => 1, 'cdef' => 5]);

		// Then the rewritten value is stored
		expect((float) $stored)->toEqualWithDelta($expected, 1e-9);
	})->with([
		'bytes to bits'                      => [[[4, 'CURRENT_DATA_SOURCE'], [6, '8'], [2, 3]], 125, 1000],
		'a subtraction applies in order'     => [[[4, 'CURRENT_DATA_SOURCE'], [6, '30'], [2, 2]], 100, 70],
		'a modulo of the reading'            => [[[4, 'CURRENT_DATA_SOURCE'], [6, '60'], [2, 5]], 130, 10],
		'an addition of a constant'          => [[[4, 'CURRENT_DATA_SOURCE'], [6, '5'], [2, 1]], 10, 15],
		'two operators in sequence'          => [[[4, 'CURRENT_DATA_SOURCE'], [6, '8'], [2, 3], [6, '1000000'], [2, 4]], 125000, 1],
		'a negative reading'                 => [[[4, 'CURRENT_DATA_SOURCE'], [6, '8'], [2, 3]], -2, -16],
	]);

	test('a CDEF that cannot be evaluated stores an unavailable reading', function (array $items) {
		// Given a CDEF that divides by zero
		bdd_exprcdef_cdef($items);

		// When the poller sees a reading
		$stored = bdd_exprcdef_poll(['used' => 125], ['data_type' => 1, 'cdef' => 5]);

		// Then nothing is stored as the reading
		expect($stored)->toBe('');
	})->with([
		'a division by zero'  => [[[4, 'CURRENT_DATA_SOURCE'], [6, '0'], [2, 4]]],
		'a modulo by zero'    => [[[4, 'CURRENT_DATA_SOURCE'], [6, '0'], [2, 5]]],
	]);

	test('a CDEF that names an unsupported property leaves the raw reading and logs it', function () {
		// Given a CDEF whose first item is a property thold does not implement
		bdd_exprcdef_cdef([[4, 'SOMETHING_ELSE'], [6, '8'], [2, 3]]);

		// When the poller sees a reading
		$stored = bdd_exprcdef_poll(['used' => 125], ['data_type' => 1, 'cdef' => 5]);

		// Then the raw reading is stored and the problem is logged
		expect($stored)->toBe(125)
			->and(implode("\n", CactiStubs::$log))->toContain('Issues with CDEF property: SOMETHING_ELSE');
	});

	test('a CDEF that uses an unknown item type leaves the raw reading', function () {
		// Given a CDEF with an item type that is neither constant nor operator
		bdd_exprcdef_cdef([[4, 'CURRENT_DATA_SOURCE'], [1, 'SIN']]);

		// When the poller sees a reading
		$stored = bdd_exprcdef_poll(['used' => 125], ['data_type' => 1, 'cdef' => 5]);

		// Then the raw reading is stored
		expect($stored)->toBe(125);
	});

	test('no CDEF selected keeps the raw reading', function () {
		// Given a CDEF data type with no CDEF chosen
		// When the poller sees a reading
		$stored = bdd_exprcdef_poll(['used' => 125], ['data_type' => 1, 'cdef' => 0]);

		// Then the reading is stored unchanged
		expect($stored)->toBe(125);
	});

	test('an unknown reading stays unknown through a CDEF', function () {
		// Given a CDEF that scales the reading
		bdd_exprcdef_cdef([[4, 'CURRENT_DATA_SOURCE'], [6, '8'], [2, 3]]);

		// When the poller sees an unknown reading
		$stored = bdd_exprcdef_poll(['used' => 'U'], ['data_type' => 1, 'cdef' => 5]);

		// Then it is not turned into a number
		expect($stored)->toBe('');
	});

	test('a CDEF can divide the reading by a total read from the rrd', function () {
		// Given a CDEF of reading divided by the hdd_total data source, which holds 200
		bdd_exprcdef_cdef([[4, 'CURRENT_DATA_SOURCE'], [4, 'VALUE_OF_HDD_TOTAL'], [2, 4]]);
		bdd_exprcdef_rrd(['hdd_total' => 200]);

		// When the poller sees a reading of 50
		$stored = bdd_exprcdef_poll(['used' => 50], ['data_type' => 1, 'cdef' => 5]);

		// Then the quotient is stored
		expect((float) $stored)->toBe(0.25);
	});

	test('a CDEF over the sum of every data source stores that sum', function () {
		// Given a CDEF that is the total of the data set's data sources
		bdd_exprcdef_cdef([[4, 'ALL_DATA_SOURCES_NODUPS']]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM data_template_rrd', [
			['data_source_name' => 'in'],
			['data_source_name' => 'out'],
		]);
		bdd_exprcdef_rrd(['in' => 10, 'out' => 20]);

		// When the poller runs
		$stored = bdd_exprcdef_poll(['used' => 1], ['data_type' => 1, 'cdef' => 5]);

		// Then the total is the reading
		expect((float) $stored)->toBe(30.0);
	});

	test('the limits are rescaled by the CDEF and the stored reading is judged against them', function () {
		// Given a CDEF of x8 and a threshold alerting above 90 in raw units
		bdd_exprcdef_cdef([[4, 'CURRENT_DATA_SOURCE'], [6, '8'], [2, 3]]);
		$stored = bdd_exprcdef_poll(['used' => 100], ['data_type' => 1, 'cdef' => 5]);

		// When the stored reading is checked
		$outcome = ThresholdScenario::threshold([
			'data_type' => 1,
			'cdef'      => 5,
			'thold_hi'  => 90,
			'lastread'  => $stored,
		])->alertRecipient('ops@example.org')->poll();

		// Then 800 is compared with the limit scaled to 720, and both are reported
		expect($outcome->subjects())->toBe(['ALERT: CPU utilisation went above Threshold of 720.00 with 800.00']);
	});
});

describe('Feature: a CDEF rescales the limits but not the stored reading', function () {
	test('a CDEF threshold with no CDEF chosen judges its raw reading against its limits as configured', function () {
		// Given a graph item that carries a CDEF of x8, and a CDEF threshold with none chosen
		bdd_exprcdef_cdef([[4, 'CURRENT_DATA_SOURCE'], [6, '8'], [2, 3]]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT MAX(cdef_id)', 5);
		$stored = bdd_exprcdef_poll(['used' => 100], ['data_type' => 1, 'cdef' => 0]);

		// When the stored reading is checked against a limit of 90
		$outcome = ThresholdScenario::threshold([
			'data_type' => 1,
			'cdef'      => 0,
			'thold_hi'  => 90,
			'lastread'  => $stored,
		])->alertRecipient('ops@example.org')->poll();

		// Then the raw reading of 100 breaches the limit of 90
		expect($stored)->toBe(100)
			->and($outcome->subjects())->toBe(['ALERT: CPU utilisation went above Threshold of 90.00 with 100.00']);
	});

	test('Hi / Low limits are scaled and the reading is left alone', function () {
		// Given a CDEF of x8
		bdd_exprcdef_cdef([[4, 'CURRENT_DATA_SOURCE'], [6, '8'], [2, 3]]);
		$thold = bdd_exprcdef_bounds();

		// When the limits are modified for the CDEF
		thold_modify_values_by_cdef($thold);

		// Then each Hi / Low limit is multiplied by eight, the reading is not
		expect([$thold['thold_hi'], $thold['thold_low'], $thold['thold_warning_hi'], $thold['thold_warning_low']])
			->toEqual([800, 80, 640, 160])
			->and($thold['lastread'])->toBe(50);
	});

	test('a time based threshold has its time limits scaled and its Hi / Low limits left', function () {
		// Given a CDEF of x8 on a time based threshold
		bdd_exprcdef_cdef([[4, 'CURRENT_DATA_SOURCE'], [6, '8'], [2, 3]]);
		$thold = bdd_exprcdef_bounds(['thold_type' => 2]);

		// When the limits are modified for the CDEF
		thold_modify_values_by_cdef($thold);

		// Then the time limits are scaled and the Hi / Low limits are not
		expect([$thold['time_hi'], $thold['time_low'], $thold['time_warning_hi'], $thold['time_warning_low']])
			->toEqual([800, 80, 640, 160])
			->and($thold['thold_hi'])->toBe(100);
	});

	test('a baseline threshold keeps its limits', function () {
		// Given a CDEF on a baseline threshold
		bdd_exprcdef_cdef([[4, 'CURRENT_DATA_SOURCE'], [6, '8'], [2, 3]]);
		$thold = bdd_exprcdef_bounds(['thold_type' => 1]);

		// When the limits are modified for the CDEF
		thold_modify_values_by_cdef($thold);

		// Then no limit changes
		expect([$thold['thold_hi'], $thold['thold_low'], $thold['time_hi']])->toBe([100, 10, 100]);
	});

	test('a threshold that does not use the CDEF data type keeps its limits', function ($data_type) {
		// Given a CDEF id on a threshold of another data type
		bdd_exprcdef_cdef([[4, 'CURRENT_DATA_SOURCE'], [6, '8'], [2, 3]]);
		$thold = bdd_exprcdef_bounds(['data_type' => $data_type]);

		// When the limits are modified for the CDEF
		thold_modify_values_by_cdef($thold);

		// Then no limit changes
		expect([$thold['thold_hi'], $thold['thold_low']])->toBe([100, 10]);
	})->with([
		'exact value' => [0],
		'expression'  => [3],
	]);

	test('a limit left empty stays empty', function () {
		// Given a CDEF and a threshold with no low limit
		bdd_exprcdef_cdef([[4, 'CURRENT_DATA_SOURCE'], [6, '8'], [2, 3]]);
		$thold = bdd_exprcdef_bounds(['thold_low' => '']);

		// When the limits are modified for the CDEF
		thold_modify_values_by_cdef($thold);

		// Then the empty limit is not turned into a number
		expect($thold['thold_low'])->toBe('')->and($thold['thold_hi'])->toEqual(800);
	});

	test('a negative limit is scaled with its sign', function () {
		// Given a CDEF of x8 and a low limit of -10
		bdd_exprcdef_cdef([[4, 'CURRENT_DATA_SOURCE'], [6, '8'], [2, 3]]);
		$thold = bdd_exprcdef_bounds(['thold_low' => -10]);

		// When the limits are modified for the CDEF
		thold_modify_values_by_cdef($thold);

		// Then the low limit is -80
		expect($thold['thold_low'])->toEqual(-80);
	});

	test('the CDEF chosen on the threshold wins over the one on the graph item', function () {
		// Given a threshold CDEF and a different CDEF on its graph item
		bdd_exprcdef_cdef([[4, 'CURRENT_DATA_SOURCE'], [6, '8'], [2, 3]]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT MAX(cdef_id)', 6);
		$thold = bdd_exprcdef_bounds();

		// When the limits are modified for the CDEF
		thold_modify_values_by_cdef($thold);

		// Then the graph item is not consulted and the limits are scaled
		$asked = array_filter(CactiStubs::callsTo('db_fetch_cell_prepared'), function ($call) {
			return strpos($call['sql'], 'MAX(cdef_id)') !== false;
		});

		expect($asked)->toBeEmpty()->and($thold['thold_hi'])->toEqual(800);
	});

	test('a threshold with no CDEF of its own keeps its limits whatever its graph item carries', function ($graph_cdef) {
		// Given a graph item with or without a CDEF of x8, and no CDEF on the threshold
		bdd_exprcdef_cdef([[4, 'CURRENT_DATA_SOURCE'], [6, '8'], [2, 3]]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT MAX(cdef_id)', $graph_cdef);
		$thold = bdd_exprcdef_bounds(['cdef' => 0]);

		// When the limits are modified for the CDEF
		thold_modify_values_by_cdef($thold);

		// Then no limit changes, as the reading has no CDEF either
		expect([$thold['thold_hi'], $thold['thold_low']])->toBe([100, 10]);
	})->with([
		'a graph item CDEF' => [5],
		'none'              => [null],
	]);

	test('a CDEF that cannot be applied leaves the limits as configured', function () {
		// Given a CDEF over a property thold does not implement
		bdd_exprcdef_cdef([[4, 'SOMETHING_ELSE'], [6, '8'], [2, 3]]);
		$thold = bdd_exprcdef_bounds();

		// When the limits are modified for the CDEF
		thold_modify_values_by_cdef($thold);

		// Then the limits are the originals
		expect([$thold['thold_hi'], $thold['thold_low']])->toBe([100, 10]);
	});
});

describe('Feature: a threshold list shows the reading through the graph item CDEF', function () {
	test('a reading is shown through the CDEF of its graph item', function () {
		// Given a graph item CDEF of x8
		bdd_exprcdef_cdef([[4, 'CURRENT_DATA_SOURCE'], [6, '8'], [2, 3]]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT MAX(cdef_id)', 5);
		$thold = bdd_exprcdef_bounds(['lastread' => 50]);

		// When the column is resolved
		$shown = thold_get_column_by_cdef($thold);

		// Then the CDEF applies
		expect((float) $shown)->toBe(400.0);
	});

	test('a reading without a CDEF is shown as stored', function () {
		// Given a graph item without a CDEF
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT MAX(cdef_id)', 0);
		$thold = bdd_exprcdef_bounds(['lastread' => 50]);

		// When the column is resolved
		$shown = thold_get_column_by_cdef($thold);

		// Then it is the stored reading
		expect($shown)->toBe(50);
	});

	test('a row that is not tied to a data source shows a dash', function () {
		// Given a threshold row with no data source
		$thold = ['lastread' => 50];

		// When the column is resolved
		$shown = thold_get_column_by_cdef($thold);

		// Then a dash stands for it
		expect($shown)->toBe('-');
	});
});

describe('Feature: only CDEFs that read the data source can be chosen for a threshold', function () {
	test('the usable CDEFs are those with a CURRENT_DATA_SOURCE item', function () {
		// Given CDEF items of which two rows belong to CDEFs 3 and 8
		CactiStubs::willReturnFor('db_fetch_assoc', 'CURRENT_DATA_SOURCE', [['cdef_id' => 3], ['cdef_id' => 8]]);

		// When the usable ids are listed
		$usable = thold_cdef_get_usable();

		// Then those ids are returned
		expect($usable)->toBe([3, 8]);
	});

	test('the choice list holds a blank entry and the usable CDEFs by name', function () {
		// Given three CDEFs of which only 3 and 8 are usable
		CactiStubs::willReturnFor('db_fetch_assoc', 'CURRENT_DATA_SOURCE', [['cdef_id' => 3], ['cdef_id' => 8]]);
		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM cdef', [
			['id' => 3, 'name' => 'Bits'],
			['id' => 5, 'name' => 'Unrelated'],
			['id' => 8, 'name' => 'Percent'],
		]);

		// When the choices are built
		$names = thold_cdef_select_usable_names();

		// Then the unusable CDEF is left out
		expect($names)->toBe([0 => '', 3 => 'Bits', 8 => 'Percent']);
	});

	test('with no usable CDEFs only the blank choice is offered', function () {
		// Given no CDEF reads the data source
		// When the choices are built
		$names = thold_cdef_select_usable_names();

		// Then only the blank entry remains
		expect($names)->toBe([0 => '']);
	});
});
