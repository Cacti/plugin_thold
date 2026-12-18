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
 * Pins every message and highlighted field thold_validate_save() produces for
 * each threshold type. The expected results in
 * tests/Fixtures/validate/outcomes.json were captured from the code before its
 * repeated message-and-field blocks were folded into a helper.
 */

require_once dirname(__DIR__, 2) . '/includes/functions.php';

/**
 * The save arrays under test, keyed by scenario name.
 *
 * @return array<string, array<string, mixed>>
 */
function thold_validate_scenarios() {
	$hilo = ['id' => 1, 'thold_type' => 0, 'thold_warning_hi' => '', 'thold_warning_low' => ''];
	$time = ['id' => 1, 'thold_type' => 2, 'time_warning_hi' => '', 'time_warning_low' => '', 'time_fail_trigger' => 1, 'time_fail_length' => 1];

	return [
		'hilo valid'                 => ['thold_hi' => '90', 'thold_low' => '10'] + $hilo,
		'hilo no limits'             => ['thold_hi' => '', 'thold_low' => ''] + $hilo,
		'hilo inverted with warning' => ['thold_hi' => '10', 'thold_low' => '20', 'thold_warning_hi' => '5', 'thold_warning_low' => '8'] + $hilo,
		'hilo warning outside alert' => ['thold_hi' => '90', 'thold_low' => '10', 'thold_warning_hi' => '95', 'thold_warning_low' => '5'] + $hilo,
		'hilo without values'        => $hilo,
		'baseline valid'             => ['id' => 1, 'thold_type' => 1, 'bl_ref_time_range' => 86400, 'bl_pct_up' => 10, 'bl_pct_down' => ''],
		'baseline empty'             => ['id' => 1, 'thold_type' => 1, 'bl_ref_time_range' => 0, 'bl_pct_up' => '', 'bl_pct_down' => ''],
		'time valid'                 => ['time_hi' => '90', 'time_low' => '10'] + $time,
		'time everything wrong'      => ['time_hi' => '', 'time_low' => '', 'time_fail_trigger' => 0, 'time_fail_length' => -1, 'time_warning_hi' => '5', 'time_warning_low' => '8', 'time_warning_fail_trigger' => 0, 'time_warning_fail_length' => -1] + $time,
		'time inverted'              => ['time_hi' => '10', 'time_low' => '20', 'time_fail_trigger' => 3, 'time_fail_length' => 2, 'time_warning_hi' => '15', 'time_warning_low' => '25', 'time_warning_fail_trigger' => 2, 'time_warning_fail_length' => 1] + $time,
		'time warning below alert'   => ['time_hi' => '90', 'time_low' => '20', 'time_warning_hi' => '80', 'time_warning_low' => '5', 'time_warning_fail_trigger' => 1, 'time_warning_fail_length' => 1] + $time,
		'unknown type'               => ['id' => 1, 'thold_type' => 7],
		'missing type'               => ['id' => 1],
	];
}

/**
 * Run thold_validate_save() and collect what it reported.
 *
 * @param array<string, mixed> $save
 *
 * @return array{result: bool, banner: string, fields: array<string, string>}
 */
function thold_validate_outcome(array $save) {
	CactiStubs::reset();
	$_SESSION = [];

	$result = thold_validate_save($save, 'thold');
	$banner = '';

	foreach (CactiStubs::$log as $line) {
		if (preg_match('/^raise_message\(thold_message_\d+, (.*), \d+\);/s', $line, $match)) {
			$banner = $match[1];
		}
	}

	return [
		'result' => $result,
		'banner' => $banner,
		'fields' => $_SESSION['sess_error_fields'] ?? [],
	];
}

it('reports the same messages and fields for every threshold type', function () {
	$outcomes = [];

	foreach (thold_validate_scenarios() as $name => $save) {
		$outcomes[$name] = thold_validate_outcome($save);
	}

	$expected = json_decode(file_get_contents(dirname(__DIR__) . '/Fixtures/validate/outcomes.json'), true);

	expect($outcomes)->toBe($expected);
});
