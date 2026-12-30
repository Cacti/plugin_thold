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


/*
 * Feature: a device that goes down, or comes back, is announced.
 *
 * After every poll thold_update_host_status() looks for devices that have
 * just reached their failure count and for devices recorded as failed that
 * are up again. It mails the people the device is set up to notify, tells
 * other plugins, can run the Device Command, and rebuilds the table of
 * failed devices. Mail goes through the notification queue in the scenarios
 * that need to read the body and the topic, and straight to the mailer
 * otherwise; no command is executed.
 */

thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');
thold_test_load(dirname(__DIR__, 2) . '/includes/polling.php');

beforeAll(function () {
	thold_test_load_always(dirname(__DIR__, 2) . '/includes/arrays.php');
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

beforeEach(function () {
	// thold_putenv() keeps its queue in a static: start each scenario from an empty one.
	CactiStubs::$configOptions['thold_notification_queue'] = 'on';
	thold_putenv('THOLD_RESET=1', true);
	CactiStubs::$configOptions = [];

	$GLOBALS['bdd_devstat_temp'] = [];
});

afterEach(function () {
	foreach (array_reverse($GLOBALS['bdd_devstat_temp'] ?? []) as $path) {
		if (is_link($path) || is_file($path)) {
			unlink($path);
		} elseif (is_dir($path)) {
			rmdir($path);
		}
	}

	$GLOBALS['bdd_devstat_temp'] = [];
});

/**
 * A harmless executable for the Device Command: it exits at once.
 *
 * @return string
 */
function bdd_devstat_command() {
	$path = sys_get_temp_dir() . '/bdd_devstat_cmd_' . uniqid('', true);

	file_put_contents($path, "#!/bin/sh\nexit 0\n");
	chmod($path, 0700);

	$GLOBALS['bdd_devstat_temp'][] = $path;

	return $path;
}

/**
 * A device that has just reached its failure count.
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function bdd_devstat_down(array $overrides = []) {
	return $overrides + [
		'id'                => 42,
		'hostname'          => 'core-rtr.example.org',
		'description'       => 'Core Router',
		'status'            => HOST_DOWN,
		'site_id'           => 0,
		'location'          => 'Rack 4',
		'notes'             => 'Primary uplink',
		'status_fail_date'  => '0000-00-00 00:00:00',
		'status_rec_date'   => '0000-00-00 00:00:00',
		'status_last_error' => 'ICMP timeout',
		'availability'      => 99.5,
		'cur_time'          => 1.5,
		'avg_time'          => 1.25,
		'total_polls'       => 10,
		'failed_polls'      => 1,
		'thold_send_email'  => '1',
		'thold_host_email'  => 0,
		'snmp_sysName'      => '',
		'snmp_sysLocation'  => '',
		'snmp_sysContact'   => '',
	];
}

/**
 * A device that is reachable again, with no SNMP.
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function bdd_devstat_up(array $overrides = []) {
	return $overrides + [
		'id'                => 42,
		'hostname'          => 'core-rtr.example.org',
		'description'       => 'Core Router',
		'status'            => HOST_UP,
		'snmp_community'    => '',
		'snmp_username'     => '',
		'snmp_version'      => 0,
		'site_id'           => 0,
		'location'          => 'Rack 4',
		'notes'             => 'Primary uplink',
		'status_fail_date'  => '0000-00-00 00:00:00',
		'status_rec_date'   => '0000-00-00 00:00:00',
		'status_last_error' => '',
		'availability'      => 100,
		'total_polls'       => 20,
		'failed_polls'      => 2,
		'cur_time'          => 0.5,
		'avg_time'          => 0.75,
		'thold_send_email'  => '1',
		'thold_host_email'  => 0,
	];
}

/**
 * Run one host status pass.
 *
 * @param array<string, mixed> $setup  down: devices newly down; failed: rows of
 *                                     plugin_thold_host_failed; device: the row
 *                                     the failed row's device now has; rebuild:
 *                                     devices that are not up when the table is
 *                                     rebuilt; site: name of the site; list:
 *                                     addresses of the notification list;
 *                                     options: Cacti settings; poller: poller id.
 *
 * @return string What the pass printed.
 */
function bdd_devstat_run(array $setup = []) {
	global $config;

	$setup += ['down' => [], 'failed' => [], 'device' => [], 'rebuild' => [], 'site' => false, 'list' => '', 'options' => [], 'poller' => 1];

	CactiStubs::$configOptions = $setup['options'] + ['alert_deadnotify' => 'on', 'alert_email' => 'ops@example.org'];

	// The rebuild query also mentions status_event_count, so it is registered first.
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT id, status, hostname', $setup['rebuild']);
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'availability_method', $setup['down']);
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM plugin_thold_host_failed', $setup['failed']);
	CactiStubs::willReturnFor('db_fetch_assoc', 'FROM plugin_thold_host_failed', $setup['failed']);
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM host WHERE id', $setup['device']);
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM sites', $setup['site']);
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT emails', $setup['list']);

	$savedPoller = $config['poller_id'] ?? null;

	$config['poller_id'] = $setup['poller'];

	ob_start();

	try {
		thold_update_host_status();
	} finally {
		$output = (string) ob_get_clean();

		if ($savedPoller === null) {
			unset($config['poller_id']);
		} else {
			$config['poller_id'] = $savedPoller;
		}
	}

	return $output;
}

/**
 * Put every device into a maintenance window.
 *
 * @return void
 */
function bdd_devstat_maintenance() {
	CactiStubs::willAlwaysReturn('api_plugin_is_enabled', true);
	CactiStubs::willAlwaysReturn('plugin_maint_check_cacti_host', true);

	// A throwaway Cacti root: plugins/thold is this tree, plugins/maint an empty file.
	$root = sys_get_temp_dir() . '/bdd_devstat_root_' . uniqid('', true);

	mkdir($root);
	mkdir($root . '/plugins');
	mkdir($root . '/plugins/maint');
	touch($root . '/plugins/maint/functions.php');
	symlink(dirname(__DIR__, 2), $root . '/plugins/thold');

	array_push($GLOBALS['bdd_devstat_temp'], $root, $root . '/plugins', $root . '/plugins/maint', $root . '/plugins/maint/functions.php', $root . '/plugins/thold');

	$GLOBALS['config']['base_path'] = $root;
}

/**
 * The rows the pass wrote to the notification queue.
 *
 * @return array<int, array{topic: string, list: int, host_id: int, data: array<string, mixed>}>
 */
function bdd_devstat_queued() {
	$rows = [];

	foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
		if (strpos($call['sql'], 'INSERT INTO notification_queue') !== false) {
			$rows[] = [
				'topic'   => $call['params'][0],
				'list'    => $call['params'][1],
				'host_id' => $call['params'][4],
				'data'    => json_decode($call['params'][7], true),
			];
		}
	}

	return $rows;
}

/**
 * The data handed to a plugin hook, or null when the hook never ran.
 *
 * @param string $hook
 *
 * @return array<string, mixed>|null
 */
function bdd_devstat_hook($hook) {
	foreach (CactiStubs::callsTo('api_plugin_hook_function') as $call) {
		if ($call['sql'] === $hook) {
			return $call['params'];
		}
	}

	return null;
}

/**
 * Failed-device rows deleted, by the column they were deleted on.
 *
 * @param string $column
 *
 * @return array<int, mixed>
 */
function bdd_devstat_deleted($column) {
	$values = [];

	foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
		if (preg_match('/DELETE\s+FROM plugin_thold_host_failed\s+WHERE ' . $column . ' = \?/', $call['sql'])) {
			$values[] = $call['params'][0];
		}
	}

	return $values;
}

/**
 * The INSERT that rebuilds the table of failed devices, or null.
 *
 * @return string|null
 */
function bdd_devstat_rebuilt() {
	foreach (CactiStubs::callsTo('db_execute') as $call) {
		if (strpos($call['sql'], 'INSERT INTO plugin_thold_host_failed') !== false) {
			return preg_replace('/\s+/', ' ', $call['sql']);
		}
	}

	return null;
}

/**
 * Whether a log line starting with $prefix and containing $text was written.
 *
 * @param string $text
 *
 * @return bool
 */
function bdd_devstat_logged($text) {
	foreach (CactiStubs::$log as $line) {
		if (strpos($line, $text) !== false) {
			return true;
		}
	}

	return false;
}

describe('Feature: a device that is down is announced', function () {
	test('nothing is checked or sent while device notifications are off', function () {
		// Given device down notifications are switched off and a device is down
		// When the host status pass runs
		bdd_devstat_run(['options' => ['alert_deadnotify' => ''], 'down' => [bdd_devstat_down()]]);

		// Then the pass returns at once: no query, no mail, no log line
		expect(CactiStubs::$calls)->toBe([])
			->and(CactiStubs::$mail)->toBe([])
			->and(CactiStubs::$log)->toBe([]);
	});

	test('a device down at its failure count is mailed to the alert address with the default subject', function () {
		// Given device notifications are on and a device has just reached its failure count
		// When the host status pass runs
		bdd_devstat_run(['down' => [bdd_devstat_down()]]);

		// Then the alert address receives one mail naming the device
		expect(CactiStubs::$mail)->toHaveCount(1)
			->and(CactiStubs::$mail[0]['to'])->toBe('ops@example.org')
			->and(CactiStubs::$mail[0]['subject'])->toBe('Devices Error: Core Router (core-rtr.example.org) is DOWN')
			->and(bdd_devstat_logged('WARNING: Device[42] Hostname[core-rtr.example.org] is down!'))->toBeTrue();
	});

	test('the default down message fills in the description, hostname, site, location, reason and notes', function () {
		// Given a down device that belongs to a site
		// When the host status pass runs with queued mail
		bdd_devstat_run(['options' => ['thold_notification_queue' => 'on'], 'site' => 'Berlin', 'down' => [bdd_devstat_down()]]);

		// Then the queued message carries every tag filled in
		$queued = bdd_devstat_queued();
		$body   = $queued[0]['data']['body'];

		expect($queued)->toHaveCount(1)
			->and($body)->toContain('System Error : Core Router (core-rtr.example.org) is DOWN<br>')
			->and($body)->toContain('Site: Berlin<br>Location: Rack 4<br>Reason: ICMP timeout<br>')
			->and($body)->toContain('NOTE: Primary uplink')
			->and($body)->not->toContain('<DESCRIPTION>')
			->and($body)->not->toContain('<MESSAGE>');
	});

	test('a custom down subject is expanded and stripped of markup, and a device without a site is Unspecified', function () {
		// Given a custom down subject using several tags and a down device with no site
		$options = ['thold_down_subject' => '<b>[<DOWN/UP>]</b> <DESCRIPTION> at <SITE> / <LOCATION>'];

		// When the host status pass runs
		bdd_devstat_run(['options' => $options, 'down' => [bdd_devstat_down()]]);

		// Then the subject is the expanded template without the markup
		expect(CactiStubs::$mail[0]['subject'])->toBe('[DOWN] Core Router at Unspecified / Rack 4');
	});

	test('a device set to send no email is only noted in the log', function () {
		// Given a down device whose notification setting is disabled
		// When the host status pass runs
		bdd_devstat_run(['down' => [bdd_devstat_down(['thold_send_email' => '0'])]]);

		// Then no mail is sent and the log says why
		expect(CactiStubs::$mail)->toBe([])
			->and(bdd_devstat_logged("NOTE: Device[42] Hostname[core-rtr.example.org] did not send a Device down email for 'Core Router', disabled per Device setting!"))->toBeTrue();
	});

	test('a device set to its own list mails only the notification list', function () {
		// Given a down device set to use its device list only
		// When the host status pass runs
		bdd_devstat_run(['list' => 'noc@example.org', 'down' => [bdd_devstat_down(['thold_send_email' => '2', 'thold_host_email' => 5])]]);

		// Then the notification list is mailed and the alert address is not
		expect(CactiStubs::$mail)->toHaveCount(1)
			->and(CactiStubs::$mail[0]['to'])->toBe('noc@example.org');
	});

	test('a device set to global and device lists mails both', function () {
		// Given a down device set to use the global address and its device list
		// When the host status pass runs
		bdd_devstat_run(['list' => 'noc@example.org', 'down' => [bdd_devstat_down(['thold_send_email' => '3', 'thold_host_email' => 5])]]);

		// Then one mail goes to the alert address and the list together
		expect(CactiStubs::$mail)->toHaveCount(1)
			->and(CactiStubs::$mail[0]['to'])->toBe('ops@example.org,noc@example.org');
	});

	test('a device with sending enabled but no address logs that it can not send', function () {
		// Given no alert address is configured and the device sends to the global list
		// When the host status pass runs
		bdd_devstat_run(['options' => ['alert_email' => ''], 'down' => [bdd_devstat_down()]]);

		// Then nothing is mailed and the log warns about the missing Alert Email
		expect(CactiStubs::$mail)->toBe([])
			->and(bdd_devstat_logged("WARNING: Device[42] Hostname[core-rtr.example.org] can not send a Device down email for 'Core Router' since the 'Alert Email' setting is not set for Device!"))->toBeTrue();
	});

	test('a device in a maintenance window that goes down is only logged', function () {
		// Given the device is in a maintenance window
		bdd_devstat_maintenance();

		// When the host status pass runs
		bdd_devstat_run(['down' => [bdd_devstat_down()]]);

		// Then there is no mail and no hook, only a log line
		expect(CactiStubs::$mail)->toBe([])
			->and(bdd_devstat_hook('thold_device_down'))->toBeNull()
			->and(bdd_devstat_logged('WARNING: Device[42] Hostname[core-rtr.example.org] is DOWN. Only logging, maint device'))->toBeTrue();
	});

	test('a device that goes down in a maintenance window is announced when the window ends', function (int $storage) {
		// Given a device that is still down, whose notice was withheld in an earlier poll
		$failed = [['id' => 5, 'poller_id' => 1, 'host_id' => 42, 'withheld' => 'on']];

		// When the host status pass runs after the window
		bdd_devstat_run(['failed' => $failed, 'device' => bdd_devstat_down(), 'down' => [bdd_devstat_down()], 'rebuild' => [bdd_devstat_down()], 'options' => ['remote_storage_method' => $storage]]);

		// Then the lookup includes that device whatever its count is, the notice is mailed and the record no longer withholds one
		$lookup = array_values(array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), fn ($call) => strpos($call['sql'], 'availability_method') !== false))[0];

		expect($lookup['sql'])->toContain('status_event_count > IF(')->toContain('AND id IN (42)')
			->and(substr_count($lookup['sql'], '?'))->toBe(count($lookup['params']))
			->and(CactiStubs::$mail)->toHaveCount(1)
			->and(bdd_devstat_rebuilt())->toEndWith('(poller_id, host_id, withheld) VALUES (1, 42, "")');
	})->with([0, 1]);

	test('a notice that is withheld is kept until the window ends and logged once', function (array $failed, bool $logged) {
		// Given a down device in a maintenance window
		bdd_devstat_maintenance();

		// When the host status pass runs
		bdd_devstat_run(['failed' => $failed, 'device' => bdd_devstat_down(), 'down' => [bdd_devstat_down()], 'rebuild' => [bdd_devstat_down()]]);

		// Then it is recorded, and only the first poll logs it
		expect(CactiStubs::$mail)->toBe([])
			->and(bdd_devstat_rebuilt())->toEndWith('VALUES (1, 42, "on")')
			->and(bdd_devstat_logged('is DOWN. Only logging, maint device'))->toBe($logged);
	})->with([
		'in the first poll' => [[], true],
		'in a later poll'   => [[['id' => 5, 'poller_id' => 1, 'host_id' => 42, 'withheld' => 'on']], false],
	]);

	test('the recovery of a device whose notice was withheld is announced', function () {
		$failed = [['id' => 5, 'poller_id' => 1, 'host_id' => 42, 'withheld' => 'on']];

		bdd_devstat_run(['failed' => $failed, 'device' => bdd_devstat_up()]);

		// An earlier DOWN notice may have been sent before the window
		expect(CactiStubs::$mail)->toHaveCount(1);
	});

	test('without the column of a later upgrade the table is rebuilt as before', function () {
		CactiStubs::willAlwaysReturn('db_column_exists', false);

		bdd_devstat_run(['down' => [bdd_devstat_down()], 'rebuild' => [bdd_devstat_down()]]);

		expect(bdd_devstat_rebuilt())->toEndWith('(poller_id, host_id) VALUES (1, 42)');
	});

	test('plugins are given the subject, message and addresses of a down device', function () {
		// Given a down device
		// When the host status pass runs
		bdd_devstat_run(['down' => [bdd_devstat_down()]]);

		// Then the device_down hook receives the device, its subject, the message and the email address
		$hook = bdd_devstat_hook('thold_device_down');

		expect($hook)->not->toBeNull()
			->and($hook['device']['id'])->toBe(42)
			->and($hook['subject'])->toBe('Devices Error: Core Router (core-rtr.example.org) is DOWN')
			->and($hook['message'])->toContain('Reason: ICMP timeout')
			->and($hook['email'])->toBe('ops@example.org');
	});

	test('the Device Command of a down device is queued with the device in its environment', function () {
		// Given a Device Command that exists and the notification queue is on
		$command = bdd_devstat_command();
		$options = ['thold_notification_queue' => 'on', 'thold_device_command' => $command];

		// When the host status pass runs
		bdd_devstat_run(['options' => $options, 'down' => [bdd_devstat_down()]]);

		// Then the command is queued, not run, with the device's details as its environment
		$commands = array_values(array_filter(bdd_devstat_queued(), fn ($row) => $row['topic'] === 'thold_dhost_cmd'));

		expect($commands)->toHaveCount(1)
			->and($commands[0]['data']['command'])->toBe($command)
			->and($commands[0]['host_id'])->toBe(42)
			->and($commands[0]['data']['environment'])->toContain('THOLD_HOSTNAME=core-rtr.example.org')
			->and($commands[0]['data']['environment'])->toContain('THOLD_DOWNUP=DOWN')
			->and($commands[0]['data']['environment'])->toContain('THOLD_MESSAGE=ICMP timeout');
	});

	test('each down device queues a command environment holding only its own details', function () {
		// Given a Device Command and two devices that are down in the same pass

		$options = ['thold_notification_queue' => 'on', 'thold_device_command' => bdd_devstat_command()];
		$devices = [bdd_devstat_down(['thold_send_email' => '0']), bdd_devstat_down(['id' => 43, 'hostname' => 'edge-rtr.example.org', 'thold_send_email' => '0'])];

		// When the host status pass runs
		bdd_devstat_run(['options' => $options, 'down' => $devices]);

		// Then the second queued command's environment names only the second device
		$commands = array_values(array_filter(bdd_devstat_queued(), fn ($row) => $row['topic'] === 'thold_dhost_cmd'));
		$hostnames = array_values(array_filter($commands[1]['data']['environment'], fn ($pair) => strpos($pair, 'THOLD_HOSTNAME=') === 0));

		expect($commands)->toHaveCount(2)
			->and($hostnames)->toBe(['THOLD_HOSTNAME=edge-rtr.example.org']);
	});

	test('a Device Command that does not exist is reported and not queued', function () {
		// Given a Device Command that is not on the system
		$options = ['thold_notification_queue' => 'on', 'thold_device_command' => '/nonexistent/thold-device-down'];

		// When the host status pass runs
		bdd_devstat_run(['options' => $options, 'down' => [bdd_devstat_down(['thold_send_email' => '0'])]]);

		// Then the log warns that it is not found or not executable and nothing is queued
		expect(bdd_devstat_logged('WARNING: Device Down Command for Device[42] Command[/nonexistent/thold-device-down] Is either Not found or Not executable!'))->toBeTrue()
			->and(bdd_devstat_queued())->toBe([]);
	});
});

describe('Feature: a device that is up again is announced', function () {
	test('a recovering device is mailed with the recovery topic and its failed row is deleted', function () {
		// Given a failed device that is up again, with queued mail
		$setup = [
			'options' => ['thold_notification_queue' => 'on'],
			'failed'  => [['id' => 5, 'poller_id' => 1, 'host_id' => 42]],
			'device'  => bdd_devstat_up(),
		];

		// When the host status pass runs
		bdd_devstat_run($setup);

		// Then a recovery mail is queued for the alert address and the row is deleted by its id
		$queued = bdd_devstat_queued();

		expect($queued)->toHaveCount(1)
			->and($queued[0]['topic'])->toBe('thold_uhost_mail')
			->and($queued[0]['data']['to'])->toBe('ops@example.org')
			->and($queued[0]['data']['subject'])->toBe('Devices Notice: Core Router (core-rtr.example.org) returned from DOWN state')
			->and(bdd_devstat_deleted('id'))->toBe([5]);
	});

	test('a custom up subject is expanded with the downtime of the device', function () {
		// Given a custom up subject and a device that failed three hours and two minutes ago
		$failedAt = date('Y-m-d H:i:s', time() - (3 * 3600) - 120);
		$setup    = [
			'options' => ['thold_up_subject' => '<DOWN/UP>: <HOSTNAME> was down <DOWNTIME>'],
			'failed'  => [['id' => 5, 'poller_id' => 1, 'host_id' => 42]],
			'device'  => bdd_devstat_up(['status_fail_date' => $failedAt]),
		];

		// When the host status pass runs
		bdd_devstat_run($setup);

		// Then the subject names the host and how long it was down
		expect(CactiStubs::$mail)->toHaveCount(1)
			->and(CactiStubs::$mail[0]['subject'])->toMatch('/^UP: core-rtr\.example\.org was down 3h 2m \d+s$/');
	});

	test('a device that no longer exists has its failed row removed and nobody is mailed', function () {
		// Given a failed row whose device has been deleted
		$setup = ['failed' => [['id' => 5, 'poller_id' => 1, 'host_id' => 77]], 'device' => []];

		// When the host status pass runs
		bdd_devstat_run($setup);

		// Then the row is deleted by the device id and no mail is sent
		expect(bdd_devstat_deleted('host_id'))->toBe([77])
			->and(CactiStubs::$mail)->toBe([])
			->and(bdd_devstat_hook('thold_device_recovering'))->toBeNull();
	});

	test('plugins are given the subject, message and addresses of a recovering device', function () {
		// Given a failed device that is up again
		$setup = ['failed' => [['id' => 5, 'poller_id' => 1, 'host_id' => 42]], 'device' => bdd_devstat_up()];

		// When the host status pass runs
		bdd_devstat_run($setup);

		// Then the device_recovering hook receives the device, its subject, the message and the address
		$hook = bdd_devstat_hook('thold_device_recovering');

		expect($hook)->not->toBeNull()
			->and($hook['device']['id'])->toBe(42)
			->and($hook['subject'])->toBe('Devices Notice: Core Router (core-rtr.example.org) returned from DOWN state')
			->and($hook['message'])->toContain('status: UP')
			->and($hook['email'])->toBe('ops@example.org');
	});
});

describe('Feature: the table of failed devices follows the poll', function () {
	test('every device that is down when the pass ends is recorded as failed', function () {
		// Given two devices are down when the table is rebuilt
		$rebuild = [
			['id' => 42, 'status' => HOST_DOWN, 'hostname' => 'core-rtr'],
			['id' => 43, 'status' => HOST_DOWN, 'hostname' => 'edge-rtr'],
		];

		// When the host status pass runs
		bdd_devstat_run(['rebuild' => $rebuild]);

		// Then the table is emptied and refilled with both
		$truncated = array_filter(CactiStubs::callsTo('db_execute'), fn ($call) => strpos($call['sql'], 'TRUNCATE plugin_thold_host_failed') !== false);

		expect($truncated)->toHaveCount(1)
			->and(bdd_devstat_rebuilt())->toContain('VALUES (1, 42, ""), (1, 43, "")');
	});

	test('a recovering device is recorded only when it was already failed', function () {
		// Given device 43 is recovering and was failed earlier, device 44 is recovering and was not
		$rebuild = [
			['id' => 43, 'status' => HOST_RECOVERING, 'hostname' => 'edge-rtr'],
			['id' => 44, 'status' => HOST_RECOVERING, 'hostname' => 'new-rtr'],
		];
		$setup = ['failed' => [['id' => 9, 'poller_id' => 1, 'host_id' => 43]], 'rebuild' => $rebuild, 'device' => bdd_devstat_up(['id' => 43, 'status' => HOST_RECOVERING])];

		// When the host status pass runs
		bdd_devstat_run($setup);

		// Then only device 43 is written back
		expect(bdd_devstat_rebuilt())->toContain('VALUES (1, 43, "")')
			->and(bdd_devstat_rebuilt())->not->toContain('44');
	});

	test('with remote storage a poller reads and rewrites only its own rows', function () {
		// Given remote storage is on and this is poller 3
		$setup = [
			'poller'  => 3,
			'options' => ['remote_storage_method' => 1],
			'rebuild' => [['id' => 42, 'status' => HOST_DOWN, 'hostname' => 'core-rtr']],
		];

		// When the host status pass runs
		bdd_devstat_run($setup);

		// Then each lookup is scoped to poller 3, the delete clears only its rows and the insert carries its id
		$scoped = array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), fn ($call) => in_array(3, $call['params'], true));

		expect($scoped)->toHaveCount(3)
			->and(bdd_devstat_deleted('poller_id'))->toBe([3])
			->and(bdd_devstat_rebuilt())->toContain('VALUES (3, 42, "")');
	});
});
