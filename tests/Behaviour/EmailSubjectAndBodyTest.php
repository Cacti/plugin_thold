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
 * Feature: a notification reads well. The subject names the breach, the body
 * is the operator's text with the threshold's facts filled in, and the mail
 * wraps both for HTML and plain text readers.
 *
 * Subjects and bodies are built by plain functions, so most scenarios call
 * them directly. The bodies that only exist inside a mail are read from the
 * mail the plugin queues, because the mailer double records no body.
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
 * A Hi / Low threshold with the columns the subject and the body read.
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function bdd_subject_thold(array $overrides = []) {
	return $overrides + [
		'id'                     => 3,
		'name'                   => 'CPU utilisation',
		'name_cache'             => 'CPU utilisation',
		'host_id'                => 2,
		'local_graph_id'         => 7,
		'local_data_id'          => 4,
		'data_source_name'       => 'traffic_in',
		'data_type'              => 0,
		'thold_type'             => 0,
		'lastread'               => 50,
		'thold_hi'               => 90,
		'thold_low'              => 10,
		'thold_warning_hi'       => 80,
		'thold_warning_low'      => 20,
		'thold_fail_trigger'     => 1,
		'time_hi'                => 70,
		'time_low'               => 30,
		'time_warning_hi'        => 60,
		'time_warning_low'       => 40,
		'time_fail_trigger'      => 2,
		'time_fail_length'       => 300,
		'show_units'             => '',
		'units_suffix'           => '',
		'decimals'               => 2,
		'location'               => 'rack 4',
		'notes'                  => '',
		'dnotes'                 => '',
		'external_id'            => '',
		'email_subject'          => '',
		'email_subject_warn'     => '',
		'email_subject_restoral' => '',
		'email_body'             => '',
		'email_body_warn'        => '',
		'email_body_restoral'    => '',
	];
}

/**
 * The device row the body functions read.
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function bdd_subject_device(array $overrides = []) {
	return $overrides + [
		'id'          => 2,
		'description' => 'core-switch-1',
		'hostname'    => '10.0.0.1',
		'location'    => 'rack 4',
		'site_id'     => 1,
	];
}

/**
 * Compose a subject with the lookups the function makes answered.
 *
 * @param string               $phase
 * @param bool                 $trigger
 * @param mixed                $lastread
 * @param bool                 $ra
 * @param bool                 $up
 * @param array<string, mixed> $thold
 * @param array<string, mixed> $world
 *
 * @return string
 */
function bdd_subject_compose($phase, $trigger, $lastread, $ra, $up, array $thold = [], array $world = []) {
	$world += ['hostname' => '10.0.0.1', 'site' => 'Berlin', 'base' => 1000];

	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT base_value', $world['base']);
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT hostname', $world['hostname']);
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT s.name', $world['site']);

	$data = bdd_subject_thold($thold);

	return get_email_subject($phase, $trigger, $lastread, $ra, $up, $data);
}

/**
 * Compose a subject with per-threshold subjects switched on.
 *
 * @param string               $phase
 * @param array<string, mixed> $thold
 * @param array<string, mixed> $call
 * @param array<string, mixed> $world
 *
 * @return string
 */
function bdd_subject_custom($phase, array $thold, array $call = [], array $world = []) {
	CactiStubs::$configOptions['thold_enable_per_thold_body'] = 'on';

	$call += ['trigger' => false, 'lastread' => 95, 'ra' => false, 'up' => true];

	return bdd_subject_compose($phase, $call['trigger'], $call['lastread'], $call['ra'], $call['up'], $thold, $world);
}

/**
 * The mail bodies thold_mail() queued, decoded.
 *
 * @return array<int, array<string, mixed>>
 */
function bdd_subject_queued_mail() {
	$mail = [];

	foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
		if (strpos($call['sql'], 'INSERT INTO notification_queue') !== false) {
			$mail[] = json_decode($call['params'][7], true);
		}
	}

	return $mail;
}

/**
 * Queue one mail the way a poll would and return what was queued.
 *
 * @param string               $message
 * @param string               $subject
 * @param array<string, mixed> $graph
 *
 * @return array<string, mixed>
 */
function bdd_subject_send($message, $subject = 'ALERT: CPU', array $graph = []) {
	CactiStubs::$configOptions['thold_notification_queue'] = 'on';
	CactiStubs::$configOptions['thold_from_email']         = 'cacti@example.org';

	$host = ['id' => 2];

	thold_mail('ops@example.org', '', '', $subject, $message, $graph, [], 0, $host);

	return bdd_subject_queued_mail()[0];
}

/**
 * Program the graph and data source lookups the expansion makes.
 *
 * @return void
 */
function bdd_subject_graph() {
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM graph_local', ['host_id' => 2, 'snmp_query_id' => 0, 'snmp_index' => '']);
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT name_cache FROM data_template_data', 'Interface eth0');
}

describe('Feature: the default subject says what happened and how far', function () {
	test('an alert, warning or trigger subject names the breach direction and both values', function ($phase, $trigger, $lastread, $ra, $up, $subject) {
		// Given a Hi / Low threshold with alert limits 10..90 and warning limits 20..80
		// When the subject is composed
		$text = bdd_subject_compose($phase, $trigger, $lastread, $ra, $up);

		// Then it states the phase, the limit crossed and the reading
		expect($text)->toBe($subject);
	})->with([
		'an alert above the high limit'            => ['ALERT', false, 95, false, true, 'ALERT: CPU utilisation went above Threshold of 90.00 with 95.00'],
		'an alert below the low limit'             => ['ALERT', false, 5, false, false, 'ALERT: CPU utilisation went below Threshold of 10.00 with 5.00'],
		'an alert that is still breaching'         => ['ALERT', false, 95, true, true, 'ALERT: CPU utilisation is still above Threshold of 90.00 with 95.00'],
		'an alert before it reaches its trigger'   => ['ALERT', true, 95, false, true, 'TRIGGER: CPU utilisation went above Threshold of 90.00 with 95.00'],
		'a warning above the warning high limit'   => ['WARNING', false, 85, false, true, 'WARNING: CPU utilisation went above Threshold of 80.00 with 85.00'],
		'a warning below the warning low limit'    => ['WARNING', false, 15, false, false, 'WARNING: CPU utilisation went below Threshold of 20.00 with 15.00'],
		'a warning that is still breaching'        => ['WARNING', false, 85, true, true, 'WARNING: CPU utilisation is still above Threshold of 80.00 with 85.00'],
		'a warning before it reaches its trigger'  => ['WARNING', true, 85, false, true, 'TRIGGER: CPU utilisation went above Threshold of 80.00 with 85.00'],
	]);

	test('an alert that eases to a warning reports the stored reading, not the one passed in', function () {
		// Given a threshold whose stored reading is 50
		// When the alert-to-warning subject is composed with a different reading argument
		$text = bdd_subject_compose('ALERT > WARNING', false, 95, false, true);

		// Then the wording is the changed-to-warning one carrying the stored reading
		expect($text)->toBe('ALERT > WARNING: CPU utilisation changed to Warning Threshold with value 50.00');
	});

	test('a restoral reports the stored reading, not the one passed in', function () {
		// Given a threshold whose stored reading is 50
		// When the restoral subject is composed with a different reading argument
		$text = bdd_subject_compose('NORMAL', false, 95, false, false);

		// Then it says the threshold was restored with the stored reading
		expect($text)->toBe('NORMAL: CPU utilisation restored to Normal Threshold with value 50.00');
	});

	test('the limit named comes from the columns of the threshold type', function ($type, $phase, $up, $subject) {
		// Given a threshold of this type with distinct limits for every column
		// When the subject is composed
		$text = bdd_subject_compose($phase, false, 95, false, $up, ['thold_type' => $type]);

		// Then the limit and the wording are those of the type
		expect($text)->toBe($subject);
	})->with([
		'a baseline alert above uses the high limit'  => [1, 'ALERT', true, 'ALERT: CPU utilisation went above Baseline Threshold of 90.00 with 95.00'],
		'a baseline alert below uses the low limit'   => [1, 'ALERT', false, 'ALERT: CPU utilisation went below Baseline Threshold of 10.00 with 95.00'],
		'a baseline warning uses the same limits'     => [1, 'WARNING', true, 'WARNING: CPU utilisation went above Baseline Threshold of 90.00 with 95.00'],
		'a time based alert above uses time high'     => [2, 'ALERT', true, 'ALERT: CPU utilisation went above Threshold of 70.00 with 95.00'],
		'a time based alert below uses time low'      => [2, 'ALERT', false, 'ALERT: CPU utilisation went below Threshold of 30.00 with 95.00'],
		'a time based warning above uses warning high' => [2, 'WARNING', true, 'WARNING: CPU utilisation went above Threshold of 60.00 with 95.00'],
		'a time based warning below uses warning low' => [2, 'WARNING', false, 'WARNING: CPU utilisation went below Threshold of 40.00 with 95.00'],
	]);

	test('an unknown threshold type falls back to the stored reading as the limit', function () {
		// Given a threshold whose type has no limit columns
		// When an alert subject is composed
		$text = bdd_subject_compose('ALERT', false, 95, false, true, ['thold_type' => 9]);

		// Then the stored reading stands in for the limit
		expect($text)->toBe('ALERT: CPU utilisation went above Threshold of 50.00 with 95.00');
	});
});

describe('Feature: the subject follows the threshold display settings', function () {
	test('the data source is appended to the name only when the setting asks for it', function ($setting, $name, $phase, $subject) {
		// Given the show data source setting and a threshold name
		CactiStubs::$configOptions['show_datasource'] = $setting;

		// When a subject is composed
		$text = bdd_subject_compose($phase, false, 95, false, true, ['name_cache' => $name, 'thold_warning_hi' => 80]);

		// Then the data source appears in brackets, or not
		expect($text)->toBe($subject);
	})->with([
		'an alert with the setting on'                  => ['on', 'CPU', 'ALERT', 'ALERT: CPU [traffic_in] went above Threshold of 90.00 with 95.00'],
		'an alert with the setting off'                 => ['', 'CPU', 'ALERT', 'ALERT: CPU went above Threshold of 90.00 with 95.00'],
		'an alert whose name already shows the source'  => ['on', 'CPU [traffic_in]', 'ALERT', 'ALERT: CPU [traffic_in] went above Threshold of 90.00 with 95.00'],
		'a warning with the setting on'                 => ['on', 'CPU', 'WARNING', 'WARNING: CPU [traffic_in] went above Threshold of 80.00 with 95.00'],
		'a restoral with the setting on'                => ['on', 'CPU', 'NORMAL', 'NORMAL: CPU [traffic_in] restored to Normal Threshold with value 50.00'],
		'an alert to warning with the setting on'       => ['on', 'CPU', 'ALERT > WARNING', 'ALERT > WARNING: CPU [traffic_in] changed to Warning Threshold with value 50.00'],
	]);

	test('values are shown with the threshold decimals, base and unit settings', function (array $thold, array $world, $subject) {
		// Given a threshold with unit and decimal settings
		// When an alert subject is composed
		$text = bdd_subject_compose('ALERT', false, $world['lastread'] ?? 95, false, true, $thold, $world);

		// Then both numbers are formatted accordingly
		expect($text)->toBe($subject);
	})->with([
		'zero decimals'                       => [['decimals' => 0], [], 'ALERT: CPU utilisation went above Threshold of 90 with 95'],
		'three decimals'                      => [['decimals' => 3], [], 'ALERT: CPU utilisation went above Threshold of 90.000 with 95.000'],
		'a negative decimals setting'         => [['decimals' => -1], [], 'ALERT: CPU utilisation went above Threshold of 90.00 with 95.00'],
		'a fixed unit suffix'                 => [['units_suffix' => 'bps'], [], 'ALERT: CPU utilisation went above Threshold of 90.00 bps with 95.00 bps'],
		'a large value scaled by 1000'        => [['thold_hi' => 2500000, 'show_units' => 'on'], [], 'ALERT: CPU utilisation went above Threshold of 2.50 M with 95.00'],
		'a large value scaled by 1024'        => [['thold_hi' => 2048, 'show_units' => 'on'], ['base' => 1024, 'lastread' => 3072], 'ALERT: CPU utilisation went above Threshold of 2.00 Ki with 3.00 Ki'],
		'a gauge that is not binary-suffixed' => [['thold_hi' => 2048, 'show_units' => 'on', 'data_type' => 2], ['base' => 1024, 'lastread' => 3072], 'ALERT: CPU utilisation went above Threshold of 2.00 K with 3.00 K'],
		'a limit that is zero'                => [['thold_hi' => 0], [], 'ALERT: CPU utilisation went above Threshold of 0 with 95.00'],
	]);

	test('a reading below the first unit step is shown without a unit prefix or binary suffix', function () {
		$this->markTestSkipped('https://github.com/Cacti/plugin_thold/issues/947 includes/display.php:690 thold_format_number() appends the binary "i" suffix to a value that was never scaled, so a base 1024 subject reads "with 95.00i"');

		// Given a binary-scaled threshold that shows units and a reading of 95
		// When the alert subject is composed
		$text = bdd_subject_compose('ALERT', false, 95, false, true, ['thold_hi' => 2048, 'show_units' => 'on'], ['base' => 1024]);

		// Then the small reading is a plain number, not "95.00i"
		expect($text)->toBe('ALERT: CPU utilisation went above Threshold of 2.00 Ki with 95.00');
	});

	test('a reading that is not a number is shown as a dash', function () {
		// Given a threshold whose reading could not be read
		// When the restoral subject is composed
		$text = bdd_subject_compose('NORMAL', false, 'U', false, false, ['lastread' => 'U']);

		// Then the reading is a dash rather than a number
		expect($text)->toBe('NORMAL: CPU utilisation restored to Normal Threshold with value -');
	});
});

describe('Feature: a threshold can carry its own subject text', function () {
	test('an alert subject template has each tag filled in', function ($template, $expected) {
		// Given per-threshold subjects are on and the alert subject uses one tag
		// When an alert above the high limit is composed
		$text = bdd_subject_custom('ALERT', ['email_subject' => $template]);

		// Then the tag is replaced by its value
		expect($text)->toBe($expected);
	})->with([
		'the phase'            => ['<PHASE>', 'ALERT'],
		'the limit that broke' => ['<THRESHOLDVALUE>', '90'],
		'the current reading'  => ['<CURRENTVALUE>', '95'],
		'the threshold name'   => ['<THRESHOLDNAME>', 'CPU utilisation'],
		'the data source name' => ['<DSNAME>', 'traffic_in'],
		'the device hostname'  => ['<HOSTNAME>', '10.0.0.1'],
		'the direction'        => ['<BREACHUP>', 'above'],
		'the repeat wording'   => ['<REALERT>', 'went'],
		'the location'         => ['<LOCATION>', 'rack 4'],
		'the site'             => ['<SITE>', 'Berlin'],
		'text without tags'    => ['Disk full', 'Disk full'],
		'an unknown tag'       => ['<NOPE> on <HOSTNAME>', '<NOPE> on 10.0.0.1'],
		'several tags'         => ['[<PHASE>] <THRESHOLDNAME> is <CURRENTVALUE> (limit <THRESHOLDVALUE>)', '[ALERT] CPU utilisation is 95 (limit 90)'],
		'the same tag twice'   => ['<HOSTNAME>/<HOSTNAME>', '10.0.0.1/10.0.0.1'],
	]);

	test('a custom subject shows the values the breach actually has', function ($call, $thold, $world, $expected) {
		// Given a subject template that shows the direction, repeat wording, limit and site
		$thold += ['email_subject' => '<PHASE>|<BREACHUP>|<REALERT>|<THRESHOLDVALUE>|<SITE>'];

		// When the alert is composed for this breach
		$text = bdd_subject_custom('ALERT', $thold, $call, $world);

		// Then the tags reflect it
		expect($text)->toBe($expected);
	})->with([
		'a breach below the low limit'  => [['up' => false], [], [], 'ALERT|below|went|10|Berlin'],
		'a re-alert'                    => [['ra' => true], [], [], 'ALERT|above|is still|90|Berlin'],
		'a breach before its trigger'   => [['trigger' => true], [], [], 'TRIGGER|above|went|90|Berlin'],
		'a device with no site'         => [[], [], ['site' => false], 'ALERT|above|went|90|Default'],
		'a time based threshold'        => [[], ['thold_type' => 2], [], 'ALERT|above|went|70|Berlin'],
		'a baseline threshold below'    => [['up' => false], ['thold_type' => 1], [], 'ALERT|below|went|10|Berlin'],
	]);

	test('a warning subject template is used for warnings and for alerts that ease', function ($phase, $call, $expected) {
		// Given per-threshold subjects are on and a warning template
		$thold = ['email_subject_warn' => '<PHASE>: <THRESHOLDVALUE> vs <CURRENTVALUE>', 'email_subject' => 'not this one'];

		// When the warning is composed
		$text = bdd_subject_custom($phase, $thold, $call + ['lastread' => 85]);

		// Then the warning template is used with the warning limit
		expect($text)->toBe($expected);
	})->with([
		'a warning'                   => ['WARNING', [], 'WARNING: 80 vs 85'],
		'a warning before its trigger' => ['WARNING', ['trigger' => true], 'TRIGGER: 80 vs 85'],
		'an alert easing to a warning' => ['ALERT > WARNING', [], 'ALERT > WARNING: 80 vs 85'],
		'a warning below its low limit' => ['WARNING', ['up' => false], 'WARNING: 20 vs 85'],
	]);

	test('a restoral subject template has its tags filled in', function ($template, $expected) {
		// Given per-threshold subjects are on and the restoral template uses one tag
		// When the restoral is composed
		$text = bdd_subject_custom('NORMAL', ['email_subject_restoral' => $template], ['lastread' => 50, 'up' => false]);

		// Then the tag is replaced by its value
		expect($text)->toBe($expected);
	})->with([
		'the phase'            => ['<PHASE>', 'NORMAL'],
		'the current reading'  => ['<CURRENTVALUE>', '50'],
		'the threshold name'   => ['<THRESHOLDNAME>', 'CPU utilisation'],
		'the data source name' => ['<DSNAME>', 'traffic_in'],
		'the device hostname'  => ['<HOSTNAME>', '10.0.0.1'],
		'the direction'        => ['<BREACHUP>', 'below'],
		'the repeat wording'   => ['<REALERT>', 'went'],
		'the location'         => ['<LOCATION>', 'rack 4'],
		'the site'             => ['<SITE>', 'Berlin'],
	]);

	test('the restoral subject fills the limit tag the settings page documents', function () {
		$this->markTestSkipped('https://github.com/Cacti/plugin_thold/issues/946 includes/notify.php:259 the restoral branch substitutes <THOLDVALUE> while the settings page (thold.php:2091) documents <THRESHOLDVALUE>, so the documented tag is left in the subject');

		// Given the settings page lists <THRESHOLDVALUE> as a restoral subject tag
		// When a restoral subject uses it
		$text = bdd_subject_custom('NORMAL', ['email_subject_restoral' => 'back to normal, limit <THRESHOLDVALUE>'], ['lastread' => 50, 'up' => false]);

		// Then the tag is replaced, as it is in the alert and warning subjects
		expect($text)->not->toContain('<THRESHOLDVALUE>')
			->and($text)->toStartWith('back to normal, limit ');
	});

	test('a threshold subject is ignored unless per-threshold subjects are enabled', function ($phase, $column) {
		// Given a threshold with a custom subject but the global switch off
		// When the subject is composed
		$text = bdd_subject_compose($phase, false, 95, false, true, [$column => 'custom subject']);

		// Then the default wording is used
		expect($text)->not->toContain('custom subject')
			->and($text)->toStartWith($phase . ':');
	})->with([
		'an alert'   => ['ALERT', 'email_subject'],
		'a warning'  => ['WARNING', 'email_subject_warn'],
		'a restoral' => ['NORMAL', 'email_subject_restoral'],
	]);

	test('an empty threshold subject falls back to the default wording even when the switch is on', function ($phase, $column) {
		// Given per-threshold subjects are on but this one is empty
		// When the subject is composed
		$text = bdd_subject_custom($phase, [$column => '']);

		// Then the default wording is used
		expect($text)->toStartWith($phase . ':');
	})->with([
		'an alert'   => ['ALERT', 'email_subject'],
		'a warning'  => ['WARNING', 'email_subject_warn'],
		'a restoral' => ['NORMAL', 'email_subject_restoral'],
	]);
});

describe('Feature: the body is the operator text with the facts filled in', function () {
	test('the global text is used for each kind of notification', function ($function, $option) {
		// Given a global body for this kind that mentions the device
		CactiStubs::$configOptions[$option] = 'Look at <DESCRIPTION> now';

		// When the body is built
		$body = $function('traffic_in', bdd_subject_thold(), bdd_subject_device(), 95, 7);

		// Then the device is filled in
		expect($body)->toBe('Look at core-switch-1 now');
	})->with([
		'an alert'   => ['get_thold_alert_text', 'thold_alert_text'],
		'a warning'  => ['get_thold_warning_text', 'thold_warning_text'],
		'a restoral' => ['get_thold_restoral_text', 'thold_restoral_text'],
	]);

	test('the threshold own text replaces the global text when per-threshold bodies are on', function ($function, $option, $column) {
		// Given a global body and a different body on the threshold
		CactiStubs::$configOptions[$option]                       = 'GLOBAL <HOSTNAME>';
		CactiStubs::$configOptions['thold_enable_per_thold_body'] = 'on';

		// When the body is built
		$body = $function('traffic_in', bdd_subject_thold([$column => 'OWN <HOSTNAME>']), bdd_subject_device(), 95, 7);

		// Then only the threshold's own text is used
		expect($body)->toBe('OWN 10.0.0.1');
	})->with([
		'an alert'   => ['get_thold_alert_text', 'thold_alert_text', 'email_body'],
		'a warning'  => ['get_thold_warning_text', 'thold_warning_text', 'email_body_warn'],
		'a restoral' => ['get_thold_restoral_text', 'thold_restoral_text', 'email_body_restoral'],
	]);

	test('a threshold that has no text of its own gets the built-in message, not the global one', function ($function, $option, $needle) {
		// Given per-threshold bodies are on, a global body is set and the threshold has none
		CactiStubs::$configOptions[$option]                       = 'GLOBAL';
		CactiStubs::$configOptions['thold_enable_per_thold_body'] = 'on';

		// When the body is built
		$body = $function('traffic_in', bdd_subject_thold(), bdd_subject_device(), 95, 7);

		// Then the built-in message is used
		expect($body)->toContain($needle)->and($body)->not->toContain('GLOBAL');
	})->with([
		'an alert'   => ['get_thold_alert_text', 'thold_alert_text', 'An alert has been issued'],
		'a warning'  => ['get_thold_warning_text', 'thold_warning_text', 'A warning has been issued'],
		'a restoral' => ['get_thold_restoral_text', 'thold_restoral_text', 'has returned to normal status'],
	]);

	test('with nothing configured the built-in message keeps the tokens the mailer fills later', function ($function, $needle) {
		// Given no global body at all
		// When the body is built
		$body = $function('traffic_in', bdd_subject_thold(), bdd_subject_device(), 95, 7);

		// Then the device is filled in but the subject and graph tokens are left for thold_mail()
		expect($body)->toContain($needle)
			->and($body)->toContain('core-switch-1 (10.0.0.1)')
			->and($body)->toContain('<SUBJECT>')
			->and($body)->toContain('<GRAPH>');
	})->with([
		'an alert'   => ['get_thold_alert_text', 'An alert has been issued'],
		'a warning'  => ['get_thold_warning_text', 'A warning has been issued'],
		'a restoral' => ['get_thold_restoral_text', 'has returned to normal status'],
	]);

	test('the notes of a threshold are expanded and placed where the body asks for them', function ($function, $option) {
		// Given a body with a notes placeholder and notes that mention the device
		CactiStubs::$configOptions[$option] = 'Notes: <NOTES>';
		$thold                              = bdd_subject_thold(['notes' => 'Reboot <HOSTNAME> first']);

		// When the body is built
		$body = $function('traffic_in', $thold, bdd_subject_device(), 95, 7);

		// Then the notes are in the body with their own tags resolved
		expect($body)->toBe('Notes: Reboot 10.0.0.1 first');
	})->with([
		'an alert'   => ['get_thold_alert_text', 'thold_alert_text'],
		'a warning'  => ['get_thold_warning_text', 'thold_warning_text'],
		'a restoral' => ['get_thold_restoral_text', 'thold_restoral_text'],
	]);

	test('a body that asks for notes the threshold does not have shows nothing in their place', function () {
		// Given a body with a notes placeholder and a threshold with no notes
		CactiStubs::$configOptions['thold_alert_text'] = 'Notes:<NOTES>.';

		// When the body is built
		// Then the placeholder is gone
		expect(get_thold_alert_text('traffic_in', bdd_subject_thold(), bdd_subject_device(), 95, 7))->toBe('Notes:.');
	});

	test('the reading zero is shown as zero, not as blank', function () {
		// Given a body that quotes the current reading
		CactiStubs::$configOptions['thold_alert_text'] = 'Reading <CURRENTVALUE>';

		// When the reading is zero
		// Then the body says zero
		expect(get_thold_alert_text('traffic_in', bdd_subject_thold(), bdd_subject_device(), 0, 7))->toBe('Reading 0');
	});

	test('the date and time tags carry the moment of the notification', function ($tag, $pattern) {
		// Given a body that uses one time tag
		CactiStubs::$configOptions['thold_restoral_text'] = $tag;

		// When the body is built
		$body = get_thold_restoral_text('traffic_in', bdd_subject_thold(), bdd_subject_device(), 50, 7);

		// Then it has the shape of that tag
		expect($body)->toMatch($pattern);
	})->with([
		'the unix time'       => ['<TIME>', '/^\d{10}$/'],
		'the database format' => ['<DATE>', '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/'],
		'the RFC 822 format'  => ['<DATE_RFC822>', '/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{2} \d{2}:\d{2}:\d{2} [+-]\d{4}$/'],
	]);

	test('the graph link gets a scheme when the base url has none', function ($forceHttps, $scheme) {
		// Given a base url without a scheme and the https setting
		CactiStubs::$configOptions['base_url']         = 'cacti.example.org';
		CactiStubs::$configOptions['force_https']      = $forceHttps;
		CactiStubs::$configOptions['thold_alert_text'] = '<URL>';

		// When the body is built
		$body = get_thold_alert_text('traffic_in', bdd_subject_thold(), bdd_subject_device(), 95, 7);

		// Then the link uses the right scheme and the setting is stored with it
		expect($body)->toContain("href='" . $scheme . "cacti.example.org/graph.php?local_graph_id=7'")
			->and(CactiStubs::$configOptions['base_url'])->toBe($scheme . 'cacti.example.org');
	})->with([
		'by default'              => ['', 'http://'],
		'when https is forced'    => ['on', 'https://'],
	]);
});

describe('Feature: a message becomes an email with an HTML and a text part', function () {
	test('the subject is trimmed and fills the subject token of the body', function () {
		// Given a body that repeats the subject and a subject with stray whitespace
		$mail = bdd_subject_send('Heads up: <SUBJECT>', "  ALERT: CPU \n");

		// When the mail is queued
		// Then the subject is trimmed and quoted in both parts
		expect($mail['subject'])->toBe('ALERT: CPU')
			->and($mail['body'])->toContain('Heads up: ALERT: CPU')
			->and($mail['body_text'])->toBe('Heads up: ALERT: CPU');
	});

	test('a message without a body element is wrapped in one', function () {
		// Given a message with no body element
		$mail = bdd_subject_send('Plain message');

		// When it is queued
		// Then the HTML part is wrapped once
		expect($mail['body'])->toBe('<body>Plain message<br></body>');
	});

	test('a message that already has a body element is not wrapped again', function () {
		// Given a message that brings its own body element
		$mail = bdd_subject_send('<html><body>Own body</body></html>');

		// When it is queued
		// Then it is kept as it was, plus the line break the mailer appends
		expect($mail['body'])->toBe('<html><body>Own body</body></html><br>')
			->and(substr_count($mail['body'], '<body>'))->toBe(1);
	});

	test('the text part has no markup and keeps the line breaks', function ($message, $text) {
		// Given a message with line breaks and markup
		$mail = bdd_subject_send($message);

		// When it is queued
		// Then the text part is readable
		expect($mail['body_text'])->toBe($text);
	})->with([
		'lower case line breaks' => ["First<br>Second", "First\nSecond"],
		'upper case line breaks' => ["First<BR>Second", "First\nSecond"],
		'closing line breaks'    => ["First</BR>Second", "First\nSecond"],
		'bold markup'            => ['A <b>bold</b> word', 'A bold word'],
		'links keep their text'  => ["See <a href='http://x.example'>here</a>", 'See here'],
	]);

	test('a message with a graph attachment keeps line breaks only in lower case', function () {
		// Given a message to send with a graph descriptor and upper case line breaks
		$mail = bdd_subject_send('First<br>Second<BR>Third', 'ALERT: CPU', ['local_graph_id' => 7, 'local_data_id' => 4]);

		// When it is queued
		// Then the lower case break is a newline and the upper case one is just stripped
		expect($mail['body_text'])->toBe("First\nSecondThird");
	});

	test('an html part is flagged for html unless text only mail is on', function ($textOnly, $html) {
		// Given the text only setting
		CactiStubs::$configOptions['thold_send_text_only'] = $textOnly;

		// When a mail is queued
		$mail = bdd_subject_send('Body');

		// Then the html flag follows it
		expect($mail['html'])->toBe($html);
	})->with([
		'text only off' => ['', true],
		'text only on'  => ['on', false],
	]);

	test('a mail without a recipient is refused and nothing is queued', function () {
		// Given no recipient
		CactiStubs::$configOptions['thold_notification_queue'] = 'on';
		$host = ['id' => 2];

		// When the mail is sent
		$error = thold_mail('', '', '', 'ALERT: CPU', 'Body', [], [], 0, $host);

		// Then the caller gets an explanation and the queue is untouched
		expect($error)->toContain('No <b>TO</b> address set')
			->and(bdd_subject_queued_mail())->toBe([]);
	});

	test('the mail names the plugin version in its headers', function () {
		// Given an installed plugin version
		CactiStubs::willReturnFor('db_fetch_cell', 'FROM plugin_config', '2.1.0');

		// When a mail is queued
		$mail = bdd_subject_send('Body');

		// Then both identifying headers carry it
		expect($mail['headers'])->toBe(['X-Mailer' => 'Cacti-Thold-v2.1.0', 'User-Agent' => 'Cacti-Thold-v2.1.0']);
	});

	test('high priority mail adds the priority header', function ($setting, array $extra) {
		// Given the priority setting
		CactiStubs::$configOptions['thold_email_prio'] = $setting;
		CactiStubs::willReturnFor('db_fetch_cell', 'FROM plugin_config', '2.1.0');

		// When a mail is queued
		$mail = bdd_subject_send('Body');

		// Then X-Priority is present only when asked for
		expect($mail['headers'])->toBe(['X-Mailer' => 'Cacti-Thold-v2.1.0', 'User-Agent' => 'Cacti-Thold-v2.1.0'] + $extra);
	})->with([
		'priority on'  => ['on', ['X-Priority' => '1']],
		'priority off' => ['', []],
	]);
});
