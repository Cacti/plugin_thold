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

	$this->assertStringContainsString('gl.id = ?', $call['sql']);
	$this->assertStringNotContainsString('42', $call['sql']);
	$this->assertSame([42], $call['params']);
})->with(get_allowed_thresholds_accessorProvider());

test('malicious graph id never reaches query text', function ($function): void {
	$payload = '1 UNION SELECT password FROM user_auth';
	$total   = 0;
	$function('', 'td.name', '', $total, -1, $payload);

	foreach (CactiStubs::$calls as $call) {
		$this->assertStringNotContainsString('UNION', $call['sql']);
	}
})->with(get_allowed_thresholds_accessorProvider());

test('caller parameters are bound before the graph id parameter', function ($function): void {
	$total = 0;
	$function('td.thold_type = ?', 'td.name', '', $total, -1, 7, [3]);

	$call = CactiStubs::callsTo('db_fetch_assoc_prepared')[0];

	$this->assertSame([3, 7], $call['params']);
	$this->assertStringContainsString('td.thold_type = ? AND  gl.id = ?', $call['sql']);
})->with(get_allowed_thresholds_accessorProvider());

test('no where clause is emitted when nothing filters the query', function ($function): void {
	$total = 0;
	$function('', 'td.name', '', $total, -1, 0);

	$call = CactiStubs::callsTo('db_fetch_assoc_prepared')[0];

	$this->assertStringNotContainsString('WHERE', $call['sql']);
	$this->assertSame([], $call['params']);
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

	$this->assertStringContainsString('ORDER BY td.id DESC', $call['sql']);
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

	$this->assertSame([['id' => 5]], $rows);
})->with(get_allowed_thresholds_accessorProvider());

test('total rows is set by reference', function ($function): void {
	CactiStubs::willReturn('db_fetch_cell_prepared', 17);

	$total = 0;
	$function('', 'td.name', '', $total, -1, 3);

	$this->assertSame(17, $total);
})->with(get_allowed_thresholds_accessorProvider());

test('no query runs when authentication is on and no user is resolved', function ($function): void {
	CactiStubs::$configOptions['auth_method'] = 1;
	unset($_SESSION['sess_user_id']);

	$total = 0;
	$rows  = $function('', 'td.name', '', $total, 0, 0);

	$this->assertSame([], $rows);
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

	$this->assertStringContainsString('policy_applied = 1', $call['sql']);
})->with(get_allowed_thresholds_accessorProvider());
