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

/*
 * The actions every threshold type shares when it changes state (#906): the
 * log row, the thold_action hook, the SNMP notification varbinds, and the
 * fields read back from a queued notification.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

beforeEach(fn() => CactiStubs::reset());

function shared_actions_thold(): array {
	return ['id' => 7, 'host_id' => 3, 'local_graph_id' => 11, 'lastread' => 42];
}

function shared_actions_log_rows(): array {
	return array_values(array_filter(CactiStubs::callsTo('sql_save'), fn($call) => $call['sql'] === 'plugin_thold_log'));
}

it('logs a transition with the threshold and the reading', function () {
	thold_record_transition(shared_actions_thold(), 2, 90, ST_NOTIFYAL, 'High CPU', false, 'ops@example.com', 'audit@example.com');

	$row = shared_actions_log_rows()[0]['params'];

	expect($row)->toMatchArray([
		'type'            => 2,
		'host_id'         => 3,
		'local_graph_id'  => 11,
		'threshold_id'    => 7,
		'threshold_value' => 90,
		'current'         => 42,
		'status'          => ST_NOTIFYAL,
		'description'     => 'High CPU',
	]);
});

it('notes in the log that a device in maintenance was only logged', function () {
	thold_record_transition(shared_actions_thold(), 0, '', ST_NOTIFYRS, 'Restored', true, '', '');

	expect(shared_actions_log_rows()[0]['params']['description'])->toBe('Restored. Only logging, maint device');
});

it('passes the action class, re-alert flag and breach flags to the thold_action hook', function () {
	$breach = ['breach_up' => true, 'breach_down' => false, 'warning_breach_up' => true, 'warning_breach_down' => false];

	thold_fire_action('alert', shared_actions_thold(), 'High CPU', ['id' => 3], $breach, true);

	$call = CactiStubs::callsTo('api_plugin_hook_function')[0];

	expect($call['sql'])->toBe('thold_action');
	expect(array_keys($call['params']))->toBe([
		'class', 'thold_data', 'subject', 'repeat_alert', 'host_data',
		'breach_up', 'breach_down', 'warning_breach_up', 'warning_breach_down',
	]);
	expect($call['params']['class'])->toBe('alert');
	expect($call['params']['repeat_alert'])->toBeTrue();
	expect($call['params']['host_data'])->toBe(['id' => 3]);
});

it('leaves the re-alert flag out of a restoral action', function () {
	thold_fire_action('blnormal', shared_actions_thold(), 'Restored', ['id' => 3]);

	$params = CactiStubs::callsTo('api_plugin_hook_function')[0]['params'];

	expect(array_keys($params))->toBe(['class', 'thold_data', 'subject', 'host_data']);
});

it('fills the fail count and duration into the trap description', function () {
	$varbinds = thold_threshold_trap_varbinds(
		['eventDescription' => 'Failed <FAIL_COUNT> times for <FAIL_DURATION>s on <HOSTIP>', 'eventClass' => 0],
		['eventClass' => 3, 'eventFailCount' => 4, 'eventFailDuration' => 1200],
		'192.0.2.10'
	);

	expect($varbinds['eventClass'])->toBe(3);
	expect($varbinds['eventDeviceIp'])->toBe('192.0.2.10');
	expect($varbinds['eventDescription'])->toBe('Failed 4 times for 1200s on <HOSTIP>');
});

it('fills only the fail count when the event reports no duration', function () {
	$varbinds = thold_threshold_trap_varbinds(
		['eventDescription' => '<FAIL_COUNT> breaches in <FAIL_DURATION>'],
		['eventFailCount' => 5],
		'192.0.2.10'
	);

	expect($varbinds['eventDescription'])->toBe('5 breaches in <FAIL_DURATION>');
});

it('leaves the trap description alone for a restoral', function () {
	$varbinds = thold_threshold_trap_varbinds(
		['eventDescription' => 'Restored after <FAIL_COUNT>'],
		['eventClass' => 1, 'eventStatus' => 1],
		'192.0.2.10'
	);

	expect($varbinds['eventDescription'])->toBe('Restored after <FAIL_COUNT>');
});

it('reads queued notification fields, with an empty string for any that are missing or null', function () {
	$fields = thold_notification_fields(['to' => 'ops@example.com', 'cc' => null, 'extra' => 'x'], ['to', 'cc', 'bcc']);

	expect($fields)->toBe(['to' => 'ops@example.com', 'cc' => '', 'bcc' => '']);
	expect(thold_notification_fields(null, ['command']))->toBe(['command' => '']);
});
