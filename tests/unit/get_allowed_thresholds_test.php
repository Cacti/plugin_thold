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
 * Query construction in get_allowed_thresholds() and
 * get_allowed_threshold_logs().
 *
 * $graph_id used to be interpolated straight into the WHERE clause. It is now
 * a bound placeholder, and these tests assert both that no caller value ever
 * reaches the SQL text and that the bound values stay in placeholder order.
 */

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

it('graph id is bound rather than interpolated', function ($function) {
		$total = 0;
		$function('', 'td.name', '', $total, -1, 42);

		$call = CactiStubs::callsTo('db_fetch_assoc_prepared')[0];

		expect($call['sql'])->toContain('gl.id = ?');
		expect($call['sql'])->not->toContain('42');
		expect($call['params'])->toBe([42]);
	
})->with(function () {
		return [
			'thresholds' => ['get_allowed_thresholds'],
			'logs'       => ['get_allowed_threshold_logs'],
		];
	
});

it('malicious graph id never reaches query text', function ($function) {
		$payload = '1 UNION SELECT password FROM user_auth';
		$total   = 0;
		$function('', 'td.name', '', $total, -1, $payload);

		foreach (CactiStubs::$calls as $call) {
			expect($call['sql'])->not->toContain('UNION');
		}
	
})->with(function () {
		return [
			'thresholds' => ['get_allowed_thresholds'],
			'logs'       => ['get_allowed_threshold_logs'],
		];
	
});

it('caller parameters are bound before the graph id parameter', function ($function) {
		$total = 0;
		$function('td.thold_type = ?', 'td.name', '', $total, -1, 7, [3]);

		$call = CactiStubs::callsTo('db_fetch_assoc_prepared')[0];

		expect($call['params'])->toBe([3, 7]);
		expect($call['sql'])->toContain('td.thold_type = ? AND  gl.id = ?');
	
})->with(function () {
		return [
			'thresholds' => ['get_allowed_thresholds'],
			'logs'       => ['get_allowed_threshold_logs'],
		];
	
});

it('no where clause is emitted when nothing filters the query', function ($function) {
		$total = 0;
		$function('', 'td.name', '', $total, -1, 0);

		$call = CactiStubs::callsTo('db_fetch_assoc_prepared')[0];

		expect($call['sql'])->not->toContain('WHERE');
		expect($call['params'])->toBe([]);
	
})->with(function () {
		return [
			'thresholds' => ['get_allowed_thresholds'],
			'logs'       => ['get_allowed_threshold_logs'],
		];
	
});

it('row count query binds the same parameters', function ($function) {
		$total = 0;
		$function('td.thold_type = ?', 'td.name', '', $total, -1, 7, [3]);

		$count = CactiStubs::callsTo('db_fetch_cell_prepared')[0];

		expect($count['params'])->toBe([3, 7]);
	
})->with(function () {
		return [
			'thresholds' => ['get_allowed_thresholds'],
			'logs'       => ['get_allowed_threshold_logs'],
		];
	
});

it('order by and limit are applied to the query', function ($function) {
		$total = 0;
		$function('', 'td.id DESC', '0,30', $total, -1, 0);

		$call = CactiStubs::callsTo('db_fetch_assoc_prepared')[0];

		expect($call['sql'])->toContain('ORDER BY td.id DESC');
		expect($call['sql'])->toContain('LIMIT 0,30');
	
})->with(function () {
		return [
			'thresholds' => ['get_allowed_thresholds'],
			'logs'       => ['get_allowed_threshold_logs'],
		];
	
});

it('order by comes before limit', function ($function) {
		$total = 0;
		$function('', 'td.id DESC', '0,30', $total, -1, 0);

		expect(CactiStubs::callsTo('db_fetch_assoc_prepared')[0]['sql'])->toMatch('/ORDER BY td\.id DESC\s+LIMIT 0,30/');
	
})->with(function () {
		return [
			'thresholds' => ['get_allowed_thresholds'],
			'logs'       => ['get_allowed_threshold_logs'],
		];
	
});

it('result rows are returned to the caller', function ($function) {
		CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => 5]]);

		$total = 0;
		$rows  = $function('', 'td.name', '', $total, -1, 0);

		expect($rows)->toBe([['id' => 5]]);
	
})->with(function () {
		return [
			'thresholds' => ['get_allowed_thresholds'],
			'logs'       => ['get_allowed_threshold_logs'],
		];
	
});

it('total rows is set by reference', function ($function) {
		CactiStubs::willReturn('db_fetch_cell_prepared', 17);

		$total = 0;
		$function('', 'td.name', '', $total, -1, 3);

		expect($total)->toBe(17);
	
})->with(function () {
		return [
			'thresholds' => ['get_allowed_thresholds'],
			'logs'       => ['get_allowed_threshold_logs'],
		];
	
});

it('no query runs when authentication is on and no user is resolved', function ($function) {
		CactiStubs::$configOptions['auth_method'] = 1;
		unset($_SESSION['sess_user_id']);

		$total = 0;
		$rows  = $function('', 'td.name', '', $total, 0, 0);

		expect($rows)->toBe([]);
		expect(CactiStubs::callsTo('db_fetch_assoc_prepared'))->toBe([]);
	
})->with(function () {
		return [
			'thresholds' => ['get_allowed_thresholds'],
			'logs'       => ['get_allowed_threshold_logs'],
		];
	
});

it('policy where is applied when permissions are not simple', function ($function) {
		CactiStubs::$configOptions['auth_method'] = 1;
		CactiStubs::willReturn('get_simple_graph_perms', false);
		CactiStubs::willReturn('get_policy_where', 'WHERE policy_applied = 1');
		$_SESSION['sess_user_id'] = 9;

		$total = 0;
		$function('', 'td.name', '', $total, 0, 0);

		unset($_SESSION['sess_user_id']);

		$call = CactiStubs::callsTo('db_fetch_assoc_prepared')[0];

		expect($call['sql'])->toContain('policy_applied = 1');
	
})->with(function () {
		return [
			'thresholds' => ['get_allowed_thresholds'],
			'logs'       => ['get_allowed_threshold_logs'],
		];
	
});
