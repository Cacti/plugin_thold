<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

include(__DIR__ . '/../../../include/cli_check.php');
require_once(dirname(__DIR__) . '/includes/TholdThreshold.php');

$setting_names = [
	'high'            => 'thold_hi',
	'low'             => 'thold_low',
	'warning-high'    => 'thold_warning_hi',
	'warning-low'     => 'thold_warning_low',
	'trigger'         => 'trigger',
	'warning-trigger' => 'warning_trigger',
	'repeat'          => 'repeat_alert'
];
$options       = [];

foreach (array_slice($_SERVER['argv'], 1) as $argument) {
	if (in_array($argument, ['--help', '-H', '-h'], true)) {
		thold_replay_display_help();
		exit(0);
	}

	if (in_array($argument, ['--version', '-V', '-v'], true)) {
		thold_replay_display_version();
		exit(0);
	}

	[$name, $value] = explode('=', $argument, 2) + [1 => null];
	$name           = substr($name, 2);

	// A mistyped setting must stop the command. Ignoring it would replay a different threshold.
	if (!str_starts_with($argument, '--') || isset($options[$name])
		|| !($value === null ? $name === 'current-state' : isset($setting_names[$name]) || in_array($name, ['user-id', 'threshold-id', 'samples'], true))) {
		thold_replay_fail("Unknown, repeated or incomplete argument: $argument");
	}

	$options[$name] = $value ?? true;
}

foreach (['user-id', 'threshold-id', 'trigger', 'warning-trigger', 'repeat'] as $name) {
	if (isset($options[$name])) {
		$options[$name] = filter_var($options[$name], FILTER_VALIDATE_INT);

		if ($options[$name] === false) {
			thold_replay_fail("--$name needs a whole number.");
		}
	}
}

foreach (['high', 'low', 'warning-high', 'warning-low'] as $name) {
	if (($options[$name] ?? '') !== '' && !is_numeric($options[$name])) {
		thold_replay_fail("--$name needs a number, or nothing after the = to unset the limit.");
	}
}

if (isset($options['samples']) && (!is_string($options['samples']) || $options['samples'] === '')) {
	thold_replay_fail('--samples needs a file name.');
}

if (isset($options['threshold-id']) !== isset($options['user-id'])) {
	thold_replay_fail('--threshold-id and --user-id go together.');
}

$definition = [];
$state      = [];

if (isset($options['threshold-id'])) {
	$threshold = TholdThreshold::get($options['user-id'], $options['threshold-id']);

	if ($threshold->error !== null) {
		thold_replay_fail($threshold->error . ': ' . [
			'invalid_request'       => 'The user or threshold ID is not valid.',
			'access_denied'         => 'The user is missing, disabled or may not view thresholds, or Cacti authentication is off.',
			'not_found'             => 'The threshold does not exist or the user may not view its graph.',
			'unsupported_threshold' => 'Only Hi / Low thresholds whose limits no CDEF changes can be replayed.',
			'read_failed'           => 'The threshold could not be read. See the Cacti log.'
		][$threshold->error]);
	}

	$definition = $threshold->settings;

	if (isset($options['current-state'])) {
		$state = $threshold->state;
	}
} elseif (isset($options['current-state'])) {
	thold_replay_fail('--current-state needs --threshold-id.');
} elseif (!array_intersect_key($options, ['high' => 1, 'low' => 1, 'warning-high' => 1, 'warning-low' => 1])) {
	thold_replay_fail('Give --threshold-id and --user-id, or at least one limit.');
}

foreach ($setting_names as $name => $setting) {
	if (isset($options[$name])) {
		$definition[$setting] = $options[$name];
	}
}

$file  = $options['samples'] ?? 'php://stdin';
$input = @fopen($file, 'r');

if ($input === false) {
	thold_replay_fail("Cannot read $file.");
}

$samples  = [];
$number   = 0;
$previous = -1;

while (($line = fgets($input)) !== false) {
	$number++;
	$line = trim($line);

	if ($line === '' || $line[0] === '#') {
		continue;
	}

	// Accept "time,value" and the "time: value" lines of rrdtool fetch.
	if (!preg_match('/^(\d{1,18})\s*[,:\s]\s*([^\s,]+)(?:\s*[,\s]\s*(maintenance))?$/i', $line, $field)) {
		thold_replay_fail("Line $number is not a Unix time and a value.");
	}

	$value = in_array(strtolower($field[2]), ['u', 'nan', '-nan'], true) ? null : $field[2];

	if ($value !== null && (!is_numeric($value) || !is_finite((float) $value))) {
		thold_replay_fail("The value on line $number is not a number.");
	}

	if ((int) $field[1] <= $previous) {
		thold_replay_fail("The time on line $number is not later than the one before it.");
	}

	if (cacti_sizeof($samples) === TholdThreshold::MAX_SAMPLES) {
		thold_replay_fail('There are more than ' . TholdThreshold::MAX_SAMPLES . ' readings.');
	}

	$previous  = (int) $field[1];
	$samples[] = ['timestamp' => $previous, 'value' => $value, 'maintenance' => isset($field[3])];
}

$result = TholdThreshold::replay($definition, $samples, $state);

if ($result->error !== null) {
	thold_replay_fail($result->error . ': A limit, trigger or repeat interval is not valid.');
}

print implode("\t", ['time', 'value', 'level', 'alert_count', 'warning_count', 'notification']) . PHP_EOL;

foreach ($result->steps as $step) {
	print implode("\t", [
		$step['timestamp'],
		$step['value'] ?? 'U',
		$step['level'],
		$step['state']['thold_fail_count'],
		$step['state']['thold_warning_fail_count'],
		($step['notification'] ?? '-') . ($step['repeat'] ? ' (repeat)' : '')
	]) . PHP_EOL;
}

/**
 * thold_replay_fail - print an error and stop.
 *
 * @param string $error What went wrong.
 *
 * @return never
 */
function thold_replay_fail(string $error): never {
	fwrite(STDERR, 'ERROR: ' . $error . PHP_EOL);
	exit(1);
}

/**
 * thold_replay_display_version - print the command's name and the plugin version.
 *
 * @return void
 */
function thold_replay_display_version(): void {
	$info = parse_ini_file(dirname(__DIR__) . '/INFO', true);

	print 'Thold Replay Utility, Version ' . $info['info']['version'] . ', ' . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * thold_replay_display_help - print the options.
 *
 * @return void
 */
function thold_replay_display_help(): void {
	thold_replay_display_version();

	print PHP_EOL . 'usage: replay_threshold.php [--threshold-id=<id> --user-id=<id> [--current-state]]' . PHP_EOL;
	print '    [--high=<value>] [--low=<value>] [--warning-high=<value>] [--warning-low=<value>]' . PHP_EOL;
	print '    [--trigger=<count>] [--warning-trigger=<count>] [--repeat=<count>] [--samples=<file>]' . PHP_EOL . PHP_EOL;
	print 'Shows what a Hi / Low threshold would do with a series of readings. Sends no' . PHP_EOL;
	print 'notifications and changes nothing.' . PHP_EOL . PHP_EOL;
	print 'Starting from an existing threshold:' . PHP_EOL;
	print '    --threshold-id    - Use this threshold\'s settings where no option below changes them.' . PHP_EOL;
	print '    --user-id         - The Cacti user whose permissions apply.' . PHP_EOL;
	print '    --current-state   - Start from its current alert and counts instead of from normal.' . PHP_EOL . PHP_EOL;
	print 'Settings to try:' . PHP_EOL;
	print '    --high            - High alert limit. Leave the value empty to unset a limit.' . PHP_EOL;
	print '    --low             - Low alert limit.' . PHP_EOL;
	print '    --warning-high    - High warning limit.' . PHP_EOL;
	print '    --warning-low     - Low warning limit.' . PHP_EOL;
	print '    --trigger         - Breaches in a row before the alert. 0 never sends the first one.' . PHP_EOL;
	print '    --warning-trigger - Breaches in a row before the warning, likewise.' . PHP_EOL;
	print '    --repeat          - After the alert, alert again whenever the breach count is a' . PHP_EOL;
	print '                        multiple of this. 0 is never.' . PHP_EOL . PHP_EOL;
	print 'Readings:' . PHP_EOL;
	print '    --samples         - The file to read. Standard input is read when this is missing.' . PHP_EOL . PHP_EOL;
	print 'Each line has a Unix time and a value, in the units of the threshold, separated by a' . PHP_EOL;
	print 'comma, a colon or a space. U or nan is a missing reading. Give 0 for these if Consider' . PHP_EOL;
	print 'Unknown Data as Zero is on. Add the word maintenance for a reading taken in a' . PHP_EOL;
	print 'maintenance window. Blank lines and lines that start with #' . PHP_EOL;
	print 'are skipped. At most ' . TholdThreshold::MAX_SAMPLES . ' readings are read.' . PHP_EOL;
}
