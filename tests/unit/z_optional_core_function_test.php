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

// Cacti core's exec_background(), as DaemonWorkerLaunchTest stubs it: records the command it was given.
if (!function_exists('exec_background')) {
	function exec_background($filename, $args = '', $redirect_args = '') {
		$GLOBALS['__thold_test_exec_background'][] = [$filename, $args];
	}
}

/**
 * Behaviour when the running Cacti provides the functions the plugin treats as
 * optional.
 *
 * The file is sorted after the fallback-path tests so defining these optional
 * functions cannot change the code paths exercised by earlier tests.
 */

function z_optional_core_function_accessorProvider() {
	return [
		'thresholds' => ['get_allowed_thresholds', 'thold'],
		'logs'       => ['get_allowed_threshold_logs', 'thold_log'],
	];
}

beforeEach(function (): void {
require_once dirname(__DIR__) . '/Fixtures/optional-core-functions.php';
	require_once dirname(__DIR__, 2) . '/includes/functions.php';
});

test('rlike clause delegates to the core helper', function (): void {
	$this->assertSame(db_qstr_rlike('router'), thold_rlike_clause('router'));
});

test('rlike clause inherits the core operand restrictions', function (): void {
	$clause = thold_rlike_clause('(a|a){9,}');

	$this->assertStringNotContainsString('|', $clause);
	$this->assertStringNotContainsString('{', $clause);
});

test('row count uses the core cache when not filtered by graph', function ($function, $class): void {
	CactiStubs::willReturn('get_total_row_data', 12);

	$total = 0;
	$function('', 'td.name', '', $total, -1, 0);

	$this->assertSame(12, $total);
	$this->assertSame([], CactiStubs::callsTo('db_fetch_cell_prepared'));
})->with(z_optional_core_function_accessorProvider());

test('row count bypasses the cache for asingle graph', function ($function, $class): void {
	$total = 0;
	$function('', 'td.name', '', $total, -1, 5);

	$this->assertSame([], CactiStubs::callsTo('get_total_row_data'));
	$this->assertNotEmpty(CactiStubs::callsTo('db_fetch_cell_prepared'));
})->with(z_optional_core_function_accessorProvider());

test('windows scripts start without ashell where core can', function (): void {
	require_once dirname(__DIR__, 2) . '/includes/polling.php';

	$saved_os                             = $GLOBALS['config']['cacti_server_os'] ?? null;
	$GLOBALS['config']['cacti_server_os'] = 'win32';

	CactiStubs::$configOptions['path_php_binary'] = 'C:\\Program Files\\PHP\\php.exe';
	CactiStubs::willReturn('exec_background_process', false);

	try {
		$this->assertFalse(thold_launch_php_script('C:/cacti/plugins/thold/thold_process.php', ['--thread=2', '--debug']));
	} finally {
		$GLOBALS['config']['cacti_server_os'] = $saved_os;
	}

	$this->assertSame([[
		'fn'     => 'exec_background_process',
		'sql'    => 'C:\\Program Files\\PHP\\php.exe',
		'params' => ['C:/cacti/plugins/thold/thold_process.php', '--thread=2', '--debug'],
	]], CactiStubs::callsTo('exec_background_process'));
});

test('unix scripts are detached through the quoting shell where core can', function (): void {
	require_once dirname(__DIR__, 2) . '/includes/polling.php';

	$saved_os                             = $GLOBALS['config']['cacti_server_os'] ?? null;
	$GLOBALS['config']['cacti_server_os'] = 'unix';

	CactiStubs::$configOptions['path_php_binary'] = '/opt/php(8.3)/bin/php';
	unset($GLOBALS['__thold_test_exec_background']);

	try {
		$this->assertTrue(thold_launch_php_script('/var/www/cacti $(id)/plugins/thold/thold_process.php', ['--thread=2', 3]));
	} finally {
		$GLOBALS['config']['cacti_server_os'] = $saved_os;
	}

	expect(CactiStubs::callsTo('exec_background_process'))->toBe([])
		->and($GLOBALS['__thold_test_exec_background'] ?? null)->toBe([['/opt/php(8.3)/bin/php', ['/var/www/cacti $(id)/plugins/thold/thold_process.php', '--thread=2', '3']]]);
});

test('device status count tracks changes between requests', function (): void {
	$count = 0;
	$where = 'h.status = 1';

	CactiStubs::willAlwaysReturn('get_total_row_data', '0');
	CactiStubs::willReturn('db_fetch_cell', '0');
	CactiStubs::willReturn('db_fetch_cell', '1');

	thold_get_allowed_devices($where, 'h.description', 10, $count, -1);
	expect($count)->toBe('0');

	thold_get_allowed_devices($where, 'h.description', 10, $count, -1);
	expect($count)->toBe('1')
		->and(CactiStubs::callsTo('get_total_row_data'))->toBe([]);

	foreach (CactiStubs::callsTo('db_fetch_cell') as $call) {
		expect($call['sql'])->toContain($where);
	}
});
