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
 * Feature: an administrator edits, enables, disables and deletes thresholds.
 *
 * The edit form is validated by the rules of each threshold type, what is
 * posted is normalised into the row that is saved, and the device, graph and
 * data source hooks keep the thresholds in step with the objects they watch.
 */

uses(TestCase::class);

thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');
thold_test_load(dirname(__DIR__, 2) . '/setup.php');

if (!defined('POLLER_VERBOSITY_NONE')) {
	define('POLLER_VERBOSITY_NONE', 1);
}

// Cacti core helpers the form and hook code calls and the unit bootstrap does not provide.
if (!function_exists('form_input_validate')) {
	function form_input_validate($value, $name = '', $regexp = '', $allow_nulls = false, $custom_message = 3) {
		return $value;
	}
}

if (!function_exists('is_error_message')) {
	function is_error_message() {
		return CactiStubs::nextReturn('is_error_message', false);
	}
}

if (!function_exists('get_data_source_title')) {
	function get_data_source_title($local_data_id) {
		return 'Data source ' . $local_data_id;
	}
}

if (!function_exists('draw_edit_form')) {
	function draw_edit_form($array) {
		// Records the fields as GraphWizardTest's stand-in does, so whichever file loads first serves both.
		CactiStubs::record('draw_edit_form', '', $array['fields'] ?? []);
	}
}

beforeAll(function () {
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

afterEach(function () {
	unset($_SESSION['sess_user_id'], $GLOBALS['config']['is_web']);
});

/**
 * Validate a threshold save and report what the administrator would see.
 *
 * @param array<string, mixed> $save
 *
 * @return array{valid: bool, fields: array<int, string>, message: string}
 */
function bdd_editing_validate(array $save) {
	$_SESSION['sess_error_fields'] = [];

	$valid    = thold_validate_save($save, 'thold');
	$messages = array_column(array_column(CactiStubs::callsTo('raise_message'), 'params'), 0);
	$fields   = array_keys($_SESSION['sess_error_fields']);

	sort($fields);

	return ['valid' => $valid, 'fields' => $fields, 'message' => $messages[0] ?? ''];
}

/**
 * A time based threshold save with valid alert settings and no warning.
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function bdd_editing_time_save(array $overrides = []) {
	return $overrides + [
		'id'                       => 1,
		'thold_type'               => 2,
		'time_hi'                  => '90',
		'time_low'                 => '10',
		'time_fail_trigger'        => 2,
		'time_fail_length'         => 4,
		'time_warning_hi'          => '',
		'time_warning_low'         => '',
		'time_warning_fail_trigger' => 1,
		'time_warning_fail_length' => 1,
	];
}

/**
 * A Hi / Low threshold save with valid alert limits and no warning.
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function bdd_editing_hilow_save(array $overrides = []) {
	return $overrides + [
		'id'                => 1,
		'thold_type'        => 0,
		'thold_hi'          => '90',
		'thold_low'         => '10',
		'thold_warning_hi'  => '',
		'thold_warning_low' => '',
	];
}

/**
 * Program the lookups save_thold() makes for data source 4 (item 5) on graph 7 of device 3,
 * and post the edit form for a new Hi / Low threshold on it.
 *
 * @param array<string, string> $overrides Request values to change.
 *
 * @return void
 */
function bdd_editing_post(array $overrides = []) {
	CactiStubs::$allowedGraphs = [7];
	CactiStubs::$requestVars   = $overrides + [
		'id'                   => '0',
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
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT data_template_id, data_source_name', [
		'data_template_id' => 9,
		'data_source_name' => 'traffic_in',
	]);
}

/**
 * Save the posted form and return the row that was written.
 *
 * @return array<string, mixed>
 */
function bdd_editing_saved_row() {
	$return_url = null;

	save_thold($return_url);

	$saves = CactiStubs::callsTo('sql_save');

	return $saves[0]['params'] ?? [];
}

/**
 * The messages shown to the user, as [text, level].
 *
 * @return array<int, array{0: string, 1: int}>
 */
function bdd_editing_messages() {
	return array_map(function ($call) {
		return [$call['params'][0], $call['params'][1]];
	}, CactiStubs::callsTo('raise_message'));
}

/**
 * The statements issued through db_execute_prepared(), whitespace collapsed.
 *
 * @param string $fragment Keep only statements containing this text; '' keeps all.
 *
 * @return array<int, array{sql: string, params: array<int|string, mixed>}>
 */
function bdd_editing_writes($fragment = '') {
	$writes = [];

	foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
		$sql = preg_replace('/\s+/', ' ', $call['sql']);

		if ($fragment === '' || strpos($sql, $fragment) !== false) {
			$writes[] = ['sql' => $sql, 'params' => $call['params']];
		}
	}

	return $writes;
}

/**
 * Run a callable that logs changes and return the lines written to the Cacti log.
 *
 * @param callable $run
 *
 * @return array<int, string>
 */
function bdd_editing_change_log(callable $run) {
	$logfile = tempnam(sys_get_temp_dir(), 'thold-bdd');

	CactiStubs::$configOptions['thold_log_changes'] = 'on';
	CactiStubs::$configOptions['log_destination']   = 1;
	CactiStubs::$configOptions['log_verbosity']     = 3;
	CactiStubs::$configOptions['path_cactilog']     = $logfile;

	$GLOBALS['config']['is_web'] = false;

	$run();

	$lines = [];

	foreach (file($logfile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
		$lines[] = substr($line, strpos($line, 'THOLD: ') + 7);
	}

	unlink($logfile);

	return $lines;
}

/**
 * Run a callable and return what it printed.
 *
 * @param callable $callable
 *
 * @return string
 */
function bdd_editing_output(callable $callable) {
	ob_start();

	try {
		$callable();
	} finally {
		$output = (string) ob_get_clean();
	}

	return $output;
}

describe('Feature: a Hi / Low threshold is validated before it is saved', function () {
	test('the alert and warning limits must be consistent', function (array $overrides, $valid, array $fields) {
		// Given a Hi / Low save with these values
		$save = bdd_editing_hilow_save($overrides);

		// When it is validated
		$result = bdd_editing_validate($save);

		// Then it is accepted or refused, naming the fields to fix
		expect($result['valid'])->toBe($valid)
			->and($result['fields'])->toBe($fields);
	})->with([
		'a low alert limit alone'                  => [['thold_hi' => ''], true, []],
		'a high alert limit alone'                 => [['thold_low' => ''], true, []],
		'a zero low limit under a high limit'      => [['thold_low' => '0'], true, []],
		'a warning band inside the alert band'     => [['thold_warning_hi' => '80', 'thold_warning_low' => '20'], true, []],
		'a low limit equal to the high limit'      => [['thold_hi' => '50', 'thold_low' => '50'], false, ['thold_hi', 'thold_low']],
		'a warning high equal to the alert high'   => [['thold_warning_hi' => '90'], false, ['thold_hi', 'thold_warning_hi']],
		'a warning low equal to the alert low'     => [['thold_warning_low' => '10'], false, ['thold_low', 'thold_warning_low']],
		'a warning low above the warning high'     => [['thold_warning_hi' => '30', 'thold_warning_low' => '40'], false, ['thold_warning_hi', 'thold_warning_low']],
	]);

	test('every problem found is shown together in one message', function () {
		// Given a save with an impossible alert pair and an impossible warning pair
		$save = bdd_editing_hilow_save(['thold_hi' => '10', 'thold_low' => '50', 'thold_warning_hi' => '5', 'thold_warning_low' => '8']);

		// When it is validated
		$result = bdd_editing_validate($save);

		// Then one error message lists the problems separated by line breaks
		expect($result['valid'])->toBeFalse()
			->and(count(CactiStubs::callsTo('raise_message')))->toBe(1)
			->and($result['message'])->toContain("Impossible threshold: 'High Alert Threshold' smaller than the 'Low Alert Threshold'!<br>")
			->and($result['message'])->toContain("Impossible threshold: 'High Warning Threshold' smaller than the 'Low Warning Threshold'!");
	});
});

describe('Feature: a baseline threshold is validated before it is saved', function () {
	test('it needs a positive reference range and a deviation', function (array $overrides, $valid, array $fields) {
		// Given a baseline save with these values
		$save = $overrides + ['id' => 1, 'thold_type' => 1, 'bl_ref_time_range' => 3600, 'bl_pct_up' => '', 'bl_pct_down' => '20'];

		// When it is validated
		$result = bdd_editing_validate($save);

		// Then it is accepted or refused, naming the fields to fix
		expect($result['valid'])->toBe($valid)
			->and($result['fields'])->toBe($fields);
	})->with([
		'a downward deviation alone'      => [[], true, []],
		'an upward deviation alone'       => [['bl_pct_up' => '10', 'bl_pct_down' => ''], true, []],
		'a reference range of zero'       => [['bl_ref_time_range' => 0], false, ['bl_ref_time_range']],
		'a negative reference range'      => [['bl_ref_time_range' => -5], false, ['bl_ref_time_range']],
		'no deviation in either direction' => [['bl_pct_down' => ''], false, ['bl_pct_down', 'bl_pct_up']],
	]);
});

describe('Feature: a time based threshold is validated before it is saved', function () {
	test('the limits, triggers and lengths must be consistent', function (array $overrides, $valid, array $fields) {
		// Given a time based save with these values
		$save = bdd_editing_time_save($overrides);

		// When it is validated
		$result = bdd_editing_validate($save);

		// Then it is accepted or refused, naming the fields to fix
		expect($result['valid'])->toBe($valid)
			->and($result['fields'])->toBe($fields);
	})->with([
		'a low alert limit alone'                       => [['time_hi' => ''], true, []],
		'a warning band inside the alert band'          => [['time_warning_hi' => '80', 'time_warning_low' => '20'], true, []],
		'an alert trigger of zero'                      => [['time_fail_trigger' => 0], false, ['time_fail_trigger']],
		'a length shorter than the trigger'             => [['time_fail_length' => 1], false, ['time_fail_length', 'time_fail_trigger']],
		'a warning high above the alert high'           => [['time_warning_hi' => '95'], false, ['time_hi', 'time_warning_hi']],
		'a warning low below the alert low'             => [['time_warning_low' => '5'], false, ['time_low', 'time_warning_low']],
		'a warning without a warning trigger'           => [['time_warning_hi' => '80', 'time_warning_fail_trigger' => 0], false, ['time_warning_fail_trigger']],
		'a warning length shorter than its trigger'     => [['time_warning_hi' => '80', 'time_warning_fail_trigger' => 3, 'time_warning_fail_length' => 2], false, ['time_warning_fail_length', 'time_warning_fail_trigger']],
	]);
});

describe('Feature: values typed into the edit form are normalised', function () {
	test('a typed limit becomes a number', function ($posted, $expected) {
		// Given the administrator typed this into High Alert
		CactiStubs::$requestVars['thold_hi'] = $posted;

		// When the form value is read
		$value = trim_round_request_var('thold_hi', 4, 'thold_hi');

		// Then it is the number that is stored
		expect($value)->toBe($expected);
	})->with([
		'a plain number'               => ['90', 90.0],
		'a number padded with spaces'  => ['  12.5  ', 12.5],
		'more than four decimals'      => ['12.34567', 12.3457],
		'a negative number'            => ['-5.55555', -5.5556],
		'a thousands suffix'           => ['5K', 5000.0],
		'a millions suffix'            => ['1.5M', 1500000.0],
		'a milli suffix'               => ['250m', 0.25],
		'a literal zero'               => ['0', '0'],
		'nothing'                      => ['', ''],
		'only spaces'                  => ['   ', ''],
	]);

	test('a value that was never posted reads as empty', function () {
		// Given the field is absent from the form
		// When it is read
		// Then it is empty
		expect(trim_round_request_var('thold_hi', 4, 'thold_hi'))->toBe('');
	});

	test('rounding can be skipped', function () {
		// Given a long number
		CactiStubs::$requestVars['thold_hi'] = '12.34567';

		// When it is read with no digits requested
		// Then it is returned as typed
		expect(trim_round_request_var('thold_hi', 0, 'thold_hi'))->toBe('12.34567');
	});

	test('the text the administrator typed is remembered for redisplay', function () {
		// Given a limit typed with a unit
		CactiStubs::$requestVars['thold_hi'] = ' 5K ';

		// When it is read
		trim_round_request_var('thold_hi', 4, 'thold_hi');

		// Then the original entry is kept in the session under the field name
		expect($_SESSION['sess_field_values']['thold_hi'])->toBe('5K');
	});

	test('the wizard\'s empty first save is recognised by the absence of any threshold value', function (array $posted, $expected) {
		// Given the fields of the post
		CactiStubs::$requestVars = $posted;

		// When the request is examined
		$free = thold_request_is_value_free();

		// Then only a post with no threshold value is value free
		expect($free)->toBe($expected);
	})->with([
		'only the identity of the data source' => [['host_id' => '3', 'local_data_id' => '4', 'name' => 'x'], true],
		'a blank limit'                        => [['thold_hi' => ''], true],
		'a limit of only spaces'               => [['thold_hi' => '   '], true],
		'a limit'                              => [['thold_hi' => '90'], false],
		'a type of zero'                       => [['thold_type' => '0'], false],
		'a baseline deviation'                 => [['bl_pct_up' => '10'], false],
		'a time based length'                  => [['time_fail_length' => '4'], false],
	]);

	test('the form is reopened by values cast to integers', function (array $save, $expected) {
		// Given a save that failed validation
		// When the edit address is built
		$url = thold_edit_url($save);

		// Then the identifiers in the address are numbers
		expect($url)->toBe($expected);
	})->with([
		'a saved threshold with text after its id' => [['id' => '12abc'], 'thold.php?action=edit&header=false&id=12'],
		'a new threshold with nothing known'       => [['id' => 0], 'thold.php?action=edit&header=false&local_data_id=0&local_graph_id=0&host_id=0&data_template_id=0&data_template_rrd_id=0&thold_template_id=0'],
		'a new threshold with markup in a value'   => [['host_id' => '<b>3</b>', 'local_data_id' => '4'], 'thold.php?action=edit&header=false&local_data_id=4&local_graph_id=0&host_id=0&data_template_id=0&data_template_rrd_id=0&thold_template_id=0'],
	]);
});

describe('Feature: the edit form is saved as a threshold', function () {
	test('a blank trigger takes the configured default and a posted one is kept', function ($posted, $expected) {
		// Given an alert trigger default of 5
		CactiStubs::$configOptions['alert_trigger'] = '5';
		bdd_editing_post($posted);

		// When the form is saved
		$row = bdd_editing_saved_row();

		// Then the trigger is the posted value, or the default when blank
		expect($row['thold_fail_trigger'])->toBe($expected)
			->and($row['thold_warning_fail_trigger'])->toBe('5');
	})->with([
		'left blank' => [['thold_fail_trigger' => ''], '5'],
		'not posted' => [[], '5'],
		'posted'     => [['thold_fail_trigger' => '3'], '3'],
	]);

	test('time based lengths default to the configured length and never below one', function ($configured, $expected) {
		// Given the configured default length
		CactiStubs::$configOptions['thold_warning_time_fail_length'] = $configured;
		bdd_editing_post();

		// When the form is saved with no lengths
		$row = bdd_editing_saved_row();

		// Then the length is the default, at least one
		expect($row['time_fail_length'])->toBe($expected)
			->and($row['time_warning_fail_length'])->toBe($expected);
	})->with([
		'a configured length' => ['4', '4'],
		'nothing configured'  => ['', 1],
	]);

	test('baseline settings default to the configured range and trigger', function () {
		// Given configured baseline defaults
		CactiStubs::$configOptions['alert_bl_timerange_def'] = '86400';
		CactiStubs::$configOptions['alert_bl_trigger']       = '2';
		bdd_editing_post();

		// When the form is saved with no baseline values
		$row = bdd_editing_saved_row();

		// Then the defaults are saved and the baseline is marked for recomputation
		expect($row['bl_ref_time_range'])->toBe('86400')
			->and($row['bl_fail_trigger'])->toBe('2')
			->and($row['bl_thold_valid'])->toBe('0');
	});

	test('limits are saved as numbers with units expanded and rounded', function () {
		// Given limits typed with a unit and with many decimals
		bdd_editing_post(['thold_hi' => '2G', 'thold_low' => '10.123456']);

		// When the form is saved
		$row = bdd_editing_saved_row();

		// Then the stored limits are numbers
		expect($row['thold_hi'])->toBe(2000000000.0)
			->and($row['thold_low'])->toBe(10.1235);
	});

	test('the acknowledgment choice decides the reset and persist flags', function ($choice, $reset, $persist) {
		// Given the acknowledgment option chosen on the form (none posted when null)
		bdd_editing_post($choice === null ? [] : ['acknowledgment' => $choice]);

		// When the form is saved
		$row = bdd_editing_saved_row();

		// Then the flags follow the choice
		expect($row['reset_ack'])->toBe($reset)
			->and($row['persist_ack'])->toBe($persist);
	})->with([
		'none'            => ['none', '', ''],
		'reset'           => ['reset_ack', 'on', ''],
		'persist'         => ['persist_ack', '', 'on'],
		'nothing posted'  => [null, '', ''],
	]);

	test('a tick box is saved as on when posted and off when absent', function ($field, $column, $absent, $present) {
		// Given the tick box left unposted
		bdd_editing_post();
		$without = bdd_editing_saved_row();

		// And the same form with the tick box ticked
		CactiStubs::reset();
		bdd_editing_post([$field => 'on']);
		$with = bdd_editing_saved_row();

		// Then the saved column flips
		expect($without[$column])->toBe($absent)
			->and($with[$column])->toBe($present);
	})->with([
		'exempt from maintenance'   => ['exempt', 'exempt', '', 'on'],
		'send restoral email'       => ['restored_alert', 'restored_alert', '', 'on'],
		'skip graph scaling'        => ['skipscale', 'skipscale', '', 'on'],
		'syslog'                    => ['syslog_enabled', 'syslog_enabled', '', 'on'],
		'show units'                => ['show_units', 'show_units', 'off', 'on'],
	]);

	test('a threshold without a template is always enabled and one with a template only when ticked', function ($overrides, $expected) {
		// Given an existing threshold on a viewable graph
		bdd_editing_post($overrides + ['id' => '5']);
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT local_graph_id, local_data_id', ['local_graph_id' => 7, 'local_data_id' => 4]);

		// When the form is saved
		$row = bdd_editing_saved_row();

		// Then the enabled flag follows the template rules
		expect($row['thold_enabled'])->toBe($expected);
	})->with([
		'no template'                      => [['thold_template_id' => '0'], 'on'],
		'a template, enabled ticked'       => [['thold_template_id' => '3', 'thold_enabled' => 'on'], 'on'],
		'a template, enabled not ticked'   => [['thold_template_id' => '3'], 'off'],
	]);

	test('quotes and backslashes are removed from the SNMP event text', function () {
		// Given SNMP event fields typed with quoting characters
		bdd_editing_post(['snmp_event_category' => " it's \"core\"\\x ", 'snmp_event_description' => 'a\'b"c\\d']);

		// When the form is saved
		$row = bdd_editing_saved_row();

		// Then the stored text carries none of them
		expect($row['snmp_event_category'])->toBe('its corex')
			->and($row['snmp_event_description'])->toBe('abcd')
			->and(CactiStubs::$requestFilters)->not->toHaveKey('snmp_event_category');
	});

	test('SNMP event severities default when the form does not carry them', function ($overrides, $alert, $warning) {
		// Given a form with or without severities
		bdd_editing_post($overrides);

		// When it is saved
		$row = bdd_editing_saved_row();

		// Then the defaults are 4 and 3
		expect($row['snmp_event_severity'])->toBe($alert)
			->and($row['snmp_event_warning_severity'])->toBe($warning);
	})->with([
		'not posted' => [[], 4, 3],
		'posted'     => [['snmp_event_severity' => '2', 'snmp_event_warning_severity' => '1'], '2', '1'],
	]);

	test('a blank name falls back to the data source description pattern', function () {
		// Given a form with no name and a data source whose description is known
		bdd_editing_post(['name' => '']);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT name_cache', 'eth0 traffic');

		// When it is saved
		$row = bdd_editing_saved_row();

		// Then the pattern is stored and its expansion is cached
		expect($row['name'])->toBe('|data_source_description| [|data_source_name|]')
			->and($row['name_cache'])->toBe('eth0 traffic [traffic_in]');
	});

	test('the notification contacts chosen on the form replace the previous ones', function () {
		// Given two contacts ticked
		bdd_editing_post(['notify_accounts' => [4, 8]]);
		CactiStubs::willReturn('sql_save', 12);

		// When the form is saved
		$return_url = null;
		save_thold($return_url);

		// Then the old contacts are removed and each chosen one is inserted for the threshold
		expect(array_column(bdd_editing_writes('plugin_thold_threshold_contact'), 'params'))->toBe([[12], [12, 4], [12, 8]]);
	});

	test('a form with no contact ticked clears the contacts', function () {
		// Given no contacts posted
		bdd_editing_post();
		CactiStubs::willReturn('sql_save', 12);

		// When the form is saved
		$return_url = null;
		save_thold($return_url);

		// Then only the delete is issued
		expect(array_column(bdd_editing_writes('plugin_thold_threshold_contact'), 'params'))->toBe([[12]]);
	});

	test('the administrator is told whether a threshold was created or updated', function ($id, $expected) {
		// Given a new or an existing threshold
		bdd_editing_post(['id' => $id]);
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT local_graph_id, local_data_id', ['local_graph_id' => 7, 'local_data_id' => 4]);

		// When the form is saved
		$return_url = null;
		$result     = save_thold($return_url);

		// Then the matching message is shown and the threshold id returned
		expect($result)->toBe(1)
			->and(bdd_editing_messages())->toBe([[$expected, 1]]);
	})->with([
		'new'      => ['0', 'Created Threshold: Traffic'],
		'existing' => ['5', 'Record Updated'],
	]);

	test('only a new threshold marks the thresholds as changed', function ($id, $stamped) {
		// Given a new or an existing threshold
		bdd_editing_post(['id' => $id]);
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT local_graph_id, local_data_id', ['local_graph_id' => 7, 'local_data_id' => 4]);

		// When the form is saved
		bdd_editing_saved_row();

		// Then the change time is stored only for the new threshold
		expect(isset(CactiStubs::$configOptions['time_last_change_thold']))->toBe($stamped);
	})->with([
		'new'      => ['', true],
		'existing' => ['5', false],
	]);

	test('a missing template target leaves the posted threshold untouched', function () {
		bdd_editing_post(['id' => '5', 'template_enabled' => 'on']);
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT local_graph_id, local_data_id', ['local_graph_id' => 7, 'local_data_id' => 4]);
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT id, thold_template_id', false);

		$return_url = null;

		expect(save_thold($return_url))->toBeFalse()
			->and(bdd_editing_writes('UPDATE thold_data'))->toBeEmpty()
			->and(array_column(bdd_editing_messages(), 0))->toContain('The Threshold could not be saved');
	});

	test('a save the database refuses is not reported as a success', function () {
		// Given a database that refuses the row
		bdd_editing_post();
		CactiStubs::willReturn('sql_save', false);

		// When the form is saved
		$return_url = null;
		$result     = save_thold($return_url);

		// Then the administrator is told the save failed, not that it succeeded
		$texts = array_column(bdd_editing_messages(), 0);

		expect($result)->toBeFalsy()
			->and($texts)->not->toContain('Created Threshold')
			->and($texts)->not->toContain('Record Updated')
			->and($texts)->toContain('The Threshold could not be saved')
			->and(bdd_editing_writes('plugin_thold_threshold_contact'))->toBeEmpty();
	});
});

describe('Feature: a threshold is enabled or disabled', function () {
	test('enabling switches the threshold on and clears its alert state', function () {
		// Given a threshold on a viewable graph
		CactiStubs::$allowedGraphs = [2];
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT local_graph_id, local_data_id', ['local_graph_id' => 2, 'local_data_id' => 4]);
		CactiStubs::willAlwaysReturn('api_user_realm_auth', true);

		// When it is enabled
		thold_threshold_enable(7);

		// Then the per-threshold flag is on and every counter and alert is reset
		$updates = bdd_editing_writes('UPDATE thold_data');

		expect($updates)->toHaveCount(1)
			->and($updates[0]['params'])->toBe([7])
			->and($updates[0]['sql'])->toContain("thold_per_enabled = 'on'")
			->and($updates[0]['sql'])->toContain('thold_fail_count = 0, thold_warning_fail_count = 0, bl_fail_count = 0, thold_alert = 0, bl_alert = 0');
	});

	test('disabling switches the threshold off and clears its alert state', function () {
		// Given a threshold on a viewable graph
		CactiStubs::$allowedGraphs = [2];
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT local_graph_id, local_data_id', ['local_graph_id' => 2, 'local_data_id' => 4]);
		CactiStubs::willAlwaysReturn('api_user_realm_auth', true);

		// When it is disabled
		thold_threshold_disable(7);

		// Then the per-threshold flag is cleared and every counter and alert is reset
		$updates = bdd_editing_writes('UPDATE thold_data');

		expect($updates)->toHaveCount(1)
			->and($updates[0]['sql'])->toContain("thold_per_enabled = ''")
			->and($updates[0]['sql'])->toContain('thold_alert = 0, bl_alert = 0');
	});
});

describe('Feature: thresholds are deleted', function () {
	test('removing a threshold deletes its row, contacts and queued daemon data', function () {
		// Given threshold 5
		// When it is removed
		thold_api_thold_remove(5);

		// Then its row, its contacts and its daemon data go
		$writes = bdd_editing_writes();

		expect(array_column($writes, 'params'))->toBe([[5], [5], [5]])
			->and($writes[0]['sql'])->toStartWith('DELETE FROM thold_data')
			->and($writes[1]['sql'])->toStartWith('DELETE FROM plugin_thold_threshold_contact')
			->and($writes[2]['sql'])->toStartWith('DELETE FROM plugin_thold_daemon_data');
	});

	test('thresholds whose data source is gone are deleted and each deletion is logged', function () {
		// Given two thresholds whose data source no longer exists
		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM thold_data AS td', [
			['id' => 5, 'data_template_rrd_id' => 0, 'local_data_id' => 4],
			['id' => 6, 'data_template_rrd_id' => 0, 'local_data_id' => 9],
		]);
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_data', ['data_template_id' => 3, 'data_source_name' => 'traffic_in']);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT name', 'Interface Traffic');

		// When the cleanup runs
		$lines = bdd_editing_change_log('delete_old_thresholds');

		// Then each is logged with the reason and removed
		expect($lines)->toBe([
			'Threshold Deleted by User[poller] TH[5] DataTemplate[Interface Traffic] DataSource[traffic_in] Note[Auto-delete due to Data Source removal]',
			'Threshold Deleted by User[poller] TH[6] DataTemplate[Interface Traffic] DataSource[traffic_in] Note[Auto-delete due to Data Source removal]',
		])->and(count(bdd_editing_writes('DELETE FROM thold_data')))->toBe(2);
	});

	test('the cleanup deletes nothing when every threshold still has its data source', function () {
		// Given no orphaned thresholds
		// When the cleanup runs
		delete_old_thresholds();

		// Then nothing is deleted
		expect(bdd_editing_writes())->toBe([]);
	});

	test('removing data sources removes their thresholds and returns the ids unchanged', function () {
		// Given thresholds 5 and 6 watch the data sources being removed
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'WHERE local_data_id IN', [['id' => 5], ['id' => 6]]);
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_data', ['data_template_id' => 3, 'data_source_name' => 'traffic_in']);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT name', 'Interface Traffic');
		$returned = null;

		// When the data sources are removed
		$lines = bdd_editing_change_log(function () use (&$returned) {
			$returned = thold_data_source_remove([4, 9]);
		});

		// Then the thresholds are looked up by data source, logged and deleted
		$lookup = CactiStubs::callsTo('db_fetch_assoc_prepared')[0];

		expect($returned)->toBe([4, 9])
			->and($lookup['sql'])->toContain('local_data_id IN (?, ?)')
			->and($lookup['params'])->toBe([4, 9])
			->and($lines[0])->toBe('Threshold Deleted by User[poller] TH[5] DataTemplate[Interface Traffic] DataSource[traffic_in] Note[Deleted due to Data Source removal]')
			->and(array_column(bdd_editing_writes('DELETE FROM thold_data'), 'params'))->toBe([[5], [6]]);
	});

	test('removing data sources that have no thresholds deletes nothing', function () {
		// Given no thresholds on the data sources
		// When they are removed
		$returned = thold_data_source_remove([4]);

		// Then nothing is deleted
		expect($returned)->toBe([4])
			->and(bdd_editing_writes())->toBe([]);
	});
});

describe('Feature: device actions and saves keep thresholds in step with devices', function () {
	test('the Apply Thresholds confirmation lists the selected devices', function () {
		// Given the Apply Thresholds action on two devices
		$save = ['drp_action' => 'thold', 'host_list' => '<li>core-1</li><li>edge-2</li>'];

		// When the confirmation is drawn
		$html = bdd_editing_output(function () use ($save, &$returned) {
			$returned = thold_device_action_prepare($save);
		});

		// Then the devices are listed under the prompt and the payload is returned
		expect($html)->toContain("Click 'Continue' to apply all appropriate Thresholds to these Device(s).")
			->and($html)->toContain('<li>core-1</li><li>edge-2</li>')
			->and($returned)->toBe($save);
	});

	test('no threshold confirmation is drawn for a user without the thresholds realm', function ($function, $save) {
		// Given a user without the Configure Thresholds realm
		CactiStubs::willAlwaysReturn('api_user_realm_auth', false);

		// When the confirmation hook runs for a threshold action
		$html = bdd_editing_output(function () use ($function, $save, &$returned) {
			$returned = $function($save);
		});

		// Then nothing is printed and the payload is returned unchanged
		expect($html)->toBe('')
			->and($returned)->toBe($save);
	})->with([
		'devices'      => ['thold_device_action_prepare', ['drp_action' => 'thold', 'host_list' => '<li>core-1</li>']],
		'data sources' => ['thold_data_source_action_prepare', ['drp_action' => 'plugin_thold_create', 'ds_array' => [4]]],
		'graphs'       => ['thold_graphs_action_prepare', ['drp_action' => 'plugin_thold_create', 'graph_array' => [7]]],
	]);

	test('another device action is not drawn', function () {
		// Given a different action
		$save = ['drp_action' => 'delete', 'host_list' => '<li>core-1</li>'];

		// When the confirmation hook runs
		$html = bdd_editing_output(function () use ($save, &$returned) {
			$returned = thold_device_action_prepare($save);
		});

		// Then nothing is printed
		expect($html)->toBe('')
			->and($returned)->toBe($save);
	});

	test('disabling a device disables its thresholds and enabling it enables them', function ($was, $now, $statement, $logged) {
		// Given a device that is saved with a changed disabled state
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT disabled', ['disabled' => $was]);
		$returned = null;

		// When the device is saved
		$lines = bdd_editing_change_log(function () use ($now, &$returned) {
			$returned = thold_api_device_save(['id' => 9, 'disabled' => $now]);
		});

		// Then its thresholds follow, the change is logged and the save is handed back
		$updates = bdd_editing_writes('UPDATE thold_data');

		expect($updates)->toHaveCount(1)
			->and($updates[0]['sql'])->toBe($statement)
			->and($updates[0]['params'])->toBe([9])
			->and($lines)->toBe([$logged])
			->and($returned['id'])->toBe(9);
	})->with([
		'being disabled' => ['', 'on', 'UPDATE thold_data SET thold_enabled = "off" WHERE host_id = ?', 'Device Disabled by User[poller] Device[9]'],
		'being enabled'  => ['on', '', 'UPDATE thold_data SET thold_enabled = "on" WHERE host_id = ?', 'Device Enabled by User[poller] Device[9]'],
	]);

	test('a device saved with the same disabled state leaves its thresholds alone', function ($id, $was) {
		// Given a device whose disabled state does not change, or one that is brand new
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT disabled', ['disabled' => $was]);

		// When it is saved
		thold_api_device_save(['id' => $id, 'disabled' => '']);

		// Then no threshold is touched
		expect(bdd_editing_writes('UPDATE thold_data'))->toBe([]);
	})->with([
		'an unchanged device' => [9, ''],
		'a new device'        => [0, 'on'],
	]);

	test('partial device saves preserve omitted notification settings and accept zero', function () {
		$device = ['id' => 9, 'thold_host_email' => 4, 'thold_send_email' => 2];

		expect(thold_api_device_save($device))->toBe($device);
		CactiStubs::$requestVars = ['thold_send_email' => '0'];

		expect(thold_api_device_save($device))->toBe(array_replace($device, ['thold_send_email' => '0']));
	});

	test('the notification settings of the device form are carried into the saved device', function () {
		// Given the device form with the plugin's three settings
		CactiStubs::$requestVars = ['thold_send_email' => '2', 'thold_host_email' => '7', 'thold_failure_count' => '3'];
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT disabled', ['disabled' => '']);

		// When the device is saved
		$save = thold_api_device_save(['id' => 9, 'disabled' => '']);

		// Then they are part of the saved row
		expect([$save['thold_send_email'], $save['thold_host_email'], $save['thold_failure_count']])->toBe(['2', '7', '3']);
	});
});

describe('Feature: the Console data source list links to thresholds', function () {
	test('a data source that has a threshold links to it', function () {
		// Given data source 4 already has threshold 9
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT id FROM thold_data', 9);

		// When the row is rendered
		$row = thold_data_sources_table(['local_data_id' => 4, 'host_id' => 3, 'data_template_name' => 'Interface Traffic']);

		// Then the template name links to the threshold's edit form
		expect($row['data_template_name'])->toContain("href='plugins/thold/thold.php?action=edit&amp;id=9'")
			->and($row['data_template_name'])->toContain('>Interface Traffic</a>');
	});

	test('a data source on a graph without a threshold links to creating one', function () {
		// Given a graph that draws the data source and a data template
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT id FROM thold_data', 0);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT DISTINCT gl.id', 7);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT data_template_id', 21);

		// When the row is rendered
		$row = thold_data_sources_table(['local_data_id' => 4, 'host_id' => 3, 'data_template_name' => 'Interface Traffic']);

		// Then the link carries the device, graph and data source of the new threshold
		expect($row['data_template_name'])->toContain('local_data_id=4&amp;host_id=3&amp;data_template_id=21&amp;data_template_rrd_id=&amp;local_graph_id=7&amp;thold_template_id=0');
	});

	test('a data source that no graph draws is left as it is', function () {
		// Given no threshold and no graph
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT id FROM thold_data', 0);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT DISTINCT gl.id', 0);

		// When the row is rendered
		$row = thold_data_sources_table(['local_data_id' => 4, 'host_id' => 3, 'data_template_name' => 'Interface Traffic']);

		// Then the name is not a link
		expect($row['data_template_name'])->toBe('Interface Traffic');
	});

	test('a row without a data source is untouched and costs no query', function () {
		// Given a row with no local data id
		$source = ['host_id' => 3, 'data_template_name' => 'Interface Traffic'];

		// When it is rendered
		// Then it is returned as it came
		expect(thold_data_sources_table($source))->toBe($source)
			->and(CactiStubs::callsTo('db_fetch_cell_prepared'))->toBe([]);
	});

	test('the name shown in the link is escaped, and a missing name reads None', function ($name, $shown) {
		// Given a data source with a threshold and this template name
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT id FROM thold_data', 9);

		// When the row is rendered
		$row = thold_data_sources_table(['local_data_id' => 4, 'host_id' => 3, 'data_template_name' => $name]);

		// Then the link text is safe
		expect($row['data_template_name'])->toContain('>' . $shown . '</a>');
	})->with([
		'markup in the name' => ['<script>x</script>', '&lt;script&gt;x&lt;/script&gt;'],
		'no name'            => ['', '<em>None</em>'],
	]);

	test('the new graphs page offers an Auto-create Thresholds link for its device', function () {
		// Given the new graphs page of device 4
		CactiStubs::$requestVars['host_id'] = '4';
		$GLOBALS['config']['url_path']      = '/cacti/';

		// When the link is drawn
		$html = bdd_editing_output('thold_graphs_new');

		// Then it posts the autocreate action for that device
		expect($html)->toContain('data-url="/cacti/plugins/thold/thold.php?action=autocreate&amp;host_id=4"')
			->and($html)->toContain('tholdPostAction(')
			->and($html)->toContain('Auto-create Thresholds');
	});
});

describe('Feature: a user\'s email address is kept as a threshold contact', function () {
	test('a failed user save leaves the contacts alone', function () {
		// Given the core reports a validation error for the user form
		CactiStubs::willReturn('is_error_message', true);
		CactiStubs::$requestVars['email_address'] = 'ops@example.org';

		// When the user save hook runs
		$save = thold_user_admin_setup_sql_save(['id' => 3]);

		// Then nothing is written
		expect($save)->toBe(['id' => 3])
			->and(bdd_editing_writes())->toBe([]);
	});

	test('a user who already has a contact gets that contact updated', function () {
		// Given user 3 with contact 8 and a new address
		CactiStubs::$requestVars['email_address'] = 'ops@example.org';
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM plugin_thold_contacts', 8);

		// When the user is saved
		thold_user_admin_setup_sql_save(['id' => 3]);

		// Then the contact row is replaced in place
		$writes = bdd_editing_writes('REPLACE INTO plugin_thold_contacts');

		expect($writes)->toHaveCount(1)
			->and($writes[0]['params'])->toBe([8, 3, 'ops@example.org']);
	});

	test('a user without a contact gets one', function () {
		// Given user 3 with no contact
		CactiStubs::$requestVars['email_address'] = 'ops@example.org';

		// When the user is saved
		thold_user_admin_setup_sql_save(['id' => 3]);

		// Then a new contact row is inserted for them
		$writes = bdd_editing_writes('REPLACE INTO plugin_thold_contacts');

		expect($writes)->toHaveCount(1)
			->and($writes[0]['params'])->toBe([3, 'ops@example.org']);
	});

	test('a user created in the same save gets their contact under the new id', function () {
		// Given a new user whose row is saved first and receives id 11
		CactiStubs::$requestVars['email_address'] = 'ops@example.org';
		CactiStubs::willReturn('sql_save', 11);

		// When the user is saved
		$save   = thold_user_admin_setup_sql_save(['id' => 0]);
		$writes = bdd_editing_writes('REPLACE INTO plugin_thold_contacts');

		// Then the contact is stored for that id and the id is handed back
		expect($save['id'])->toBe(11)
			->and(CactiStubs::callsTo('sql_save')[0]['sql'])->toBe('user_auth')
			->and($writes[0]['params'])->toBe([11, 'ops@example.org']);
	});

	test('a new user the database refuses gets no contact', function () {
		// Given a new user whose row the database refuses
		CactiStubs::$requestVars['email_address'] = 'ops@example.org';
		CactiStubs::willReturn('sql_save', false);

		// When the user is saved
		$save = thold_user_admin_setup_sql_save(['id' => 0]);

		// Then no contact is looked up or written and the save is handed back unchanged
		expect($save)->toBe(['id' => 0])
			->and(CactiStubs::callsTo('db_fetch_cell_prepared'))->toBe([])
			->and(bdd_editing_writes())->toBe([]);
	});

	test('a user form with no email field leaves the contacts alone', function () {
		// Given a form without an email field
		// When the user is saved
		$save = thold_user_admin_setup_sql_save(['id' => 3]);

		// Then nothing is written
		expect($save)->toBe(['id' => 3])
			->and(bdd_editing_writes())->toBe([]);
	});
});

describe('Feature: the bulk create-from-template confirmation lists what will be created', function () {
	/**
	 * Program the lookups so that the first selected item has a template and the second does not.
	 *
	 * @return void
	 */
	$data_source_lookups = function () {
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT data_template_id', function () {
			$calls = CactiStubs::callsTo('db_fetch_cell_prepared');

			return end($calls)['params'][0] === 4 ? 21 : 22;
		});
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_template', function () {
			$calls = CactiStubs::callsTo('db_fetch_assoc_prepared');

			return end($calls)['params'][0] === 21 ? [['id' => 1]] : [];
		});
	};

	test('another action is handed back unchanged', function ($function, $key) {
		// Given a different bulk action
		$save = ['drp_action' => 'delete', $key => [4]];

		// When the confirmation hook runs
		$html = bdd_editing_output(function () use ($function, $save, &$returned) {
			$returned = $function($save);
		});

		// Then nothing is printed
		expect($html)->toBe('')
			->and($returned)->toBe($save);
	})->with([
		'data sources' => ['thold_data_source_action_prepare', 'ds_array'],
		'graphs'       => ['thold_graphs_action_prepare', 'graph_array'],
	]);

	test('data sources with a template are listed and those without are called out', function () use ($data_source_lookups) {
		// Given one selected data source with a template and one without
		$data_source_lookups();

		// When the confirmation is drawn
		$html = bdd_editing_output(function () {
			thold_data_source_action_prepare(['drp_action' => 'plugin_thold_create', 'ds_array' => [4, 5]]);
		});

		// Then both groups are named and a template picker is offered
		expect($html)->toContain('The following Data Sources have no Threshold Templates associated with them')
			->and($html)->toContain('<li>Data source 5</li></ul>')
			->and($html)->toContain("Click 'Continue' to create Thresholds for these Data Sources?")
			->and($html)->toContain('<li>Data source 4</li>')
			->and(count(CactiStubs::callsTo('draw_edit_form')))->toBe(1);
	});

	test('data sources none of which have a template get no template picker', function () {
		// Given selected data sources with no templates
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT data_template_id', 22);

		// When the confirmation is drawn
		$html = bdd_editing_output(function () {
			thold_data_source_action_prepare(['drp_action' => 'plugin_thold_create', 'ds_array' => [4]]);
		});

		// Then the page says none can be created and offers no picker
		expect($html)->toContain('There are no Threshold Templates associated with the following Data Sources')
			->and(CactiStubs::callsTo('draw_edit_form'))->toBe([]);
	});

	test('graphs none of which have a template get no template picker', function () {
		// Given a selected graph whose data template has no threshold template
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT DISTINCT dtr.data_template_id', [['data_template_id' => 22]]);

		// When the confirmation is drawn
		$html = bdd_editing_output(function () {
			thold_graphs_action_prepare(['drp_action' => 'plugin_thold_create', 'graph_array' => [7]]);
		});

		// Then the page says none can be created and offers no picker
		expect($html)->toContain('There are no Threshold Templates associated with the following Graphs')
			->and(CactiStubs::callsTo('draw_edit_form'))->toBe([]);
	});

	test('graphs with a template are listed and the picker is limited to their data templates', function () {
		// Given a selected graph whose data template 21 has a threshold template
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT DISTINCT dtr.data_template_id', [['data_template_id' => 21]]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT id FROM thold_template', [['id' => 1]]);

		// When the confirmation is drawn
		$html = bdd_editing_output(function () {
			thold_graphs_action_prepare(['drp_action' => 'plugin_thold_create', 'graph_array' => [7]]);
		});

		// Then the graph is listed and the picker is drawn
		expect($html)->toContain("Press 'Continue' if you wish to create Threshold(s) for these Graph(s)")
			->and($html)->toContain('<li>Traffic - eth0</li>')
			->and(count(CactiStubs::callsTo('draw_edit_form')))->toBe(1);
	});
});
