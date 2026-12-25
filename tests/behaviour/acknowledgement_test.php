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
 * Feature: a breach on a threshold that persists or resets acknowledgment
 * waits for an operator, and the operator's acknowledgment is recorded.
 *
 * acknowledgment = "on" means the breach still waits for the operator; the
 * Acknowledge action clears it.
 */

thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');

beforeAll(function () {
	thold_test_load_always(dirname(__DIR__, 2) . '/includes/arrays.php');
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

// Cacti's include/global_constants.php; the change log checks it before writing.
if (!defined('POLLER_VERBOSITY_NONE')) {
	define('POLLER_VERBOSITY_NONE', 1);
}

afterEach(function () {
	unset($GLOBALS['config']['is_web']);

	if (isset($GLOBALS['bdd_ack_log']) && is_file($GLOBALS['bdd_ack_log'])) {
		unlink($GLOBALS['bdd_ack_log']);
	}

	unset($GLOBALS['bdd_ack_log']);
});

/**
 * A Hi / Low threshold with an alert limit of 90 and a warning limit of 80.
 *
 * @param array<string, mixed> $overrides
 *
 * @return ThresholdOutcome
 */
function bdd_ack_poll(array $overrides) {
	return ThresholdScenario::threshold($overrides + ['thold_hi' => 90, 'thold_warning_hi' => 80])
		->alertRecipient('ops@example.org')
		->poll();
}

/**
 * Threshold 5 on graph 12, which the signed-in operator 7 may view, with
 * change logging on.
 *
 * @return void
 */
function bdd_ack_operator() {
	$GLOBALS['config']['is_web'] = true;
	$_SESSION['sess_user_id']    = 7;

	CactiStubs::$configOptions['thold_log_changes'] = 'on';
	CactiStubs::$allowedGraphs                      = [12];

	CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT local_graph_id, local_data_id', ['local_graph_id' => 12, 'local_data_id' => 4]);
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT name_cache, host_id', [
		'name_cache'      => 'Disk /var',
		'host_id'         => 2,
		'thold_hi'        => 90,
		'thold_low'       => '',
		'syslog_enabled'  => '',
		'syslog_facility' => 1,
		'syslog_priority' => 5,
		'lastread'        => 95,
		'local_graph_id'  => 12,
	]);
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_data', ['data_template_id' => 3, 'data_source_name' => 'used']);
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_template', 'Disk Usage');
}

/**
 * Send the change log to a file of its own and return what was written to it.
 *
 * @return string
 */
function bdd_ack_change_log() {
	if (!isset($GLOBALS['bdd_ack_log'])) {
		$GLOBALS['bdd_ack_log'] = tempnam(sys_get_temp_dir(), 'bdd-ack-');

		CactiStubs::$configOptions['log_destination'] = 1;
		CactiStubs::$configOptions['log_verbosity']   = 3;
		CactiStubs::$configOptions['path_cactilog']   = $GLOBALS['bdd_ack_log'];
	}

	return (string) file_get_contents($GLOBALS['bdd_ack_log']);
}

/**
 * The acknowledgment updates the action wrote, as [sql, params].
 *
 * @return array<int, array{0: string, 1: array<int|string, mixed>}>
 */
function bdd_ack_updates() {
	$updates = [];

	foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
		if (preg_match('/SET\s+acknowledgment\s*=/', $call['sql'])) {
			$updates[] = [preg_replace('/\s+/', ' ', $call['sql']), $call['params']];
		}
	}

	return $updates;
}

describe('Feature: a new breach waits for an operator when acknowledgment is required', function () {
	test('a first notification sets the acknowledgment flag only for thresholds that ask for it', function ($persist, $reset, $reading, $flagged) {
		// Given a threshold with these acknowledgment settings
		// When a reading breaches at the trigger
		$outcome = bdd_ack_poll(['persist_ack' => $persist, 'reset_ack' => $reset, 'lastread' => $reading]);

		// Then the flag is set exactly when one of the settings is on
		expect($outcome->acknowledged())->toBe($flagged);
	})->with([
		'persistent acknowledgment on an alert'   => ['on', '', 95, true],
		'reset acknowledgment on an alert'        => ['', 'on', 95, true],
		'persistent acknowledgment on a warning'  => ['on', '', 85, true],
		'reset acknowledgment on a warning'       => ['', 'on', 85, true],
		'no acknowledgment setting on an alert'   => ['', '', 95, false],
		'no acknowledgment setting on a warning'  => ['', '', 85, false],
	]);

	test('a breach that has not reached its trigger does not ask for acknowledgment', function () {
		// Given a persistent-acknowledgment threshold with a trigger of three
		$outcome = bdd_ack_poll(['persist_ack' => 'on', 'thold_fail_trigger' => 3, 'lastread' => 95]);

		// Then no acknowledgment is requested yet
		expect($outcome->acknowledged())->toBeFalse();
	});

	test('a re-alert does not raise the acknowledgment flag again', function () {
		// Given an alerting threshold an operator acknowledged, persisting acknowledgment
		$outcome = bdd_ack_poll(['persist_ack' => 'on', 'repeat_alert' => 2, 'thold_fail_count' => 1, 'thold_alert' => STAT_HI, 'acknowledgment' => '', 'lastread' => 95]);

		// Then the re-alert is sent without re-arming the flag
		expect($outcome->logStatuses())->toBe([ST_NOTIFYRA])
			->and($outcome->acknowledged())->toBeFalse();
	});

	test('a persistent acknowledgment never holds back a re-alert, whether or not the operator acknowledged', function () {
		// Given a persistent-acknowledgment threshold due a re-alert, first still waiting and then already acknowledged
		$mails = [];

		foreach (['on', ''] as $acknowledgment) {
			CactiStubs::reset();

			// When the re-alert poll runs
			$mails[] = bdd_ack_poll(['persist_ack' => 'on', 'repeat_alert' => 2, 'thold_fail_count' => 1, 'thold_alert' => STAT_HI, 'acknowledgment' => $acknowledgment, 'lastread' => 95])->mailCount();
		}

		// Then both re-alerts are mailed, because only reset acknowledgment suspends them
		expect($mails)->toBe([1, 1]);
	});
});

describe('Feature: a restoral resets the acknowledgment only when the threshold says so', function () {
	test('a Hi / Low restoral clears the flag for reset acknowledgment and keeps it for persistent acknowledgment', function ($persist, $reset, $cleared) {
		// Given an alerting threshold waiting for acknowledgment
		// When the reading returns to normal
		$outcome = bdd_ack_poll(['persist_ack' => $persist, 'reset_ack' => $reset, 'acknowledgment' => 'on', 'thold_alert' => STAT_HI, 'thold_fail_count' => 1, 'lastread' => 50]);

		// Then only reset acknowledgment clears the flag
		expect($outcome->acknowledgmentCleared())->toBe($cleared);
	})->with([
		'reset acknowledgment'      => ['', 'on', true],
		'persistent acknowledgment' => ['on', '', false],
		'neither'                   => ['', '', false],
	]);

	test('a restoral clears a reset acknowledgment even when the alert never reached its trigger', function () {
		// Given a reset-acknowledgment threshold that counted one of three breaches
		$outcome = bdd_ack_poll(['reset_ack' => 'on', 'acknowledgment' => 'on', 'thold_alert' => STAT_HI, 'thold_fail_count' => 1, 'thold_fail_trigger' => 3, 'lastread' => 50]);

		// Then the flag is still cleared with the state
		expect($outcome->acknowledgmentCleared())->toBeTrue();
	});
});

describe('Feature: an operator acknowledges an alerting threshold', function () {
	test('an operator acknowledges an alerting threshold and the flag is cleared', function () {
		// Given an operator allowed to see the threshold's graph
		bdd_ack_operator();

		// When the operator acknowledges threshold 5
		thold_threshold_ack(5);

		// Then the flag on threshold 5 is cleared
		expect(bdd_ack_updates())->toBe([['UPDATE thold_data SET acknowledgment = "" WHERE id = ?', [5]]]);
	});

	test('the acknowledgment and the operator comment are written to the threshold log', function ($comment) {
		// Given an operator who leaves a comment
		bdd_ack_operator();
		CactiStubs::$requestVars['message'] = $comment;

		// When the operator acknowledges
		thold_threshold_ack(5);

		// Then a log row of type 99 records the comment and the reading
		$row = CactiStubs::callsTo('sql_save')[0]['params'];

		expect($row['type'])->toBe(99)
			->and($row['status'])->toBe(99)
			->and($row['threshold_id'])->toBe(5)
			->and($row['current'])->toBe(95)
			->and($row['description'])->toBe('Threshold Name Disk /var has been acknowledged. Additional Comments: "' . $comment . '"');
	})->with([
		'a comment'     => ['disk replaced'],
		'no comment'    => [''],
	]);

	test('the acknowledgment is written to the Cacti log', function () {
		// Given an operator acknowledging with a comment
		bdd_ack_operator();
		CactiStubs::$requestVars['message'] = 'looking into it';

		// When the operator acknowledges
		thold_threshold_ack(5);

		// Then the Cacti log names the threshold and the comment
		expect(CactiStubs::$log)->toContain('Threshold TH[5] has been acknowledged. Additional Comments: looking into it');
	});

	test('the acknowledgment is recorded in the change log with the operator', function () {
		// Given change logging on
		bdd_ack_operator();
		bdd_ack_change_log();

		// When operator 7 acknowledges
		thold_threshold_ack(5);

		// Then the change log names the operator, the threshold and its data source
		expect(bdd_ack_change_log())->toContain('THOLD: Threshold Acknowledged by User[7] TH[5] DataTemplate[Disk Usage] DataSource[used]');
	});

	test('suspending a reset acknowledgment clears the flag only on reset-acknowledgment thresholds', function () {
		// Given an allowed operator
		bdd_ack_operator();

		// When the operator suspends acknowledgment of threshold 5
		thold_threshold_suspend_ack(5);

		// Then only a reset-acknowledgment threshold is cleared
		expect(bdd_ack_updates())->toBe([['UPDATE thold_data SET acknowledgment="" WHERE id = ? AND reset_ack = "on"', [5]]]);
	});

	test('resuming acknowledgment re-arms the flag only while the threshold is still alerting', function () {
		// Given an allowed operator
		bdd_ack_operator();

		// When the operator resumes acknowledgment of threshold 5
		thold_threshold_resume_ack(5);

		// Then the flag is re-armed only for an alerting reset-acknowledgment threshold
		expect(bdd_ack_updates())->toBe([['UPDATE thold_data SET acknowledgment="on" WHERE id = ? AND thold_alert > 0 AND reset_ack = "on"', [5]]]);
	});

	test('suspending or resuming acknowledgment is recorded in the change log', function ($action, $needle) {
		// Given change logging on
		bdd_ack_operator();
		bdd_ack_change_log();

		// When the operator suspends or resumes acknowledgment
		$action(5);

		// Then the change log records it like an acknowledgment
		expect(bdd_ack_change_log())->toContain($needle);
	})->with([
		'suspend' => ['thold_threshold_suspend_ack', 'by User[7] TH[5]'],
		'resume'  => ['thold_threshold_resume_ack', 'by User[7] TH[5]'],
	]);

	test('each notification action reports that it ran for an allowed operator', function ($action) {
		// Given an allowed operator
		bdd_ack_operator();

		// When the operator acknowledges, suspends or resumes threshold 5
		// Then the action reports that it ran
		expect($action(5))->toBeTrue();
	})->with([
		'acknowledge' => ['thold_threshold_ack'],
		'suspend'     => ['thold_threshold_suspend_ack'],
		'resume'      => ['thold_threshold_resume_ack'],
	]);

	test('each notification action reports that it did not run for a threshold that does not exist', function ($action) {
		// Given an operator and no threshold 404
		$GLOBALS['config']['is_web'] = true;
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT local_graph_id, local_data_id', []);

		// When the operator acts on it
		// Then the action reports that it did not run, and nothing is written
		expect($action(404))->toBeFalse()
			->and(bdd_ack_updates())->toBe([])
			->and(CactiStubs::callsTo('sql_save'))->toBe([]);
	})->with([
		'acknowledge' => ['thold_threshold_ack'],
		'suspend'     => ['thold_threshold_suspend_ack'],
		'resume'      => ['thold_threshold_resume_ack'],
	]);

	test('nothing is acknowledged for a threshold that does not exist', function () {
		// Given an operator and no threshold 404
		$GLOBALS['config']['is_web'] = true;
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT local_graph_id, local_data_id', []);

		// When the operator acknowledges it
		thold_threshold_ack(404);

		// Then nothing is written
		expect(bdd_ack_updates())->toBe([])
			->and(CactiStubs::callsTo('sql_save'))->toBe([]);
	});
});
