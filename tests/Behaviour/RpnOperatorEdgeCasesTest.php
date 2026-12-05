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
 * Feature: the edges of the RPN language a threshold expression is written in.
 *
 * The common operators are covered with the expression scenarios. These
 * scenarios follow the corners: an operator that has nothing to work on, a
 * value that is unknown or infinite, an operator the plugin accepts but must
 * not guess at, the CDEF of a graph item handed to the graph, and the tags a
 * threshold name can carry. rrdtool is the reference for what an operator
 * means; anything that cannot be evaluated must be unavailable, never a number.
 */

uses(TestCase::class);

// At file scope so the ST_* and STAT_* constants exist when the scenarios run.
thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');
thold_test_load(dirname(__DIR__, 2) . '/includes/polling.php');

beforeAll(function () {
	thold_test_load_always(dirname(__DIR__, 2) . '/includes/arrays.php');
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

/**
 * Evaluate an expression the way the poller does, for a data source sampled at
 * 1700000300.
 *
 * @param string $expression
 * @param mixed  $currentval
 *
 * @return mixed
 */
function bdd_rpnedge_eval($expression, $currentval = 0) {
	$thold = [
		'id'             => 1,
		'name'           => 'CPU',
		'lastread'       => 5,
		'local_data_id'  => 4,
		'local_graph_id' => 7,
		'expression'     => $expression,
	];

	$reindexed      = [4 => []];
	$time_reindexed = [4 => 1700000300];

	return thold_calculate_expression($thold, $currentval, $reindexed, $time_reindexed);
}

/**
 * The cacti_log lines that carry a fragment.
 *
 * @param string $fragment
 *
 * @return array<int, string>
 */
function bdd_rpnedge_log($fragment) {
	return array_values(array_filter(CactiStubs::$log, function ($line) use ($fragment) {
		return strpos($line, $fragment) !== false;
	}));
}

/**
 * Program the CDEF a graph item is drawn with.
 *
 * Each item is [type, value]: type 4 is a special data source, 6 a constant,
 * 2 an operator coded 1 add, 2 subtract, 3 multiply, 4 divide, 5 modulo.
 *
 * @param int                                  $cdef_id
 * @param array<int, array{0: int, 1: mixed}> $items
 *
 * @return void
 */
function bdd_rpnedge_graph_cdef($cdef_id, array $items) {
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT gti.cdef_id', $cdef_id);

	$rows = [];

	foreach ($items as [$type, $value]) {
		$rows[] = ['type' => $type, 'value' => $value];
	}

	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM cdef_items', $rows);
}

describe('Feature: an operator that has nothing sound to work on makes the reading unavailable', function () {
	test('a modulo by zero is unavailable and says why', function () {
		// Given a threshold whose expression takes a remainder by exactly zero
		// When it is evaluated
		$modulo = bdd_rpnedge_eval('5,0,%');

		// Then the reading is not a number, and one log line names the operator
		expect($modulo)->toBe('')
			->and(bdd_rpnedge_log('v1 can not be "0" when the operator is "%"'))->toHaveCount(1);
	});

	test('POP, EXC and SORT on a stack that is too short is unavailable', function () {
		// Given expressions whose operator needs more values than were pushed
		$expressions = ['POP', '4,EXC', '1,2,5,SORT'];

		// When each is evaluated
		$results = [];

		foreach ($expressions as $expression) {
			$results[$expression] = [bdd_rpnedge_eval($expression), $GLOBALS['rpn_error']];
		}

		// Then each is unavailable with the error raised, never a number made of what was left
		foreach ($results as $expression => $outcome) {
			expect($outcome)->toBe(['', true], $expression);
		}
	});

	test('an unknown in a comparison steers IF to its else branch', function () {
		// Given a comparison with an unknown, which is false, feeding IF
		// When the expression is evaluated
		$result = bdd_rpnedge_eval('UNKN,5,GT,10,20,IF');

		// Then the else value is chosen
		expect((float) $result)->toBe(20.0);
	});
});

describe('Feature: limits and infinity follow rrdtool', function () {
	test('MIN and MAX compare a finite number with an infinity numerically', function () {
		// Given the smaller of infinity and 3, and the larger of negative infinity and 3
		$this->markTestSkipped('https://github.com/Cacti/plugin_thold/issues/956 includes/expression.php:404 MIN/MAX return the infinity instead of the finite operand (INF,3,MIN is INF, rrdtool gives 3)');

		// When they are evaluated
		$min = bdd_rpnedge_eval('INF,3,MIN');
		$max = bdd_rpnedge_eval('NEGINF,3,MAX');

		// Then each picks the finite number, as rrdtool does
		expect((float) $min)->toBe(3.0)
			->and((float) $max)->toBe(3.0);
	});

	test('ATAN2 takes y then x, so 1 over 0 is a quarter turn', function () {
		// Given y = 1 pushed first and x = 0 second
		$this->markTestSkipped('https://github.com/Cacti/plugin_thold/issues/956 includes/expression.php:238 ATAN2 pops x then y but calls atan2(x, y), so the arguments are swapped (1,0,ATAN2 is 0, rrdtool gives pi/2)');

		// When ATAN2 is evaluated
		$result = bdd_rpnedge_eval('1,0,ATAN2');

		// Then it is pi / 2, as atan2(y, x) is in rrdtool
		expect((float) $result)->toEqualWithDelta(M_PI / 2, 1e-9);
	});

	test('ADDNAN of two unknowns is unknown, not zero', function () {
		// Given two unknown values added with ADDNAN
		$this->markTestSkipped('https://github.com/Cacti/plugin_thold/issues/956 includes/expression.php:248 ADDNAN turns two unknowns into 0, a real zero reading, where rrdtool leaves UNKN');

		// When it is evaluated
		$result = bdd_rpnedge_eval('UNKN,UNKN,ADDNAN');

		// Then the sum is unknown: a real zero would be alerted on
		expect($result)->toBe('U');
	});

	test('AVG over no values is unknown', function () {
		// Given a mean over a span of zero values
		$this->markTestSkipped('https://github.com/Cacti/plugin_thold/issues/956 includes/expression.php:555 AVG with a count of 0 pushes nothing (rrdtool pushes UNKN), so 0,AVG is the unbalanced-stack error and 5,0,AVG leaves 5 as the result');

		// When it is evaluated
		$result = bdd_rpnedge_eval('0,AVG');

		// Then the mean of nothing is unknown, the symbol thold uses for an unknown value
		expect($result)->toBe('U');
	});

	test('IF with an unknown condition takes its else branch', function () {
		// Given an unknown condition choosing between 10 and 20
		$this->markTestSkipped('https://github.com/Cacti/plugin_thold/issues/956 includes/expression.php:316 IF tests the condition with == 0, and the unknown symbol U is not equal to 0 on PHP 8, so an unknown condition takes the then branch (rrdtool treats an unknown condition as false)');

		// When it is evaluated
		$result = bdd_rpnedge_eval('UNKN,10,20,IF');

		// Then the else value is chosen, as rrdtool does
		expect((float) $result)->toBe(20.0);
	});
});

describe('Feature: an unknown stays unknown, and thold reads the operators rrdtool leaves open its own way', function () {
	test('LIMIT keeps a value on a bound, and thold accepts the bounds in either order', function () {
		// Given values on the low bound, the high bound and inside bounds given high first
		// When each is limited
		$low  = bdd_rpnedge_eval('1,1,10,LIMIT');
		$high = bdd_rpnedge_eval('10,1,10,LIMIT');
		$swap = bdd_rpnedge_eval('5,10,1,LIMIT');
		$edge = bdd_rpnedge_eval('1,10,1,LIMIT');
		$out  = bdd_rpnedge_eval('11,10,1,LIMIT');

		// Then the value survives on a bound and inside swapped bounds, and falls out past them
		expect((float) $low)->toBe(1.0)
			->and((float) $high)->toBe(10.0)
			->and((float) $swap)->toBe(5.0)
			->and((float) $edge)->toBe(1.0)
			->and($out)->toBe('U');
	});

	test('AND and OR treat an unknown operand as false, as the comparisons do', function () {
		// Given an unknown combined with a true value by AND, and with a false value by OR
		$this->markTestSkipped('https://github.com/Cacti/plugin_thold/issues/957 includes/expression.php:297 AND/OR compare the string U with 0 and read an unknown as true (UNKN,1,AND is 1), unlike thold comparisons and UN which treat U as unknown');

		// When they are evaluated
		$and = bdd_rpnedge_eval('UNKN,1,AND');
		$or  = bdd_rpnedge_eval('UNKN,0,OR');

		// Then neither is true: a comparison with an unknown is 0, so these are too
		expect((string) $and)->toBe('0')
			->and((string) $or)->toBe('0');
	});
});

describe('Feature: the time operators', function () {
	test('TIME pushes the time of the sample being judged', function () {
		// Given a sample taken at 1700000300 compared with TIME
		$this->markTestSkipped('https://github.com/Cacti/plugin_thold/issues/956 includes/expression.php:529 TIME is accepted but pushes nothing, so the stack is unbalanced or the previous operand becomes the result');

		// When it is evaluated
		$result = bdd_rpnedge_eval('1700000300,TIME,EQ');

		// Then the two are equal, as rrdtool's TIME is the timestamp of the sample
		expect((int) $result)->toBe(1);
	});
});

describe('Feature: the graph item CDEF is handed to the graph as an RPN template', function () {
	test('a CDEF of the reading times 8 becomes a template with the reading left in place', function () {
		// Given a graph item drawn with a CDEF that multiplies the reading by 8
		bdd_rpnedge_graph_cdef(5, [[4, 'CURRENT_DATA_SOURCE'], [6, ' 8 '], [2, 3]]);

		// When the template is built
		$rpn = thold_graph_item_cdef_rpn(['id' => 3, 'local_graph_id' => 7, 'data_template_rrd_id' => 9]);

		// Then the reading stays a placeholder and the constant is trimmed
		expect($rpn)->toBe('CURRENT_DATA_SOURCE,8,*');
	});

	test('a CDEF the template cannot express is drawn unscaled and noted', function () {
		// Given a CDEF that takes a function of the reading, a type a template cannot hold
		bdd_rpnedge_graph_cdef(6, [[4, 'CURRENT_DATA_SOURCE'], [1, 'LOG']]);

		// When the template is built
		$rpn = thold_graph_item_cdef_rpn(['id' => 3, 'local_graph_id' => 7, 'data_template_rrd_id' => 9]);

		// Then no template is returned and the choice is logged against the threshold
		expect($rpn)->toBe('')
			->and(bdd_rpnedge_log('cannot be applied to the percentage HRULE of TH[3]'))->toHaveCount(1);
	});
});

describe('Feature: the tags in a threshold name are resolved from the device and the data source', function () {
	test('the data source description tag becomes the cached name, or is left as typed', function () {
		// Given a data source with a cached name
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'name_cache', 'Router 4 - Traffic');

		// When the tag is resolved for it, and then for a data source with no cached name
		$named = thold_substitute_data_source_description('|data_source_description|', 4);

		CactiStubs::reset();
		$unnamed = thold_substitute_data_source_description('|data_source_description|', 9);

		// Then the cached name replaces the tag, and the other data source keeps the tag
		expect($named)->toBe('Router 4 - Traffic')
			->and($unnamed)->toBe('|data_source_description|');
	});

	test('a host tag becomes the device field and the device row is read only once', function () {
		// Given a device with a description and a hostname
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM host WHERE id = ?', [
			'id'          => 2,
			'description' => 'core-switch-1',
			'hostname'    => '10.0.0.1',
		]);

		// When two tags of that device are resolved
		$description = thold_substitute_host_data('|host_description|', '|', '|', 2);
		$hostname    = thold_substitute_host_data('|host_hostname|', '|', '|', 2);

		// Then both come from the one device row
		expect($description)->toBe('core-switch-1')
			->and($hostname)->toBe('10.0.0.1')
			->and(CactiStubs::callsTo('db_fetch_row_prepared'))->toHaveCount(1);
	});
});
