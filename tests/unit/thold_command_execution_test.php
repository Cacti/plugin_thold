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
 * thold_command_execution() runs the operator's trigger command for a breach.
 *
 * The command is assembled from an admin-configured template, so the point of
 * these tests is which template is chosen for which breach direction, and that
 * the values spliced into it cannot extend the command line.
 */
beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

function cmd_exec_threshold(array $overrides = []): array {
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

function cmd_exec_device(array $overrides = []): array {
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

/**
 * The queued command, or null when nothing was queued.
 */
function cmd_exec_queued_command(): ?string {
	foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
		foreach ($call['params'] as $param) {
			if (is_string($param) && strpos($param, '"command"') !== false) {
				$decoded = json_decode($param, true);

				return $decoded['command'] ?? null;
			}
		}
	}

	return null;
}

describe('thold_command_execution()', function (): void {
	beforeEach(function (): void {
		CactiStubs::$configOptions['thold_enable_scripts']     = 'on';
		CactiStubs::$configOptions['thold_notification_queue'] = 'on';
		CactiStubs::$configOptions['base_url']                 = 'http://cacti.example.org';
	});

	$breach_directions = [
		'high'    => ['trigger_cmd_high', [true, false, false]],
		'low'     => ['trigger_cmd_low', [false, true, false]],
		'restore' => ['trigger_cmd_norm', [false, false, true]],
	];

	it('runs its own command for each breach direction', function (string $column, array $breaches): void {
		$thold  = cmd_exec_threshold([$column => '/usr/bin/alert <HOSTNAME>']);
		$device = cmd_exec_device();

		thold_command_execution($thold, $device, $breaches[0], $breaches[1], $breaches[2]);

		expect(cmd_exec_queued_command())->toBe("/usr/bin/alert '10.0.0.1'");
	})->with($breach_directions);

	it('quotes shell metacharacters in device data', function (string $column, array $breaches): void {
		$thold  = cmd_exec_threshold([$column => '/usr/bin/alert <DESCRIPTION>']);
		$device = cmd_exec_device(['description' => '; touch /tmp/pwned']);

		thold_command_execution($thold, $device, $breaches[0], $breaches[1], $breaches[2]);

		expect(cmd_exec_queued_command())->toBe("/usr/bin/alert '; touch /tmp/pwned'");
	})->with($breach_directions);

	/*
	 * thold_command_execution() resolves |pipe| tokens (thold_expand_string())
	 * and <TAG> tokens (thold_replace_threshold_tags()) through a shared
	 * deferred-placeholder map, so a device value that happens to contain the
	 * literal text of the other family's token can't be expanded a second
	 * time and break out of its own quoting.
	 */
	it('does not re-expand a device value containing a pipe token as a host token', function (): void {
		$malicious = "'; touch /tmp/pwned; echo '";
		$thold     = cmd_exec_threshold(['trigger_cmd_high' => '/usr/bin/alert <DESCRIPTION>']);
		$device    = cmd_exec_device(['description' => '|host_hostname|', 'hostname' => $malicious]);

		thold_command_execution($thold, $device, true, false, false);

		expect(cmd_exec_queued_command())->toBe('/usr/bin/alert ' . escapeshellarg('|host_hostname|'));
	});

	it('runs nothing when scripts are disabled', function (): void {
		CactiStubs::$configOptions['thold_enable_scripts'] = '';

		$thold  = cmd_exec_threshold(['trigger_cmd_high' => '/usr/bin/alert']);
		$device = cmd_exec_device();

		thold_command_execution($thold, $device, true, false, false);

		expect(cmd_exec_queued_command())->toBeNull();
	});

	it('runs nothing when the direction has no command configured', function (): void {
		$thold  = cmd_exec_threshold();
		$device = cmd_exec_device();

		thold_command_execution($thold, $device, true, false, false);

		expect(cmd_exec_queued_command())->toBeNull();
	});

	/*
	 * A high breach takes precedence, so a threshold configured for both cannot
	 * run two commands in one evaluation.
	 */
	it('gives high breach precedence over low', function (): void {
		$thold = cmd_exec_threshold([
			'trigger_cmd_high' => '/usr/bin/high',
			'trigger_cmd_low'  => '/usr/bin/low',
		]);
		$device = cmd_exec_device();

		thold_command_execution($thold, $device, true, true, false);

		expect(cmd_exec_queued_command())->toBe('/usr/bin/high');
	});

	/*
	 * With the queue off the command runs inline, and its exit status and
	 * output are logged.
	 */
	it('logs command output during inline execution', function (string $column, array $breaches): void {
		CactiStubs::$configOptions['thold_notification_queue'] = '';

		$thold  = cmd_exec_threshold([$column => '/bin/echo breach']);
		$device = cmd_exec_device();

		thold_command_execution($thold, $device, $breaches[0], $breaches[1], $breaches[2]);

		expect(cmd_exec_queued_command())->toBeNull()
			->and(CactiStubs::$log)->not->toBeEmpty();
	})->with($breach_directions);

	/*
	 * A trigger command that fails is the operator's only signal that their
	 * alerting is broken, so the exit status has to reach the log either way.
	 */
	it('logs the exit status during inline execution', function (string $command, string $level): void {
		CactiStubs::$configOptions['thold_notification_queue'] = '';

		$thold  = cmd_exec_threshold(['trigger_cmd_high' => $command]);
		$device = cmd_exec_device();

		thold_command_execution($thold, $device, true, false, false);

		expect(CactiStubs::$log[0])->toStartWith($level);
	})->with(function (): array {
		// macOS keeps true and false in /usr/bin only, and Alpine in /bin only
		$bin = is_executable('/bin/true') ? '/bin' : '/usr/bin';

		return [
			'success without output' => [$bin . '/true', 'NOTE'],
			'success with output'    => ['/bin/echo ok', 'NOTE'],
			'failure without output' => [$bin . '/false', 'WARNING'],
			'failure with output'    => ["/bin/sh -c 'echo oops; exit 1'", 'WARNING'],
		];
	});
});
