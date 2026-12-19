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
 * thold_command_execution() runs the operator's trigger command for a breach.
 *
 * The command is assembled from an admin-configured template, so the point of
 * these tests is which template is chosen for which breach direction, and that
 * the values spliced into it cannot extend the command line.
 */

function thold_test_thold_command_execution_threshold(array $overrides = []) {
		return $overrides + [
			'id'                 => 3,
			'local_data_id'      => 4,
			'local_graph_id'     => 7,
			'name'               => 'CPU',
			'name_cache'         => 'CPU',
			'data_source_name'   => 'traffic_in',
			'lastread'           => 95,
			'notes'              => '',
			'dnotes'             => '',
			'external_id'        => '',
			'thold_type'         => 0,
			'thold_hi'           => 90,
			'thold_low'          => 10,
			'thold_fail_trigger' => 3,
			'thold_template_id'  => 0,
			'trigger_cmd_high'   => '',
			'trigger_cmd_low'    => '',
			'trigger_cmd_norm'   => '',
		];

}

function thold_test_thold_command_execution_device(array $overrides = []) {
		return $overrides + [
			'id'                => 2,
			'description'       => 'router1',
			'hostname'          => '10.0.0.1',
			'location'          => 'rack 4',
			'site_id'           => 1,
			'status'            => 3,
			'status_fail_date'  => '2026-01-01 00:00:00',
			'status_rec_date'   => '2026-01-02 00:00:00',
			'status_last_error' => '',
		];

}

function thold_test_thold_command_execution_queuedCommand() {
		foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
			foreach ($call['params'] as $param) {
				if (is_string($param) && strpos($param, '"command"') !== false) {
					$decoded = json_decode($param, true);
	
					return isset($decoded['command']) ? $decoded['command'] : null;
				}
			}
		}
	
		return null;

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

beforeEach(function () {
		CactiStubs::$configOptions['thold_enable_scripts']      = 'on';
		CactiStubs::$configOptions['thold_notification_queue']  = 'on';
		CactiStubs::$configOptions['base_url']                  = 'http://cacti.example.org';
	
});

it('each breach direction runs its own command', function ($column, array $breaches) {
		$thold  = thold_test_thold_command_execution_threshold([$column => '/usr/bin/alert <HOSTNAME>']);
		$device = thold_test_thold_command_execution_device();

		thold_command_execution($thold, $device, $breaches[0], $breaches[1], $breaches[2]);

		expect(thold_test_thold_command_execution_queuedCommand())->toBe("/usr/bin/alert '10.0.0.1'");
	
})->with(function () {
		return [
			'high'    => ['trigger_cmd_high', [true, false, false]],
			'low'     => ['trigger_cmd_low', [false, true, false]],
			'restore' => ['trigger_cmd_norm', [false, false, true]],
		];
	
});

it('shell metacharacters in device data are quoted', function ($column, array $breaches) {
		$thold  = thold_test_thold_command_execution_threshold([$column => '/usr/bin/alert <DESCRIPTION>']);
		$device = thold_test_thold_command_execution_device(['description' => '; touch /tmp/pwned']);

		thold_command_execution($thold, $device, $breaches[0], $breaches[1], $breaches[2]);

		expect(thold_test_thold_command_execution_queuedCommand())->toBe("/usr/bin/alert '; touch /tmp/pwned'");
	
})->with(function () {
		return [
			'high'    => ['trigger_cmd_high', [true, false, false]],
			'low'     => ['trigger_cmd_low', [false, true, false]],
			'restore' => ['trigger_cmd_norm', [false, false, true]],
		];
	
});

it('a device value containing a pipe token is not re expanded as a host token', function () {
		$malicious = "'; touch /tmp/pwned; echo '";
		$thold     = thold_test_thold_command_execution_threshold(['trigger_cmd_high' => '/usr/bin/alert <DESCRIPTION>']);
		$device    = thold_test_thold_command_execution_device(['description' => '|host_hostname|', 'hostname' => $malicious]);

		thold_command_execution($thold, $device, true, false, false);

		expect(thold_test_thold_command_execution_queuedCommand())->toBe('/usr/bin/alert ' . escapeshellarg('|host_hostname|'));
	
});

it('nothing runs when scripts are disabled', function () {
		CactiStubs::$configOptions['thold_enable_scripts'] = '';

		$thold  = thold_test_thold_command_execution_threshold(['trigger_cmd_high' => '/usr/bin/alert']);
		$device = thold_test_thold_command_execution_device();

		thold_command_execution($thold, $device, true, false, false);

		expect(thold_test_thold_command_execution_queuedCommand())->toBeNull();
	
});

it('nothing runs when the direction has no command configured', function () {
		$thold  = thold_test_thold_command_execution_threshold();
		$device = thold_test_thold_command_execution_device();

		thold_command_execution($thold, $device, true, false, false);

		expect(thold_test_thold_command_execution_queuedCommand())->toBeNull();
	
});

it('high breach takes precedence over low', function () {
		$thold = thold_test_thold_command_execution_threshold([
			'trigger_cmd_high' => '/usr/bin/high',
			'trigger_cmd_low'  => '/usr/bin/low',
		]);
		$device = thold_test_thold_command_execution_device();

		thold_command_execution($thold, $device, true, true, false);

		expect(thold_test_thold_command_execution_queuedCommand())->toBe('/usr/bin/high');
	
});

it('inline execution logs the command output', function ($column, array $breaches) {
		CactiStubs::$configOptions['thold_notification_queue'] = '';

		$thold  = thold_test_thold_command_execution_threshold([$column => '/bin/echo breach']);
		$device = thold_test_thold_command_execution_device();

		thold_command_execution($thold, $device, $breaches[0], $breaches[1], $breaches[2]);

		expect(thold_test_thold_command_execution_queuedCommand())->toBeNull();
		expect(CactiStubs::$log)->not->toBeEmpty();
	
})->with(function () {
		return [
			'high'    => ['trigger_cmd_high', [true, false, false]],
			'low'     => ['trigger_cmd_low', [false, true, false]],
			'restore' => ['trigger_cmd_norm', [false, false, true]],
		];
	
});

it('inline execution logs the exit status', function ($command, $level) {
		CactiStubs::$configOptions['thold_notification_queue'] = '';

		$thold  = thold_test_thold_command_execution_threshold(['trigger_cmd_high' => $command]);
		$device = thold_test_thold_command_execution_device();

		thold_command_execution($thold, $device, true, false, false);

		expect(CactiStubs::$log[0])->toStartWith($level);
	
})->with(function () {
		// macOS keeps true and false in /usr/bin only, and Alpine in /bin only
		$bin = is_executable('/bin/true') ? '/bin' : '/usr/bin';
	
		return [
			'success without output' => [$bin . '/true', 'NOTE'],
			'success with output'    => ['/bin/echo ok', 'NOTE'],
			'failure without output' => [$bin . '/false', 'WARNING'],
			'failure with output'    => ["/bin/sh -c 'echo oops; exit 1'", 'WARNING'],
		];
	
});
