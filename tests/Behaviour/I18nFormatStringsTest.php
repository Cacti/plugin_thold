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
 * Feature: the plugin's own translatable strings carry their arguments.
 *
 * Labels such as "Every %d Minutes" or "%% Dev [TIP:%s]" are format strings;
 * a wrong argument or a missing escape shows up as a wrong label in the
 * interface. Scenarios call the plugin functions and arrays that render them
 * and read the text a person would see.
 */

uses(TestCase::class);

// At file scope so the ST_* and STAT_* constants exist when the datasets are built.
thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');
thold_test_load(dirname(__DIR__, 2) . '/includes/database.php');

beforeAll(function () {
	thold_test_load_always(dirname(__DIR__, 2) . '/includes/arrays.php');
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

/**
 * The arrays includes/arrays.php builds for a given data source step.
 *
 * Repeat, alert and time labels depend on the step, so the file is read with
 * the step already set, the way plugin_thold_duration_convert() reads it.
 *
 * @param int|string $step
 *
 * @return array<string, mixed>
 */
function bdd_i18n_arrays($step = 300) {
	global $config;

	CactiStubs::$configOptions['poller_interval'] = $step;

	include dirname(__DIR__, 2) . '/includes/arrays.php';

	return get_defined_vars();
}

/**
 * How many minutes a duration label names, or the count of pollings it names.
 *
 * @param string $label
 *
 * @return array{0: float, 1: string} Quantity and its unit.
 */
function bdd_i18n_label_quantity($label) {
	if (!preg_match('/(\d+(?:\.\d+)?)?\s*(Polling|Minute|Hour|Day|Week|Month)/', $label, $match)) {
		return [0.0, ''];
	}

	$count   = $match[1] === '' ? 1.0 : (float) $match[1];
	$minutes = ['Minute' => 1, 'Hour' => 60, 'Day' => 1440, 'Week' => 10080, 'Month' => 43200];

	return $match[2] === 'Polling' ? [$count, 'Polling'] : [$count * $minutes[$match[2]], 'Minute'];
}

/**
 * The codes whose label names a different span than the code does.
 *
 * @param array<int, string> $labels Code to label.
 * @param float|int          $factor Codes per minute of the data source step.
 *
 * @return array<int, string>
 */
function bdd_i18n_mislabelled(array $labels, $factor) {
	$wrong = [];

	foreach ($labels as $code => $label) {
		if ($code === 0) {
			continue;
		}

		[$minutes, $unit] = bdd_i18n_label_quantity($label);

		if ($unit !== 'Minute' || abs($minutes - $code * $factor) > 1e-9) {
			$wrong[$code] = $label;
		}
	}

	return $wrong;
}

describe('Feature: baseline types are labelled with their consolidation function', function () {
	test('a type that names a consolidation function shows it in brackets', function ($type, $cf, $label) {
		// Given a baseline threshold of this type using a consolidation function
		// When its label is rendered
		$text = get_bl_type($type, $cf);

		// Then the function is named inside the label and the percent sign is a single one
		expect($text)->toBe($label);
	})->with([
		'percent deviation over a time in the past'      => ['1', 'AVERAGE', '% Dev [TIP:AVERAGE]'],
		'absolute value over a time in the past'         => ['3', 'MAX', 'Abs Val [TIP:MAX]'],
		'percent deviation over an average over time'    => ['5', 'MIN', '% Dev [AOT:MIN]'],
		'absolute value over an average over time'       => ['7', 'LAST', 'Abs Val [AOT:LAST]'],
		'a function name is printed as given'            => ['1', 'average', '% Dev [TIP:average]'],
		'an empty function leaves empty brackets'        => ['3', '', 'Abs Val [TIP:]'],
	]);

	test('a type that uses no consolidation function is abbreviated from its full name', function ($type, $label) {
		// Given a min/max baseline type
		// When its label is rendered
		$text = get_bl_type($type, 'AVERAGE');

		// Then Deviation and Absolute are shortened and the function is not shown
		expect($text)->toBe($label);
	})->with([
		'percent deviation of min and max'  => ['0', '% Dev Min/Max [TIP]'],
		'absolute value of min and max'     => ['2', 'Abs Val Min/Max [TIP]'],
		'percent deviation of an average'   => ['4', '% Dev Avg [AOT]'],
		'absolute value of an average'      => ['6', 'Abs Val Avg [AOT]'],
	]);

	test('an unknown baseline type has no label', function ($type) {
		// Given a type outside 0 to 7
		// When its label is rendered
		$text = get_bl_type($type, 'AVERAGE');

		// Then it is empty
		expect($text)->toBe('');
	})->with([
		'beyond the last type' => ['8'],
		'not a number'         => ['x'],
	]);
});

describe('Feature: choice lists spell out their counts', function () {
	test('the recent time choices name their minutes and hours', function () {
		// Given the Recent Time setting
		// When its choices are listed
		$choices = thold_recent_times();

		// Then each is labelled with its own count
		expect($choices)->toBe([
			600   => '10 Minutes',
			1200  => '20 Minutes',
			1800  => '30 Minutes',
			3600  => '1 Hour',
			7200  => '2 Hours',
			14400 => '4 Hours',
			28800 => '8 Hours',
		]);
	});

	test('the refresh choices name their seconds and minutes', function () {
		// Given the auto refresh setting
		// When its choices are listed
		$choices = thold_refresh_intervals();

		// Then each is labelled with its own count
		expect($choices)->toBe([
			0   => 'Never',
			30  => '30 Seconds',
			60  => '1 Minute',
			120 => '2 Minutes',
			300 => '5 Minutes',
			600 => '10 Minutes',
		]);
	});

	test('the Recent Time window falls back to thirty minutes unless it is a listed choice', function ($configured, $seconds) {
		// Given a configured Recent Time
		CactiStubs::$configOptions['thold_recent_time'] = $configured;

		// When the window is resolved
		$resolved = thold_recent_seconds();

		// Then a listed choice is used and anything else is thirty minutes
		expect($resolved)->toBe($seconds);
	})->with([
		'a listed choice'      => ['7200', 7200],
		'a choice not listed'  => ['999', 1800],
		'nothing configured'   => ['', 1800],
		'text'                 => ['soon', 1800],
	]);

	test('the log retention choices count their months and years', function ($days, $label) {
		// Given the log retention setting
		$arrays = bdd_i18n_arrays();

		// When a choice is read
		$text = $arrays['thold_log_retention'][$days];

		// Then it is labelled with the count of months or years the days stand for
		expect($text)->toBe($label);
	})->with([
		'indefinitely'  => ['-1', 'Indefinitely'],
		'one month'     => ['31', '1 Month'],
		'two months'    => ['62', '2 Months'],
		'three months'  => ['93', '3 Months'],
		'four months'   => ['124', '4 Months'],
		'six months'    => ['186', '6 Months'],
		'one year'      => ['365', '1 Year'],
	]);

	test('the notification pause choices state their device counts and percentages', function ($key, $label) {
		// Given the notification pause setting
		$arrays = bdd_i18n_arrays();

		// When a choice is read
		$text = $arrays['notification_pause_values'][$key];

		// Then the count and the percent sign are rendered
		expect($text)->toBe($label);
	})->with([
		'devices globally'          => ['10|eg', '> 10 Devices'],
		'a percentage globally'     => ['30|peg', '> 30 % of Devices Globally'],
		'devices in a site'         => ['1000|es', '> 1000 Devices in a Site'],
		'a percentage in a site'    => ['40|pes', '> 40 % of Devices in a Site'],
		'disabled'                  => ['-1', 'Disabled'],
	]);

	test('the notification delay choices render their minutes from string counts', function ($minutes, $label) {
		// Given the notification delay setting
		$arrays = bdd_i18n_arrays();

		// When a choice is read
		$text = $arrays['notification_delay_values'][$minutes];

		// Then the count is rendered
		expect($text)->toBe($label);
	})->with([
		'five'    => [5, '5 Minutes'],
		'twenty'  => [20, '20 Minutes'],
	]);
});

describe('Feature: a duration label states the time its code stands for', function () {
	test('every repeat, alert and time label states the minutes its code spans', function ($step, $factor, $type) {
		// Given the labels for a data source step, where a code counts pollings
		$labels = bdd_i18n_arrays($step)[$type . 'array'];

		// A five minute step mislabels code 8: see the skipped scenario below.
		if ($step === 300) {
			unset($labels[8]);
		}

		// When each label is converted to the minutes it states
		$wrong = bdd_i18n_mislabelled($labels, $factor);

		// Then no label names a different span than its code
		expect($wrong)->toBe([]);
	})->with([
		'repeat on a ten second step'    => [10, 1 / 6, 'repeat'],
		'alert on a ten second step'     => [10, 1 / 6, 'alert'],
		'time on a ten second step'      => [10, 1 / 6, 'time'],
		'repeat on a twenty second step' => [20, 1 / 3, 'repeat'],
		'alert on a twenty second step'  => [20, 1 / 3, 'alert'],
		'time on a twenty second step'   => [20, 1 / 3, 'time'],
		'repeat on a thirty second step' => [30, 1 / 2, 'repeat'],
		'alert on a thirty second step'  => [30, 1 / 2, 'alert'],
		'time on a thirty second step'   => [30, 1 / 2, 'time'],
		'repeat on a one minute step'    => [60, 1, 'repeat'],
		'alert on a one minute step'     => [60, 1, 'alert'],
		'time on a one minute step'      => [60, 1, 'time'],
		'repeat on a five minute step'   => [300, 5, 'repeat'],
		'alert on a five minute step'    => [300, 5, 'alert'],
		'time on a five minute step'     => [300, 5, 'time'],
	]);

	test('no label on a five minute step names a span other than its code', function ($type) {
		$this->markTestSkipped('https://github.com/Cacti/plugin_thold/issues/947 includes/arrays.php:386,407,428 the 45 minute label sits on code 8, which is 40 minutes at a five minute step');

		// Given the labels for a five minute step, every code being five minutes
		$labels = bdd_i18n_arrays(300)[$type . 'array'];

		// When each label is converted to the minutes it states
		$wrong = bdd_i18n_mislabelled($labels, 5);

		// Then none disagrees with its code, including code 8 that is 40 minutes
		expect($wrong)->toBe([]);
	})->with([
		'repeat' => ['repeat'],
		'alert'  => ['alert'],
		'time'   => ['time'],
	]);

	test('on an unusual step the labels count pollings, one per code', function ($type) {
		// Given a data source step with no minute based labels
		$labels = bdd_i18n_arrays(120)[$type . 'array'];

		// Two codes are known to be mislabelled, repeat 2 and alert 48: see the skipped scenarios below.
		$known = ['repeat' => 2, 'alert' => 48];

		if (isset($known[$type])) {
			unset($labels[$known[$type]]);
		}

		// When each label is read
		$wrong = [];

		foreach ($labels as $code => $label) {
			if ($code === 0) {
				continue;
			}

			[$count, $unit] = bdd_i18n_label_quantity($label);

			if ($unit !== 'Polling' || $count != $code) {
				$wrong[$code] = $label;
			}
		}

		// Then each label names as many pollings as its code
		expect($wrong)->toBe([]);
	})->with([
		'repeat' => ['repeat'],
		'alert'  => ['alert'],
		'time'   => ['time'],
	]);

	test('a repeat every second polling is labelled with a two', function () {
		$this->markTestSkipped('https://github.com/Cacti/plugin_thold/issues/947 includes/arrays.php:448 the repeat label for 2 pollings is rendered with an argument of 1 ("Every 1 Pollings")');

		// Given a step that counts pollings
		// When the label for a code of 2 is read
		$label = bdd_i18n_arrays(120)['repeatarray'][2];

		// Then it says every 2 pollings
		expect($label)->toBe('Every 2 Pollings');
	});

	test('an alert after forty eight pollings is labelled with a forty eight', function () {
		$this->markTestSkipped('https://github.com/Cacti/plugin_thold/issues/947 includes/arrays.php:475 the alert label for 48 pollings is rendered with an argument of 45 ("45 Pollings")');

		// Given a step that counts pollings
		// When the label for a code of 48 is read
		$label = bdd_i18n_arrays(120)['alertarray'][48];

		// Then it says 48 pollings
		expect($label)->toBe('48 Pollings');
	});
});

describe('Feature: the upgrade notice names the supported baseline', function () {
	test('the legacy upgrade notice fills in the baseline version and keeps its command', function () {
		// Given an install older than the upgrade baseline
		// When the notice is rendered
		$notice = thold_upgrade_legacy_message();

		// Then the baseline version replaces the placeholder and the command is intact
		expect($notice)->toContain('older than ' . THOLD_UPGRADE_BASELINE . ' and')
			->and($notice)->toContain("'php plugins/thold/cli/upgrade_legacy.php'")
			->and($notice)->not->toContain('%s');
	});
});
