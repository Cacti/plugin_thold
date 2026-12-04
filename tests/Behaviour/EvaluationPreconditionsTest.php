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
 * Feature: a threshold is only evaluated when checking is enabled, the
 * reading is usable, no weekend exemption applies and its device is up; a
 * device in a maintenance window is evaluated but only logged.
 */

uses(TestCase::class);

thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');

beforeAll(function () {
	thold_test_load_always(dirname(__DIR__, 2) . '/includes/arrays.php');
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

/**
 * A Hi / Low threshold whose reading of 95 breaches its alert limit of 90.
 *
 * @param array<string, mixed> $overrides
 *
 * @return ThresholdScenario
 */
function bdd_pre_breaching(array $overrides = []) {
	return ThresholdScenario::threshold($overrides + ['thold_hi' => 90, 'lastread' => 95])->alertRecipient('ops@example.org');
}

/**
 * Replace the device row the scenario programmed with one in this state.
 *
 * @param ThresholdScenario $scenario
 * @param int               $status
 *
 * @return ThresholdScenario
 */
function bdd_pre_device_status(ThresholdScenario $scenario, $status) {
	CactiStubs::$matchedReturns['db_fetch_row_prepared'] = array_values(array_filter(
		CactiStubs::$matchedReturns['db_fetch_row_prepared'],
		function ($entry) {
			return $entry[0] !== 'FROM host WHERE id = ?';
		}
	));

	return $scenario->device(['status' => $status]);
}

describe('Feature: global and weekend switches stop threshold checking', function () {
	test('the skip reason names the first rule that stops the check', function (array $options, array $row, $weekday, $reason) {
		// Given these global settings, threshold columns and day of the week
		CactiStubs::$configOptions = $options;

		// When the preconditions are checked
		$skip = thold_evaluation_skip_reason($row + ['lastread' => 95, 'exempt' => ''], $weekday);

		// Then the reason is the expected one, or null to go ahead
		expect($skip)->toBe($reason);
	})->with([
		'checking disabled globally'                      => [['thold_disable_all' => 'on'], [], 'Monday', 'Threshold checking is disabled globally'],
		'global disable wins over a bad reading'          => [['thold_disable_all' => 'on'], ['lastread' => 'U'], 'Monday', 'Threshold checking is disabled globally'],
		'a reading that is not a number'                  => [[], ['lastread' => 'U'], 'Monday', 'Threshold checking skipped, the current value is not numeric'],
		'an empty reading'                                => [[], ['lastread' => ''], 'Monday', 'Threshold checking skipped, the current value is not numeric'],
		'a global weekend exemption on Saturday'          => [['alert_exempt' => 'on'], [], 'Saturday', 'Threshold checking is disabled by global weekend exemption'],
		'a global weekend exemption on Sunday'            => [['alert_exempt' => 'on'], [], 'Sunday', 'Threshold checking is disabled by global weekend exemption'],
		'a global weekend exemption on a weekday'         => [['alert_exempt' => 'on'], [], 'Friday', null],
		'a threshold weekend exemption on Sunday'         => [[], ['exempt' => 'on'], 'Sunday', 'Threshold checking is disabled by global weekend exemption'],
		'a threshold weekend exemption on a weekday'      => [[], ['exempt' => 'on'], 'Wednesday', null],
		'no switch on a weekend day'                      => [[], [], 'Saturday', null],
		'a zero reading is a usable number'               => [[], ['lastread' => 0], 'Monday', null],
	]);

	test('a breach is not evaluated while checking is disabled globally', function () {
		// Given All Thresholds Disabled
		$outcome = bdd_pre_breaching()->option('thold_disable_all', 'on')->poll();

		// Then nothing is sent, logged or written
		expect($outcome->isSilent())->toBeTrue()
			->and($outcome->persistedColumns())->toBe([]);
	});
});

describe('Feature: a threshold on a device that is not up is not evaluated', function () {
	test('the device status decides whether a breach is evaluated', function ($status, $evaluated) {
		// Given the threshold's device in this state
		// When a breaching reading is polled
		$outcome = bdd_pre_device_status(bdd_pre_breaching(), $status)->poll();

		// Then only an up device produces the alert
		expect($outcome->logStatuses())->toBe($evaluated ? [ST_NOTIFYAL] : []);
	})->with([
		'up'         => [3, true],
		'down'       => [1, false],
		'recovering' => [2, false],
		'unknown'    => [0, false],
		'in error'   => [4, false],
	]);

	test('a device that is down does not restore an alerting threshold either', function () {
		// Given an alerting threshold on a device that went down
		$outcome = bdd_pre_device_status(bdd_pre_breaching(['lastread' => 50, 'thold_alert' => STAT_HI, 'thold_fail_count' => 1]), 1)->poll();

		// Then the alert is left as it was
		expect($outcome->persistedColumns())->toBe([]);
	});

	test('an unknown threshold type evaluates nothing', function () {
		// Given a threshold of a type thold does not know
		$outcome = bdd_pre_breaching(['thold_type' => 9])->poll();

		// Then nothing happens
		expect($outcome->isSilent())->toBeTrue()
			->and($outcome->persistedColumns())->toBe([]);
	});
});

describe('Feature: a device in a maintenance window is evaluated but only logged', function () {
	test('a restoral during maintenance is logged with the maintenance note and not mailed', function () {
		// Given an alerting threshold on a device inside a maintenance window
		// When the reading returns to normal
		$outcome = bdd_pre_breaching(['lastread' => 50, 'thold_alert' => STAT_HI, 'thold_fail_count' => 1])->inMaintenance()->poll();

		// Then the restoral is logged with the note, nobody is mailed and the state is cleared
		$descriptions = array_column(array_column(CactiStubs::callsTo('sql_save'), 'params'), 'description');

		expect($outcome->mailCount())->toBe(0)
			->and($outcome->logStatuses())->toBe([ST_NOTIFYRS])
			->and($descriptions[0])->toEndWith('. Only logging, maint device')
			->and($outcome->persistedAlertState())->toBe(STAT_NORMAL);
	});

	test('maintenance only applies when the maintenance plugin says the device is in a window', function () {
		// Given the maintenance plugin is not enabled
		$outcome = bdd_pre_breaching()->poll();

		// Then the breach is mailed as usual
		expect($outcome->mailCount())->toBe(1);
	});

	test('the maintenance plugin is loaded from either of its layouts', function ($root) {
		// Given the maintenance plugin installed in this layout
		// When the threshold is checked
		$in_maintenance = (function () use ($root) {
			bdd_pre_breaching()->inMaintenance(dirname(__DIR__) . '/Fixtures/' . $root);

			return thold_evaluation_in_maintenance(['host_id' => 2]);
		})();

		// Then the device is found to be in maintenance
		expect($in_maintenance)->toBeTrue()
			->and(CactiStubs::$log)->not->toContain('ERROR: cannot include maint functions');
	})->with([
		'functions at the plugin root'     => ['cacti-root'],
		'functions under includes'         => ['cacti-root-maint-includes'],
	]);

	test('a missing maintenance plugin is reported in the Cacti log', function () {
		// Given the maintenance plugin reported enabled but not installed
		bdd_pre_breaching()->inMaintenance(dirname(__DIR__) . '/Fixtures/cacti-root-no-maint');

		// When the threshold is checked
		thold_evaluation_in_maintenance(['host_id' => 2]);

		// Then the include failure is logged
		expect(CactiStubs::$log)->toContain('ERROR: cannot include maint functions');
	});
});

describe('Feature: the graph attachment and recipients are prepared once per evaluation', function () {
	test('the evaluation context attaches the graph unless text-only mail is on', function ($text_only, $graph, $attached) {
		// Given these settings and a threshold on this graph
		CactiStubs::$configOptions['thold_send_text_only'] = $text_only;
		CactiStubs::$configOptions['base_url']             = 'https://cacti.example.org/cacti';

		$context = thold_evaluation_context([
			'id' => 1, 'name' => 'x', 'name_cache' => 'CPU utilisation', 'local_graph_id' => $graph, 'local_data_id' => 4,
			'notify_warning' => 0, 'notify_alert' => 0, 'notify_extra' => '', 'notify_warning_extra' => '',
			'syslog_enabled' => '', 'syslog_priority' => 5, 'syslog_facility' => 1,
			'thold_fail_trigger' => 1, 'thold_warning_fail_trigger' => 1, 'thold_alert' => 0, 'lastread' => 95, 'host_id' => 2,
		]);

		// Then the attachment points at the graph image or is absent
		expect($context['file_array'] === [] ? null : $context['file_array']['file'])->toBe($attached);
	})->with([
		'HTML mail with a graph'   => ['', 7, 'https://cacti.example.org/cacti/graph_image.php?local_graph_id=7&rra_id=0&view_type=tree'],
		'text-only mail'           => ['on', 7, null],
		'a threshold with no graph' => ['', 0, null],
	]);

	test('the threshold trigger falls back to the global alert trigger when empty', function ($own, $global, $expected) {
		// Given the global Alert Trigger and the threshold's own trigger
		CactiStubs::$configOptions['alert_trigger'] = $global;

		$context = thold_evaluation_context([
			'id' => 1, 'local_graph_id' => 0, 'local_data_id' => 4, 'notify_warning' => 0, 'notify_alert' => 0,
			'notify_extra' => '', 'notify_warning_extra' => '', 'syslog_enabled' => '', 'syslog_priority' => 5, 'syslog_facility' => 1,
			'thold_fail_trigger' => $own, 'thold_warning_fail_trigger' => $own, 'thold_alert' => 0, 'lastread' => 1, 'host_id' => 2,
		]);

		// Then the effective triggers are the expected ones
		expect([$context['trigger'], $context['warning_trigger']])->toBe([$expected, $expected]);
	})->with([
		'an empty trigger takes the global one' => ['', 4, 4],
		'a set trigger is kept'                 => [2, 4, 2],
	]);
});
