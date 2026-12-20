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
 * Which thresholds a poller run evaluates, and what it does with the dirty
 * flag afterwards.
 */

function thold_test_poller_scheduling_threshold($id) {
		return [
			'id'                   => $id, 'host_id' => 2, 'local_data_id' => 4, 'local_graph_id' => 9,
			'data_template_rrd_id' => 3, 'name' => 'CPU', 'name_cache' => 'CPU',
			'data_source_name'     => 'traffic_in', 'thold_type' => 0, 'data_type' => 0,
			'lastread'             => 50, 'oldvalue' => 50, 'lasttime' => 0, 'rrd_step' => 300,
			'thold_hi'             => '', 'thold_low' => '', 'thold_warning_hi' => '', 'thold_warning_low' => '',
			'thold_fail_trigger'   => 1, 'thold_warning_fail_trigger' => 1,
			'thold_fail_count'     => 0, 'thold_warning_fail_count' => 0,
			'thold_alert'          => 0, 'repeat_alert' => 0,
			'time_hi'              => '', 'time_low' => '', 'time_warning_hi' => '', 'time_warning_low' => '',
			'time_fail_trigger'    => 1, 'time_warning_fail_trigger' => 1,
			'time_fail_length'     => 300, 'time_warning_fail_length' => 300,
			'bl_fail_count'        => 0, 'bl_alert' => 0, 'bl_pct_down' => '', 'bl_pct_up' => '',
			'bl_fail_trigger'      => 1, 'bl_ref_time_range' => 3600, 'bl_type' => 0,
			'bl_cf'                => 'AVG', 'bl_thold_valid' => 0, 'cdef' => 0,
			'notify_warning'       => 0, 'notify_alert' => 0, 'notify_extra' => '',
			'notify_warning_extra' => '', 'persist_ack' => '', 'reset_ack' => '',
			'acknowledgment'       => '', 'exempt' => '', 'restored_alert' => '',
			'syslog_enabled'       => '', 'syslog_priority' => 5, 'syslog_facility' => 1,
			'snmp_event_severity'  => 3, 'snmp_event_description' => '', 'snmp_engine_id' => '',
			'trigger_cmd_high'     => '', 'trigger_cmd_low' => '', 'trigger_cmd_norm' => '',
			'notes'                => '', 'dnotes' => '', 'external_id' => '',
			'email_subject'        => '', 'email_subject_warn' => '', 'email_subject_restoral' => '',
			'graph_timespan'       => 7, 'show_units' => '', 'units_suffix' => '', 'decimals' => 2,
			'format_file'          => '', 'thold_enabled' => 'on', 'thold_daemon_id' => 0,
		];

}

function thold_test_poller_scheduling_pollerThreshold(array $overrides = []) {
		return $overrides + [
			'id'                   => 9,
			'thold_name'           => 'CPU',
			'local_graph_id'       => 9,
			'percent_ds'           => '',
			'expression'           => '',
			'upper_ds'             => '',
			'data_type'            => 0,
			'cdef'                 => 0,
			'local_data_id'        => 4,
			'data_template_rrd_id' => 3,
			'lastread'             => '',
			'lasttime'             => 0,
			'oldvalue'             => '',
			'name'                 => 'traffic_in',
			'data_source_type_id'  => 1,
			'rrd_step'             => 300,
			'rrd_maximum'          => 0,
			'rrd_heartbeat'        => 600,
		];

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
		thold_load_source('includes/polling.php');
	
});

beforeEach(function () {
		$GLOBALS['config']['poller_id'] = 1;
		$GLOBALS['config']['base_path'] = sys_get_temp_dir() . '/thold-poller-scheduling';

		$plugins = $GLOBALS['config']['base_path'] . '/plugins';

		if (!is_dir($plugins)) {
			mkdir($plugins, 0777, true);
		}

		if (!file_exists($plugins . '/thold')) {
			symlink(dirname(__DIR__, 2), $plugins . '/thold');
		}

		/*
		 * includes/polling.php includes Cacti's lib/time.php at call time.
		 * Supply an empty one under the configured base path; nothing under
		 * test reads from it.
		 */
		$lib = $GLOBALS['config']['base_path'] . '/lib';

		if (!is_dir($lib)) {
			mkdir($lib, 0777, true);
		}

		if (!file_exists($lib . '/time.php')) {
			file_put_contents($lib . '/time.php', "<?php\n");
		}

		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM host WHERE id = ?', [
			'id'                => 2,
			'description'       => 'core-switch-1',
			'hostname'          => '10.0.0.1',
			'location'          => 'rack 4',
			'site_id'           => 1,
			'status'            => 3,
			'status_fail_date'  => '2026-01-01 00:00:00',
			'status_rec_date'   => '2026-01-02 00:00:00',
			'status_last_error' => '',
			'snmp_engine_id'    => '',
			'notes'             => '',
		]);
	
});

it('only the evaluated thresholds are cleared', function () {
		CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => 7], ['id' => 9]]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data AS td INNER JOIN host', [
			thold_test_poller_scheduling_threshold(7),
			thold_test_poller_scheduling_threshold(9),
		]);

		thold_check_all_thresholds();

		$clears = array_values(array_filter(CactiStubs::callsTo('db_execute_prepared'), static function ($call) {
			return strpos($call['sql'], 'SET tcheck = 0') !== false;
		}));

		expect($clears)->toHaveCount(1);
		expect($clears[0]['params'])->toBe([7, 9]);
		expect($clears[0]['sql'])->toContain('WHERE id IN (?, ?)');
	
});

it('the device columns that the evaluator reuses are selected', function () {
		CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => 7]]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data AS td INNER JOIN host', []);

		thold_check_all_thresholds();

		$queries = array_filter(array_column(CactiStubs::callsTo('db_fetch_assoc_prepared'), 'sql'), static function ($sql) {
			return strpos($sql, 'SELECT td.*') !== false;
		});

		expect($queries)->toHaveCount(1);

		$selected = explode(' FROM ', preg_replace('/\s+/', ' ', reset($queries)))[0];
		$reused   = thold_evaluation_device(['id' => 7, 'host_id' => 2, 'status' => 3]);

		foreach (array_diff(array_keys($reused), ['id', 'thold_id']) as $column) {
			expect($selected)->toMatch('/\\bh\\.' . $column . '\\b/');
		}
	
});

it('nothing is cleared when nothing was evaluated', function () {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data AS td INNER JOIN host', []);

		thold_check_all_thresholds();

		$clears = array_filter(CactiStubs::$calls, static function ($call) {
			return strpos($call['sql'], 'tcheck = 0') !== false;
		});

		expect(array_values($clears))->toBe([]);
	
});

it('the run reports how many thresholds it evaluated', function () {
		CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => 1], ['id' => 2], ['id' => 3]]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data AS td INNER JOIN host', [
			thold_test_poller_scheduling_threshold(1),
			thold_test_poller_scheduling_threshold(2),
			thold_test_poller_scheduling_threshold(3),
		]);

		expect(thold_check_all_thresholds())->toBe(3);
	
});

it('the dirty flag is never cleared table wide', function () {
		CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => 7]]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data AS td INNER JOIN host', [
			thold_test_poller_scheduling_threshold(7),
		]);

		thold_check_all_thresholds();

		foreach (CactiStubs::$calls as $call) {
			if (strpos($call['sql'], 'tcheck = 0') !== false) {
				expect($call['sql'])->toContain('WHERE id IN');
			}
		}
	
});

it('large run reads and clears thresholds in pages', function () {
		CactiStubs::$configOptions['thold_disable_all'] = 'on';
		$ids   = array_map(static fn ($id) => ['id' => $id], range(1, 400));
		$first = array_map(fn ($id) => thold_test_poller_scheduling_threshold($id), range(1, 400));
		CactiStubs::willReturn('db_fetch_assoc_prepared', $ids);
		CactiStubs::willReturn('db_fetch_assoc_prepared', $first);
		CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => 401]]);
		CactiStubs::willReturn('db_fetch_assoc_prepared', [thold_test_poller_scheduling_threshold(401)]);

		expect(thold_check_all_thresholds())->toBe(401);

		$reads  = array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), static fn ($call) => str_contains($call['sql'], 'LIMIT 400'));
		$clears = array_filter(CactiStubs::callsTo('db_execute_prepared'), static fn ($call) => str_contains($call['sql'], 'SET tcheck = 0'));
		expect(array_column($reads, 'params'))->toBe([[0], [400]]);
		expect(array_column($clears, 'params'))->toBe([range(1, 400), [401]]);
	
});

it('a filtered page does not prevent checking the next page', function () {
		CactiStubs::$configOptions['thold_disable_all'] = 'on';
		$first = array_map(static fn ($id) => ['id' => $id], range(1, 400));
		CactiStubs::willReturn('db_fetch_assoc_prepared', $first);
		CactiStubs::willReturn('db_fetch_assoc_prepared', []);
		CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => 401]]);
		CactiStubs::willReturn('db_fetch_assoc_prepared', [thold_test_poller_scheduling_threshold(401)]);

		expect(thold_check_all_thresholds())->toBe(1);

		$reads = array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), static fn ($call) => str_contains($call['sql'], 'LIMIT 400'));
		$clears = array_filter(CactiStubs::callsTo('db_execute_prepared'), static fn ($call) => str_contains($call['sql'], 'SET tcheck = 0'));
		expect(array_column($reads, 'params'))->toBe([[0], [400]]);
		expect(array_column($clears, 'params'))->toBe([[401]]);
	
});

it('failed host join leaves dirty thresholds for retry', function () {
		CactiStubs::willReturn('db_fetch_assoc_prepared', [['id' => 7]]);
		CactiStubs::willReturn('db_fetch_assoc_prepared', false);

		expect(thold_check_all_thresholds())->toBe(0);
		expect(CactiStubs::callsTo('db_execute_prepared'))->toBe([]);
	
});

it('synchronous sample pages bind at most400 source ids', function () {
		$readings = [];

		for ($id = 1; $id <= 401; $id++) {
			$readings[] = ['local_data_id' => $id, 'times' => [1700000300 => ['traffic_in' => 55]]];
		}

		thold_poller_output($readings);

		$reads = CactiStubs::callsTo('db_fetch_assoc_prepared');
		expect($reads)->toHaveCount(2);
		expect($reads[0]['params'])->toBe(array_merge(range(1, 400), [0]));
		expect($reads[1]['params'])->toBe([401, 0]);
		expect($reads[0]['sql'])->toContain('LIMIT 400');
	
});

it('failed sample page does not persist partial source batch', function () {
		$page = [];
		for ($id = 1; $id <= 400; $id++) {
			$page[] = ['id' => $id] + thold_test_poller_scheduling_pollerThreshold();
		}
		CactiStubs::willReturn('db_fetch_assoc_prepared', $page);
		CactiStubs::willReturn('db_fetch_assoc_prepared', false);
		$readings = [['local_data_id' => 4, 'times' => [1700000300 => ['traffic_in' => 55]]]];

		thold_poller_output($readings);

		$reads = CactiStubs::callsTo('db_fetch_assoc_prepared');
		expect(array_column($reads, 'params'))->toBe([[4, 0], [4, 400]]);
		expect(CactiStubs::callsTo('db_execute_prepared'))->toBe([]);
	
});

it('poller runtime uses the configured interval', function () {
		expect(thold_poller_runtime_level(100, 0))->toBe('normal');
		expect(thold_poller_runtime_level(44.99, 60))->toBe('normal');
		expect(thold_poller_runtime_level(45, 60))->toBe('warning');
		expect(thold_poller_runtime_level(60, 60))->toBe('overrun');
		expect(thold_poller_runtime_level(60, 300))->toBe('normal');
	
});

it('the daemon writes readings in batches of fifty', function () {
		CactiStubs::$configOptions['thold_daemon_enable'] = 'on';

		$readings = [];

		for ($i = 1; $i <= 120; $i++) {
			$readings[] = ['local_data_id' => $i, 'times' => [1700000000 => ['traffic_in' => 5]]];
		}

		// One threshold per reading, answering with just the batch that was asked
		// about so each write matches the readings it was given.
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT id, local_data_id, thread_id', static function ($sql) {
			preg_match('/IN \(([^)]*)\)/', $sql, $matches);

			return array_map(static function ($id) {
				$id = (int) trim($id);

				return ['id' => $id, 'local_data_id' => $id, 'thread_id' => 1];
			}, explode(',', $matches[1]));
		});

		thold_poller_output($readings);

		$inserts = array_values(array_filter(CactiStubs::$calls, static function ($call) {
			return strpos($call['sql'], 'plugin_thold_daemon_data') !== false;
		}));

		// 120 readings at 50 to a batch is three writes, not one per reading.
		expect($inserts)->toHaveCount(3);
	
});

it('the daemon path does not interpolate raw identifiers', function () {
		CactiStubs::$configOptions['thold_daemon_enable'] = 'on';

		$GLOBALS['config']['poller_id'] = '1); DROP TABLE thold_data; -- ';

		$readings = [
			['local_data_id' => '7) OR (1=1', 'times' => [1700000000 => ['traffic_in' => 5]]],
		];

		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT id, local_data_id, thread_id', [
			['id' => 3, 'local_data_id' => 7, 'thread_id' => '1, 1, 1, 1); DROP TABLE x; -- '],
		]);

		thold_poller_output($readings);

		$select = array_values(array_filter(CactiStubs::$calls, static function ($call) {
			return strpos($call['sql'], 'SELECT id, local_data_id, thread_id') !== false;
		}));

		expect($select)->toHaveCount(1);
		expect($select[0]['sql'])->toMatch('/IN \(7\)/');

		$inserts = array_values(array_filter(CactiStubs::$calls, static function ($call) {
			return strpos($call['sql'], 'plugin_thold_daemon_data') !== false;
		}));

		expect($inserts)->toHaveCount(1);
		expect($inserts[0]['sql'])->not->toContain('DROP TABLE');
		expect($inserts[0]['sql'])->toContain('(?, ?, ?, ?, ?)');
	
});

it('non daemon path persists a numeric sample row', function () {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'dtr.rrd_maximum, dtr.rrd_heartbeat', [
			thold_test_poller_scheduling_pollerThreshold(),
		]);

		$readings = [
			['local_data_id' => 4, 'times' => [1700000300 => ['traffic_in' => 55]]],
		];

		thold_poller_output($readings);

		$upserts = array_values(array_filter(CactiStubs::$calls, static function ($call) {
			return strpos($call['sql'], 'FROM_UNIXTIME(?)') !== false
				&& in_array(1700000300, $call['params'], true);
		}));

		expect($upserts)->toHaveCount(1);

		$status_inserts = array_filter(CactiStubs::callsTo('db_execute_prepared'), static function ($call) {
			return strpos($call['sql'], 'INSERT INTO thold_data') !== false && strpos($call['sql'], 'lasttime') === false;
		});

		expect(array_values($status_inserts))->toBe([]);
	
});

it('non daemon path persists a status only row for an unavailable reading', function () {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'dtr.rrd_maximum, dtr.rrd_heartbeat', [
			thold_test_poller_scheduling_pollerThreshold(),
		]);

		$readings = [
			['local_data_id' => 4, 'times' => [1700000300 => ['traffic_in' => 'U']]],
		];

		thold_poller_output($readings);

		$status_inserts = array_values(array_filter(CactiStubs::callsTo('db_execute_prepared'), static function ($call) {
			return strpos($call['sql'], 'INSERT INTO thold_data') !== false && strpos($call['sql'], 'lasttime') === false;
		}));

		expect($status_inserts)->toHaveCount(1);
		expect($status_inserts[0]['params'])->toBe([9, 1, '']);

		$sample_upserts = array_filter(CactiStubs::$calls, static function ($call) {
			return strpos($call['sql'], 'FROM_UNIXTIME') !== false;
		});

		expect(array_values($sample_upserts))->toBe([]);
	
});

it('non daemon path logs and still preserves unavailable state when consider unknown zero is on', function () {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'dtr.rrd_maximum, dtr.rrd_heartbeat', [
			thold_test_poller_scheduling_pollerThreshold(),
		]);
		CactiStubs::$configOptions['thold_consider_unknown_zero'] = 'on';
		CactiStubs::$configOptions['thold_log_unknown_to_zero']   = 'on';

		$readings = [
			['local_data_id' => 4, 'times' => [1700000300 => ['traffic_in' => 'U']]],
		];

		thold_poller_output($readings);

		$notes = array_values(array_filter(CactiStubs::$log, static function ($message) {
			return strpos($message, 'would have been treated as zero') !== false;
		}));

		expect($notes)->not->toBeEmpty();

		$status_inserts = array_values(array_filter(CactiStubs::callsTo('db_execute_prepared'), static function ($call) {
			return strpos($call['sql'], 'INSERT INTO thold_data') !== false && strpos($call['sql'], 'lasttime') === false;
		}));

		expect($status_inserts)->toHaveCount(1);
		expect($status_inserts[0]['params'])->toBe([9, 1, '']);
	
});

it('non daemon path runs cleanup after writing', function () {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'dtr.rrd_maximum, dtr.rrd_heartbeat', [
			thold_test_poller_scheduling_pollerThreshold(),
		]);

		$readings = [
			['local_data_id' => 4, 'times' => [1700000300 => ['traffic_in' => 55]]],
		];

		thold_poller_output($readings);

		$cleanup = array_filter(CactiStubs::callsTo('db_execute_prepared'), static function ($call) {
			return strpos($call['sql'], 'DELETE FROM thold_data WHERE local_data_id = 0') !== false;
		});

		expect($cleanup)->toHaveCount(1);
	
});

it('the poller alternation is parenthesised', function () {
		$src = file_get_contents(dirname(__DIR__, 2) . '/includes/polling.php');

		expect($src)->toContain('AND (h.poller_id = 1 OR h.poller_id IS NULL)');
		expect($src)->not->toContain("AND h.poller_id = 1 OR h.poller_id IS NULL\n");
	
});

it('the daemon batches readings fifty at a time', function () {
		$src = file_get_contents(dirname(__DIR__, 2) . '/includes/polling.php');

		expect($src)->toContain('array_chunk($rrd_update_array, 50, true)');
		expect($src)->not->toContain('ceil(sizeof($rrd_update_array) / 50)');
	
});
