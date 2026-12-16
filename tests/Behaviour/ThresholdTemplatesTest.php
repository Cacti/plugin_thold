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
 * Feature: an administrator manages thresholds through threshold templates.
 *
 * A template is turned into a threshold for a data source, edits to the
 * template flow to the thresholds that still follow it, devices get their
 * thresholds created automatically, and templates move between installs as
 * XML. The database is a recording stub, so each scenario reads the rows the
 * plugin saved and the statements it issued.
 */

uses(TestCase::class);

// At file scope so the MESSAGE_LEVEL_* constants exist when the datasets are built.
thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');

beforeAll(function () {
	require_once dirname(__DIR__, 2) . '/setup.php';
	require_once dirname(__DIR__, 2) . '/includes/settings.php';
	thold_config_insert();
});

beforeEach(function () {
	// Cacti always defines it; the unit bootstrap does not.
	$GLOBALS['config']['is_web'] = false;
});

afterEach(function () {
	unset($GLOBALS['config']['is_web'], $_SERVER['REQUEST_METHOD']);
});

/**
 * A threshold template row in which every copied column holds its own value, so
 * a column copied to the wrong place cannot go unnoticed.
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function bdd_templates_template(array $overrides = []) {
	return $overrides + [
		'id'                          => 3,
		'suggested_name'              => 'Load Average',
		'data_template_id'            => 21,
		'data_source_name'            => 'load_1min',
		'thold_enabled'               => 'on',
		'thold_type'                  => 0,
		'restored_alert'              => 'on',
		'repeat_alert'                => 12,
		'exempt'                      => 'on',
		'thold_hi'                    => '91',
		'thold_low'                   => '11',
		'thold_fail_trigger'          => 31,
		'thold_warning_hi'            => '81',
		'thold_warning_low'           => '21',
		'thold_warning_fail_trigger'  => 32,
		'thold_warning_fail_count'    => 0,
		'time_hi'                     => '71',
		'time_low'                    => '41',
		'time_fail_trigger'           => 33,
		'time_fail_length'            => 34,
		'time_warning_hi'             => '61',
		'time_warning_low'            => '51',
		'time_warning_fail_trigger'   => 35,
		'time_warning_fail_length'    => 36,
		'bl_type'                     => 1,
		'bl_cf'                       => 'MAX',
		'bl_ref_time_range'           => 7200,
		'bl_pct_down'                 => '15',
		'bl_pct_up'                   => '25',
		'bl_fail_trigger'             => 37,
		'bl_fail_count'               => 0,
		'bl_alert'                    => 0,
		'notify_alert'                => 41,
		'notify_warning'              => 42,
		'notify_extra'                => 'ops@example.org',
		'notify_warning_extra'        => 'warn@example.org',
		'data_type'                   => 1,
		'cdef'                        => 5,
		'percent_ds'                  => 'ds_in',
		'expression'                  => 'a+b',
		'upper_ds'                    => 'ds_out',
		'decimals'                    => 3,
		'units_suffix'                => 'bps',
		'show_units'                  => 'on',
		'thold_hrule_alert'           => 1,
		'thold_hrule_warning'         => 2,
		'skipscale'                   => 'on',
		'syslog_enabled'              => 'on',
		'syslog_priority'             => 4,
		'syslog_facility'             => 16,
		'trigger_cmd_high'            => '/bin/high',
		'trigger_cmd_low'             => '/bin/low',
		'trigger_cmd_norm'            => '/bin/norm',
		'reset_ack'                   => 'on',
		'persist_ack'                 => '',
		'email_subject'               => 'alert subject',
		'email_subject_warn'          => 'warning subject',
		'email_subject_restoral'      => 'restoral subject',
		'email_body'                  => 'alert body',
		'email_body_warn'             => 'warning body',
		'email_body_restoral'         => 'restoral body',
		'snmp_event_category'         => 'cacti',
		'snmp_event_description'      => 'event text',
		'snmp_event_severity'         => 4,
		'snmp_event_warning_severity' => 3,
		'notes'                       => 'template notes',
		'external_id'                 => 'ext-77',
		'format_file'                 => 'format.html',
		'graph_timespan'              => 9,
	];
}

/**
 * The statements issued through db_execute_prepared(), whitespace collapsed.
 *
 * @param string $fragment Keep only statements containing this text; '' keeps all.
 *
 * @return array<int, array{sql: string, params: array<int|string, mixed>}>
 */
function bdd_templates_writes($fragment = '') {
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
 * The messages shown to the user, as [text, level].
 *
 * @return array<int, array{0: string, 1: int}>
 */
function bdd_templates_messages() {
	return array_map(function ($call) {
		return [$call['params'][0], $call['params'][1]];
	}, CactiStubs::callsTo('raise_message'));
}

/**
 * The lookups thold_create_from_template() makes for a data source that matches
 * the template and sits on graph 2 of device 1.
 *
 * @return void
 */
function bdd_templates_graph_lookups() {
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT data_source_name', 'load_1min');
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM graph_templates_graph', [
		'local_graph_id'    => 2,
		'title_cache'       => 'Graph 2',
		'graph_template_id' => 5,
		'host_id'           => 1,
	]);
}

/**
 * A device that maps one threshold template and shows the given data sources.
 *
 * @param array<int, array<string, mixed>> $data_sources
 * @param array<string, mixed>             $template_overrides
 *
 * @return void
 */
function bdd_templates_device_with_template(array $data_sources, array $template_overrides = []) {
	bdd_templates_graph_lookups();

	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'INNER JOIN plugin_thold_host', [bdd_templates_template($template_overrides)]);
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM data_template_rrd AS dtr', array_map(function ($data_source) {
		return $data_source + ['snmp_query_id' => 0];
	}, $data_sources));
}

describe('Feature: a threshold template seeds the settings of a new threshold', function () {
	test('every setting of its group is copied from the template', function (array $keys) {
		// Given a template with a distinct value in every column
		$template = bdd_templates_template();

		// When a threshold is seeded from it
		$save = thold_create_thold_save_from_template([], $template);

		// Then each column of the group holds the template's value
		foreach ($keys as $key) {
			expect($save[$key])->toBe($template[$key]);
		}
	})->with([
		'alert limits and trigger'    => [['thold_hi', 'thold_low', 'thold_fail_trigger']],
		'warning limits and trigger'  => [['thold_warning_hi', 'thold_warning_low', 'thold_warning_fail_trigger', 'thold_warning_fail_count']],
		'time based alert'            => [['time_hi', 'time_low', 'time_fail_trigger', 'time_fail_length']],
		'time based warning'          => [['time_warning_hi', 'time_warning_low', 'time_warning_fail_trigger', 'time_warning_fail_length']],
		'baseline deviation'          => [['bl_type', 'bl_cf', 'bl_ref_time_range', 'bl_pct_down', 'bl_pct_up', 'bl_fail_trigger', 'bl_fail_count', 'bl_alert']],
		'notification lists'          => [['notify_alert', 'notify_warning', 'notify_extra', 'notify_warning_extra']],
		'data manipulation'           => [['data_type', 'cdef', 'percent_ds', 'expression', 'upper_ds', 'decimals', 'units_suffix', 'show_units']],
		'graph rules'                 => [['thold_hrule_alert', 'thold_hrule_warning', 'skipscale']],
		'syslog'                      => [['syslog_enabled', 'syslog_priority', 'syslog_facility']],
		'trigger commands'            => [['trigger_cmd_high', 'trigger_cmd_low', 'trigger_cmd_norm']],
		'acknowledgment'              => [['reset_ack', 'persist_ack']],
		'email subjects and bodies'   => [['email_subject', 'email_subject_warn', 'email_subject_restoral', 'email_body', 'email_body_warn', 'email_body_restoral']],
		'snmp event'                  => [['snmp_event_category', 'snmp_event_description', 'snmp_event_severity', 'snmp_event_warning_severity']],
		'notes and presentation'      => [['notes', 'external_id', 'format_file', 'graph_timespan']],
		'repeat and restoral options' => [['restored_alert', 'repeat_alert', 'exempt']],
	]);

	test('the threshold is named after the suggested name and linked to its template', function () {
		// Given a template with a suggested name
		$template = bdd_templates_template();

		// When a threshold is seeded from it
		$save = thold_create_thold_save_from_template([], $template);

		// Then it is named and linked so later template edits reach it
		expect($save['name'])->toBe('Load Average')
			->and($save['thold_template_id'])->toBe(3)
			->and($save['template_enabled'])->toBe('on')
			->and($save['data_template_id'])->toBe(21)
			->and($save['data_source_name'])->toBe('load_1min');
	});

	test('a new threshold starts in the normal state whatever the template says', function () {
		// Given a seed that already carries an alert state
		// When the template is applied over it
		$save = thold_create_thold_save_from_template(['thold_alert' => 2], bdd_templates_template());

		// Then the threshold is not alerting
		expect($save['thold_alert'])->toBe(0);
	});

	test('a template that is switched off yields a threshold that is switched off', function ($enabled) {
		// Given a template with this enabled state
		$template = bdd_templates_template(['thold_enabled' => $enabled]);

		// When a threshold is seeded from it
		$save = thold_create_thold_save_from_template([], $template);

		// Then the threshold mirrors it
		expect($save['thold_enabled'])->toBe($enabled);
	})->with([
		'on'  => ['on'],
		'off' => ['off'],
	]);

	test('the identity of the data source the caller chose is kept', function () {
		// Given a seed that already names the device, graph and data source
		$seed = ['id' => 0, 'host_id' => 1, 'local_graph_id' => 2, 'local_data_id' => 4, 'data_template_rrd_id' => 9];

		// When the template is applied over it
		$save = thold_create_thold_save_from_template($seed, bdd_templates_template());

		// Then those values are untouched
		expect(array_intersect_key($save, $seed))->toBe($seed);
	});
});

describe('Feature: a threshold is created from a template for one data source', function () {
	test('the threshold is saved on the graph\'s device with an expanded name', function () {
		// Given a template whose suggested name uses the data source name
		bdd_templates_graph_lookups();
		$template = bdd_templates_template(['suggested_name' => '|data_source_name| usage']);

		// When a threshold is created for graph 2
		$message = '';
		$created = thold_create_from_template(4, 2, 9, $template, $message);

		// Then one row is saved against the graph's device, linked to the template and named
		$saves = CactiStubs::callsTo('sql_save');

		expect($created)->toBeTrue()
			->and($saves)->toHaveCount(1)
			->and($saves[0]['sql'])->toBe('thold_data')
			->and($saves[0]['params']['host_id'])->toBe(1)
			->and($saves[0]['params']['local_graph_id'])->toBe(2)
			->and($saves[0]['params']['data_template_rrd_id'])->toBe(9)
			->and($saves[0]['params']['thold_template_id'])->toBe(3)
			->and($saves[0]['params']['name_cache'])->toBe('load_1min usage');
	});

	test('the creation is reported to the caller', function () {
		// Given a template with a plain suggested name
		bdd_templates_graph_lookups();

		// When a threshold is created
		$message = '';
		thold_create_from_template(4, 2, 9, bdd_templates_template(), $message);

		// Then the summary line names it
		expect($message)->toBe('Created Threshold: Load Average<br>');
	});

	test('the template is applied to the new threshold and the change is stamped', function () {
		// Given a save that returns id 77
		bdd_templates_graph_lookups();
		CactiStubs::willReturn('sql_save', 77);

		// When a threshold is created
		$message = '';
		thold_create_from_template(4, 2, 9, bdd_templates_template(), $message);

		// Then the template is re-applied to threshold 77 and the change time is stored
		$updates = bdd_templates_writes('UPDATE thold_data AS td, thold_template AS tt');

		expect($updates)->toHaveCount(1)
			->and($updates[0]['params'])->toBe([77, 3])
			->and((int) CactiStubs::$configOptions['time_last_change_thold'])->toBeGreaterThan(0);
	});

	test('other plugins may adjust the threshold before it is saved', function () {
		// Given a standard creation
		bdd_templates_graph_lookups();

		// When a threshold is created
		$message = '';
		thold_create_from_template(4, 2, 9, bdd_templates_template(), $message);

		// Then the thold_edit_save_thold hook is offered the row that is saved
		$hooks = array_values(array_filter(CactiStubs::callsTo('api_plugin_hook_function'), function ($call) {
			return $call['sql'] === 'thold_edit_save_thold';
		}));

		expect($hooks)->toHaveCount(1)
			->and($hooks[0]['params']['name_cache'])->toBe('Load Average');
	});

	test('a template for another data source creates nothing', function () {
		// Given a data source named differently from the template's
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT data_source_name', 'load_5min');

		// When a threshold is requested
		$message = '';
		$created = thold_create_from_template(4, 2, 9, bdd_templates_template(), $message);

		// Then nothing is saved
		expect($created)->toBeFalse()
			->and(CactiStubs::callsTo('sql_save'))->toBe([])
			->and($message)->toBe('');
	});

	test('a data source that already has the threshold gets no second one', function () {
		// Given a threshold that already exists for the graph and data source
		bdd_templates_graph_lookups();
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM thold_data', 9);

		// When a threshold is requested again
		$message = '';
		$created = thold_create_from_template(4, 2, 9, bdd_templates_template(), $message);

		// Then nothing is saved
		expect($created)->toBeFalse()
			->and(CactiStubs::callsTo('sql_save'))->toBe([]);
	});

	test('a graph that no longer exists creates nothing', function () {
		// Given a graph the database cannot find
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT data_source_name', 'load_1min');

		// When a threshold is requested for it
		$message = '';
		$created = thold_create_from_template(4, 99, 9, bdd_templates_template(), $message);

		// Then nothing is saved
		expect($created)->toBeFalse()
			->and(CactiStubs::callsTo('sql_save'))->toBe([]);
	});

	test('a template given by id is looked up first', function () {
		// Given a template stored under id 3
		bdd_templates_graph_lookups();
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_template', bdd_templates_template());

		// When a threshold is created from the id
		$message = '';
		$created = thold_create_from_template(4, 2, 9, 3, $message);

		// Then the template row is read by that id and the threshold is saved
		$lookups = array_values(array_filter(CactiStubs::callsTo('db_fetch_row_prepared'), function ($call) {
			return strpos($call['sql'], 'FROM thold_template') !== false;
		}));

		expect($created)->toBeTrue()
			->and($lookups[0]['params'])->toBe([3])
			->and(CactiStubs::callsTo('sql_save'))->toHaveCount(1);
	});

	test('a save the database refuses creates nothing and reports nothing', function () {
		// Given a save that fails
		bdd_templates_graph_lookups();
		CactiStubs::willReturn('sql_save', 0);

		// When a threshold is created
		$message = '';
		$created = thold_create_from_template(4, 2, 9, bdd_templates_template(), $message);

		// Then no summary is added and the template is not applied
		expect($created)->toBeFalse()
			->and($message)->toBe('')
			->and(bdd_templates_writes('UPDATE thold_data AS td'))->toBe([]);
	});
});

describe('Feature: edits to a template reach the thresholds that follow it', function () {
	test('a single threshold is rewritten from the template only while it follows the template', function () {
		// Given threshold 5 linked to template 3
		// When the template is re-applied to it
		thold_template_update_threshold(5, 3);

		// Then the update is limited to that threshold and template, and to thresholds still on the template
		$updates = bdd_templates_writes('UPDATE thold_data AS td, thold_template AS tt');

		expect($updates)->toHaveCount(1)
			->and($updates[0]['params'])->toBe([5, 3])
			->and($updates[0]['sql'])->toContain("td.template_enabled = 'on'")
			->and($updates[0]['sql'])->toContain('WHERE td.id = ?', 'td.show_units = tt.show_units', 'td.units_suffix = tt.units_suffix', 'td.decimals = tt.decimals');
	});

	test('the contacts of the threshold are replaced by the contacts of the template', function () {
		// Given threshold 5 linked to template 3
		// When the template is re-applied
		thold_template_update_threshold(5, 3);

		// Then its contacts are cleared and then copied from the template
		$contacts = bdd_templates_writes('plugin_thold_threshold_contact');

		expect($contacts)->toHaveCount(2)
			->and($contacts[0]['sql'])->toStartWith('DELETE FROM plugin_thold_threshold_contact')
			->and($contacts[0]['params'])->toBe([5])
			->and($contacts[1]['sql'])->toContain('FROM plugin_thold_template_contact')
			->and($contacts[1]['params'])->toBe([5, 3]);
	});

	test('the name cache of the threshold is recomputed from the suggested name', function () {
		// Given template 3 whose suggested name uses the data source name and threshold 5 following it
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT suggested_name', '|data_source_name| usage');
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data', [
			['id' => 5, 'local_graph_id' => 2, 'local_data_id' => 4, 'data_source_name' => 'load_1min', 'name' => ''],
		]);

		// When the template is re-applied to threshold 5
		thold_template_update_threshold(5, 3);

		// Then only its cached name is rewritten
		$names = bdd_templates_writes('SET name_cache = ?');

		expect($names)->toHaveCount(1)
			->and($names[0]['params'])->toBe(['load_1min usage', 5]);
	});

	test('notification lists follow the template only when the template enforces them', function ($templated, $expected_updates) {
		// Given a template with this notify setting
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT notify_templated', $templated);

		// When its notification lists are propagated to threshold 5
		update_notification_list_from_template(3, 5);

		// Then the lists are copied only when the setting is on
		$updates = bdd_templates_writes('td.notify_alert = tt.notify_alert');

		expect(count($updates))->toBe($expected_updates);
	})->with([
		'enforced'     => ['on', 1],
		'not enforced' => ['', 0],
	]);

	test('a notification list update for one threshold is limited to it', function () {
		// Given an enforcing template
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT notify_templated', 'on');

		// When the lists are propagated to threshold 5 only
		update_notification_list_from_template(3, 5);

		// Then the statement is limited to that threshold and still to thresholds on the template
		$updates = bdd_templates_writes('td.notify_alert = tt.notify_alert');

		expect($updates[0]['sql'])->toContain('AND td.id = 5')
			->and($updates[0]['sql'])->toContain("td.template_enabled = 'on'")
			->and($updates[0]['params'])->toBe([3, 3]);
	});

	test('a notification list update for the whole template is not limited to one threshold', function () {
		// Given an enforcing template
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT notify_templated', 'on');

		// When the lists are propagated to every threshold of the template
		update_notification_list_from_template(3);

		// Then no single threshold is named
		$updates = bdd_templates_writes('td.notify_alert = tt.notify_alert');

		expect($updates[0]['sql'])->not->toContain('td.id =');
	});

	test('every threshold of a template gets its cached name from the suggested name', function () {
		// Given a suggested name and two thresholds that follow the template
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT suggested_name', '|data_source_name| usage');
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM thold_data', [
			['id' => 5, 'local_graph_id' => 2, 'local_data_id' => 4, 'data_source_name' => 'load_1min', 'name' => ''],
			['id' => 6, 'local_graph_id' => 3, 'local_data_id' => 5, 'data_source_name' => 'load_5min', 'name' => ''],
		]);

		// When the names are refreshed
		update_suggested_names_from_template(3);

		// Then each threshold has its own expanded name
		$names = bdd_templates_writes('SET name_cache = ?');

		expect(array_column($names, 'params'))->toBe([['load_1min usage', 5], ['load_5min usage', 6]]);
	});

	test('name refreshing only considers thresholds that still follow the template', function () {
		// Given a template
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT suggested_name', 'Load');

		// When the names are refreshed
		update_suggested_names_from_template(3);

		// Then the thresholds are selected by template and restricted to those following it
		$lookup = CactiStubs::callsTo('db_fetch_assoc_prepared')[0];

		expect($lookup['sql'])->toContain('template_enabled = "on"')
			->and($lookup['params'])->toBe([3]);
	});

	test('a template with no thresholds rewrites no names', function () {
		// Given no thresholds follow the template
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT suggested_name', 'Load');

		// When the names are refreshed
		update_suggested_names_from_template(3);

		// Then nothing is written
		expect(bdd_templates_writes())->toBe([]);
	});

	test('the name refresh can be limited to one threshold', function () {
		// Given a template
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT suggested_name', 'Load');

		// When one threshold is refreshed
		update_suggested_names_from_template(3, 5);

		// Then the lookup names that threshold
		$lookup = CactiStubs::callsTo('db_fetch_assoc_prepared')[0];

		expect($lookup['sql'])->toContain('AND id = 5');
	});

	test('editing a template rewrites every threshold on it and replaces each one\'s contacts', function () {
		// Given two thresholds following template 3
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', "WHERE thold_data.thold_template_id = ?", [
			['id' => 5, 'thold_template_id' => 3],
			['id' => 6, 'thold_template_id' => 3],
		]);

		// When the template is pushed to its thresholds
		thold_template_update_thresholds(3);

		// Then one bulk update runs for the template, limited to thresholds that follow it
		$updates = bdd_templates_writes('UPDATE thold_data AS td, thold_template AS tt SET td.name');

		expect($updates)->toHaveCount(1)
			->and($updates[0]['params'])->toBe([3, 3])
			->and($updates[0]['sql'])->toContain("td.template_enabled = 'on'");

		// And each threshold has its contacts cleared and copied from the template
		$inserts = bdd_templates_writes('INSERT INTO plugin_thold_threshold_contact');
		$deletes = bdd_templates_writes('DELETE FROM plugin_thold_threshold_contact');

		expect(array_column($deletes, 'params'))->toBe([[5], [6]])
			->and(array_column($inserts, 'params'))->toBe([[5, 3], [6, 3]]);
	});

	test('editing a template that nothing follows rewrites no contacts', function () {
		// Given no thresholds on template 3
		// When the template is pushed
		thold_template_update_thresholds(3);

		// Then no contact statements are issued
		expect(bdd_templates_writes('plugin_thold_threshold_contact'))->toBe([]);
	});
});

describe('Feature: the contacts of a template are managed', function () {
	test('saving contacts replaces the previous list', function () {
		// Given a template with contacts 4 and 8 chosen
		// When they are saved
		thold_save_template_contacts(3, [4, 8]);

		// Then the old list is deleted before each contact is inserted
		$writes = bdd_templates_writes();

		expect(array_column($writes, 'params'))->toBe([[3], [3, 4], [3, 8]])
			->and($writes[0]['sql'])->toStartWith('DELETE FROM plugin_thold_template_contact');
	});

	test('saving an empty list only clears the contacts', function () {
		// Given every contact was unticked
		// When the list is saved
		thold_save_template_contacts(3, []);

		// Then only the delete is issued
		expect(array_column(bdd_templates_writes(), 'params'))->toBe([[3]]);
	});

	test('removing a template detaches the thresholds that used it', function () {
		// Given template 3 with linked thresholds
		// When it is removed
		thold_api_thold_template_remove(3);

		// Then the template and its contacts go and the thresholds stop following a template
		$writes = bdd_templates_writes();

		expect($writes)->toHaveCount(3)
			->and($writes[0]['sql'])->toStartWith('DELETE FROM thold_template')
			->and($writes[1]['sql'])->toStartWith('DELETE FROM plugin_thold_template_contact')
			->and($writes[2]['sql'])->toContain('thold_template_id = 0, template_enabled = "off"')
			->and(array_column($writes, 'params'))->toBe([[3], [3], [3]]);
	});
});

describe('Feature: suggested names', function () {
	test('a default template name combines the data template and the data source', function () {
		// Given a template row
		// When its default name is built
		$name = thold_get_default_template_name(['data_template_name' => 'Unix - Load Average', 'data_source_name' => 'load_1min']);

		// Then both parts appear
		expect($name)->toBe('Unix - Load Average [load_1min]');
	});

	test('the suggested name pattern is chosen from what is known', function (array $thold_data, $id, array $stored, $expected) {
		// Given a stored template that may be consulted
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_template', $stored);

		// When the pattern is resolved
		$pattern = thold_get_default_suggested_name($thold_data, $id);

		// Then the most specific pattern wins
		expect($pattern)->toBe($expected);
	})->with([
		'an explicit suggested name'                 => [['suggested_name' => 'My |data_source_name|'], 0, [], 'My |data_source_name|'],
		'nothing known'                              => [[], 0, [], '|data_source_description| [|data_source_name|]'],
		'a blank suggested name'                     => [['suggested_name' => ''], 0, [], '|data_source_description| [|data_source_name|]'],
		'a template id with no row at hand'          => [[], 3, ['suggested_name' => 'From store'], 'From store'],
		'a row without a name ignores the stored id' => [['name' => 'x'], 3, ['suggested_name' => 'From store'], '|data_source_description| [|data_source_name|]'],
	]);
});

describe('Feature: templates are exported as XML', function () {
	test('values are escaped and nested lists become nested elements', function () {
		// Given a template with markup in a value and a nested list
		// When it is rendered
		$xml = ia2xml(['name' => 'A & <B>', 'contacts' => ['one' => '1']]);

		// Then the markup is escaped and the list is nested
		expect($xml)->toBe("\t<name>A &amp; &lt;B&gt;</name>\n\t<contacts>\t<one>1</one>\n</contacts>\n");
	});

	test('an empty list renders nothing', function () {
		// Given no values
		// When they are rendered
		// Then there is no output
		expect(ia2xml([]))->toBe('');
	});

	test('each exported template gets its own numbered root element', function () {
		// Given two templates exported in one document
		// When they are wrapped
		$first  = array2xml(['name' => 'one']);
		$second = array2xml(['name' => 'two']);

		// Then the roots are consecutive and each wraps its own content
		preg_match('/^<template(\d+)>/', $first, $a);
		preg_match('/^<template(\d+)>/', $second, $b);

		expect((int) $b[1])->toBe((int) $a[1] + 1)
			->and($first)->toContain('<name>one</name>')
			->and($second)->toContain('<name>two</name>')
			->and($second)->toEndWith('</template' . $b[1] . ">\n");
	});

	test('a template keeps the hash it is stored with', function () {
		// Given a template with a well-formed stored hash
		$hash = str_repeat('ab', 16);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT hash', $hash);

		// When its hash is read
		// Then the stored value is returned
		expect(get_hash_thold_template(3))->toBe($hash);
	});
});

describe('Feature: threshold templates are imported from XML', function () {
	/**
	 * One exported template with the keys the importer understands.
	 *
	 * @param array<string, mixed> $extra
	 *
	 * @return array<string, array<string, mixed>>
	 */
	$export = function (array $extra = []) {
		return ['template1' => $extra + [
			'hash'               => str_repeat('c', 32),
			'name'               => 'CPU',
			'data_template_hash' => str_repeat('d', 32),
			'data_source_id'     => str_repeat('e', 32),
			'thold_hi'           => '90',
		]];
	};

	/**
	 * Make the hash lookups succeed.
	 *
	 * @param int $existing Id of a stored template with the same hash, or 0.
	 */
	$known_data = function ($existing = 0) {
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_template WHERE hash', 21);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_template_rrd WHERE hash', 33);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM thold_template WHERE hash', $existing);
	};

	test('an empty document is refused', function () {
		// Given nothing to import
		// When the import runs
		$result = thold_template_import('');

		// Then it fails without reading any XML
		expect($result['failure'])->toBe(['Threshold Template Import data was not correct while importing Threshold Template.'])
			->and(CactiStubs::callsTo('xml2array'))->toBe([]);
	});

	test('text that does not parse as XML is refused', function () {
		// Given a document the XML reader cannot turn into templates
		// When the import runs
		$result = thold_template_import('not xml');

		// Then the failure says so and nothing is saved
		expect($result['failure'])->toBe(['Threshold Template Import data was not found to be XML data.'])
			->and(CactiStubs::callsTo('sql_save'))->toBe([]);
	});

	test('a template new to this install is imported', function () use ($export, $known_data) {
		// Given a template whose hash is not stored yet
		$known_data(0);
		CactiStubs::willReturn('xml2array', $export());

		// When it is imported
		$result = thold_template_import('<xml/>');

		// Then it is saved as a new row and reported as imported
		$saves = CactiStubs::callsTo('sql_save');

		expect($result['success'])->toBe(["Threshold Template 'CPU' Imported!"])
			->and($saves)->toHaveCount(1)
			->and($saves[0]['sql'])->toBe('thold_template')
			->and($saves[0]['params']['id'])->toBe(0)
			->and($saves[0]['params']['data_template_id'])->toBe(21)
			->and($saves[0]['params']['thold_hi'])->toBe('90');
	});

	test('a template already stored under the same hash is updated in place', function () use ($export, $known_data) {
		// Given a stored template with the same hash
		$known_data(4);
		CactiStubs::willReturn('xml2array', $export());

		// When it is imported
		$result = thold_template_import('<xml/>');

		// Then the stored row is overwritten and reported as updated
		$saves = CactiStubs::callsTo('sql_save');

		expect($result['success'])->toBe(["Threshold Template 'CPU' Updated!"])
			->and($saves[0]['params']['id'])->toBe(4);
	});

	test('an export without a hash is always imported as a new template', function () use ($known_data) {
		// Given a template with no hash element
		$known_data(0);
		CactiStubs::willReturn('xml2array', ['template1' => ['name' => 'CPU', 'data_template_hash' => str_repeat('d', 32)]]);

		// When it is imported
		$result = thold_template_import('<xml/>');

		// Then it is reported as imported, not updated
		expect($result['success'])->toBe(["Threshold Template 'CPU' Imported!"]);
	});

	test('a template whose data template is unknown is rejected', function () use ($export) {
		// Given a data template hash this install does not have
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_template WHERE hash', 0);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_template_rrd WHERE hash', 33);
		CactiStubs::willReturn('xml2array', $export());

		// When it is imported
		$result = thold_template_import('<xml/>');

		// Then the error is reported and nothing is saved
		expect($result['errors'])->toBe(['Threshold Template Subordinate Data Template Not Found!'])
			->and($result['failure'])->toBe(['Errors encountered while attempting to import Threshold Template data.'])
			->and(CactiStubs::callsTo('sql_save'))->toBe([]);
	});

	test('a template whose data source is unknown is rejected', function () use ($export) {
		// Given a data source hash this install does not have
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_template WHERE hash', 21);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_template_rrd WHERE hash', 0);
		CactiStubs::willReturn('xml2array', $export());

		// When it is imported
		$result = thold_template_import('<xml/>');

		// Then the error is reported and nothing is saved
		expect($result['errors'])->toBe(['Threshold Template Subordinate Data Source Not Found!'])
			->and(CactiStubs::callsTo('sql_save'))->toBe([]);
	});

	test('an element that is not a column of this install is dropped and the rest imported', function () use ($export, $known_data) {
		// Given an export with a column this version of the schema lacks
		$known_data(0);
		CactiStubs::willReturn('xml2array', $export(['column_from_the_future' => 'x']));
		CactiStubs::willReturn('db_column_exists', false);

		// When it is imported
		$result = thold_template_import('<xml/>');

		// Then the template is imported without that column
		$saved = CactiStubs::callsTo('sql_save')[0]['params'];

		expect($result['success'])->toBe(["Threshold Template 'CPU' Imported!"])
			->and($saved)->not->toHaveKey('column_from_the_future');
	});

	test('a template that fails the final schema check is refused and the column is logged', function () use ($export, $known_data) {
		// Given a column accepted while reading but rejected by the final check
		// (the importer asks db_column_exists once for each element it has no rule for, which
		// are the unknown column and thold_hi, then once per key of the row it is about to save,
		// starting with the unknown column because it comes first in the document)
		$known_data(0);
		CactiStubs::willReturn('xml2array', $export(['strange_column' => 'x']));

		foreach ([true, true, false] as $answer) {
			CactiStubs::willReturn('db_column_exists', $answer);
		}

		// When it is imported
		$result = thold_template_import('<xml/>');

		// Then the schema mismatch is reported, the column logged and nothing saved
		expect($result['errors'])->toBe(['Threshold Template import columns do not match the database schema'])
			->and($result['failure'])->toBe(['Errors encountered while attempting to import Threshold Template data.'])
			->and(CactiStubs::$log)->toContain("Template column 'strange_column' is not valid for a threshold template.")
			->and(CactiStubs::callsTo('sql_save'))->toBe([]);
	});

	test('a save the database refuses is reported as a failed import or update', function ($existing, $expected) use ($export, $known_data) {
		// Given a save that fails
		$known_data($existing);
		CactiStubs::willReturn('xml2array', $export());
		CactiStubs::willReturn('sql_save', 0);

		// When the template is imported
		$result = thold_template_import('<xml/>');

		// Then the failure names the operation that was attempted
		expect($result['failure'])->toBe([$expected])
			->and($result)->not->toHaveKey('success');
	})->with([
		'a new template'      => [0, "Threshold Template 'CPU' Import Failed!"],
		'an existing template' => [4, "Threshold Template 'CPU' Update Failed!"],
	]);

	test('the template name is escaped for the web and left alone on the command line', function ($is_web, $expected) use ($known_data) {
		// Given a template whose name contains markup
		$GLOBALS['config']['is_web'] = $is_web;
		$known_data(0);
		CactiStubs::willReturn('xml2array', ['template1' => ['hash' => str_repeat('c', 32), 'name' => '<b>CPU</b>']]);

		// When it is imported
		$result = thold_template_import('<xml/>');

		// Then the message is safe for the audience
		expect($result['success'])->toBe([$expected]);
	})->with([
		'in the web interface' => [true, 'Threshold Template &#039;&lt;b&gt;CPU&lt;/b&gt;&#039; Imported!'],
		'on the command line'  => [false, "Threshold Template '<b>CPU</b>' Imported!"],
	]);

	test('each template of one document succeeds or fails on its own', function () use ($known_data) {
		// Given two templates, the second naming a data template this install lacks
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_template WHERE hash', function () {
			$calls = CactiStubs::callsTo('db_fetch_cell_prepared');

			return end($calls)['params'][0] === str_repeat('d', 32) ? 21 : 0;
		});
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM thold_template WHERE hash', 0);
		CactiStubs::willReturn('xml2array', [
			'template1' => ['hash' => str_repeat('a', 32), 'name' => 'Good', 'data_template_hash' => str_repeat('d', 32)],
			'template2' => ['hash' => str_repeat('b', 32), 'name' => 'Bad', 'data_template_hash' => str_repeat('f', 32)],
		]);

		// When the document is imported
		$result = thold_template_import('<xml/>');

		// Then the first is imported and the second fails
		expect($result['success'])->toBe(["Threshold Template 'Good' Imported!"])
			->and($result['failure'])->toBe(['Errors encountered while attempting to import Threshold Template data.'])
			->and(CactiStubs::callsTo('sql_save'))->toHaveCount(1);
	});
});

describe('Feature: thresholds are created automatically for a device', function () {
	test('a request that switches autocreation off creates nothing', function () {
		// Given the form posted save_autocreate = 0
		CactiStubs::$requestVars['save_autocreate'] = '0';

		// When autocreate runs for device 1
		$created = autocreate(1);

		// Then it stops before touching the database
		expect($created)->toBeNull()
			->and(CactiStubs::$calls)->toBe([]);
	});

	test('a device whose template maps no threshold templates creates nothing', function ($log, $expected_messages) {
		// Given a device with no mapped threshold templates
		// When autocreate runs
		$created = autocreate(1, '', '', '', $log);

		// Then nothing is created and the administrator is told only when asked to log
		expect($created)->toBe(0)
			->and(bdd_templates_messages())->toBe($expected_messages);
	})->with([
		'quietly'           => [false, []],
		'when asked to log' => [true, [['No Thresholds Templates associated with the Device\'s Template.', 3]]],
	]);

	test('every matching data source gets a threshold and the creation is reported', function () {
		// Given a device mapping one template and showing two matching data sources
		bdd_templates_device_with_template([
			['id' => 11, 'local_graph_id' => 2, 'local_data_id' => 2],
			['id' => 12, 'local_graph_id' => 2, 'local_data_id' => 3],
		]);

		// When autocreate runs for the device
		$created = autocreate(1);

		// Then two thresholds are saved and one summary is shown
		expect($created)->toBe(2)
			->and(CactiStubs::callsTo('sql_save'))->toHaveCount(2)
			->and(bdd_templates_messages())->toBe([['Created Threshold: Load Average<br>Created Threshold: Load Average<br>', 1]]);
	});

	test('a device with nothing to create is told so', function () {
		// Given a mapped template but no matching data sources
		bdd_templates_device_with_template([]);

		// When autocreate runs
		$created = autocreate(1);

		// Then the administrator sees why nothing happened
		expect($created)->toBe(0)
			->and(bdd_templates_messages())->toBe([['No Threshold(s) Created.  Either they already exist, or no suitable matches found.', 1]]);
	});

	test('a data query data source that already has a threshold from the template is skipped', function () {
		// Given two data sources of data queries, one already covered by the template
		bdd_templates_device_with_template([
			['id' => 11, 'local_graph_id' => 2, 'local_data_id' => 2, 'snmp_query_id' => 4],
			['id' => 12, 'local_graph_id' => 2, 'local_data_id' => 3, 'snmp_query_id' => 4],
		]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'WHERE local_data_id = ? AND thold_template_id = ?', function () {
			$calls = CactiStubs::callsTo('db_fetch_cell_prepared');

			return end($calls)['params'][0] === 2 ? 9 : 0;
		});

		// When autocreate runs
		$created = autocreate(1);

		// Then only the uncovered data source gets a threshold
		$saves = CactiStubs::callsTo('sql_save');

		expect($created)->toBe(1)
			->and($saves)->toHaveCount(1)
			->and($saves[0]['params']['local_data_id'])->toBe(3);
	});

	test('a threshold that is already on the graph is not created again', function () {
		// Given a data source whose threshold exists
		bdd_templates_device_with_template([['id' => 11, 'local_graph_id' => 2, 'local_data_id' => 2]]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'WHERE local_graph_id = ?', 9);

		// When autocreate runs again
		$created = autocreate(1);

		// Then nothing new is saved
		expect($created)->toBe(0)
			->and(CactiStubs::callsTo('sql_save'))->toBe([]);
	});

	test('the search is narrowed to the graphs and template that were asked for', function (array $arguments, $fragment) {
		// Given a device with a mapped template
		bdd_templates_device_with_template([]);

		// When autocreate is limited
		autocreate(...$arguments);

		// Then the data source search carries the limit
		$search = array_values(array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), function ($call) {
			return strpos($call['sql'], 'FROM data_template_rrd AS dtr') !== false;
		}));

		expect($search[0]['sql'])->toContain($fragment);
	})->with([
		'to some graphs'        => [[1, [5, 6]], 'gti.local_graph_id IN(5, 6)'],
		'to a graph template'   => [[1, '', 8], 'gl.graph_template_id = 8'],
		'to a threshold template' => [[1, '', 8, 3], 'tt.id = 3'],
	]);

	test('a threshold template limit also limits the graph templates to those of its data template', function () {
		// Given threshold template 3 on data template 21, drawn by graph templates 11 and 12
		bdd_templates_device_with_template([]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT data_template_id', 21);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT DISTINCT gti.graph_template_id', [
			['graph_template_id' => 11],
			['graph_template_id' => 12],
		]);

		// When autocreate is limited to the threshold template
		autocreate(1, '', '', 3);

		// Then the search only covers those graph templates
		$search = array_values(array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), function ($call) {
			return strpos($call['sql'], 'FROM data_template_rrd AS dtr') !== false;
		}));

		expect($search[0]['sql'])->toContain('gl.graph_template_id IN (11, 12)');
	});

	test('several devices are searched together and their ids are forced to integers', function () {
		// Given one matching data source on each device, and an id carrying SQL
		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM data_template_rrd AS dtr', [
			['id' => 11, 'local_graph_id' => 2, 'local_data_id' => 2, 'thold_template_id' => 3, 'snmp_query_id' => 0],
			['id' => 12, 'local_graph_id' => 3, 'local_data_id' => 3, 'thold_template_id' => 3, 'snmp_query_id' => 4],
		]);
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT * FROM thold_template', bdd_templates_template());
		bdd_templates_graph_lookups();

		// When autocreate runs for the devices
		$created = autocreate(['1', '2; DROP TABLE host']);

		// Then the search names integers only and the matching data source is covered
		$search = CactiStubs::callsTo('db_fetch_assoc')[0]['sql'];

		expect($search)->toContain('gl.host_id IN(1, 2)')
			->and($search)->not->toContain('DROP')
			->and($created)->toBe(2)
			->and(array_column(array_column(CactiStubs::callsTo('sql_save'), 'params'), 'local_data_id'))->toBe([2, 3]);
	});

	test('a new device gets thresholds when automatic creation is enabled', function ($setting, $device_id, $expected_creations) {
		// Given the thold_autocreate setting and a mapped template
		CactiStubs::$configOptions['thold_autocreate'] = $setting;
		bdd_templates_device_with_template([['id' => 11, 'local_graph_id' => 2, 'local_data_id' => 2]]);

		// When Cacti reports a new device
		$save = thold_api_device_new(['id' => $device_id]);

		// Then thresholds are created only when the setting is on and the device has an id
		expect(count(CactiStubs::callsTo('sql_save')))->toBe($expected_creations)
			->and($save)->toBe(['id' => $device_id]);
	})->with([
		'setting on'              => ['on', 1, 1],
		'setting off'             => ['', 1, 0],
		'setting on, no id yet'   => ['on', 0, 0],
	]);

	test('the device autocreate hook creates thresholds and hands the device id back', function () {
		// Given a device mapping a template
		bdd_templates_device_with_template([['id' => 11, 'local_graph_id' => 2, 'local_data_id' => 2]]);

		// When the hook runs
		$result = thold_device_autocreate(1);

		// Then the id is returned and a threshold exists
		expect($result)->toBe(1)
			->and(CactiStubs::callsTo('sql_save'))->toHaveCount(1);
	});

	test('a new graph gets thresholds for its own device and graph only', function () {
		// Given automatic creation is on and graph 7 belongs to device 1
		CactiStubs::$configOptions['thold_autocreate'] = 'on';
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM graph_local', ['id' => 7, 'host_id' => 1]);
		bdd_templates_device_with_template([]);

		// When Cacti reports the new graph
		$save = thold_create_graph_thold(['id' => 7]);

		// Then the search is for that device and that graph
		$search = array_values(array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'), function ($call) {
			return strpos($call['sql'], 'FROM data_template_rrd AS dtr') !== false;
		}));

		expect($save)->toBe(['id' => 7])
			->and($search[0]['sql'])->toContain('gti.local_graph_id IN(7)')
			->and($search[0]['sql'])->toContain('gl.host_id = 1');
	});

	test('a new graph gets nothing when automatic creation is off or the graph vanished', function ($setting, $graph_row) {
		// Given the setting and what the database knows about the graph
		CactiStubs::$configOptions['thold_autocreate'] = $setting;
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM graph_local', $graph_row);

		// When Cacti reports the new graph
		thold_create_graph_thold(['id' => 7]);

		// Then no threshold search is made
		expect(CactiStubs::callsTo('db_fetch_assoc_prepared'))->toBe([]);
	})->with([
		'setting off'            => ['', ['id' => 7, 'host_id' => 1]],
		'graph no longer exists' => ['on', []],
	]);

	test('the Apply Thresholds device action creates thresholds for every selected device', function () {
		// Given three devices selected in the device list and posted
		$_SERVER['REQUEST_METHOD']                 = 'POST';
		CactiStubs::$requestVars['selected_items'] = serialize([2, 3, 4]);

		// When the action executes
		$action = thold_device_action_execute('thold');

		// Then each device is looked up by id and the action is handed back
		$lookups = array_values(array_filter(CactiStubs::callsTo('db_fetch_cell_prepared'), function ($call) {
			return strpos($call['sql'], 'SELECT host_template_id') !== false;
		}));

		expect($action)->toBe('thold')
			->and(array_column($lookups, 'params'))->toBe([[2], [3], [4]]);
	});

	test('another device action is left alone', function () {
		// Given a different action selected
		CactiStubs::$requestVars['selected_items'] = serialize([2]);

		// When the hook runs
		$action = thold_device_action_execute('delete');

		// Then it is handed back untouched and nothing is queried
		expect($action)->toBe('delete')
			->and(CactiStubs::$calls)->toBe([]);
	});

	test('a device that changes device template inherits the threshold templates of the new one', function () {
		// Given a device template mapping two threshold templates
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM plugin_thold_host_template', [
			['host_template_id' => 6, 'thold_template_id' => 3],
			['host_template_id' => 6, 'thold_template_id' => 4],
		]);

		// When the device is moved to it
		$data = thold_device_template_change(['device_id' => 9, 'device_template_id' => 6]);

		// Then each mapping is copied to the device and the payload is returned
		$replaces = bdd_templates_writes('REPLACE INTO plugin_thold_host');

		expect(array_column($replaces, 'params'))->toBe([[9, 3], [9, 4]])
			->and($data)->toBe(['device_id' => 9, 'device_template_id' => 6]);
	});

	test('a device template with no threshold templates changes nothing', function () {
		// Given a device template that maps none
		// When a device is moved to it
		thold_device_template_change(['device_id' => 9, 'device_template_id' => 6]);

		// Then no mapping is written
		expect(bdd_templates_writes())->toBe([]);
	});
});

describe('Feature: thresholds are created from a template for selected data sources and graphs', function () {
	test('every selected item gets a threshold and the total is reported', function ($function, $select) {
		// Given template 3 and one selected item with one matching data source, posted
		$_SERVER['REQUEST_METHOD']                    = 'POST';
		CactiStubs::$requestVars['selected_items']    = serialize([$select]);
		CactiStubs::$requestVars['thold_template_id'] = '3';
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT * FROM thold_template', bdd_templates_template());
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT DISTINCT dtr.id', [['id' => 9, 'local_graph_id' => 2, 'local_data_id' => 4]]);
		bdd_templates_graph_lookups();

		// When the bulk action runs
		$action = $function('plugin_thold_create');

		// Then a threshold is saved and the administrator is told how many
		expect($action)->toBe('plugin_thold_create')
			->and(CactiStubs::callsTo('sql_save'))->toHaveCount(1)
			->and(bdd_templates_messages())->toBe([['Created 1 thresholds<br>Created Threshold: Load Average<br>', 1]]);
	})->with([
		'from the data source list' => ['thold_data_source_action_execute', 4],
		'from the graph list'       => ['thold_graphs_action_execute', 2],
	]);

	test('an unknown template is reported as an error and creates nothing', function ($function) {
		// Given a selection but a template that no longer exists, posted
		$_SERVER['REQUEST_METHOD']                    = 'POST';
		CactiStubs::$requestVars['selected_items']    = serialize([4]);
		CactiStubs::$requestVars['thold_template_id'] = '99';

		// When the bulk action runs
		$function('plugin_thold_create');

		// Then the error is shown and nothing is saved
		expect(bdd_templates_messages())->toBe([['No Threshold(s) Created.  Threshold(s) Template not found.', 3]])
			->and(CactiStubs::callsTo('sql_save'))->toBe([]);
	})->with([
		'from the data source list' => ['thold_data_source_action_execute'],
		'from the graph list'       => ['thold_graphs_action_execute'],
	]);

	test('a selection that matches nothing reports that no threshold was created', function ($function) {
		// Given a template but selected items with no matching data source, posted
		$_SERVER['REQUEST_METHOD']                    = 'POST';
		CactiStubs::$requestVars['selected_items']    = serialize([4]);
		CactiStubs::$requestVars['thold_template_id'] = '3';
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT * FROM thold_template', bdd_templates_template());

		// When the bulk action runs
		$function('plugin_thold_create');

		// Then the standard notice is shown
		expect(bdd_templates_messages())->toBe([['No Threshold(s) Created.  Either they already exist, or no suitable matches found.', 1]]);
	})->with([
		'from the data source list' => ['thold_data_source_action_execute'],
		'from the graph list'       => ['thold_graphs_action_execute'],
	]);

	test('any other bulk action is handed back untouched', function ($function) {
		// Given a different bulk action
		// When the hook runs
		$action = $function('delete');

		// Then it does nothing
		expect($action)->toBe('delete')
			->and(CactiStubs::callsTo('db_fetch_row_prepared'))->toBe([]);
	})->with([
		'data sources' => ['thold_data_source_action_execute'],
		'graphs'       => ['thold_graphs_action_execute'],
	]);
});

describe('Feature: creating a graph and threshold from a template in one step', function () {
	test('the form is refused when it does not say which device', function () {
		// Given a post without a device
		CactiStubs::$requestVars = ['save_component_new_graphs' => '1'];

		// When it is saved
		$return_url = null;
		$result     = save_thold($return_url);

		// Then the administrator is told why and nothing is saved
		expect($result)->toBeFalse()
			->and(bdd_templates_messages())->toBe([['The Device ID was not set while trying to create Graph and Threshold', 3]])
			->and(CactiStubs::callsTo('sql_save'))->toBe([]);
	});

	test('the form is refused when it does not say which template', function () {
		// Given a post with a device but no threshold template
		CactiStubs::$requestVars = ['save_component_new_graphs' => '1', 'host_id' => '2'];

		// When it is saved
		$return_url = null;
		$result     = save_thold($return_url);

		// Then the error is shown and logged
		expect($result)->toBeFalse()
			->and(bdd_templates_messages())->toBe([['The Threshold Template ID was not set while trying to create Graph and Threshold', 3]])
			->and(CactiStubs::$log)->toContain('ERROR: The Threshold Template ID not set for save');
	});

	test('the form is refused when the template does not exist', function () {
		// Given a template id with no stored template
		CactiStubs::$requestVars = ['save_component_new_graphs' => '1', 'host_id' => '2', 'thold_template_id' => '99'];

		// When it is saved
		$return_url = null;
		$result     = save_thold($return_url);

		// Then the error is shown and logged
		expect($result)->toBeFalse()
			->and(bdd_templates_messages())->toBe([['The Threshold Template ID was not found while trying to create Graph and Threshold', 3]])
			->and(CactiStubs::$log)->toContain('ERROR: The Threshold Template ID was not found');
	});

	test('a threshold that device template mapping already created is returned instead of duplicated', function () {
		// Given a device mapped to the template and a threshold that autocreation already made
		CactiStubs::$requestVars = [
			'save_component_new_graphs' => '1',
			'host_id'                   => '2',
			'thold_template_id'         => '3',
			'local_graph_id'            => '7',
			'local_data_id'             => '4',
			'data_template_rrd_id'      => '5',
		];
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_template', bdd_templates_template());
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM plugin_thold_host', 1);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT id FROM thold_data', 9);

		// When the form is saved
		$return_url = null;
		$result     = save_thold($return_url);

		// Then the existing threshold is returned with a note and no second row is written
		expect($result)->toBe(9)
			->and(bdd_templates_messages())->toBe([['Threshold was Autocreated due to Device Template mapping', 1]])
			->and(CactiStubs::callsTo('sql_save'))->toBe([]);
	});
});
