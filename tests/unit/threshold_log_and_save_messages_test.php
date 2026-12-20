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

if (!defined('POLLER_VERBOSITY_NONE')) {
	define('POLLER_VERBOSITY_NONE', 1);
}

/**
 * The change log, the Cacti log summary and the edit-form messages.
 *
 *  - suspending and resuming acknowledgment are written to the change log;
 *  - a notified restoral (what Hi / Low and Time Based evaluation log) is
 *    summarised as a restoral in the Cacti log, not as a breach;
 *  - a save the database refuses reports an error instead of a success;
 *  - saving a template-linked threshold updates the threshold being edited
 *    even when another threshold watches the same data source.
 */

function thold_test_threshold_log_and_save_messages_loggedLines(callable $action) {
		global $config;
	
		$logfile = tempnam(sys_get_temp_dir(), 'thold-log');
	
		CactiStubs::$configOptions['thold_log_changes'] = 'on';
		CactiStubs::$configOptions['thold_log_cacti']   = 'on';
		CactiStubs::$configOptions['log_destination']   = 1;
		CactiStubs::$configOptions['log_verbosity']     = 3;
		CactiStubs::$configOptions['path_cactilog']     = $logfile;
	
		$saved  = $config;
		$config = array_merge($config ?? [], ['is_web' => false]);
	
		try {
			$action();
		} finally {
			$config = $saved;
		}
	
		$lines = [];
	
		foreach (file($logfile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
			$lines[] = substr($line, strpos($line, 'THOLD: ') + 7);
		}
	
		unlink($logfile);
	
		return $lines;

}

function thold_test_threshold_log_and_save_messages_knownThreshold() {
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_data', [
			'data_template_id'  => 3,
			'data_source_name'  => 'traffic_in',
			'local_data_id'     => 4,
			'thold_type'        => 0,
			'thold_enabled'     => 'on',
			'thold_per_enabled' => 'on',
			'thold_hi'          => 90,
			'thold_low'         => 10,
			'thold_fail_trigger'         => 1,
			'thold_warning_hi'           => '',
			'thold_warning_low'          => '',
			'thold_warning_fail_trigger' => 1,
		]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT name', 'Interface Traffic');

}

function thold_test_threshold_log_and_save_messages_postSave(array $overrides = []) {
		CactiStubs::$allowedGraphs = [7];
		CactiStubs::$requestVars   = $overrides + [
			'id'                   => '5',
			'host_id'              => '3',
			'local_data_id'        => '4',
			'local_graph_id'       => '7',
			'data_template_rrd_id' => '5',
			'thold_type'           => '0',
			'thold_hi'             => '90',
			'thold_low'            => '10',
			'name'                 => 'Traffic',
		];
	
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM graph_templates_item', [['local_graph_id' => 7]]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT local_data_id', 4);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT data_source_name', 'traffic_in');
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_local', 3);
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT local_graph_id, local_data_id', ['local_graph_id' => 7, 'local_data_id' => 4]);
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT data_template_id, data_source_name', [
			'data_template_id' => 9,
			'data_source_name' => 'traffic_in',
		]);

}

function thold_test_threshold_log_and_save_messages_messages() {
		return array_map(function ($call) {
			return [$call['params'][0], $call['params'][1]];
		}, CactiStubs::callsTo('raise_message'));

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
		thold_load_source('includes/logging.php');
		thold_load_source('includes/webapi.php');
		thold_load_source_always('includes/arrays.php');
		thold_load_constants();
	
});

beforeEach(function () {
		CactiStubs::reset();
		CactiStubs::willAlwaysReturn('api_user_realm_auth', true);
	
});

it('suspending and resuming acknowledgment are change logged', function ($changed, $expected) {
		thold_test_threshold_log_and_save_messages_knownThreshold();

		$lines = thold_test_threshold_log_and_save_messages_loggedLines(function () use ($changed) {
			plugin_thold_log_changes(5, $changed, ['id' => 5]);
		});

		expect($lines)->toHaveCount(1);
		expect($lines[0])->toStartWith($expected);
	
})->with(function () {
		return [
			'suspend' => ['suspend_acknowledge_threshold', 'Threshold Acknowledgment Suspended by User[poller] TH[5]'],
			'resume'  => ['resume_acknowledge_threshold', 'Threshold Acknowledgment Resumed by User[poller] TH[5]'],
		];
	
});

it('cacti log summary names restorals as restorals', function ($status, $expected) {
		thold_test_threshold_log_and_save_messages_knownThreshold();

		$lines = thold_test_threshold_log_and_save_messages_loggedLines(function () use ($status) {
			thold_log([
				'threshold_id' => 5,
				'type'         => 0,
				'status'       => $status,
				'current'      => '50',
			]);
		});

		// Only a restoral is mirrored to the Cacti log, so a breach status writes nothing
		if ($status === 4) {
			expect($lines)->toBe([]);
		} else {
			expect($lines)->toHaveCount(1);
			expect($lines[0])->toStartWith($expected);
		}
	
})->with(function () {
		return [
			// ST_RESTORAL, ST_NOTIFYRS and ST_NOTIFYAL; the constants load after providers run
			'restoral'          => [0, 'Threshold Restored  ID: 5'],
			'notified restoral' => [5, 'Threshold Restored  ID: 5'],
			'notified alert'    => [4, 'Threshold Breached  ID: 5'],
		];
	
});

it('a refused save is reported as an error not a success', function ($id) {
		thold_test_threshold_log_and_save_messages_postSave(['id' => $id]);
		CactiStubs::willReturn('sql_save', false);

		$return_url = null;

		expect(save_thold($return_url))->toBeFalse();

		$messages = thold_test_threshold_log_and_save_messages_messages();

		expect($messages)->toHaveCount(1);
		expect($messages[0][1])->toBe(MESSAGE_LEVEL_ERROR);

		$contactWrites = array_filter(CactiStubs::callsTo('db_execute_prepared'), function ($call) {
			return strpos($call['sql'], 'plugin_thold_threshold_contact') !== false;
		});

		expect(array_values($contactWrites))->toBe([]);
	
})->with(function () {
		return [
			'new'      => ['0'],
			'existing' => ['5'],
		];
	
});

it('template linked save updates the threshold being edited', function () {
		thold_test_threshold_log_and_save_messages_postSave(['template_enabled' => 'on']);
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT id, thold_template_id', function ($sql) {
			return strpos(preg_replace('/\s+/', ' ', $sql), 'AND id = ?') !== false
				? ['id' => 5, 'thold_template_id' => 2]
				: ['id' => 9, 'thold_template_id' => 2];
		});

		$return_url = null;

		expect(save_thold($return_url))->toEqual(5);

		$applied = [];

		foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
			if (strpos($call['sql'], 'UPDATE thold_data AS td, thold_template AS tt') !== false) {
				$applied[] = $call['params'];
			}
		}

		expect($applied)->toBe([[5, 2]]);
	
});
