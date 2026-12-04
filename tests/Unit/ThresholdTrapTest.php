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
 * The SNMP notification each threshold transition sends when traps are on
 * (#906): one per poll, with the event class, status and notification type
 * of that transition, and the fail count and duration filled into the
 * description only where the transition reports them.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

beforeEach(fn() => CactiStubs::reset());

function threshold_trap_scenario(array $overrides): ThresholdScenario {
	$scenario = ThresholdScenario::threshold($overrides)
		->alertRecipient('ops@example.org')
		->option('thold_alert_snmp', 'on')
		->option('thold_alert_snmp_warning', 'on')
		->option('thold_alert_snmp_normal', 'on')
		->option('poller_interval', 300);

	if (($overrides['thold_type'] ?? 0) == 1) {
		$scenario->referenceStatistics(100, 100, 100, 100);
	}

	return $scenario;
}

$hilow    = ['thold_hi' => 90, 'thold_warning_hi' => 80];
$time     = ['thold_type' => 2, 'time_hi' => 90, 'time_warning_hi' => 80];
$baseline = ['thold_type' => 1, 'bl_type' => 0, 'bl_pct_up' => 10, 'bl_pct_down' => 10];

it('sends one trap describing the transition', function (array $overrides, array $expected, string $description) {
	threshold_trap_scenario($overrides + ['snmp_event_description' => '<FAIL_COUNT>/<FAIL_DURATION>'])->poll();

	$traps = CactiStubs::callsTo('snmpagent_notification');

	expect($traps)->toHaveCount(1);
	expect($traps[0]['sql'])->toBe('tholdNotify');

	$varbinds = $traps[0]['params'];

	expect($varbinds)->toMatchArray($expected + ['eventDeviceIp' => '10.0.0.1']);
	expect($varbinds['eventDescription'])->toBe($description);
})->with([
	'hi / low alert' => [
		['lastread' => 95] + $hilow,
		['eventClass' => 3, 'eventStatus' => STAT_HI + 1, 'eventRealertStatus' => 1, 'eventNotificationType' => ST_NOTIFYAL + 1, 'eventFailCount' => 1],
		'1/300',
	],
	'hi / low warning' => [
		['lastread' => 85] + $hilow,
		['eventClass' => 2, 'eventSeverity' => 2, 'eventStatus' => STAT_HI + 1, 'eventRealertStatus' => 1, 'eventNotificationType' => ST_NOTIFYWA + 1, 'eventFailCount' => 1],
		'1/300',
	],
	'hi / low alert eased to warning' => [
		['lastread' => 85, 'thold_alert' => STAT_HI, 'thold_fail_count' => 5, 'thold_warning_fail_count' => 5] + $hilow,
		['eventClass' => 2, 'eventNotificationType' => ST_NOTIFYAW + 1, 'eventFailCount' => 6],
		'6/1800',
	],
	'hi / low restored from warning' => [
		['lastread' => 50, 'thold_alert' => STAT_HI, 'thold_warning_fail_count' => 2] + $hilow,
		['eventClass' => 1, 'eventSeverity' => 1, 'eventStatus' => 1, 'eventNotificationType' => ST_NOTIFYRS + 1],
		'<FAIL_COUNT>/<FAIL_DURATION>',
	],
	'hi / low restored from alert' => [
		['lastread' => 50, 'thold_alert' => STAT_HI, 'thold_fail_count' => 3] + $hilow,
		['eventClass' => 1, 'eventSeverity' => 1, 'eventStatus' => 1, 'eventNotificationType' => ST_NOTIFYRS + 1],
		'<FAIL_COUNT>/<FAIL_DURATION>',
	],
	'time based alert' => [
		['lastread' => 95] + $time,
		['eventClass' => 3, 'eventNotificationType' => ST_NOTIFYAL + 1, 'eventFailCount' => 1, 'eventFailCountTrigger' => 1],
		'1/<FAIL_DURATION>',
	],
	'time based warning' => [
		['lastread' => 85] + $time,
		['eventClass' => 2, 'eventNotificationType' => ST_NOTIFYWA + 1, 'eventFailCount' => 1, 'eventFailCountTrigger' => 1],
		'1/<FAIL_DURATION>',
	],
	'time based restored from warning' => [
		['lastread' => 50, 'thold_alert' => STAT_HI, 'time_warning_fail_trigger' => 0] + $time,
		['eventClass' => 1, 'eventSeverity' => 1, 'eventStatus' => 1, 'eventNotificationType' => ST_NOTIFYRS + 1],
		'<FAIL_COUNT>/<FAIL_DURATION>',
	],
	'time based restored from alert' => [
		['lastread' => 50, 'thold_alert' => STAT_HI, 'time_fail_trigger' => 0, 'time_warning_fail_trigger' => 5] + $time,
		['eventClass' => 1, 'eventSeverity' => 1, 'eventStatus' => 1, 'eventNotificationType' => ST_NOTIFYRS + 1],
		'<FAIL_COUNT>/<FAIL_DURATION>',
	],
	'baseline breach' => [
		['lastread' => 500] + $baseline,
		['eventClass' => 3, 'eventStatus' => STAT_HI + 1, 'eventNotificationType' => ST_NOTIFYAL + 1, 'eventFailCount' => 1],
		'1/300',
	],
	'baseline restored' => [
		['lastread' => 100, 'bl_alert' => STAT_HI, 'bl_fail_count' => 3] + $baseline,
		['eventClass' => 1, 'eventSeverity' => 1, 'eventStatus' => 1, 'eventNotificationType' => ST_NOTIFYRS + 1],
		'<FAIL_COUNT>/<FAIL_DURATION>',
	],
]);

it('reports the warning limits for a time based warning and the alert limits otherwise', function (int $lastread, float $expectedHigh) {
	threshold_trap_scenario(['thold_type' => 2, 'time_hi' => 90, 'time_warning_hi' => 80, 'lastread' => $lastread])->poll();

	$traps = CactiStubs::callsTo('snmpagent_notification');

	expect($traps[0]['params']['eventHigh'])->toEqual($expectedHigh);
})->with([
	'warning' => [85, 80.0],
	'alert'   => [95, 90.0],
]);
