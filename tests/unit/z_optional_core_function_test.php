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

beforeEach(function () {
		require_once dirname(__DIR__) . '/fixtures/optional-core-functions.php';
		require_once dirname(__DIR__, 2) . '/includes/functions.php';
	
});

it('rlike clause delegates to the core helper', function () {
		expect(thold_rlike_clause('router'))->toBe(db_qstr_rlike('router'));
	
});

it('rlike clause inherits the core operand restrictions', function () {
		$clause = thold_rlike_clause('(a|a){9,}');

		expect($clause)->not->toContain('|');
		expect($clause)->not->toContain('{');
	
});

it('row count uses the core cache when not filtered by graph', function ($function, $class) {
		CactiStubs::willReturn('get_total_row_data', 12);

		$total = 0;
		$function('', 'td.name', '', $total, -1, 0);

		expect($total)->toBe(12);
		expect(CactiStubs::callsTo('db_fetch_cell_prepared'))->toBe([]);
	
})->with(function () {
		return [
			'thresholds' => ['get_allowed_thresholds', 'thold'],
			'logs'       => ['get_allowed_threshold_logs', 'thold_log'],
		];
	
});

it('row count bypasses the cache for a single graph', function ($function, $class) {
		$total = 0;
		$function('', 'td.name', '', $total, -1, 5);

		expect(CactiStubs::callsTo('get_total_row_data'))->toBe([]);
		expect(CactiStubs::callsTo('db_fetch_cell_prepared'))->not->toBeEmpty();
	
})->with(function () {
		return [
			'thresholds' => ['get_allowed_thresholds', 'thold'],
			'logs'       => ['get_allowed_threshold_logs', 'thold_log'],
		];
	
});

it('device status count tracks changes between requests', function () {
		$count = 0;
		$where = 'h.status = 1';

		CactiStubs::willAlwaysReturn('get_total_row_data', '0');
		CactiStubs::willReturn('db_fetch_cell', '0');
		CactiStubs::willReturn('db_fetch_cell', '1');

		thold_get_allowed_devices($where, 'h.description', 10, $count, -1);
		expect($count)->toBe('0');

		thold_get_allowed_devices($where, 'h.description', 10, $count, -1);
		expect($count)->toBe('1');
		expect(CactiStubs::callsTo('get_total_row_data'))->toBe([]);

		foreach (CactiStubs::callsTo('db_fetch_cell') as $call) {
			expect($call['sql'])->toContain($where);
		}
	
});

it('windows scripts start without a shell where core can', function () {
		require_once dirname(__DIR__, 2) . '/includes/polling.php';

		$saved_os                             = $GLOBALS['config']['cacti_server_os'] ?? null;
		$GLOBALS['config']['cacti_server_os'] = 'win32';

		CactiStubs::$configOptions['path_php_binary'] = 'C:\\Program Files\\PHP\\php.exe';
		CactiStubs::willReturn('exec_background_process', false);

		try {
			expect(thold_launch_php_script('C:/cacti/plugins/thold/thold_process.php', ['--thread=2', '--debug']))->toBeFalse();
		} finally {
			$GLOBALS['config']['cacti_server_os'] = $saved_os;
		}

		expect(CactiStubs::callsTo('exec_background_process'))->toBe([[
			'fn'     => 'exec_background_process',
			'sql'    => 'C:\\Program Files\\PHP\\php.exe',
			'params' => ['C:/cacti/plugins/thold/thold_process.php', '--thread=2', '--debug'],
		]]);
	
});

it('unix scripts are detached through the quoting shell where core can', function () {
		require_once dirname(__DIR__, 2) . '/includes/polling.php';

		$saved_os                             = $GLOBALS['config']['cacti_server_os'] ?? null;
		$GLOBALS['config']['cacti_server_os'] = 'unix';

		CactiStubs::$configOptions['path_php_binary'] = '/opt/php(8.3)/bin/php';
		unset($GLOBALS['__thold_test_exec_background']);

		try {
			expect(thold_launch_php_script('/var/www/cacti $(id)/plugins/thold/thold_process.php', ['--thread=2', 3]))->toBeTrue();
		} finally {
			$GLOBALS['config']['cacti_server_os'] = $saved_os;
		}

		expect(CactiStubs::callsTo('exec_background_process'))->toBe([]);
		expect($GLOBALS['__thold_test_exec_background'] ?? null)->toBe([['/opt/php(8.3)/bin/php', ['/var/www/cacti $(id)/plugins/thold/thold_process.php', '--thread=2', '3']]]);
	
});
