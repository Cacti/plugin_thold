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
 * Query construction in get_allowed_thresholds() and
 * get_allowed_threshold_logs().
 *
 * $graph_id used to be interpolated straight into the WHERE clause. It is now
 * a bound placeholder, and these tests assert both that no caller value ever
 * reaches the SQL text and that the bound values stay in placeholder order.
 */

function get_allowed_thresholds_accessorProvider() {
	return [
		'thresholds' => ['get_allowed_thresholds'],
		'logs'       => ['get_allowed_threshold_logs'],
	];
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

test('graph id is bound rather than interpolated', function ($function): void {
	$total = 0;
	$function('', 'td.name', '', $total, -1, 42);

	$call = CactiStubs::callsTo('db_fetch_assoc_prepared')[0];

	expect($call['sql'])->toContain('gl.id = ?');
	expect($call['sql'])->not->toContain('42');
	expect($call['params'])->toBe([42]);
})->with(get_allowed_thresholds_accessorProvider());

test('malicious graph id never reaches query text', function ($function): void {
	$payload = '1 UNION SELECT password FROM user_auth';
	$total   = 0;
	$function('', 'td.name', '', $total, -1, $payload);

	foreach (CactiStubs::$calls as $call) {
		expect($call['sql'])->not->toContain('UNION');
	}
})->with(get_allowed_thresholds_accessorProvider());

test('caller parameters are bound before the graph id parameter', function ($function): void {
	$total = 0;
	$function('td.thold_type = ?', 'td.name', '', $total, -1, 7, [3]);

	$call = CactiStubs::callsTo('db_fetch_assoc_prepared')[0];

	$this->assertSame([3, 7], $call['params']);
	expect($call['sql'])->toContain('td.thold_type = ? AND  gl.id = ?');
})->with(get_allowed_thresholds_accessorProvider());

test('no where clause is emitted when nothing filters the query', function ($function): void {
	$total = 0;
	$function('', 'td.name', '', $total, -1, 0);

	$call = CactiStubs::callsTo('db_fetch_assoc_prepared')[0];

	expect($call['sql'])->not->toContain('WHERE');
	expect($call['params'])->toBe([]);
})->with(get_allowed_thresholds_accessorProvider());

test('row count query binds the same parameters', function ($function): void {
	$total = 0;
	$function('td.thold_type = ?', 'td.name', '', $total, -1, 7, [3]);

	$count = CactiStubs::callsTo('db_fetch_cell_prepared')[0];

	$this->assertSame([3, 7], $count['params']);
})->with(get_allowed_thresholds_accessorProvider());

test('order by and limit are applied to the query', function ($function): void {
	$total = 0;
	$function('', 'td.id DESC', '0,30', $total, -1, 0);

	$call = CactiStubs::callsTo('db_fetch_assoc_prepared')[0];

	expect($call['sql'])->toContain('ORDER BY td.id DESC');
	$this->assertStringContainsString('LIMIT 0,30', $call['sql']);
})->with(get_allowed_thresholds_accessorProvider());

test('order by comes before limit', function ($function): void {
	$total = 0;
	$function('', 'td.id DESC', '0,30', $total, -1, 0);

	$this->assertMatchesRegularExpression('/ORDER BY td\.id DESC\s+LIMIT 0,30/', CactiStubs::callsTo('db_fetch_assoc_prepared')[0]['sql']);
})->with(get_allowed_thresholds_accessorProvider());

test('result rows are returned to the caller', function ($function): void {
	CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => 5]]);

	$total = 0;
	$rows  = $function('', 'td.name', '', $total, -1, 0);

	expect($rows)->toBe([['id' => 5]]);
})->with(get_allowed_thresholds_accessorProvider());

test('total rows is set by reference', function ($function): void {
	CactiStubs::willReturn('db_fetch_cell_prepared', 17);

	$total = 0;
	$function('', 'td.name', '', $total, -1, 3);

	expect($total)->toBe(17);
})->with(get_allowed_thresholds_accessorProvider());

test('no query runs when authentication is on and no user is resolved', function ($function): void {
	CactiStubs::$configOptions['auth_method'] = 1;
	unset($_SESSION['sess_user_id']);

	$total = 0;
	$rows  = $function('', 'td.name', '', $total, 0, 0);

	expect($rows)->toBe([]);
	$this->assertSame([], CactiStubs::callsTo('db_fetch_assoc_prepared'));
})->with(get_allowed_thresholds_accessorProvider());

test('policy where is applied when permissions are not simple', function ($function): void {
	CactiStubs::$configOptions['auth_method'] = 1;
	CactiStubs::willReturn('get_simple_graph_perms', false);
	CactiStubs::willReturn('get_policy_where', 'WHERE policy_applied = 1');
	$_SESSION['sess_user_id'] = 9;

	$total = 0;
	$function('', 'td.name', '', $total, 0, 0);

	unset($_SESSION['sess_user_id']);

	$call = CactiStubs::callsTo('db_fetch_assoc_prepared')[0];

	expect($call['sql'])->toContain('policy_applied = 1');
})->with(get_allowed_thresholds_accessorProvider());
