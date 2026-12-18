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
 * The checks thold_check_threshold() runs before handing a threshold to the
 * evaluator for its type (#906).
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

beforeEach(function () {
	CactiStubs::reset();
});

it('reports why a threshold is skipped, in order', function () {
	$row = ['lastread' => 50, 'exempt' => ''];

	expect(thold_evaluation_skip_reason($row, 'Tuesday'))->toBeNull();

	expect(thold_evaluation_skip_reason(['lastread' => 'U'] + $row, 'Tuesday'))->toBe('Threshold checking skipped, the current value is not numeric');

	expect(thold_evaluation_skip_reason(['exempt' => 'on'] + $row, 'Sunday'))->toBe('Threshold checking is disabled by global weekend exemption');
	expect(thold_evaluation_skip_reason(['exempt' => 'on'] + $row, 'Monday'))->toBeNull();

	CactiStubs::$configOptions['alert_exempt'] = 'on';
	expect(thold_evaluation_skip_reason($row, 'Saturday'))->toBe('Threshold checking is disabled by global weekend exemption');

	CactiStubs::$configOptions['thold_disable_all'] = 'on';
	expect(thold_evaluation_skip_reason(['lastread' => 'U'] + $row, 'Saturday'))->toBe('Threshold checking is disabled globally');
});

it('builds a stand-in device during polling and refuses a device that is not up', function () {
	$polling = thold_evaluation_device(['id' => 5, 'host_id' => 0, 'snmp_engine_id' => 'e1', 'description' => 'd', 'hostname' => 'h']);

	expect($polling)->toBe(['id' => 0, 'snmp_engine_id' => 'e1', 'description' => 'd', 'hostname' => 'h', 'thold_id' => 5]);

	CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM host', ['id' => 2, 'status' => 1, 'snmp_engine_id' => '']);

	expect(thold_evaluation_device(['id' => 5, 'host_id' => 2]))->toBeNull();
});

it('reuses joined host status and metadata without a host lookup', function () {
	$columns = [
		'status'                 => 3,
		'hostname'               => 'router.example',
		'description'            => 'Core router',
		'site_id'                => 7,
		'location'               => 'Exchange',
		'snmp_engine_id'         => 'engine',
		'availability_method'    => 2,
		'status_event_count'     => 1,
		'status_fail_date'       => '2026-01-02 03:04:05',
		'status_rec_date'        => '2026-01-02 04:05:06',
		'status_last_error'      => 'Timeout',
		'total_polls'            => 900,
		'snmp_sysUpTimeInstance' => 123456,
	];

	$host = thold_evaluation_device(['id' => 5, 'host_id' => 2, 'dnotes' => 'Rack 4'] + $columns);

	$expected = $columns + ['id' => 2, 'notes' => 'Rack 4', 'thold_id' => 5];

	ksort($host);
	ksort($expected);

	expect($host)->toBe($expected)
		->and(CactiStubs::callsTo('db_fetch_row_prepared'))->toBe([]);
});

it('refuses a joined host that is not up without a host lookup', function () {
	expect(thold_evaluation_device(['id' => 5, 'host_id' => 2, 'status' => 1]))->toBeNull()
		->and(CactiStubs::callsTo('db_fetch_row_prepared'))->toBe([]);
});

it('does not evaluate a threshold whose device no longer exists (#979)', function () {
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM host', false);

	expect(thold_evaluation_device(['id' => 5, 'host_id' => 2]))->toBeNull();
});

it('does not evaluate a breaching threshold on a device that is down', function () {
	$scenario = ThresholdScenario::threshold(['thold_hi' => '10', 'lastread' => 50]);

	// Replace the up device the scenario programs by default
	CactiStubs::$matchedReturns['db_fetch_row_prepared'] = [];
	$scenario->device(['status' => 1]);

	$scenario->poll();

	expect(CactiStubs::callsTo('db_execute_prepared'))->toBe([])
		->and(CactiStubs::callsTo('thold_mail'))->toBe([]);
});

it('evaluates the same breaching threshold when the device is up', function () {
	// Guards the test above: with the default up device the breach is recorded
	ThresholdScenario::threshold(['thold_hi' => '10', 'lastread' => 50])->poll();

	expect(CactiStubs::callsTo('db_execute_prepared'))->not->toBe([]);
});
