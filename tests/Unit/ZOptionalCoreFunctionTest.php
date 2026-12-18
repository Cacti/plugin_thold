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
final class OptionalCoreFunctionTest extends TestCase {
	/**
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		require_once dirname(__DIR__) . '/Fixtures/optional-core-functions.php';
		require_once dirname(__DIR__, 2) . '/includes/functions.php';
	}

	/**
	 * @return void
	 */
	public function testRlikeClauseDelegatesToTheCoreHelper(): void {
		$this->assertSame(db_qstr_rlike('router'), thold_rlike_clause('router'));
	}

	/**
	 * Core's helper strips the alternation and quantifier characters that make
	 * a filter expensive to evaluate; the plugin must not bypass that.
	 *
	 * @return void
	 */
	public function testRlikeClauseInheritsTheCoreOperandRestrictions(): void {
		$clause = thold_rlike_clause('(a|a){9,}');

		$this->assertStringNotContainsString('|', $clause);
		$this->assertStringNotContainsString('{', $clause);
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function accessorProvider() {
		return [
			'thresholds' => ['get_allowed_thresholds', 'thold'],
			'logs'       => ['get_allowed_threshold_logs', 'thold_log'],
		];
	}

	/**
	 * The cached row count is used only for the unfiltered listing; a per-graph
	 * query counts directly so the cache is not keyed per graph.
	 *
	 * @dataProvider accessorProvider
	 *
	 * @param string $function
	 * @param string $class
	 *
	 * @return void
	 */
	public function testRowCountUsesTheCoreCacheWhenNotFilteredByGraph($function, $class): void {
		CactiStubs::willReturn('get_total_row_data', 12);

		$total = 0;
		$function('', 'td.name', '', $total, -1, 0);

		$this->assertSame(12, $total);
		$this->assertSame([], CactiStubs::callsTo('db_fetch_cell_prepared'));
	}

	/**
	 * @dataProvider accessorProvider
	 *
	 * @param string $function
	 * @param string $class
	 *
	 * @return void
	 */
	public function testRowCountBypassesTheCacheForASingleGraph($function, $class): void {
		$total = 0;
		$function('', 'td.name', '', $total, -1, 5);

		$this->assertSame([], CactiStubs::callsTo('get_total_row_data'));
		$this->assertNotEmpty(CactiStubs::callsTo('db_fetch_cell_prepared'));
	}

	/**
	 * Verify that the device pager reads a fresh count after a state change.
	 *
	 * @return void
	 */
	public function testDeviceStatusCountTracksChangesBetweenRequests(): void {
		$count = 0;
		$where = 'h.status = 1';

		CactiStubs::willAlwaysReturn('get_total_row_data', '0');
		CactiStubs::willReturn('db_fetch_cell', '0');
		CactiStubs::willReturn('db_fetch_cell', '1');

		thold_get_allowed_devices($where, 'h.description', 10, $count, -1);
		$this->assertSame('0', $count);

		thold_get_allowed_devices($where, 'h.description', 10, $count, -1);
		$this->assertSame('1', $count);
		$this->assertSame([], CactiStubs::callsTo('get_total_row_data'));

		foreach (CactiStubs::callsTo('db_fetch_cell') as $call) {
			$this->assertStringContainsString($where, $call['sql']);
		}
	}

	/**
	 * On Windows, where Cacti provides exec_background_process(), the binary
	 * starts without a shell, so the configured path and every argument reach
	 * it unchanged (#989).
	 *
	 * @return void
	 */
	public function testWindowsScriptsStartWithoutAShellWhereCoreCan(): void {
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
	}

	/**
	 * On Unix the same releases quote the binary and each array argument in
	 * exec_background(), whose shell detaches the script, so the daemon is
	 * not left with exited workers to reap.
	 *
	 * @return void
	 */
	public function testUnixScriptsAreDetachedThroughTheQuotingShellWhereCoreCan(): void {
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

		$this->assertSame([], CactiStubs::callsTo('exec_background_process'));
		$this->assertSame([['/opt/php(8.3)/bin/php', ['/var/www/cacti $(id)/plugins/thold/thold_process.php', '--thread=2', '3']]], $GLOBALS['__thold_test_exec_background'] ?? null);
	}
}
