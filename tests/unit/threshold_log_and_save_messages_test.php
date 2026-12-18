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

function threshold_log_and_save_messages_loggedLines(callable $action) {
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

function threshold_log_and_save_messages_knownThreshold() {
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

function threshold_log_and_save_messages_acknowledgmentActions() : array {
	return [
		'suspend' => ['suspend_acknowledge_threshold', 'Threshold Acknowledgment Suspended by User[poller] TH[5]'],
		'resume'  => ['resume_acknowledge_threshold', 'Threshold Acknowledgment Resumed by User[poller] TH[5]'],
	];
}

function threshold_log_and_save_messages_summarisedStatuses() : array {
	return [
		// ST_RESTORAL, ST_NOTIFYRS and ST_NOTIFYAL; the constants load after providers run
		'restoral'          => [0, 'Threshold Restored  ID: 5'],
		'notified restoral' => [5, 'Threshold Restored  ID: 5'],
		'notified alert'    => [4, 'Threshold Breached  ID: 5'],
	];
}

function threshold_log_and_save_messages_postSave(array $overrides = []) {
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

function threshold_log_and_save_messages_messages() {
	return array_map(function ($call) {
		return [$call['params'][0], $call['params'][1]];
	}, CactiStubs::callsTo('raise_message'));
}

function threshold_log_and_save_messages_newAndExisting() : array {
	return [
		'new'      => ['0'],
		'existing' => ['5'],
	];
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
	TestCase::loadPluginSource('includes/logging.php');
	TestCase::loadPluginSource('includes/webapi.php');
	TestCase::loadPluginSourceAlways('includes/arrays.php');
	TestCase::loadPluginConstants();
});

beforeEach(function (): void {
	CactiStubs::reset();
	CactiStubs::willAlwaysReturn('api_user_realm_auth', true);
});

test('suspending and resuming acknowledgment are change logged', function ($changed, $expected): void {
	threshold_log_and_save_messages_knownThreshold();

	$lines = threshold_log_and_save_messages_loggedLines(function () use ($changed) {
		plugin_thold_log_changes(5, $changed, ['id' => 5]);
	});

	$this->assertCount(1, $lines);
	$this->assertStringStartsWith($expected, $lines[0]);
})->with(threshold_log_and_save_messages_acknowledgmentActions());

test('cacti log summary names restorals as restorals', function ($status, $expected): void {
	threshold_log_and_save_messages_knownThreshold();

	$lines = threshold_log_and_save_messages_loggedLines(function () use ($status) {
		thold_log([
			'threshold_id' => 5,
			'type'         => 0,
			'status'       => $status,
			'current'      => '50',
		]);
	});

	// Only a restoral is mirrored to the Cacti log, so a breach status writes nothing
	if ($status === 4) {
		$this->assertSame([], $lines);
	} else {
		$this->assertCount(1, $lines);
		$this->assertStringStartsWith($expected, $lines[0]);
	}
})->with(threshold_log_and_save_messages_summarisedStatuses());

test('arefused save is reported as an error not asuccess', function ($id): void {
	threshold_log_and_save_messages_postSave(['id' => $id]);
	CactiStubs::willReturn('sql_save', false);

	$return_url = null;

	$this->assertFalse(save_thold($return_url));

	$messages = threshold_log_and_save_messages_messages();

	$this->assertCount(1, $messages);
	$this->assertSame(MESSAGE_LEVEL_ERROR, $messages[0][1]);

	$contactWrites = array_filter(CactiStubs::callsTo('db_execute_prepared'), function ($call) {
		return strpos($call['sql'], 'plugin_thold_threshold_contact') !== false;
	});

	$this->assertSame([], array_values($contactWrites), 'A refused save must not rewrite any threshold contacts.');
})->with(threshold_log_and_save_messages_newAndExisting());

test('template linked save updates the threshold being edited', function (): void {
	threshold_log_and_save_messages_postSave(['template_enabled' => 'on']);
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT id, thold_template_id', function ($sql) {
		return strpos(preg_replace('/\s+/', ' ', $sql), 'AND id = ?') !== false
			? ['id' => 5, 'thold_template_id' => 2]
			: ['id' => 9, 'thold_template_id' => 2];
	});

	$return_url = null;

	$this->assertEquals(5, save_thold($return_url));

	$applied = [];

	foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
		if (strpos($call['sql'], 'UPDATE thold_data AS td, thold_template AS tt') !== false) {
			$applied[] = $call['params'];
		}
	}

	$this->assertSame([[5, 2]], $applied);
});
