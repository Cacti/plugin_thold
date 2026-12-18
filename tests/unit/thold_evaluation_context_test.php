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

/**
 * The settings a threshold evaluation reads.
 *
 * These were computed inline in thold_check_threshold() and so could only be
 * reached by driving a whole poll. Now that they are their own function the
 * rules they encode -- trigger fallback, recipient resolution, whether a
 * graph is attached -- can be checked directly.
 */

function thold_evaluation_context_context(array $overrides = []) {
	return thold_evaluation_context($overrides + [
		'id'                         => 1,
		'name'                       => 'CPU',
		'name_cache'                 => 'CPU',
		'local_graph_id'             => 7,
		'local_data_id'              => 4,
		'data_source_name'           => 'traffic_in',
		'lastread'                   => 50,
		'thold_alert'                => 0,
		'thold_fail_trigger'         => 3,
		'thold_warning_fail_trigger' => 2,
		'notify_alert'               => 0,
		'notify_warning'             => 0,
		'notify_extra'               => '',
		'notify_warning_extra'       => '',
		'syslog_enabled'             => '',
		'syslog_priority'            => 5,
		'syslog_facility'            => 1,
	]);
}

function thold_evaluation_context_trapSettingProvider() {
	return [
		'alert'   => ['thold_alert_snmp', 'thold_snmp_traps'],
		'warning' => ['thold_alert_snmp_warning', 'thold_snmp_warning_traps'],
		'normal'  => ['thold_alert_snmp_normal', 'thold_snmp_normal_traps'],
	];
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

test('threshold triggers are used when set', function (): void {
	$context = thold_evaluation_context_context();

	$this->assertSame(3, $context['trigger']);
	$this->assertSame(2, $context['warning_trigger']);
});

test('unset triggers fall back to the global default', function (): void {
	CactiStubs::$configOptions['alert_trigger'] = 5;

	$context = thold_evaluation_context_context([
		'thold_fail_trigger'         => '',
		'thold_warning_fail_trigger' => '',
	]);

	$this->assertSame(5, $context['trigger']);
	$this->assertSame(5, $context['warning_trigger']);
});

test('syslog is off unless the threshold enables it', function (): void {
	$this->assertFalse(thold_evaluation_context_context()['syslog']);
	$this->assertTrue(thold_evaluation_context_context(['syslog_enabled' => 'on'])['syslog']);
});

test('each trap class follows its own setting', function ($option, $key): void {
	$this->assertFalse(thold_evaluation_context_context()[$key]);

	CactiStubs::$configOptions[$option] = 'on';

	$this->assertTrue(thold_evaluation_context_context()[$key]);
})->with(thold_evaluation_context_trapSettingProvider());

test('warning recipients are added only when configured and distinct', function (): void {
	CactiStubs::$configOptions['thold_notify_alerts_to_warning_recipients'] = 'on';

	$this->assertTrue(thold_evaluation_context_context(['notify_alert' => 1, 'notify_warning' => 2])['notify_different']);
	$this->assertFalse(thold_evaluation_context_context(['notify_alert' => 2, 'notify_warning' => 2])['notify_different']);
	$this->assertFalse(thold_evaluation_context_context(['notify_alert' => 1, 'notify_warning' => 0])['notify_different']);
});

test('warning recipients are not added when the option is off', function (): void {
	$this->assertFalse(thold_evaluation_context_context(['notify_alert' => 1, 'notify_warning' => 2])['notify_different']);
});

test('agraph is attached by default', function (): void {
	$file_array = thold_evaluation_context_context()['file_array'];

	$this->assertSame(7, $file_array['local_graph_id']);
	$this->assertSame('image/png', $file_array['mimetype']);
});

test('text only notifications attach no graph', function (): void {
	CactiStubs::$configOptions['thold_send_text_only'] = 'on';

	$this->assertSame([], thold_evaluation_context_context()['file_array']);
});

test('no graph is attached when the threshold has none', function (): void {
	$this->assertSame([], thold_evaluation_context_context(['local_graph_id' => 0])['file_array']);
});

test('the graph url points at the thresholds graph', function (): void {
	CactiStubs::$configOptions['base_url'] = 'http://cacti.example.org';

	$this->assertSame(
		'http://cacti.example.org/graph.php?local_graph_id=7&rra_id=all',
		thold_evaluation_context_context()['url']
	);
});

test('recipients are resolved for both classes', function (): void {
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM plugin_thold_contacts', [['data' => 'ops@example.org']]);

	$context = thold_evaluation_context_context();

	$this->assertStringContainsString('ops@example.org', $context['alert_emails']);
	$this->assertArrayHasKey('warning_emails', $context);
	$this->assertArrayHasKey('alert_bcc_emails', $context);
	$this->assertArrayHasKey('warning_bcc_emails', $context);
});

test('the current reading is carried through', function (): void {
	$this->assertSame(95, thold_evaluation_context_context(['lastread' => 95])['lastread']);
});

test('the previous alert state is carried through', function (): void {
	$this->assertSame(2, thold_evaluation_context_context(['thold_alert' => 2])['alertstat']);
});
