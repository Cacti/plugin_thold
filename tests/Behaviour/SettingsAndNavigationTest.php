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
 * Feature: an administrator configures the plugin and finds their way round it.
 *
 * The Alerting/Thold tab of Cacti's Settings page carries the presets every new
 * threshold starts from, the device form carries the device up/down
 * notification fields, the breadcrumbs lead to the plugin's pages, and the
 * status legends and unit suffixes are what the operator reads on the lists.
 */

uses(TestCase::class);

thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');

beforeAll(function () {
	thold_test_load_always(dirname(__DIR__, 2) . '/includes/arrays.php');
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

// These scenarios replace Cacti globals that other features read; put them back.
beforeEach(function () {
	$this->bdd_settings_saved = [];

	foreach (['settings', 'tabs', 'fields_host_edit', 'thold_states', 'thold_host_states', 'thold_log_states'] as $name) {
		$this->bdd_settings_saved[$name] = $GLOBALS[$name] ?? null;
	}
});

afterEach(function () {
	foreach ($this->bdd_settings_saved as $name => $value) {
		$GLOBALS[$name] = $value;
	}
});

/**
 * The Alerting/Thold settings as the Settings page builds them on a Cacti with a 300 second poller,
 * four concurrent processes and archives of one hour and one day.
 *
 * @return array<string, array<string, mixed>>
 */
function bdd_settings_alerts() {
	global $settings, $tabs;

	$settings = [];
	$tabs     = [];

	CactiStubs::willAlwaysReturn('get_current_page', 'settings.php');
	CactiStubs::$configOptions['poller_interval']      = 300;
	CactiStubs::$configOptions['concurrent_processes'] = '4';
	CactiStubs::$configOptions['settings_from_email']  = 'cacti@example.org';
	CactiStubs::$configOptions['settings_from_name']   = 'Cacti';
	CactiStubs::willReturnFor('db_fetch_assoc', 'FROM data_source_profiles', [['frequency' => 3600], ['frequency' => 86400]]);

	thold_config_settings();

	return $settings['alerts'];
}

describe('Feature: the plugin\'s breadcrumbs lead to pages the plugin ships', function () {
	test('every page named in the breadcrumbs exists in the plugin', function () {
		// Given the breadcrumbs the plugin adds to Cacti's
		$this->markTestSkipped('https://github.com/Cacti/plugin_thold/issues/958 includes/settings.php:54 breadcrumbs are registered for thold_view_failures.php, thold_view_normal.php, thold_view_recover.php, thold_view_recent.php and thold_view_host.php, which the plugin no longer ships (see #935 for the same files in the realm registration)');
		$nav = thold_draw_navigation_text([]);

		// When the page of each entry is looked for in the plugin
		$missing = [];

		foreach ($nav as $key => $entry) {
			if (!is_file(dirname(__DIR__, 2) . '/' . $entry['url'])) {
				$missing[$entry['url']] = $key;
			}
		}

		// Then every entry names a page that is there
		expect(array_keys($missing))->toBe([]);
	});
});

describe('Feature: a new threshold starts from the presets on the Settings page', function () {
	test('the alert and baseline presets are one breach before alerting, a repeat every 12 polls and a 20 percent baseline', function () {
		// Given the Settings page of a Cacti that has not been configured yet

		// When the Settings page is opened
		$alerts = bdd_settings_alerts();

		// Then an alert needs one breach and is repeated every 12 polling cycles
		expect($alerts['alert_trigger']['default'])->toBe(1)
			->and($alerts['alert_repeat']['default'])->toBe(12)
			->and($alerts['alert_exempt'])->not->toHaveKey('default');

		// And a baseline needs two breaches, deviates 20 percent and looks back a day
		expect($alerts['alert_bl_trigger']['default'])->toBe(2)
			->and($alerts['alert_bl_percent_def']['default'])->toBe(20)
			->and($alerts['alert_bl_timerange_def']['default'])->toBe(86400)
			->and($alerts['alert_bl_timerange_def']['array'])->toBe([3600 => '1 Hour', 86400 => '1 Day']);
	});

	test('the notification queue, the daemon and command execution start switched off and device notification on', function () {
		// Given the Settings page of a Cacti that has not been configured yet

		// When the Settings page is opened
		$alerts = bdd_settings_alerts();

		// Then the features that change how alerts leave the server are off
		foreach (['thold_notification_queue', 'thold_daemon_enable', 'thold_enable_scripts', 'thold_disable_all', 'thold_disable_legacy', 'thold_send_text_only'] as $name) {
			expect($alerts[$name]['method'])->toBe('checkbox')
				->and($alerts[$name]['default'])->toBe('');
		}

		// And device up/down notification is on, in one mail, and the daemon is reported down every two hours
		expect($alerts['alert_deadnotify']['default'])->toBe('on')
			->and($alerts['alert_deadnotify_one_mail']['default'])->toBe('on')
			->and($alerts['thold_daemon_dead_notification']['default'])->toBe(7200)
			->and($alerts['thold_daemon_dead_notification']['array'][-1])->toBe('Disabled');
	});

	test('the device and threshold notices carry the tags the mail is built from', function () {
		// Given the Settings page of a Cacti that has not been configured yet

		// When the Settings page is opened
		$alerts = bdd_settings_alerts();

		// Then the device subjects name the device and its state
		expect($alerts['thold_down_subject']['default'])->toBe('Device Error: <DESCRIPTION> (<HOSTNAME>) is DOWN')
			->and($alerts['thold_up_subject']['default'])->toBe('Device Notice: <DESCRIPTION> (<HOSTNAME>) returned from DOWN state')
			->and($alerts['alert_deadnotify_subject']['default'])->toBe('Thold Device Notification: Up/Down Devices Found');

		// And every message body can say which device and what happened
		foreach (['thold_down_text', 'thold_up_text', 'thold_alert_text', 'thold_warning_text', 'thold_restoral_text'] as $name) {
			expect($alerts[$name]['method'])->toBe('textarea')
				->and($alerts[$name]['default'])->toContain('<DESCRIPTION> (<HOSTNAME>)');
		}

		expect($alerts['thold_alert_text']['default'])->toContain('<SUBJECT>')->toContain('<GRAPH>')->toContain('<URL>');
	});

	test('syslog is off by default and offers the system priorities and facilities', function () {
		// Given the Settings page of a Cacti that has not been configured yet

		// When the Settings page is opened
		$alerts = bdd_settings_alerts();

		// Then syslog is not enabled for new thresholds
		expect($alerts['alert_syslog'])->not->toHaveKey('default')
			->and($alerts['alert_syslog']['method'])->toBe('checkbox');

		// And the default priority and facility are among the ones offered
		expect($alerts['thold_syslog_priority']['array'])->toHaveKey($alerts['thold_syslog_priority']['default'])
			->and($alerts['thold_syslog_facility']['array'])->toHaveKey($alerts['thold_syslog_facility']['default']);
	});

	test('every drop-down on the page starts on one of its own choices', function () {
		// Given the Settings page of a Cacti with four concurrent processes
		$alerts = bdd_settings_alerts();

		// When the choices of each drop-down are compared with its default
		$stray = [];

		foreach ($alerts as $name => $field) {
			if (($field['method'] ?? '') === 'drop_array' && array_key_exists('default', $field) && !array_key_exists($field['default'], $field['array'])) {
				$stray[] = $name;
			}
		}

		// Then none starts on a value the administrator cannot pick
		expect($stray)->toBe([]);
	});
});

describe('Feature: the device form carries the up/down notification settings', function () {
	test('the notification fields follow the bulk walk size and start on the global list', function () {
		// Given Cacti's device form with a bulk walk size field followed by another
		global $fields_host_edit;

		$fields_host_edit = [
			'description'    => ['method' => 'textbox'],
			'bulk_walk_size' => ['method' => 'drop_array'],
			'notes'          => ['method' => 'textarea'],
		];

		// When the plugin adds its fields
		thold_config_form();

		// Then they sit between the bulk walk size and the next field
		expect(array_keys($fields_host_edit))->toBe([
			'description', 'bulk_walk_size', 'thold_mail_spacer', 'thold_send_email', 'thold_host_email', 'thold_failure_count', 'notes',
		]);

		// And a device is notified through the global list unless told otherwise, with the Cacti failure count
		expect($fields_host_edit['thold_send_email']['default'])->toBe('1')
			->and($fields_host_edit['thold_send_email']['array'][1])->toBe('Global List')
			->and($fields_host_edit['thold_failure_count']['default'])->toBe('0')
			->and($fields_host_edit['thold_failure_count']['array'][0])->toBe('Use Cacti Setting');
	});
});

describe('Feature: the status legends and unit suffixes the operator reads', function () {
	test('a legend prints each status label as text, not as markup', function () {
		// Given a threshold status whose label contains markup
		global $thold_states;

		$thold_states = [['class' => 'tholdBreached', 'display' => 'Breached <b>now</b>']];

		// When the legend is drawn
		ob_start();
		thold_legend();
		$html = (string) ob_get_clean();

		// Then the label is escaped inside its chip
		expect($html)->toContain('<div class="tholdLegendItem tholdBreached">Breached &lt;b&gt;now&lt;/b&gt;</div>')
			->and($html)->not->toContain('<b>now</b>');

		// And the device and log legends do the same for their own labels
		global $thold_host_states, $thold_log_states;

		$thold_host_states = [['class' => 'tholdHostDown', 'display' => 'Down & out']];
		$thold_log_states  = [['class' => 'tholdLogAlert', 'display_short' => 'A<L>']];

		ob_start();
		host_legend();
		log_legend();
		$html = (string) ob_get_clean();

		expect($html)->toContain('>Down &amp; out</div>')
			->and($html)->toContain('>A&lt;L&gt;</div>');
	});

	test('a bound typed with a unit suffix is read back as the same suffix', function () {
		// Given every suffix thold accepts and a bound of 1.5 in that suffix
		$suffixes = array_keys(thold_unit_suffixes());

		// When each is converted to a raw number and shown again
		$shown = [];

		foreach ($suffixes as $suffix) {
			$raw = thold_display_to_raw('1.5' . $suffix, 'thold_hi');

			$shown[$suffix] = thold_raw_to_display($raw);
		}

		// Then the administrator sees what they typed, for the small suffixes as well as the large
		expect($shown)->toBe(array_combine($suffixes, array_map(function ($suffix) {
			return '1.5' . $suffix;
		}, $suffixes)));
	});
});
