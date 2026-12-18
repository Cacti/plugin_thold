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
 * Feature: operators read the state of their thresholds and the history behind it.
 *
 * The threshold list ranks and filters thresholds by status, the log records
 * every breach and restoral, changes are audited in the Cacti log, and old
 * history is cleaned up. The status SQL the plugin builds is run against an
 * in-memory SQLite table, so the scenarios assert which thresholds a filter
 * lists and in what order, not how the SQL is spelled.
 */

uses(TestCase::class);

// At file scope so the THOLD_SEVERITY_* and ST_* constants exist when the datasets are built.
thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');
thold_test_load(dirname(__DIR__, 2) . '/includes/polling.php');

if (!defined('POLLER_VERBOSITY_NONE')) {
	define('POLLER_VERBOSITY_NONE', 1);
}

// Cacti core helpers the filter and tab drawing call and the unit bootstrap does not provide.
if (!function_exists('html_escape_request_var')) {
	function html_escape_request_var($name, $default = '') {
		return html_escape(get_request_var($name, $default));
	}
}

if (!function_exists('load_current_session_value')) {
	function load_current_session_value($name, $session_name, $default) {
		CactiStubs::record('load_current_session_value', $name);
	}
}

beforeAll(function () {
	thold_test_load_always(dirname(__DIR__, 2) . '/includes/arrays.php');
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

afterEach(function () {
	unset($_SESSION['sess_user_id'], $GLOBALS['config']['is_web']);
});

/**
 * A thold_data row for the SQLite model: enabled, Hi / Low, healthy, with no limits.
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function bdd_logs_td(array $overrides = []) {
	return $overrides + [
		'id'                        => 1,
		'thold_enabled'             => 'on',
		'thold_per_enabled'         => 'on',
		'template_enabled'          => 'on',
		'thold_type'                => 0,
		'thold_alert'               => 0,
		'thold_hi'                  => '',
		'thold_low'                 => '',
		'thold_fail_count'          => 0,
		'thold_fail_trigger'        => 1,
		'lastread'                  => 50,
		'thold_warning_hi'          => '',
		'thold_warning_low'         => '',
		'thold_warning_fail_count'  => 0,
		'thold_warning_fail_trigger' => 1,
		'acknowledgment'            => '',
		'bl_alert'                  => 0,
		'bl_fail_count'             => 0,
		'bl_fail_trigger'           => 1,
		'time_hi'                   => '',
		'time_low'                  => '',
		'time_fail_trigger'         => 1,
		'time_warning_hi'           => '',
		'time_warning_low'          => '',
		'time_warning_fail_trigger' => 1,
	];
}

/**
 * An in-memory SQLite database holding the given thresholds and log rows.
 *
 * MySQL's UNIX_TIMESTAMP() is registered so the plugin's own SQL runs unchanged.
 *
 * @param array<int, array<string, mixed>> $thresholds
 * @param array<int, array<string, mixed>> $log_rows   threshold_id, status and time of each log row.
 *
 * @return PDO
 */
function bdd_logs_database(array $thresholds, array $log_rows = []) {
	if (method_exists('PDO', 'connect')) {
		$pdo = PDO::connect('sqlite::memory:');
		$pdo->createFunction('UNIX_TIMESTAMP', 'time', 0);
	} else {
		$pdo = new PDO('sqlite::memory:');
		$pdo->sqliteCreateFunction('UNIX_TIMESTAMP', 'time', 0);
	}

	// NUMERIC affinity turns the bound text of '3' back into a number, as MySQL would compare it.
	$pdo->exec('CREATE TABLE thold_data (
		id NUMERIC,
		thold_enabled NUMERIC,
		thold_per_enabled NUMERIC,
		template_enabled NUMERIC,
		thold_type NUMERIC,
		thold_alert NUMERIC,
		thold_hi NUMERIC,
		thold_low NUMERIC,
		thold_fail_count NUMERIC,
		thold_fail_trigger NUMERIC,
		lastread NUMERIC,
		thold_warning_hi NUMERIC,
		thold_warning_low NUMERIC,
		thold_warning_fail_count NUMERIC,
		thold_warning_fail_trigger NUMERIC,
		acknowledgment NUMERIC,
		bl_alert NUMERIC,
		bl_fail_count NUMERIC,
		bl_fail_trigger NUMERIC,
		time_hi NUMERIC,
		time_low NUMERIC,
		time_fail_trigger NUMERIC,
		time_warning_hi NUMERIC,
		time_warning_low NUMERIC,
		time_warning_fail_trigger NUMERIC
	)');
	$pdo->exec('CREATE TABLE plugin_thold_log (threshold_id NUMERIC, status NUMERIC, time NUMERIC)');

	$insert = $pdo->prepare('INSERT INTO thold_data (
		id, thold_enabled, thold_per_enabled, template_enabled, thold_type, thold_alert, thold_hi, thold_low,
		thold_fail_count, thold_fail_trigger, lastread, thold_warning_hi, thold_warning_low, thold_warning_fail_count, thold_warning_fail_trigger, acknowledgment,
		bl_alert, bl_fail_count, bl_fail_trigger, time_hi, time_low, time_fail_trigger, time_warning_hi, time_warning_low, time_warning_fail_trigger
	) VALUES (
		?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
	)');

	foreach ($thresholds as $row) {
		$row = bdd_logs_td($row);

		$insert->execute([
			$row['id'],
			$row['thold_enabled'],
			$row['thold_per_enabled'],
			$row['template_enabled'],
			$row['thold_type'],
			$row['thold_alert'],
			$row['thold_hi'],
			$row['thold_low'],
			$row['thold_fail_count'],
			$row['thold_fail_trigger'],
			$row['lastread'],
			$row['thold_warning_hi'],
			$row['thold_warning_low'],
			$row['thold_warning_fail_count'],
			$row['thold_warning_fail_trigger'],
			$row['acknowledgment'],
			$row['bl_alert'],
			$row['bl_fail_count'],
			$row['bl_fail_trigger'],
			$row['time_hi'],
			$row['time_low'],
			$row['time_fail_trigger'],
			$row['time_warning_hi'],
			$row['time_warning_low'],
			$row['time_warning_fail_trigger'],
		]);
	}

	foreach ($log_rows as $row) {
		$pdo->prepare('INSERT INTO plugin_thold_log VALUES (?, ?, ?)')->execute([$row['threshold_id'], $row['status'], $row['time']]);
	}

	return $pdo;
}

/**
 * The ids of the thresholds a WHERE condition lists, in id order.
 *
 * @param PDO    $pdo
 * @param string $condition MySQL condition on the td alias; '' lists everything.
 *
 * @return array<int, int>
 */
function bdd_logs_listed(PDO $pdo, $condition) {
	// MySQL quotes string literals with double quotes; SQLite wants single quotes.
	$condition = str_replace('"', "'", $condition);
	$sql       = 'SELECT td.id FROM thold_data AS td' . ($condition === '' ? '' : ' WHERE ' . $condition) . ' ORDER BY td.id';

	return array_map('intval', $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Run a callable and return what it printed.
 *
 * @param callable $callable
 *
 * @return string
 */
function bdd_logs_output(callable $callable) {
	ob_start();

	try {
		$callable();
	} finally {
		$output = (string) ob_get_clean();
	}

	return $output;
}

/**
 * Run a callable that writes to the Cacti log and return the lines it wrote, without their date and prefix.
 *
 * @param callable             $run
 * @param array<string, mixed> $options     Extra config options.
 * @param bool                 $keep_prefix Keep the THOLD prefix of each line.
 *
 * @return array<int, string>
 */
function bdd_logs_cacti_lines(callable $run, array $options = [], $keep_prefix = false) {
	$logfile = tempnam(sys_get_temp_dir(), 'thold-bdd');

	CactiStubs::$configOptions = $options + [
		'thold_log_changes' => 'on',
		'log_destination'   => 1,
		'log_verbosity'     => 3,
		'path_cactilog'     => $logfile,
	] + CactiStubs::$configOptions;

	$GLOBALS['config']['is_web'] = false;

	$run();

	$lines = [];

	foreach (file($logfile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
		$lines[] = $keep_prefix ? substr($line, strpos($line, ' - ') + 3) : substr($line, strpos($line, 'THOLD: ') + 7);
	}

	unlink($logfile);

	return $lines;
}

describe('Feature: the threshold list is filtered by state', function () {
	/**
	 * Eight thresholds, one per situation an administrator filters for.
	 *
	 * @return PDO
	 */
	$estate = function () {
		return bdd_logs_database([
			['id' => 1],
			['id' => 2, 'thold_alert' => 1, 'thold_hi' => '90', 'thold_fail_count' => 0, 'thold_fail_trigger' => 3],
			['id' => 3, 'thold_alert' => 1, 'thold_hi' => '90', 'thold_fail_count' => 3, 'thold_fail_trigger' => 3],
			['id' => 4, 'thold_type' => 1, 'bl_alert' => 1, 'bl_fail_count' => 0, 'bl_fail_trigger' => 2],
			['id' => 5, 'thold_per_enabled' => ''],
			['id' => 6, 'thold_enabled' => 'off'],
			['id' => 7, 'acknowledgment' => 'on'],
			['id' => 8, 'thold_per_enabled' => '', 'thold_alert' => 1, 'thold_hi' => '90', 'thold_fail_count' => 3, 'thold_fail_trigger' => 3],
		]);
	};

	test('each state lists exactly the thresholds in that state', function ($state, array $expected) use ($estate) {
		// Given eight thresholds in different situations and a state chosen in the filter
		CactiStubs::$requestVars['state'] = $state;

		// When the list is filtered
		$listed = bdd_logs_listed($estate(), thold_get_state_filter($state));

		// Then only the thresholds in that state are listed
		expect($listed)->toBe($expected);
	})->with([
		'enabled'                  => ['2', [1, 2, 3, 4, 7]],
		'breached'                 => ['1', [2, 3, 4]],
		'triggered'                => ['3', [3]],
		'breached or triggered'    => ['0', [2, 3, 4]],
		'acknowledgment required'  => ['4', [7]],
		'disabled at the threshold' => ['5', [5, 8]],
		'disabled either way'      => ['6', [5, 6, 8]],
		'disabled at the template' => ['7', [6]],
	]);

	test('a state that means everything adds no condition', function ($state) {
		// Given the filter set to All, to nothing, or to a value that is not a state
		CactiStubs::$requestVars['state'] = $state;

		// When the condition is built
		// Then there is none
		expect(thold_get_state_filter($state))->toBe('');
	})->with([
		'all'                => ['-1'],
		'a state not offered' => ['99'],
	]);

	test('without a state argument the filter is not applied whatever the request holds', function () {
		// Given a request that asks for a state
		CactiStubs::$requestVars['state'] = '2';

		// When the condition is built without the state argument
		// Then there is none
		expect(thold_get_state_filter(''))->toBe('');
	});
});

describe('Feature: a recently restored threshold is shown as Recovered', function () {
	/**
	 * Seven thresholds and their log: now is the time the scenario starts.
	 *
	 * a restored 5 minutes ago (restoral), b restored 3 hours ago, c only breached a minute ago,
	 * d alerting and restored a minute ago, e restored 25 minutes ago (notified restoral),
	 * f never logged, g in notice.
	 *
	 * @return PDO
	 */
	$estate = function () {
		$now = time();

		return bdd_logs_database([
			['id' => 1],
			['id' => 2],
			['id' => 3],
			['id' => 4, 'thold_alert' => 1, 'thold_hi' => '90', 'thold_fail_count' => 3, 'thold_fail_trigger' => 3],
			['id' => 5],
			['id' => 6],
			['id' => 7, 'thold_alert' => 1, 'thold_hi' => '90', 'thold_fail_count' => 0, 'thold_fail_trigger' => 3],
		], [
			['threshold_id' => 1, 'status' => ST_NOTIFYRS, 'time' => $now - 300],
			['threshold_id' => 2, 'status' => ST_NOTIFYRS, 'time' => $now - 10800],
			['threshold_id' => 3, 'status' => ST_NOTIFYAL, 'time' => $now - 60],
			['threshold_id' => 4, 'status' => ST_RESTORAL, 'time' => $now - 60],
			['threshold_id' => 5, 'status' => ST_RESTORAL, 'time' => $now - 1500],
		]);
	};

	test('the Recovered filter lists Ok thresholds restored within the recent window', function ($window, array $expected) use ($estate) {
		// Given the configured recent window
		CactiStubs::$configOptions['thold_recent_time'] = $window;
		CactiStubs::$requestVars['state']               = '108';

		// When the list is filtered by Recovered
		$listed = bdd_logs_listed($estate(), thold_get_state_filter('108'));

		// Then the thresholds restored inside the window are listed
		expect($listed)->toBe($expected);
	})->with([
		'ten minutes'   => ['600', [1]],
		'the default'   => ['', [1, 5]],
		'two hours'     => ['7200', [1, 5]],
		'four hours'    => ['14400', [1, 2, 5]],
	]);

	test('the Ok filter leaves out the thresholds shown as Recovered', function () use ($estate) {
		// Given the default window
		CactiStubs::$requestVars['state'] = '105';

		// When the list is filtered by Ok
		$listed = bdd_logs_listed($estate(), thold_get_state_filter('105'));

		// Then Ok thresholds without a recent restoral are listed
		expect($listed)->toBe([2, 3, 6]);
	});

	test('the breached filter with recoveries lists alerting and recently restored thresholds', function () use ($estate) {
		// Given the default window
		CactiStubs::$requestVars['state'] = '8';

		// When the list is filtered by Breached, Triggered or Recovered
		$listed = bdd_logs_listed($estate(), thold_get_state_filter('8'));

		// Then alerting ones and recovered ones are listed
		expect($listed)->toBe([1, 4, 5, 7]);
	});

	test('an alerting threshold is not Recovered just because it restored once', function () use ($estate) {
		// Given threshold 4 is alerting and logged a restoral a minute ago
		// When the recently recovered condition is applied
		$listed = bdd_logs_listed($estate(), thold_recently_recovered_sql());

		// Then it is not among the recovered
		expect($listed)->not->toContain(4);
	});

	test('a breach in the log does not count as a restoral', function () use ($estate) {
		// Given threshold 3 only logged a breach a minute ago
		// When the recent restoral condition is applied
		$listed = bdd_logs_listed($estate(), thold_recent_restoral_sql());

		// Then it is not listed
		expect($listed)->toBe([1, 4, 5]);
	});

	test('sorting by status puts Recovered between Notice and Ok', function () use ($estate) {
		// Given the seven thresholds
		$pdo = $estate();

		// When they are sorted by the status rank
		$sorted = array_map('intval', $pdo->query('SELECT td.id FROM thold_data AS td ORDER BY ' . thold_status_rank_sql() . ', td.id')->fetchAll(PDO::FETCH_COLUMN));

		// Then Alert, Notice, Recovered and then Ok
		expect($sorted)->toBe([4, 7, 1, 5, 2, 3, 6]);
	});
});

describe('Feature: the status of a threshold is a severity', function () {
	test('the severity follows the threshold type and its fail counts', function (array $overrides, $expected) {
		// Given a threshold in this situation
		$td = bdd_logs_td($overrides);

		// When its severity is read
		$severity = get_thold_severity($td);

		// Then it is the expected status
		expect($severity)->toBe($expected);
	})->with([
		'a Hi / Low alert at its trigger'               => [['thold_alert' => 1, 'thold_hi' => '90', 'thold_fail_count' => 3, 'thold_fail_trigger' => 3], THOLD_SEVERITY_ALERT],
		'a Hi / Low alert below its trigger'            => [['thold_alert' => 1, 'thold_hi' => '90', 'thold_fail_count' => 1, 'thold_fail_trigger' => 3], THOLD_SEVERITY_NOTICE],
		'a Hi / Low warning at its trigger'             => [['thold_alert' => 1, 'thold_hi' => '90', 'thold_fail_count' => 0, 'thold_fail_trigger' => 3, 'thold_warning_hi' => '80', 'thold_warning_fail_count' => 2, 'thold_warning_fail_trigger' => 2], THOLD_SEVERITY_WARNING],
		'only warning limits set and breached'          => [['thold_alert' => 1, 'thold_warning_hi' => '80', 'thold_warning_fail_count' => 2, 'thold_warning_fail_trigger' => 2], THOLD_SEVERITY_WARNING],
		'a Hi / Low threshold in its normal state'      => [[], THOLD_SEVERITY_NORMAL],
		'an acknowledgment is awaited'                  => [['acknowledgment' => 'on'], THOLD_SEVERITY_ACKREQ],
		'disabled at its template'                      => [['thold_enabled' => 'off'], THOLD_SEVERITY_DISABLED],
		'disabled on its own'                           => [['thold_per_enabled' => ''], THOLD_SEVERITY_DISABLED],
		'the template switch off but not followed'      => [['thold_enabled' => 'off', 'template_enabled' => 'off'], THOLD_SEVERITY_NORMAL],
		'a baseline breach at its trigger'              => [['thold_type' => 1, 'bl_alert' => 1, 'bl_fail_count' => 2, 'bl_fail_trigger' => 2], THOLD_SEVERITY_BASELINE],
		'a baseline breach below its trigger'           => [['thold_type' => 1, 'bl_alert' => 2, 'bl_fail_count' => 1, 'bl_fail_trigger' => 2], THOLD_SEVERITY_NOTICE],
		'a baseline threshold in its normal state'      => [['thold_type' => 1], THOLD_SEVERITY_NORMAL],
		'a time based alert at its trigger'             => [['thold_type' => 2, 'thold_alert' => 1, 'time_hi' => '90', 'thold_fail_count' => 2, 'time_fail_trigger' => 2], THOLD_SEVERITY_ALERT],
		'a time based warning at its trigger'           => [['thold_type' => 2, 'thold_alert' => 1, 'time_hi' => '90', 'time_fail_trigger' => 5, 'time_warning_hi' => '80', 'thold_warning_fail_count' => 1, 'time_warning_fail_trigger' => 1], THOLD_SEVERITY_WARNING],
		'a threshold of an unknown type'                => [['thold_type' => 9], THOLD_SEVERITY_NORMAL],
	]);

	test('a threshold with no type is shown as normal', function () {
		// Given a row without a thold_type
		$td = bdd_logs_td();
		unset($td['thold_type']);

		// When its severity is read
		// Then it is normal
		expect(get_thold_severity($td))->toBe(THOLD_SEVERITY_NORMAL);
	});

	test('sorting by severity lists Alert first and Disabled last', function () {
		// Given one threshold in each of the seven statuses
		$pdo = bdd_logs_database([
			['id' => 1, 'thold_per_enabled' => ''],
			['id' => 2, 'acknowledgment' => 'on'],
			['id' => 3],
			['id' => 4, 'thold_alert' => 1, 'thold_hi' => '90', 'thold_fail_count' => 1, 'thold_fail_trigger' => 3],
			['id' => 5, 'thold_alert' => 1, 'thold_hi' => '90', 'thold_fail_count' => 0, 'thold_fail_trigger' => 3, 'thold_warning_hi' => '80', 'thold_warning_fail_count' => 2, 'thold_warning_fail_trigger' => 2],
			['id' => 6, 'thold_type' => 1, 'bl_alert' => 1, 'bl_fail_count' => 2, 'bl_fail_trigger' => 2],
			['id' => 7, 'thold_alert' => 1, 'thold_hi' => '90', 'thold_fail_count' => 3, 'thold_fail_trigger' => 3],
		]);

		// When they are sorted by the severity rank
		$sorted = array_map('intval', $pdo->query('SELECT td.id FROM thold_data AS td ORDER BY ' . thold_severity_sql() . ', td.id')->fetchAll(PDO::FETCH_COLUMN));

		// Then it runs Alert, Baseline, Warning, Notice, Ok, Acknowledgment, Disabled
		expect($sorted)->toBe([7, 6, 5, 4, 3, 2, 1]);
	});

	test('a severity filter lists the thresholds with that rank', function ($state, array $expected) {
		// Given one threshold in each of three statuses and the Recovered pill's neighbours
		$pdo = bdd_logs_database([
			['id' => 1, 'thold_per_enabled' => ''],
			['id' => 2],
			['id' => 3, 'thold_alert' => 1, 'thold_hi' => '90', 'thold_fail_count' => 3, 'thold_fail_trigger' => 3],
			['id' => 4, 'acknowledgment' => 'on'],
		]);
		CactiStubs::$requestVars['state'] = $state;

		// When the list is filtered by that severity
		$listed = bdd_logs_listed($pdo, thold_get_state_filter($state));

		// Then only that severity is listed
		expect($listed)->toBe($expected);
	})->with([
		'alert'           => ['101', [3]],
		'acknowledgment'  => ['106', [4]],
		'disabled'        => ['107', [1]],
	]);
});

describe('Feature: the log records what happened to a threshold', function () {
	/**
	 * A log entry as the evaluators build it.
	 *
	 * @param array<string, mixed> $overrides
	 *
	 * @return array<string, mixed>
	 */
	$entry = function (array $overrides = []) {
		return $overrides + [
			'id'              => 9,
			'type'            => 0,
			'time'            => 1700000000,
			'host_id'         => 2,
			'local_graph_id'  => 7,
			'threshold_id'    => 5,
			'threshold_value' => '90',
			'current'         => '95',
			'status'          => ST_NOTIFYAL,
			'description'     => 'ALERT: CPU went above Threshold of 90.00 with 95.00',
			'emails'          => 'ops@example.org',
			'bcc_emails'      => '',
		];
	};

	/**
	 * Answer the lookups the Cacti log summary makes for threshold 5.
	 *
	 * @param array<string, mixed> $thold Columns merged over the threshold row.
	 */
	$known_threshold = function (array $thold = []) {
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_data', $thold + [
			'local_data_id'              => 4,
			'data_source_name'           => 'traffic_in',
			'thold_type'                 => 0,
			'thold_enabled'              => 'on',
			'thold_per_enabled'          => 'on',
			'thold_hi'                   => '90',
			'thold_low'                  => '10',
			'thold_fail_trigger'         => '',
			'thold_warning_hi'           => '',
			'thold_warning_low'          => '',
			'thold_warning_fail_trigger' => '',
			'time_hi'                    => '70',
			'time_low'                   => '30',
			'time_fail_trigger'          => 2,
			'time_fail_length'           => '',
			'time_warning_hi'            => '',
			'time_warning_low'           => '',
			'time_warning_fail_trigger'  => 1,
			'time_warning_fail_length'   => '',
		]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT data_template_id', 3);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT name', 'Interface Traffic');
	};

	test('the row saved is a new entry with the emails left out', function () use ($entry) {
		// Given an entry that carries the id of an earlier one, and recipients only for the Cacti log
		// When it is logged
		thold_log($entry());

		// Then a new row is written without the recipient lists
		$saves = CactiStubs::callsTo('sql_save');

		expect($saves)->toHaveCount(1)
			->and($saves[0]['sql'])->toBe('plugin_thold_log')
			->and($saves[0]['params']['id'])->toBe(0)
			->and($saves[0]['params'])->not->toHaveKey('emails')
			->and($saves[0]['params'])->not->toHaveKey('bcc_emails')
			->and($saves[0]['params']['threshold_id'])->toBe(5);
	});

	test('an entry with no current value is stored with an empty one', function () use ($entry) {
		// Given an entry whose reading is null
		// When it is logged
		thold_log($entry(['current' => null]));

		// Then the row holds an empty string
		expect(CactiStubs::callsTo('sql_save')[0]['params']['current'])->toBe('');
	});

	test('a failed event insert leaves both change times alone', function ($result) use ($entry) {
		CactiStubs::willReturn('sql_save', $result);
		CactiStubs::$configOptions['time_last_change_thold_log'] = 123;
		CactiStubs::$configOptions['time_last_change_thold']     = 124;

		thold_log($entry());

		expect(CactiStubs::$configOptions['time_last_change_thold_log'])->toBe(123)
			->and(CactiStubs::$configOptions['time_last_change_thold'])->toBe(124);
	})->with([false, '0']);

	test('a missing threshold does not discard the event or require a template lookup', function () use ($entry) {
		CactiStubs::willReturn('db_fetch_row_prepared', false);
		$lines = bdd_logs_cacti_lines(function () use ($entry) {
			thold_log($entry(['status' => ST_RESTORAL]));
		}, ['thold_log_cacti' => 'on']);

		expect($lines)->toBe(['Threshold ID: 5'])
			->and(CactiStubs::callsTo('db_fetch_cell_prepared'))->toBe([])
			->and(CactiStubs::callsTo('sql_save')[0]['params']['threshold_id'])->toBe(5);
	});

	test('a missing threshold or template still leaves a change log entry', function ($change, $expected) {
		CactiStubs::willReturn('db_fetch_row_prepared', false);
		$lines = bdd_logs_cacti_lines(function () use ($change) {
			plugin_thold_log_changes(5, $change, ['id' => 5]);
		});

		expect($lines)->toBe([$expected])
			->and(plugin_thold_log_notify_emails(false, []))->toBe(['', '']);
	})->with([
		['modified', 'Threshold Modified by User[poller] TH[5]'],
		['modified_template', 'Template Modified by User[poller] TT[5]'],
		['deleted_template', 'Template Deleted by User[poller] TH[5]'],
		['disabled_threshold', 'Threshold Disabled by User[poller] TH[5]'],
	]);

	test('the views are told the log changed', function () use ($entry) {
		// Given an entry
		// When it is logged
		thold_log($entry());

		// Then both change times are stored
		expect((int) CactiStubs::$configOptions['time_last_change_thold_log'])->toBeGreaterThan(0)
			->and((int) CactiStubs::$configOptions['time_last_change_thold'])->toBeGreaterThan(0);
	});

	test('the Cacti log notes restorals only, and only when asked', function ($option, $status, $written) use ($entry, $known_threshold) {
		// Given the Cacti log option and an entry of this status
		$known_threshold();

		// When it is logged
		$lines = bdd_logs_cacti_lines(function () use ($entry, $status) {
			thold_log($entry(['status' => $status, 'current' => '50']));
		}, ['thold_log_cacti' => $option]);

		// Then the Cacti log has a line only for a restoral with the option on
		expect(count($lines))->toBe($written ? 1 : 0);
	})->with([
		'restoral, option on'           => ['on', ST_RESTORAL, true],
		'notified restoral, option on'  => ['on', ST_NOTIFYRS, true],
		'alert, option on'              => ['on', ST_NOTIFYAL, false],
		'warning, option on'            => ['on', ST_NOTIFYWA, false],
		'restoral, option off'          => ['', ST_RESTORAL, false],
	]);

	test('a restoral is summarised with the threshold, the reading and who was told', function () use ($entry, $known_threshold) {
		// Given a Hi / Low threshold on a known data source
		$known_threshold();

		// When a restoral is logged
		$lines = bdd_logs_cacti_lines(function () use ($entry) {
			thold_log($entry(['status' => ST_RESTORAL, 'current' => '50']));
		}, ['thold_log_cacti' => 'on']);

		// Then the line says it was restored and carries the limits and recipients
		expect($lines[0])->toStartWith('Threshold Restored  ID: 5  DataTemplate: Interface Traffic  DataSource: traffic_in  Type: High / Low  Enabled: on  Current: 50  High: 90  Low: 10')
			->and($lines[0])->toEndWith(' SentTo: ops@example.org SendBCC: None');
	});

	test('a restoral notification is summarised as a restoral in the Cacti log', function () use ($entry, $known_threshold) {
		// Given a Hi / Low threshold whose restoral was notified (the status Hi / Low and time based evaluation log)
		$known_threshold();

		// When the notification is logged
		$lines = bdd_logs_cacti_lines(function () use ($entry) {
			thold_log($entry(['status' => ST_NOTIFYRS, 'current' => '50']));
		}, ['thold_log_cacti' => 'on']);

		// Then the line says restored
		expect($lines[0])->toStartWith('Threshold Restored  ID: 5');
	});

	test('a time based restoral carries its trigger counts and lengths and a baseline one only the reading', function ($type, array $present, array $absent) use ($entry, $known_threshold) {
		// Given a threshold of this type
		$known_threshold(['thold_type' => $type]);

		// When a restoral is logged
		$lines = bdd_logs_cacti_lines(function () use ($entry) {
			thold_log($entry(['status' => ST_NOTIFYRS, 'current' => '50']));
		}, ['thold_log_cacti' => 'on']);

		// Then the line carries the details of that type
		foreach ($present as $text) {
			expect($lines[0])->toContain($text);
		}

		foreach ($absent as $text) {
			expect($lines[0])->not->toContain($text);
		}
	})->with([
		'time based' => [2, ['Current: 50  High: 70  Low: 30  Trigger: 2  Time: ', 'Warning Trigger: 1'], []],
		'baseline'   => [1, ['Current: 50 SentTo'], ['High:', 'Trigger:']],
	]);

	test('an acknowledgment entry uses its own description in the Cacti log', function ($description, $expected) use ($entry, $known_threshold) {
		// Given an acknowledgment entry (type 99) that is logged as a restoral
		$known_threshold();

		// When it is logged
		$lines = bdd_logs_cacti_lines(function () use ($entry, $description) {
			$save = $entry(['type' => 99, 'status' => ST_RESTORAL]);

			if ($description === null) {
				unset($save['description']);
			} else {
				$save['description'] = $description;
			}

			thold_log($save);
		}, ['thold_log_cacti' => 'on']);

		// Then the Cacti log carries the description, or the generic text
		expect($lines)->toBe([$expected]);
	})->with([
		'with a comment'    => ['acknowledged by operator', 'acknowledged by operator'],
		'without a comment' => [null, 'Threshold Acknowledgment'],
	]);
});

describe('Feature: changes to thresholds and templates are audited', function () {
	/**
	 * Answer the lookups made while describing threshold or template 5.
	 *
	 * @param string               $table
	 * @param array<string, mixed> $row
	 */
	$known = function ($table, array $row) {
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM ' . $table, $row + [
			'data_template_id'     => 3,
			'data_template_name'   => 'Interface Traffic',
			'data_source_name'     => 'traffic_in',
			'thold_enabled'        => 'on',
			'thold_per_enabled'    => 'on',
			'local_data_id'        => 4,
			'notify_extra'         => '',
			'notify_alert'         => '',
			'notify_warning_extra' => '',
			'notify_warning'       => '',
		]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT name', 'Interface Traffic');
	};

	test('a deleted template is logged with its data template and data source', function () use ($known) {
		// Given template 6
		$known('thold_template', ['thold_type' => 0]);

		// When its deletion is audited
		$lines = bdd_logs_cacti_lines(function () {
			plugin_thold_log_changes(6, 'deleted_template');
		});

		// Then the line names the template
		expect($lines)->toBe(['Template Deleted by User[poller] TH[6] DataTemplate[Interface Traffic] DataSource[traffic_in]']);
	});

	test('a change that is not known is not logged', function () {
		// Given a change type nothing handles
		// When it is audited
		$lines = bdd_logs_cacti_lines(function () {
			plugin_thold_log_changes(6, 'renamed_something');
		});

		// Then nothing is written
		expect($lines)->toBe([]);
	});

	test('the user named is the session user on the web, unknown without one, and the poller from the command line', function ($is_web, $session, $expected) use ($known) {
		// Given who is making the change
		$known('thold_data', []);

		if ($session !== null) {
			$_SESSION['sess_user_id'] = $session;
		}

		// When an enable is audited
		$lines = bdd_logs_cacti_lines(function () use ($is_web) {
			$GLOBALS['config']['is_web'] = $is_web;
			plugin_thold_log_changes(5, 'enabled_threshold');
		});

		// Then the line names the actor
		expect($lines[0])->toStartWith('Threshold Enabled by User[' . $expected . '] TH[5]');
	})->with([
		'a web user'            => [true, 4, '4'],
		'the web with no login' => [true, null, 'unknown'],
		'the poller'            => [false, null, 'poller'],
	]);

	test('a threshold that follows its template is logged in short', function () use ($known) {
		// Given a threshold that follows its template
		$known('thold_data', ['thold_type' => 0]);

		// When its save is audited
		$lines = bdd_logs_cacti_lines(function () {
			plugin_thold_log_changes(5, 'modified', ['id' => 5, 'template_enabled' => 'on']);
		});

		// Then the line says it uses the template and gives no limits
		expect($lines)->toBe(['Threshold Modified by User[poller] TH[5] DataTemplate[Interface Traffic] DataSource[traffic_in] Use Template[On]']);
	});

	test('a threshold saved for the first time is logged as created', function () use ($known) {
		// Given a threshold with no id before the save
		$known('thold_data', ['thold_type' => 0]);

		// When its save is audited
		$lines = bdd_logs_cacti_lines(function () {
			plugin_thold_log_changes(5, 'modified', ['id' => 0, 'template_enabled' => 'on']);
		});

		// Then it reads Created
		expect($lines[0])->toStartWith('Threshold Created by User[poller] TH[5]');
	});

	test('a baseline threshold is logged with its deviation settings', function () use ($known) {
		// Given a baseline threshold
		$known('thold_data', ['thold_type' => 1]);

		// When its save is audited
		$lines = bdd_logs_cacti_lines(function () {
			plugin_thold_log_changes(5, 'modified', [
				'id' => 5, 'template_enabled' => '', 'thold_type' => 1, 'bl_type' => 1, 'bl_cf' => 'MAX',
				'bl_ref_time_range' => 7200, 'bl_pct_up' => 25, 'bl_pct_down' => 15, 'bl_fail_trigger' => 3,
				'cdef' => 0, 'repeat_alert' => '',
			]);
		});

		// Then the baseline settings are listed
		expect($lines[0])->toContain('BL Type[1] BL CF[MAX] Range[7200] DevUp[25] DevDown[15] Trigger[3]');
	});

	test('a time based threshold is logged with its limits and trigger', function () use ($known) {
		// Given a time based threshold
		$known('thold_data', ['thold_type' => 2]);

		// When its save is audited
		$lines = bdd_logs_cacti_lines(function () {
			plugin_thold_log_changes(5, 'modified', [
				'id' => 5, 'template_enabled' => '', 'thold_type' => 2, 'time_hi' => 70, 'time_low' => 30,
				'time_fail_trigger' => 3, 'time_fail_length' => '', 'time_warning_hi' => 60, 'time_warning_low' => 40,
				'time_warning_fail_trigger' => 2, 'time_warning_fail_length' => '', 'cdef' => 0, 'repeat_alert' => '',
			]);
		});

		// Then the time based settings are listed
		expect($lines[0])->toContain('High[70] Low[30] Trigger[3]')
			->and($lines[0])->toContain('WarnHigh[60] WarnLow[40] WarnTrigger[2]');
	});
});

describe('Feature: old log rows and orphaned records are cleaned up', function () {
	test('the log change time is stored only when rows were removed', function ($removed, $stamped) {
		// Given a retention of 31 days and a delete that removes this many rows
		CactiStubs::$configOptions['thold_log_storage'] = '31';
		CactiStubs::willReturn('db_affected_rows', $removed);

		// When the cleanup runs
		thold_cleanup_log();

		// Then the views are told only when something went
		expect(isset(CactiStubs::$configOptions['time_last_change_thold_log']))->toBe($stamped);
	})->with([
		'rows removed'     => [12, true],
		'nothing to remove' => [0, false],
	]);

	test('the cleanup stamps only the change times of what it removed', function (array $affected, array $stamped) {
		// Given the number of rows each of the four deletions removes
		foreach ($affected as $rows) {
			CactiStubs::willReturn('db_affected_rows', $rows);
		}

		// When the cleanup runs
		thold_prune_old_data();

		// Then only the matching change times are stored
		$set = array_values(array_intersect(['time_last_change_thold_device', 'time_last_change_thold_log', 'time_last_change_thold'], array_keys(CactiStubs::$configOptions)));

		expect($set)->toBe($stamped);
	})->with([
		'nothing removed'                    => [[0, 0, 0, 0], []],
		'failure records of deleted devices' => [[2, 0, 0, 0], ['time_last_change_thold_device']],
		'log rows of deleted devices'        => [[0, 3, 0, 0], ['time_last_change_thold_log', 'time_last_change_thold']],
		'thresholds of deleted devices'      => [[0, 0, 1, 0], ['time_last_change_thold']],
		'thresholds of deleted graphs'       => [[0, 0, 0, 1], ['time_last_change_thold']],
	]);

	test('the notification queue is cleaned only when the queue is in use, and compacted when rows went', function ($queue, $removed, $statements) {
		// Given the queue setting and what the queue delete removes
		CactiStubs::$configOptions['thold_notification_queue'] = $queue;

		foreach ([0, 0, 0, 0, $removed] as $rows) {
			CactiStubs::willReturn('db_affected_rows', $rows);
		}

		// When the cleanup runs
		thold_prune_old_data();

		// Then the queue statements are the expected ones
		$queue_sql = array_values(array_filter(array_map(function ($call) {
			return preg_replace('/\s+/', ' ', $call['sql']);
		}, CactiStubs::callsTo('db_execute')), function ($sql) {
			return strpos($sql, 'notification_queue') !== false;
		}));

		expect($queue_sql)->toBe($statements);
	})->with([
		'queue off'                        => ['', 3, []],
		'queue on, nothing to remove'      => ['on', 0, ['DELETE FROM notification_queue WHERE event_processed = 1 AND event_processed_time < FROM_UNIXTIME(UNIX_TIMESTAMP()-3600)']],
		'queue on, processed rows removed' => ['on', 3, ['DELETE FROM notification_queue WHERE event_processed = 1 AND event_processed_time < FROM_UNIXTIME(UNIX_TIMESTAMP()-3600)', 'OPTIMIZE TABLE notification_queue']],
	]);
});

describe('Feature: the threshold views show tabs, ages and filters', function () {
	test('the tabs are Dashboard, Thresholds, Log and Device Status with the current one selected', function ($action, $selected) {
		// Given the page being viewed
		CactiStubs::$requestVars['action'] = $action;
		$GLOBALS['config']['url_path']     = '/cacti/';

		// When the tabs are drawn
		$html = bdd_logs_output('thold_tabs');

		// Then all four tabs are linked, the Dashboard first, and only the current one is selected
		preg_match_all("/<a class='tab( selected)?' href='([^']+)'>([^<]+)<\\/a>/", $html, $tabs, PREG_SET_ORDER);

		expect(array_column($tabs, 3))->toBe(['Dashboard', 'Thresholds', 'Log', 'Device Status'])
			->and(array_column($tabs, 2))->toBe([
				'/cacti/plugins/thold/thold_graph.php?action=dashboard',
				'/cacti/plugins/thold/thold_graph.php?action=thold',
				'/cacti/plugins/thold/thold_graph.php?action=log',
				'/cacti/plugins/thold/thold_graph.php?action=hoststat',
			])
			->and(array_values(array_filter(array_column($tabs, 3), fn($label, $i) => $tabs[$i][1] === ' selected', ARRAY_FILTER_USE_BOTH)))->toBe([$selected]);
	})->with([
		'dashboard'     => ['dashboard', 'Dashboard'],
		'thresholds'    => ['thold', 'Thresholds'],
		'log'           => ['log', 'Log'],
		'device status' => ['hoststat', 'Device Status'],
	]);

	test('the time in the current state is described by how long it has been', function ($instate, $alert, $expected) {
		// Given a threshold that has been in its state for this long (a negative number means that long before now)
		$instate = $instate === 'now' ? time() : $instate;

		// When the age is described
		$age = get_time_since_last_event(['local_data_id' => 4, 'instate' => $instate, 'thold_alert' => $alert]);

		// Then the wording follows the age and the alert state
		expect($age)->toBe($expected);
	})->with([
		'no time recorded'                  => ['', '0', '&lt; 1 Minute'],
		'under a minute'                    => [59, '0', '&lt; 1 Minute'],
		'a threshold just created'          => ['now', '0', 'Since Created'],
		'a normal threshold some time on'   => [5000, '0', '1 day'],
		'an alert some time on'             => [5000, '1', '1 day'],
		'a warning some time on'            => [5000, '2', '1 day'],
		'any other state some time on'      => [5000, '3', 'Never'],
	]);

	test('the recent window and refresh choices are labelled for the filter', function () {
		// Given the recent window and refresh choices
		// When their labels are read
		$times    = thold_recent_times();
		$refresh  = thold_refresh_intervals();

		// Then each choice has a readable label
		expect($times[3600])->toBe('1 Hour')
			->and($times[600])->toBe('10 Minutes')
			->and($refresh[0])->toBe('Never')
			->and($refresh[60])->toBe('1 Minute');
	});

	test('the status filter marks the current state and groups the severities', function ($state, $selected_value) {
		// Given the state currently chosen
		CactiStubs::$requestVars['state'] = $state;

		// When the filter cells are drawn
		$html = bdd_logs_output(function () {
			thold_filter_state_cells('Status');
		});

		// Then that option is selected, and the severities sit under By Status
		preg_match_all("/<option value='(-?\\d+)' selected>/", $html, $selected);

		expect($selected[1])->toBe([$selected_value])
			->and($html)->toContain("<label for='state'>Status</label>")
			->and($html)->toContain("<optgroup label='By Status'>")
			->and(substr_count($html, "<option value='10"))->toBe(8);
	})->with([
		'all'                 => ['-1', '-1'],
		'breached or triggered' => ['0', '0'],
		'a severity'          => ['103', '103'],
		'recovered'           => ['108', '108'],
	]);

	test('the rows per page filter marks the chosen size and Default when none is chosen', function ($rows, $selected_value) {
		// Given the chosen page size
		CactiStubs::$requestVars['rows'] = $rows;

		// When the cells are drawn
		$html = bdd_logs_output(function () {
			thold_filter_rows_cells('Thresholds', false, ['20' => '20', '50' => '50']);
		});

		// Then exactly that option is selected
		preg_match_all("/<option value='(-?\\d+)' selected>/", $html, $selected);

		expect($selected[1])->toBe([$selected_value]);
	})->with([
		'the default' => ['-1', '-1'],
		'fifty'       => ['50', '50'],
	]);

	test('the captions of the rows filter are escaped only when asked', function ($escape, $caption) {
		// Given a caption containing markup
		// When the cells are drawn
		$html = bdd_logs_output(function () use ($escape) {
			thold_filter_rows_cells('Rows', $escape, ['20' => '<20>']);
		});

		// Then it is escaped only for pages that ask for it
		expect($html)->toContain('>' . $caption . '</option>');
	})->with([
		'escaped'     => [true, '&lt;20&gt;'],
		'as given'    => [false, '<20>'],
	]);

	test('the site filter offers All, None and the sites, marking the chosen one', function ($site_id, $selected_text) {
		// Given two sites and the site chosen
		CactiStubs::$requestVars['site_id'] = $site_id;
		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM sites', [['id' => 1, 'name' => 'Berlin <DC>'], ['id' => 2, 'name' => 'Paris']]);

		// When the cells are drawn
		$html = bdd_logs_output(function () {
			thold_filter_site_cells('Site');
		});

		// Then the chosen entry is selected and site names are escaped
		preg_match_all("/<option value='(-?\\d+)' selected>([^<]*)</", $html, $selected);

		expect($selected[2])->toBe([$selected_text])
			->and($html)->toContain('>Berlin &lt;DC&gt;</option>');
	})->with([
		'all sites'   => ['-1', 'All'],
		'no site'     => ['0', 'None'],
		'a site'      => ['2', 'Paris'],
	]);

	test('the auto refresh filter offers each interval and marks the chosen one', function () {
		// Given a refresh of one minute
		CactiStubs::$requestVars['auto_refresh'] = '60';

		// When the cells are drawn
		$html = bdd_logs_output(function () {
			thold_filter_refresh_cells('Refresh');
		});

		// Then all six intervals are offered and one minute is selected
		expect(substr_count($html, '<option '))->toBe(6)
			->and($html)->toContain("<option value='60' selected>1 Minute</option>");
	});

	test('the search box shows what was searched for, escaped', function () {
		// Given a search containing markup
		CactiStubs::$requestVars['rfilter'] = "<b>'x'</b>";

		// When the box is drawn
		$html = bdd_logs_output(function () {
			thold_filter_search_cells('Search', 'rfilter', 30);
		});

		// Then the text is in the input value, escaped
		expect($html)->toContain("id='rfilter' size='30' value='&lt;b&gt;&#039;x&#039;&lt;/b&gt;'");
	});

	test('a sort string loses the characters that could change a query', function ($dirty, $clean) {
		// Given text typed into a sort or search field
		// When it is sanitised
		// Then the dangerous characters are removed or turned into spaces
		expect(sanitize_thold_sort_string($dirty))->toBe($clean);
	})->with([
		'quotes and backticks'  => ["it's `x` \"y\"", 'its x  y '],
		'comparison operators'  => ['a<b>c=d', 'a b c d'],
		'a statement separator' => ['a;b', 'a b'],
		'line breaks'           => ["a\nb\r\nc", 'a b  c'],
		'an address'            => ['see http://example.org/x now', 'see   now'],
	]);

	test('a duration code is shown as its label and anything unknown as it was', function ($type, $array_name) {
		// Given the labels of that kind of duration (loaded by the first conversion)
		plugin_thold_duration_convert(4, 1, $type);
		$labels = $GLOBALS[$array_name];
		$code   = array_key_last($labels);

		// When a code that has a label is converted
		$label = plugin_thold_duration_convert(4, $code, $type);

		// Then the label is returned, and a code with no label comes back unchanged
		expect($label)->toBe($labels[$code])
			->and(plugin_thold_duration_convert(4, 123456789, $type))->toBe(123456789);
	})->with([
		'repeat' => ['repeat', 'repeatarray'],
		'alert'  => ['alert', 'alertarray'],
		'time'   => ['time', 'timearray'],
	]);

	test('an empty duration is empty and an unknown kind of duration is returned unchanged', function () {
		// Given an empty code and a code of an unknown kind
		// When they are converted
		// Then the empty one is empty and the other is as it was
		expect(plugin_thold_duration_convert(4, '', 'alert'))->toBe('')
			->and(plugin_thold_duration_convert(4, 5, 'banana'))->toBe(5);
	});
});

describe('Feature: the plugin writes its own diagnostics to the Cacti log', function () {
	test('a message is written with the plugin prefix and a thread tag when given', function ($thread, $prefix) {
		// Given logging to the log file
		// When a message is written
		$lines = bdd_logs_cacti_lines(function () use ($thread) {
			thold_cacti_log('  threshold checked  ', $thread);
		}, [], true);

		// Then the line carries the prefix and the trimmed text
		expect($lines)->toBe([$prefix . ': threshold checked']);
	})->with([
		'without a thread' => ['', 'THOLD'],
		'with a thread'    => ['3', 'THOLD THREAD[3]'],
	]);

	test('nothing is written when the log is silent or goes only to syslog', function ($destination, $verbosity) {
		// Given a log setting that does not write the file
		// When a message is written
		$lines = bdd_logs_cacti_lines(function () {
			thold_cacti_log('threshold checked');
		}, ['log_destination' => $destination, 'log_verbosity' => $verbosity]);

		// Then the file stays empty
		expect($lines)->toBe([]);
	})->with([
		'verbosity none'    => [1, POLLER_VERBOSITY_NONE],
		'syslog only'       => [3, 3],
	]);

	test('a message can also be echoed with the elapsed time', function () {
		// Given a request to echo
		// When a message is written
		$printed = bdd_logs_output(function () {
			bdd_logs_cacti_lines(function () {
				thold_cacti_log('threshold checked', '', true);
			});
		});

		// Then the elapsed total and the plugin prefix are printed
		expect($printed)->toMatch('/^Total\[\d+\.\d{4}\] - THOLD: threshold checked\n$/');
	});

	test('program errors are logged at debug verbosity with where they happened', function () {
		// Given debug verbosity
		CactiStubs::$configOptions['log_verbosity'] = POLLER_VERBOSITY_DEBUG;

		// When the plugin's error handler receives a warning
		thold_error_handler(E_WARNING, 'something odd', '/var/www/cacti/plugins/thold/x.php', 12);

		// Then it is logged with its type and location
		expect(CactiStubs::$log)->toBe(["PROGERR: ERRNO:'2' TYPE:'Warning' MESSAGE:'something odd' IN FILE:'/var/www/cacti/plugins/thold/x.php' LINE NO:'12'"]);
	});

	test('program errors are not logged below debug verbosity', function () {
		// Given ordinary verbosity
		CactiStubs::$configOptions['log_verbosity'] = POLLER_VERBOSITY_MEDIUM;

		// When the error handler receives a warning
		thold_error_handler(E_WARNING, 'something odd', 'x.php', 12);

		// Then nothing is logged
		expect(CactiStubs::$log)->toBe([]);
	});

	test('two known harmless messages are never logged', function ($message) {
		// Given debug verbosity
		CactiStubs::$configOptions['log_verbosity'] = POLLER_VERBOSITY_DEBUG;

		// When the handler receives a message that only noise produces
		thold_error_handler(E_NOTICE, $message, 'x.php', 3);

		// Then it is dropped
		expect(CactiStubs::$log)->toBe([]);
	})->with([
		'a timezone notice'          => ['date_default_timezone_get(): something'],
		'a by-reference notice'      => ['Only variables should be passed by reference'],
	]);
});

test('MCP counts the status buckets of the requested graph on an up device', function () {
	thold_test_load(dirname(__DIR__, 2) . '/includes/mcp.php');
	CactiStubs::$allowedGraphs = [41, 42, 43, 44];
	CactiStubs::$configOptions['thold_recent_time'] = 600;
	$pdo = bdd_logs_database([
		['id' => 1, 'thold_alert' => 1, 'thold_hi' => 90, 'thold_fail_count' => 2],
		['id' => 2, 'thold_type' => 1, 'bl_alert' => 1, 'bl_fail_count' => 2],
		['id' => 3, 'thold_alert' => 1, 'thold_warning_hi' => 60, 'thold_warning_fail_count' => 2],
		['id' => 4, 'thold_alert' => 1, 'thold_hi' => 90],
		['id' => 5], ['id' => 6], ['id' => 7, 'acknowledgment' => 'on'],
		['id' => 8, 'thold_enabled' => 'off'], ['id' => 9], ['id' => 10], ['id' => 11],
	], [
		['threshold_id' => 5, 'status' => ST_RESTORAL, 'time' => time() - 60],
		['threshold_id' => 6, 'status' => ST_RESTORAL, 'time' => time() - 1200],
	]);
	$pdo->exec('CREATE TABLE graph_local (id INTEGER, host_id INTEGER)');
	$pdo->exec('CREATE TABLE host (id INTEGER, status INTEGER)');
	$pdo->exec('INSERT INTO host VALUES (1, 3), (2, 1)');
	$pdo->exec('INSERT INTO graph_local VALUES (41, 1), (42, 1), (43, 2), (44, 1)');
	$pdo->exec('ALTER TABLE thold_data ADD COLUMN local_graph_id INTEGER DEFAULT 41');
	$pdo->exec('UPDATE thold_data SET local_graph_id = 42 WHERE id = 10');
	$pdo->exec('UPDATE thold_data SET local_graph_id = 43 WHERE id = 11');
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data', function ($sql) use ($pdo) {
		$calls = CactiStubs::callsTo('db_fetch_assoc_prepared');
		$query = $pdo->prepare(str_replace('"', "'", $sql));
		$query->execute(end($calls)['params']);

		return $query->fetchAll(PDO::FETCH_ASSOC);
	});

	$counts = thold_mcp_graph_threshold_status(25, (object) ['graphId' => 41]);
	expect($counts)->toBe(['alert' => 1, 'baselineAlert' => 1, 'warning' => 1, 'notice' => 1,
		'recovered' => 1, 'ok' => 2, 'acknowledgment' => 1, 'disabled' => 1]);
	$empty = array_fill_keys(array_keys($counts), 0);
	expect(thold_mcp_graph_threshold_status(25, (object) ['graphId' => 42]))->toBe(array_replace($empty, ['ok' => 1]));
	expect(thold_mcp_graph_threshold_status(25, (object) ['graphId' => 43]))->toBe($empty);
	expect(thold_mcp_graph_threshold_status(25, (object) ['graphId' => 44]))->toBe($empty);
});
