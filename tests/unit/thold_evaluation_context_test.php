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

/**
 * The settings a threshold evaluation reads.
 *
 * These were computed inline in thold_check_threshold() and so could only be
 * reached by driving a whole poll. Now that they are their own function the
 * rules they encode -- trigger fallback, recipient resolution, whether a
 * graph is attached -- can be checked directly.
 */

function thold_test_thold_evaluation_context_context(array $overrides = []) {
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

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

it('threshold triggers are used when set', function () {
		$context = thold_test_thold_evaluation_context_context();

		expect($context['trigger'])->toBe(3);
		expect($context['warning_trigger'])->toBe(2);
	
});

it('unset triggers fall back to the global default', function () {
		CactiStubs::$configOptions['alert_trigger'] = 5;

		$context = thold_test_thold_evaluation_context_context([
			'thold_fail_trigger'         => '',
			'thold_warning_fail_trigger' => '',
		]);

		expect($context['trigger'])->toBe(5);
		expect($context['warning_trigger'])->toBe(5);
	
});

it('syslog is off unless the threshold enables it', function () {
		expect(thold_test_thold_evaluation_context_context()['syslog'])->toBeFalse();
		expect(thold_test_thold_evaluation_context_context(['syslog_enabled' => 'on'])['syslog'])->toBeTrue();
	
});

it('each trap class follows its own setting', function ($option, $key) {
		expect(thold_test_thold_evaluation_context_context()[$key])->toBeFalse();

		CactiStubs::$configOptions[$option] = 'on';

		expect(thold_test_thold_evaluation_context_context()[$key])->toBeTrue();
	
})->with(function () {
		return [
			'alert'   => ['thold_alert_snmp', 'thold_snmp_traps'],
			'warning' => ['thold_alert_snmp_warning', 'thold_snmp_warning_traps'],
			'normal'  => ['thold_alert_snmp_normal', 'thold_snmp_normal_traps'],
		];
	
});

it('warning recipients are added only when configured and distinct', function () {
		CactiStubs::$configOptions['thold_notify_alerts_to_warning_recipients'] = 'on';

		expect(thold_test_thold_evaluation_context_context(['notify_alert' => 1, 'notify_warning' => 2])['notify_different'])->toBeTrue();
		expect(thold_test_thold_evaluation_context_context(['notify_alert' => 2, 'notify_warning' => 2])['notify_different'])->toBeFalse();
		expect(thold_test_thold_evaluation_context_context(['notify_alert' => 1, 'notify_warning' => 0])['notify_different'])->toBeFalse();
	
});

it('warning recipients are not added when the option is off', function () {
		expect(thold_test_thold_evaluation_context_context(['notify_alert' => 1, 'notify_warning' => 2])['notify_different'])->toBeFalse();
	
});

it('a graph is attached by default', function () {
		$file_array = thold_test_thold_evaluation_context_context()['file_array'];

		expect($file_array['local_graph_id'])->toBe(7);
		expect($file_array['mimetype'])->toBe('image/png');
	
});

it('text only notifications attach no graph', function () {
		CactiStubs::$configOptions['thold_send_text_only'] = 'on';

		expect(thold_test_thold_evaluation_context_context()['file_array'])->toBe([]);
	
});

it('no graph is attached when the threshold has none', function () {
		expect(thold_test_thold_evaluation_context_context(['local_graph_id' => 0])['file_array'])->toBe([]);
	
});

it('the graph url points at the thresholds graph', function () {
		CactiStubs::$configOptions['base_url'] = 'http://cacti.example.org';

		expect(thold_test_thold_evaluation_context_context()['url'])->toBe('http://cacti.example.org/graph.php?local_graph_id=7&rra_id=all');
	
});

it('recipients are resolved for both classes', function () {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM plugin_thold_contacts', [['data' => 'ops@example.org']]);

		$context = thold_test_thold_evaluation_context_context();

		expect($context['alert_emails'])->toContain('ops@example.org');
		expect($context)->toHaveKey('warning_emails');
		expect($context)->toHaveKey('alert_bcc_emails');
		expect($context)->toHaveKey('warning_bcc_emails');
	
});

it('the current reading is carried through', function () {
		expect(thold_test_thold_evaluation_context_context(['lastread' => 95])['lastread'])->toBe(95);
	
});

it('the previous alert state is carried through', function () {
		expect(thold_test_thold_evaluation_context_context(['thold_alert' => 2])['alertstat'])->toBe(2);
	
});
