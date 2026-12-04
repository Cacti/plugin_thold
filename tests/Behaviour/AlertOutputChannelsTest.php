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
 * Feature: an alert leaves thold through the channels the operator enabled.
 *
 * Besides mail, a threshold can write to the system log, send an SNMP
 * notification and attach a graph. Each channel has its own switch, and the
 * SNMP switches combine differently for alerts, warnings and restorals. These
 * scenarios drive polls and read what each channel emitted.
 *
 * The system log is the real one, so those scenarios run in a fresh process
 * and read what it wrote to its standard error stream.
 */

uses(TestCase::class);

// At file scope so the ST_* and STAT_* constants exist when the datasets are built.
thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');

beforeAll(function () {
	thold_test_load_always(dirname(__DIR__, 2) . '/includes/arrays.php');
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

beforeEach(function () {
	CactiStubs::$configOptions['base_url'] = 'http://cacti.example.org';
});

/**
 * Run PHP in a fresh process with the plugin loaded.
 *
 * The code echoes one JSON document after a marker. Whatever the process
 * wrote to standard error is returned too, split on the "@@CASE name" lines
 * the code writes before each case.
 *
 * @param string $body
 *
 * @return array{result: array<string, mixed>, stderr: array<string, array<int, string>>}
 */
function bdd_channels_fresh_process($body) {
	$root = dirname(__DIR__, 2);
	// The child loads PHPUnit from wherever this run found it: Cacti's own vendor tree may not carry it.
	$autoload = dirname((new ReflectionClass(PHPUnit\Framework\TestCase::class))->getFileName(), 5) . '/autoload.php';
	$code     = "<?php\nrequire_once " . var_export($autoload, true) . ";\nrequire " . var_export($root . '/tests/bootstrap-unit.php', true) . ";\n"
		. 'thold_test_load(' . var_export($root . '/includes/functions.php', true) . ");\n"
		. 'thold_test_load_always(' . var_export($root . '/includes/arrays.php', true) . ");\n"
		. 'require_once ' . var_export($root . '/includes/settings.php', true) . ";\nthold_config_insert();\n"
		. $body;

	// A script read from standard input has no STDERR constant, so the code runs from a file.
	$script = tempnam(sys_get_temp_dir(), 'bdd-child-');
	file_put_contents($script, $code);

	try {
		$process = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', $script], [
			0 => ['pipe', 'r'],
			1 => ['pipe', 'w'],
			2 => ['pipe', 'w'],
		], $pipes);

		fclose($pipes[0]);

		$stdout = stream_get_contents($pipes[1]);
		$stderr = stream_get_contents($pipes[2]);

		fclose($pipes[1]);
		fclose($pipes[2]);
		proc_close($process);
	} finally {
		unlink($script);
	}

	$parts  = explode('@@JSON@@', (string) $stdout);
	$result = json_decode((string) end($parts), true);
	$lines  = [];
	$case   = '';

	foreach (explode("\n", (string) $stderr) as $line) {
		if (strpos($line, '@@CASE ') === 0) {
			$case         = substr($line, 7);
			$lines[$case] = [];
		} elseif ($line !== '' && $case !== '') {
			$lines[$case][] = $line;
		}
	}

	return ['result' => $result ?? ['error' => $stdout . $stderr], 'stderr' => $lines];
}

/**
 * What logger() does for each way of being called, and what it wrote.
 *
 * @return array{result: array<string, mixed>, stderr: array<string, array<int, string>>}
 */
function bdd_channels_logger_run() {
	static $run = null;

	if ($run !== null) {
		return $run;
	}

	$run = bdd_channels_fresh_process(<<<'PHP'
$cases = [
	'explicit'         => ['options' => [], 'priority' => 3, 'facility' => 16],
	'from settings'    => ['options' => ['thold_syslog_priority' => 6, 'thold_syslog_facility' => 16], 'priority' => '', 'facility' => ''],
	'nothing anywhere' => ['options' => [], 'priority' => '', 'facility' => ''],
	'too high'         => ['options' => [], 'priority' => 9, 'facility' => 16],
	'negative'         => ['options' => [], 'priority' => -1, 'facility' => 16],
	'emergency'        => ['options' => [], 'priority' => 0, 'facility' => 16],
	'debug'            => ['options' => [], 'priority' => 7, 'facility' => 16],
	'one past debug'   => ['options' => [], 'priority' => 8, 'facility' => 16],
	'bad setting'      => ['options' => ['thold_syslog_priority' => 12], 'priority' => '', 'facility' => 16],
	'text priority'    => ['options' => [], 'priority' => '5', 'facility' => 16],
];

$out = [];

foreach ($cases as $name => $case) {
	CactiStubs::reset();
	CactiStubs::$configOptions = $case['options'];
	fwrite(STDERR, "@@CASE $name\n");
	logger('ALERT: CPU', 'http://cacti.example.org/graph.php?local_graph_id=7', $case['priority'], $case['facility']);
	$out[$name] = CactiStubs::$configOptions;
}

echo '@@JSON@@' . json_encode($out);
PHP);

	return $run;
}

/**
 * What polls of syslog-enabled thresholds wrote, per case.
 *
 * @return array{result: array<string, mixed>, stderr: array<string, array<int, string>>}
 */
function bdd_channels_syslog_run() {
	static $run = null;

	if ($run !== null) {
		return $run;
	}

	$run = bdd_channels_fresh_process(<<<'PHP'
$hilow = ['thold_hi' => 90, 'thold_warning_hi' => 80];
$time  = ['thold_type' => 2, 'time_hi' => 90, 'time_warning_hi' => 80];

$cases = [
	'alert'            => ['lastread' => 95, 'syslog_enabled' => 'on'] + $hilow,
	'alert off'        => ['lastread' => 95, 'syslog_enabled' => ''] + $hilow,
	'warning'          => ['lastread' => 85, 'syslog_enabled' => 'on'] + $hilow,
	'restoral'         => ['lastread' => 50, 'thold_alert' => STAT_HI, 'thold_fail_count' => 3, 'syslog_enabled' => 'on'] + $hilow,
	'restoral off'     => ['lastread' => 50, 'thold_alert' => STAT_HI, 'thold_fail_count' => 3, 'syslog_enabled' => ''] + $hilow,
	'time alert'       => ['lastread' => 95, 'syslog_enabled' => 'on'] + $time,
	'time restoral'    => ['lastread' => 50, 'thold_alert' => STAT_HI, 'time_fail_trigger' => 0, 'time_warning_fail_trigger' => 5, 'syslog_enabled' => 'on'] + $time,
	'own priority'     => ['lastread' => 95, 'syslog_enabled' => 'on', 'syslog_priority' => 9] + $hilow,
	'own priority off' => ['lastread' => 95, 'syslog_enabled' => '', 'syslog_priority' => 9] + $hilow,
];

$out = [];

foreach ($cases as $name => $thold) {
	CactiStubs::reset();
	CactiStubs::$configOptions['base_url'] = 'http://cacti.example.org';
	fwrite(STDERR, "@@CASE $name\n");
	ThresholdScenario::threshold($thold)->alertRecipient('ops@example.org')->poll();
	$out[$name] = ['priority' => CactiStubs::$configOptions['thold_syslog_priority'] ?? null];
}

echo '@@JSON@@' . json_encode($out);
PHP);

	return $run;
}

/**
 * A threshold that traps on its transitions, with every trap class enabled
 * unless a case turns some off.
 *
 * @param array<string, mixed> $overrides
 * @param array<string, bool>  $classes
 * @param bool                 $recipient
 *
 * @return ThresholdScenario
 */
function bdd_channels_trap_poll(array $overrides, array $classes = [], $recipient = true) {
	$classes += ['alert' => true, 'warning' => true, 'normal' => true];

	$scenario = ThresholdScenario::threshold($overrides);

	if ($recipient) {
		$scenario->alertRecipient('ops@example.org');
	}

	$scenario->option('thold_alert_snmp', $classes['alert'] ? 'on' : '')
		->option('thold_alert_snmp_warning', $classes['warning'] ? 'on' : '')
		->option('thold_alert_snmp_normal', $classes['normal'] ? 'on' : '')
		->option('poller_interval', 300);

	if (($overrides['thold_type'] ?? 0) == 1) {
		$scenario->referenceStatistics(100, 100, 100, 100);
	}

	return $scenario;
}

/**
 * The varbinds of the traps a poll sent.
 *
 * @return array<int, array<string, mixed>>
 */
function bdd_channels_traps() {
	return array_column(CactiStubs::callsTo('snmpagent_notification'), 'params');
}

/**
 * Queue one mail the way a poll would and return what was queued.
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function bdd_channels_queued_alert(array $overrides = []) {
	CactiStubs::$configOptions['thold_notification_queue'] = 'on';

	ThresholdScenario::threshold($overrides + ['thold_hi' => 90, 'lastread' => 95])->alertRecipient('ops@example.org')->poll();

	foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
		if (strpos($call['sql'], 'INSERT INTO notification_queue') !== false) {
			return json_decode($call['params'][7], true);
		}
	}

	return [];
}

/**
 * Alert limits 90 and warning limits 80 for a Hi / Low threshold.
 *
 * @return array<string, mixed>
 */
function bdd_channels_hilow() {
	return ['thold_hi' => 90, 'thold_warning_hi' => 80];
}

/**
 * The same limits on a time based threshold.
 *
 * @return array<string, mixed>
 */
function bdd_channels_time() {
	return ['thold_type' => 2, 'time_hi' => 90, 'time_warning_hi' => 80];
}

/**
 * A baseline threshold that allows ten percent either way.
 *
 * @return array<string, mixed>
 */
function bdd_channels_baseline() {
	return ['thold_type' => 1, 'bl_type' => 0, 'bl_pct_up' => 10, 'bl_pct_down' => 10];
}

/**
 * A threshold row with the columns get_thold_snmp_data() reads.
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function bdd_channels_snmp_thold(array $overrides = []) {
	return $overrides + [
		'name'                   => 'CPU',
		'name_cache'             => 'CPU utilisation',
		'thold_type'             => 0,
		'thold_hi'               => 90,
		'thold_low'              => 10,
		'time_hi'                => 70,
		'time_low'               => 30,
		'time_warning_hi'        => 60,
		'time_warning_low'       => 40,
		'thold_template_id'      => 0,
		'snmp_event_category'    => '',
		'snmp_event_description' => '',
	];
}


/**
 * The threshold columns thold_evaluation_context() reads.
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function bdd_channels_context_row(array $overrides = []) {
	return $overrides + [
		'id'                         => 1,
		'name_cache'                 => 'CPU utilisation',
		'local_graph_id'             => 7,
		'local_data_id'              => 4,
		'lastread'                   => 50,
		'thold_alert'                => 0,
		'thold_fail_trigger'         => 1,
		'thold_warning_fail_trigger' => 1,
		'notify_alert'               => 0,
		'notify_warning'             => 0,
		'notify_extra'               => '',
		'notify_warning_extra'       => '',
		'syslog_enabled'             => '',
		'syslog_priority'            => 5,
		'syslog_facility'            => 1,
	];
}


describe('Feature: an alert can be written to the system log', function () {
	test('the log line is the subject and the graph address', function () {
		// Given a call to the logger
		$run = bdd_channels_logger_run();

		// When it writes to the system log
		// Then the line carries the program tag, the subject and the graph address
		expect($run['result'])->not->toHaveKey('error')
			->and($run['stderr']['explicit'])->toHaveCount(1)
			->and($run['stderr']['explicit'][0])->toMatch('~^CactiTholdLog\[\d+\]: ALERT: CPU - http://cacti\.example\.org/graph\.php\?local_graph_id=7$~');
	});

	test('a priority and facility the caller gives are used and left out of the settings', function () {
		// Given explicit, valid values
		$run = bdd_channels_logger_run();

		// Then nothing was written back to the settings
		expect($run['result']['explicit'])->toBe([]);
	});

	test('missing values come from the settings and valid ones are left alone', function () {
		// Given priority 6 and facility 16 in the settings and none from the caller
		$run = bdd_channels_logger_run();

		// Then they are used and not rewritten
		expect($run['result']['from settings'])->toBe(['thold_syslog_priority' => 6, 'thold_syslog_facility' => 16]);
	});

	test('with nothing configured the logger settles on warning and the daemon facility and remembers them', function () {
		// Given no value from the caller or the settings
		$run = bdd_channels_logger_run();

		// Then the defaults are stored for next time
		expect($run['result']['nothing anywhere'])->toBe(['thold_syslog_priority' => LOG_WARNING, 'thold_syslog_facility' => LOG_DAEMON]);
	});

	test('a priority outside 0 to 7 is replaced by warning and the repair is stored', function ($case) {
		// Given an out-of-range priority, from the caller or from a damaged setting
		$run = bdd_channels_logger_run();

		// Then the logger uses warning and stores it
		expect($run['result'][$case]['thold_syslog_priority'])->toBe(LOG_WARNING);
	})->with([
		'above the range'            => ['too high'],
		'one above the highest'      => ['one past debug'],
		'below the range'            => ['negative'],
		'a damaged saved setting'    => ['bad setting'],
	]);

	test('the lowest and highest priorities are real priorities and are not repaired', function ($case) {
		// Given priority zero, or a priority written as text
		$run = bdd_channels_logger_run();

		// Then it is accepted as it is
		expect($run['result'][$case])->toBe([]);
	})->with([
		'emergency'          => ['emergency'],
		'debug'              => ['debug'],
		'a priority as text' => ['text priority'],
	]);

	test('every logger call writes exactly one line', function () {
		// Given ten different calls
		$run = bdd_channels_logger_run();

		// Then each wrote one line
		expect(array_map('count', $run['stderr']))->toBe(array_fill_keys(array_keys($run['stderr']), 1))
			->and($run['stderr'])->toHaveCount(10);
	});
});

describe('Feature: a threshold logs its transitions only when it asks for syslog', function () {
	test('an alert, warning or restoral is logged with its subject when syslog is on', function ($case, $subject) {
		// Given a syslog-enabled threshold
		$run = bdd_channels_syslog_run();

		// When it makes this transition
		// Then one line carries the subject and the graph address
		expect($run['result'])->not->toHaveKey('error')
			->and($run['stderr'][$case])->toHaveCount(1)
			->and($run['stderr'][$case][0])->toMatch('~^CactiTholdLog\[\d+\]: ' . preg_quote($subject, '~') . ' - http://cacti\.example\.org/graph\.php\?local_graph_id=7&rra_id=all$~');
	})->with([
		'a hi / low alert'          => ['alert', 'ALERT: CPU utilisation went above Threshold of 90.00 with 95.00'],
		'a hi / low warning'        => ['warning', 'WARNING: CPU utilisation went above Threshold of 80.00 with 85.00'],
		'a hi / low restoral'       => ['restoral', 'NORMAL: CPU utilisation restored to Normal Threshold with value 50.00'],
		'a time based alert'        => ['time alert', 'ALERT: CPU utilisation went above Threshold of 90.00 with 95.00'],
		'a time based restoral'     => ['time restoral', 'NORMAL: CPU utilisation restored to Normal Threshold with value 50.00'],
	]);

	test('nothing is logged when syslog is off', function ($case) {
		// Given a threshold that does not ask for syslog
		$run = bdd_channels_syslog_run();

		// When it makes a transition
		// Then no line is written
		expect($run['stderr'][$case])->toBe([]);
	})->with([
		'an alert'   => ['alert off'],
		'a restoral' => ['restoral off'],
	]);

	test('the threshold own syslog priority reaches the logger only when syslog is on', function () {
		// Given a threshold whose own priority is invalid
		$run = bdd_channels_syslog_run();

		// Then the logger repaired it when syslog was on and never saw it when off
		expect($run['result']['own priority']['priority'])->toBe(LOG_WARNING)
			->and($run['result']['own priority off']['priority'])->toBeNull();
	});
});

describe('Feature: SNMP notifications follow the trap switches', function () {
	test('a transition sends a trap only when the switches it needs are on', function (array $overrides, array $classes, $sent) {
		// Given a threshold making a transition and these trap switches
		// When it is polled
		bdd_channels_trap_poll($overrides, $classes)->poll();

		// Then the trap goes out or not
		expect(bdd_channels_traps())->toHaveCount($sent);
	})->with([
		'an alert needs only the alert switch'                  => [['lastread' => 95] + bdd_channels_hilow(), ['warning' => false, 'normal' => false], 1],
		'an alert is silent without the alert switch'           => [['lastread' => 95] + bdd_channels_hilow(), ['alert' => false], 0],
		'a warning needs the alert and warning switches'        => [['lastread' => 85] + bdd_channels_hilow(), ['normal' => false], 1],
		'a warning is silent without the warning switch'        => [['lastread' => 85] + bdd_channels_hilow(), ['warning' => false], 0],
		'a warning is silent without the alert switch'          => [['lastread' => 85] + bdd_channels_hilow(), ['alert' => false], 0],
		'an easing alert needs the alert and warning switches'  => [['lastread' => 85, 'thold_alert' => STAT_HI, 'thold_fail_count' => 5, 'thold_warning_fail_count' => 5] + bdd_channels_hilow(), ['normal' => false], 1],
		'an easing alert is silent without the warning switch'  => [['lastread' => 85, 'thold_alert' => STAT_HI, 'thold_fail_count' => 5, 'thold_warning_fail_count' => 5] + bdd_channels_hilow(), ['warning' => false], 0],
		'a restoral needs the alert and normal switches'        => [['lastread' => 50, 'thold_alert' => STAT_HI, 'thold_fail_count' => 3] + bdd_channels_hilow(), ['warning' => false], 1],
		'a restoral is silent without the normal switch'        => [['lastread' => 50, 'thold_alert' => STAT_HI, 'thold_fail_count' => 3] + bdd_channels_hilow(), ['normal' => false], 0],
		'a restoral is silent without the alert switch'         => [['lastread' => 50, 'thold_alert' => STAT_HI, 'thold_fail_count' => 3] + bdd_channels_hilow(), ['alert' => false], 0],
		'a restoral from a warning needs the normal switch'     => [['lastread' => 50, 'thold_alert' => STAT_HI, 'thold_warning_fail_count' => 2] + bdd_channels_hilow(), ['warning' => false], 1],
		'a restoral from a warning is silent without it'        => [['lastread' => 50, 'thold_alert' => STAT_HI, 'thold_warning_fail_count' => 2] + bdd_channels_hilow(), ['normal' => false], 0],
		'a time based alert needs only the alert switch'        => [['lastread' => 95] + bdd_channels_time(), ['warning' => false, 'normal' => false], 1],
		'a time based alert is silent without it'               => [['lastread' => 95] + bdd_channels_time(), ['alert' => false], 0],
		'a time based warning needs the warning switch'         => [['lastread' => 85] + bdd_channels_time(), ['normal' => false], 1],
		'a time based warning is silent without it'             => [['lastread' => 85] + bdd_channels_time(), ['warning' => false], 0],
		'a time based restoral needs the normal switch'         => [['lastread' => 50, 'thold_alert' => STAT_HI, 'time_fail_trigger' => 0, 'time_warning_fail_trigger' => 5] + bdd_channels_time(), ['warning' => false], 1],
		'a time based restoral is silent without it'            => [['lastread' => 50, 'thold_alert' => STAT_HI, 'time_fail_trigger' => 0, 'time_warning_fail_trigger' => 5] + bdd_channels_time(), ['normal' => false], 0],
		'a baseline alert needs only the alert switch'          => [['lastread' => 500] + bdd_channels_baseline(), ['warning' => false, 'normal' => false], 1],
		'a baseline alert is silent without it'                 => [['lastread' => 500] + bdd_channels_baseline(), ['alert' => false], 0],
		'a baseline restoral needs the normal switch'           => [['lastread' => 100, 'bl_alert' => STAT_HI, 'bl_fail_count' => 3] + bdd_channels_baseline(), ['warning' => false], 1],
		'a baseline restoral is silent without it'              => [['lastread' => 100, 'bl_alert' => STAT_HI, 'bl_fail_count' => 3] + bdd_channels_baseline(), ['normal' => false], 0],
	]);

	test('a trap goes out even when nobody is mailed', function () {
		// Given a threshold with no mail recipients and traps on
		// When it alerts
		bdd_channels_trap_poll(['lastread' => 95] + bdd_channels_hilow(), [], false)->poll();

		// Then the trap is sent and no mail is
		expect(bdd_channels_traps())->toHaveCount(1)
			->and(CactiStubs::$mail)->toBe([]);
	});

	test('the severity of a trap follows the kind of event', function (array $overrides, $severity) {
		// Given a threshold with its own alert and warning severities
		$overrides += ['snmp_event_severity' => 4, 'snmp_event_warning_severity' => 1];

		// When it makes a transition
		bdd_channels_trap_poll($overrides)->poll();

		// Then the trap carries the severity for that kind
		expect(bdd_channels_traps()[0]['eventSeverity'])->toBe($severity);
	})->with([
		'an alert uses the alert severity'     => [['lastread' => 95, 'snmp_event_severity' => 5] + bdd_channels_hilow(), 5],
		'a warning uses the warning severity'  => [['lastread' => 85, 'snmp_event_warning_severity' => 2] + bdd_channels_hilow(), 2],
		'a restoral is always severity one'    => [['lastread' => 50, 'thold_alert' => STAT_HI, 'thold_fail_count' => 3, 'snmp_event_severity' => 5] + bdd_channels_hilow(), 1],
	]);

	test('the trap names the device by address and the threshold by name', function () {
		// Given an alerting threshold
		bdd_channels_trap_poll(['lastread' => 95] + bdd_channels_hilow())->poll();

		// When its trap is read
		$trap = bdd_channels_traps()[0];

		// Then it identifies the source, device and data source
		expect($trap['eventSource'])->toBe('CPU utilisation')
			->and($trap['eventDevice'])->toBe('10.0.0.1')
			->and($trap['eventDeviceIp'])->toBe('10.0.0.1')
			->and($trap['eventDataSource'])->toBe('traffic_in')
			->and($trap['eventCurrentValue'])->toBe(95);
	});
});

describe('Feature: the trap description is filled in from the threshold and the event', function () {
	test('each tag in the event description is replaced by its fact', function ($thold, $template, $expected) {
		// Given an event description with one tag
		$thold = bdd_channels_snmp_thold(['snmp_event_description' => $template] + $thold);

		// When the SNMP data is assembled
		$data = get_thold_snmp_data('traffic_in', $thold, ['hostname' => 'core-1'], 95);

		// Then the description carries the fact
		expect($data['eventDescription'])->toBe($expected);
	})->with([
		'the threshold name'             => [[], '<THRESHOLDNAME>', 'CPU utilisation'],
		'the device host name'           => [[], '<HOSTNAME>', 'core-1'],
		'the data source name'           => [[], '<DS_NAME>', 'traffic_in'],
		'a threshold from a template'    => [['thold_template_id' => 5], '<TEMPLATE_ID>', '5'],
		'a threshold with no template'   => [[], '<TEMPLATE_ID>', 'none'],
		'the threshold type of hi / low' => [[], '<THR_TYPE>', '0'],
		'the threshold type of time'     => [['thold_type' => 2], '<THR_TYPE>', '2'],
		'the high limit of hi / low'     => [[], '<HI>', '90'],
		'the low limit of hi / low'      => [[], '<LOW>', '10'],
		'no limits for a baseline'       => [['thold_type' => 1], '[<HI>|<LOW>]', '[|]'],
		'the category'                   => [['snmp_event_category' => 'network'], '<EVENT_CATEGORY>', 'network'],
		'no category'                    => [[], '[<EVENT_CATEGORY>]', '[]'],
		'several tags'                   => [[], '<HOSTNAME>: <THRESHOLDNAME> (<HI>)', 'core-1: CPU utilisation (90)'],
		'a tag the plugin does not know' => [[], '<UNKNOWN> on <HOSTNAME>', '<UNKNOWN> on core-1'],
	]);

	test('a threshold type the plugin does not know is reported as type one', function () {
		// Given a threshold type outside the known list
		$thold = bdd_channels_snmp_thold(['thold_type' => 9]);

		// When the SNMP data is assembled
		$data = get_thold_snmp_data('traffic_in', $thold, ['hostname' => 'core-1'], 95);

		// Then the type reported is the baseline code
		expect($data['eventThresholdType'])->toBe(1);
	});

	test('a time based trap reports the limits of its alert', function () {
		$this->markTestSkipped('https://github.com/Cacti/plugin_thold/issues/946 includes/notify.php:407 a time based trap reports time_warning_hi and time_warning_low as eventHigh and eventLow, where a hi / low trap reports its alert limits and the <HI> mail tag is time_hi');

		// Given a time based threshold with an alert limit of 70 and a warning limit of 60
		$thold = bdd_channels_snmp_thold(['thold_type' => 2]);

		// When the SNMP data is assembled
		$data = get_thold_snmp_data('traffic_in', $thold, ['hostname' => 'core-1'], 95);

		// Then eventHigh and eventLow are the alert limits, as they are for a hi / low trap
		expect($data['eventHigh'])->toBe(70)
			->and($data['eventLow'])->toBe(30);
	});

	test('a hi / low trap reports its alert limits and a baseline trap none', function ($type, $high, $low) {
		// Given a threshold of this type
		$thold = bdd_channels_snmp_thold(['thold_type' => $type]);

		// When the SNMP data is assembled
		$data = get_thold_snmp_data('traffic_in', $thold, ['hostname' => 'core-1'], 95);

		// Then the limits are those the type defines
		expect($data['eventHigh'])->toBe($high)
			->and($data['eventLow'])->toBe($low);
	})->with([
		'hi / low' => [0, 90, 10],
		'baseline' => [1, '', ''],
	]);

	test('the data starts from the MIB defaults and the facts of this event', function () {
		// Given a threshold event with a category
		$thold = bdd_channels_snmp_thold(['snmp_event_category' => 'network']);

		// When the SNMP data is assembled
		$data = get_thold_snmp_data('traffic_in', $thold, ['hostname' => 'core-1'], 95);

		// Then it names the event and carries the default classes and counters
		expect($data)->toMatchArray([
			'eventClass'               => 3,
			'eventSeverity'            => 3,
			'eventCategory'            => 'network',
			'eventSource'              => 'CPU utilisation',
			'eventDevice'              => 'core-1',
			'eventDataSource'          => 'traffic_in',
			'eventCurrentValue'        => 95,
			'eventNotificationType'    => 5,
			'eventStatus'              => 3,
			'eventRealertStatus'       => 1,
			'eventFailDuration'        => 0,
			'eventFailCount'           => 0,
			'eventFailDurationTrigger' => 0,
			'eventFailCountTrigger'    => 0,
			'eventThresholdType'       => 0,
		])->and($data['eventDateRFC822'])->toMatch('/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{2} \d{2}:\d{2}:\d{2} [+-]\d{4}$/');
	});
});

describe('Feature: the fail count and duration are filled in only for events that report them', function () {
	test('an event overrides the base data and adds its own fields', function () {
		// Given base data and an event with a new severity and a field the base lacks
		$base  = ['eventSeverity' => 3, 'eventSource' => 'CPU', 'eventDescription' => ''];
		$event = ['eventSeverity' => 1, 'eventCustom' => 'x'];

		// When the varbinds are built
		$varbinds = thold_threshold_trap_varbinds($base, $event, '10.0.0.1');

		// Then the event wins, the base is kept and the field is added
		expect($varbinds)->toMatchArray(['eventSeverity' => 1, 'eventSource' => 'CPU', 'eventCustom' => 'x']);
	});

	test('the device address is always set', function () {
		// Given an event with no fields at all
		// When the varbinds are built
		$varbinds = thold_threshold_trap_varbinds(['eventDescription' => 'x'], [], '192.0.2.7');

		// Then the address is there and the description is untouched
		expect($varbinds['eventDeviceIp'])->toBe('192.0.2.7')
			->and($varbinds['eventDescription'])->toBe('x');
	});

	test('a reported duration fills both tags from the event, every time they appear', function () {
		// Given a description that repeats its tags
		$base = ['eventDescription' => '<FAIL_COUNT> of <FAIL_COUNT> over <FAIL_DURATION>s', 'eventFailCount' => 0, 'eventFailDuration' => 0];

		// When the event reports both
		$varbinds = thold_threshold_trap_varbinds($base, ['eventFailCount' => 3, 'eventFailDuration' => 900], '10.0.0.1');

		// Then every occurrence is filled in
		expect($varbinds['eventDescription'])->toBe('3 of 3 over 900s');
	});

	test('a duration without a count uses the count the base data already had', function () {
		// Given base data that counts four failures
		$base = ['eventDescription' => '<FAIL_COUNT>/<FAIL_DURATION>', 'eventFailCount' => 4, 'eventFailDuration' => 0];

		// When the event reports only a duration
		$varbinds = thold_threshold_trap_varbinds($base, ['eventFailDuration' => 1200], '10.0.0.1');

		// Then the base count and the event duration are used
		expect($varbinds['eventDescription'])->toBe('4/1200');
	});

	test('a count of zero is filled in as zero', function () {
		// Given a description with a count tag
		$base = ['eventDescription' => 'after <FAIL_COUNT> failures', 'eventFailCount' => 7];

		// When the event reports a count of zero
		$varbinds = thold_threshold_trap_varbinds($base, ['eventFailCount' => 0], '10.0.0.1');

		// Then zero is shown, not blank
		expect($varbinds['eventDescription'])->toBe('after 0 failures');
	});

	test('an event without counts leaves the tags in place', function () {
		// Given a description with both tags
		$base = ['eventDescription' => '<FAIL_COUNT>/<FAIL_DURATION>', 'eventFailCount' => 4, 'eventFailDuration' => 8];

		// When a restoral event reports neither
		$varbinds = thold_threshold_trap_varbinds($base, ['eventClass' => 1], '10.0.0.1');

		// Then the tags stay for the operator to see
		expect($varbinds['eventDescription'])->toBe('<FAIL_COUNT>/<FAIL_DURATION>');
	});
});

describe('Feature: the trap is handed to the SNMP agent', function () {
	test('the notification is sent under the thold notification name with every varbind', function () {
		// Given varbinds for an event
		$varbinds = ['eventClass' => 3, 'eventDescription' => 'x'];

		// When the trap is sent
		thold_snmptrap($varbinds);

		// Then the agent gets the thold notification with the same varbinds
		$call = CactiStubs::callsTo('snmpagent_notification')[0];

		expect($call['sql'])->toBe('tholdNotify')
			->and($call['params'])->toBe($varbinds);
	});

	test('the device address is filled into the description when both are present', function ($varbinds, $expected) {
		// Given varbinds with a description
		// When the trap is sent
		thold_snmptrap($varbinds);

		// Then the host address tag is resolved only when the address is known
		expect(CactiStubs::callsTo('snmpagent_notification')[0]['params']['eventDescription'])->toBe($expected);
	})->with([
		'with an address'    => [['eventDescription' => 'down: <HOSTIP>', 'eventDeviceIp' => '10.0.0.9'], 'down: 10.0.0.9'],
		'without an address' => [['eventDescription' => 'down: <HOSTIP>'], 'down: <HOSTIP>'],
		'without a tag'      => [['eventDescription' => 'down', 'eventDeviceIp' => '10.0.0.9'], 'down'],
	]);
});

describe('Feature: an alert carries the graph unless text only mail is on', function () {
	test('the graph descriptor names the image to attach', function () {
		// Given a threshold with a graph
		$context = thold_evaluation_context(bdd_channels_context_row());

		// When the context is built
		// Then the descriptor identifies the graph and its image address
		expect($context['file_array'])->toMatchArray([
			'local_graph_id' => 7,
			'local_data_id'  => 4,
			'rra_id'         => 0,
			'mimetype'       => 'image/png',
			'file'           => 'http://cacti.example.org/graph_image.php?local_graph_id=7&rra_id=0&view_type=tree',
		]);
	});

	test('the attachment file name is made safe from the threshold name', function ($name, $filename) {
		// Given a threshold with this name
		$context = thold_evaluation_context(bdd_channels_context_row(['name_cache' => $name]));

		// When the context is built
		// Then the file name has only safe characters
		expect($context['file_array']['filename'])->toBe($filename);
	})->with([
		'spaces become underscores'   => ['CPU utilisation', 'CPU_utilisation'],
		'dots become underscores'     => ['eth0.100 traffic', 'eth0_100_traffic'],
		'punctuation is dropped'      => ['Disk /var (used)!', 'Disk_var_used'],
	]);

	test('an alert mail carries the graph as an image unless the setting says text only', function ($textOnly, $attached, $html) {
		// Given the text only setting and the default alert body, which asks for the graph
		CactiStubs::$configOptions['thold_send_text_only'] = $textOnly;

		// When the alert is queued
		$mail = bdd_channels_queued_alert();

		// Then the image is attached and the mail is HTML, or neither
		expect($mail['html'])->toBe($html)
			->and(isset($mail['attachments'][0]['filename']) ? $mail['attachments'][0]['filename'] : null)->toBe($attached);
	})->with([
		'text only off' => ['', 'graph_7.png', true],
		'text only on'  => ['on', null, false],
	]);

	test('a threshold without a graph has nothing to attach even in an HTML mail', function () {
		// Given a threshold with no graph and a body that asks for one
		// When the alert is queued
		$mail = bdd_channels_queued_alert(['local_graph_id' => 0]);

		// Then no image is attached
		expect($mail['attachments'])->toBeNull();
	});

	test('a body that does not ask for the graph gets none attached', function () {
		// Given a custom alert body without the graph token
		CactiStubs::$configOptions['thold_alert_text'] = '<html><body>CPU is high on <HOSTNAME></body></html>';

		// When the alert is queued
		$mail = bdd_channels_queued_alert();

		// Then the image is not attached
		expect($mail['attachments'])->toBeNull()
			->and($mail['body'])->toContain('CPU is high on 10.0.0.1');
	});
});
