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
 * Object-level authorization for the threshold write paths.
 *
 * Realm authorization ("Configure Thresholds") only grants access to the
 * page; every threshold action must also honour the per-graph permission that
 * governs the device the threshold belongs to. These tests cover:
 *
 *  - the graph a threshold is checked against: the graph stored on its row, or
 *    the graph of its data source when the row has none, and no graph at all
 *    when neither resolves;
 *  - the enable and disable actions and the three acknowledgment actions;
 *  - saving a new or existing threshold from the edit form;
 *  - opening the edit form for a new or existing threshold;
 *  - creating thresholds from a template for one graph, and through
 *    thold_create_from_template() and autocreate().
 */

function thold_test_threshold_object_authorization_thresholdRow($graph_id, $data_id = 0) {
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT local_graph_id, local_data_id', [
			'local_graph_id' => $graph_id,
			'local_data_id'  => $data_id,
		]);

}

function thold_test_threshold_object_authorization_dataSourceDisplayedOn($graph_id) {
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT gti.local_graph_id', $graph_id);

}

function thold_test_threshold_object_authorization_enableFlagUpdates(): int {
		return thold_test_threshold_object_authorization_writesMentioning('thold_per_enabled');

}

function thold_test_threshold_object_authorization_acknowledgmentUpdates(): int {
		return thold_test_threshold_object_authorization_writesMentioning('acknowledgment');

}

function thold_test_threshold_object_authorization_writesMentioning($column): int {
		$count = 0;
	
		foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
			if (strpos($call['sql'], $column) !== false) {
				$count++;
			}
		}
	
		return $count;

}

function thold_test_threshold_object_authorization_saveRequest(array $overrides = []) {
		CactiStubs::$requestVars = $overrides + [
			'id'                   => '0',
			'host_id'              => '1',
			'local_data_id'        => '7',
			'local_graph_id'       => '2',
			'data_template_rrd_id' => '18',
			'thold_type'           => '0',
			'thold_hi'             => '1',
			'thold_low'            => '',
			'name'                 => 'threshold',
		];

}

function thold_test_threshold_object_authorization_dataSourceOnGraphs($local_data_id, array $owner_graphs) {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM graph_templates_item', array_map(function ($graph_id) {
			return ['local_graph_id' => $graph_id];
		}, $owner_graphs));
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT local_data_id', $local_data_id);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT data_source_name', 'load_1min');
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT data_template_id, data_source_name', [
			'data_template_id' => 2,
			'data_source_name' => 'load_1min',
		]);

}

function thold_test_threshold_object_authorization_assertSaveRefused($reason) {
		$return_url = null;
	
		expect(save_thold($return_url))->toBeFalse();
		expect(CactiStubs::callsTo('sql_save'))->toBe([]);

}

function thold_test_threshold_object_authorization_editFormThreshold(array $overrides = []): array {
		return $overrides + [
			'id'                   => 0,
			'local_data_id'        => 7,
			'local_graph_id'       => 2,
			'data_template_rrd_id' => 18,
		];

}

function thold_test_threshold_object_authorization_dataSourceItemIsOnGraph2(int $item_data_id = 7) {
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_template_rrd', $item_data_id);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT COUNT(*)', function () {
			$calls = CactiStubs::callsTo('db_fetch_cell_prepared');
	
			return (int) end($calls)['params'][1] === 2 ? 1 : 0;
		});

}

function thold_test_threshold_object_authorization_resetWithNoDataSourceGraph() {
		CactiStubs::reset();
		CactiStubs::willAlwaysReturn('is_graph_allowed', true);
		thold_test_threshold_object_authorization_dataSourceDisplayedOn(0);

}

function thold_test_threshold_object_authorization_addFromTemplateForGraph($local_graph_id, $method = 'POST') {
		CactiStubs::$requestVars = ['host_id' => '1', 'local_graph_id' => (string) $local_graph_id, 'thold_template_id' => '3'];
	
		$saved_method               = $_SERVER['REQUEST_METHOD'] ?? null;
		$_SERVER['REQUEST_METHOD'] = $method;
	
		// The action ends with a redirect; keep its header call out of the
		// test output.
		ob_start();
	
		try {
			thold_add_graphs_action_execute();
		} finally {
			ob_end_clean();
	
			if ($saved_method === null) {
				unset($_SERVER['REQUEST_METHOD']);
			} else {
				$_SERVER['REQUEST_METHOD'] = $saved_method;
			}
		}

}

function thold_test_threshold_object_authorization_thresholdTemplate(): array {
		$columns = [
			'bl_alert', 'bl_cf', 'bl_fail_count', 'bl_fail_trigger', 'bl_pct_down', 'bl_pct_up',
			'bl_ref_time_range', 'bl_type', 'cdef', 'data_type', 'decimals', 'email_body',
			'email_body_restoral', 'email_body_warn', 'email_subject', 'email_subject_restoral',
			'email_subject_warn', 'exempt', 'expression', 'external_id', 'format_file',
			'graph_timespan', 'notes', 'notify_alert', 'notify_extra', 'notify_warning',
			'notify_warning_extra', 'percent_ds', 'persist_ack', 'repeat_alert', 'reset_ack',
			'restored_alert', 'show_units', 'skipscale', 'snmp_event_category',
			'snmp_event_description', 'snmp_event_severity', 'snmp_event_warning_severity',
			'syslog_enabled', 'syslog_facility', 'syslog_priority', 'thold_enabled',
			'thold_fail_trigger', 'thold_hi', 'thold_hrule_alert', 'thold_hrule_warning',
			'thold_low', 'thold_type', 'thold_warning_fail_count', 'thold_warning_fail_trigger',
			'thold_warning_hi', 'thold_warning_low', 'time_fail_length', 'time_fail_trigger',
			'time_hi', 'time_low', 'time_warning_fail_length', 'time_warning_fail_trigger',
			'time_warning_hi', 'time_warning_low', 'trigger_cmd_high', 'trigger_cmd_low',
			'trigger_cmd_norm', 'units_suffix', 'upper_ds',
		];
	
		return array_merge(array_fill_keys($columns, ''), [
			'id'               => 3,
			'data_template_id' => 2,
			'data_source_name' => 'load_1min',
			'suggested_name'   => 'Load Average',
		]);

}

function thold_test_threshold_object_authorization_graphsForTemplateCreation(array $graph_hosts): void {
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT data_source_name', 'load_1min');
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM graph_templates_graph', function () use ($graph_hosts) {
			$calls    = CactiStubs::callsTo('db_fetch_row_prepared');
			$graph_id = (int) end($calls)['params'][0];
	
			return [
				'local_graph_id'    => $graph_id,
				'title_cache'       => 'Graph ' . $graph_id,
				'graph_template_id' => 5,
				'host_id'           => $graph_hosts[$graph_id],
			];
		});

}

function thold_test_threshold_object_authorization_loggedInUserWhoMayViewGraph2(array $graph_hosts): void {
		$_SESSION['sess_user_id']  = 4;
		CactiStubs::$allowedGraphs = [2];
		thold_test_threshold_object_authorization_graphsForTemplateCreation($graph_hosts);

}

function thold_test_threshold_object_authorization_deviceWithMappedTemplate(array $data_sources): void {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'INNER JOIN plugin_thold_host', [thold_test_threshold_object_authorization_thresholdTemplate()]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM data_template_rrd AS dtr', array_map(function ($data_source) {
			return $data_source + ['snmp_query_id' => 0];
		}, $data_sources));

}

function thold_test_threshold_object_authorization_createdOnGraphs(): array {
		return array_map(function ($call) {
			return (int) $call['params']['local_graph_id'];
		}, CactiStubs::callsTo('sql_save'));

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
		thold_load_source('includes/webapi.php');
	
});

beforeEach(function () {
		CactiStubs::reset();
		CactiStubs::willAlwaysReturn('api_user_realm_auth', true);
	
});

afterEach(function () {
		unset($_SESSION['sess_user_id']);

		
});

it('toggle is refused for a forbidden graph', function ($function) {
		thold_test_threshold_object_authorization_thresholdRow(42);
		CactiStubs::willAlwaysReturn('is_graph_allowed', false);

		$function(7);

		expect(thold_test_threshold_object_authorization_enableFlagUpdates())->toBe(0);
	
})->with(function () {
		return [
			'disable' => ['thold_threshold_disable'],
			'enable'  => ['thold_threshold_enable'],
		];
	
});

it('toggle is applied for a permitted graph', function ($function) {
		thold_test_threshold_object_authorization_thresholdRow(42);
		CactiStubs::willAlwaysReturn('is_graph_allowed', true);

		$function(7);

		expect(thold_test_threshold_object_authorization_enableFlagUpdates())->toBe(1);
	
})->with(function () {
		return [
			'disable' => ['thold_threshold_disable'],
			'enable'  => ['thold_threshold_enable'],
		];
	
});

it('toggle is refused for a threshold with no graph', function ($function) {
		thold_test_threshold_object_authorization_thresholdRow(0, 7);
		thold_test_threshold_object_authorization_dataSourceDisplayedOn(0);
		CactiStubs::willAlwaysReturn('is_graph_allowed', true);

		$function(7);

		expect(thold_test_threshold_object_authorization_enableFlagUpdates())->toBe(0);
	
})->with(function () {
		return [
			'disable' => ['thold_threshold_disable'],
			'enable'  => ['thold_threshold_enable'],
		];
	
});

it('toggle checks the data source graph when the row has none', function ($function) {
		thold_test_threshold_object_authorization_thresholdRow(0, 7);
		thold_test_threshold_object_authorization_dataSourceDisplayedOn(9);

		CactiStubs::$allowedGraphs = [9];
		$function(7);
		expect(thold_test_threshold_object_authorization_enableFlagUpdates())->toBe(1);

		CactiStubs::$allowedGraphs = [2];
		$function(7);
		expect(thold_test_threshold_object_authorization_enableFlagUpdates())->toBe(1);
	
})->with(function () {
		return [
			'disable' => ['thold_threshold_disable'],
			'enable'  => ['thold_threshold_enable'],
		];
	
});

it('toggle is refused for an unknown threshold', function () {
		CactiStubs::willAlwaysReturn('is_graph_allowed', true);

		thold_threshold_enable(99);

		expect(thold_test_threshold_object_authorization_enableFlagUpdates())->toBe(0);
	
});

it('acknowledge is refused for a threshold with no graph', function ($function) {
		thold_test_threshold_object_authorization_thresholdRow(0, 0);
		CactiStubs::willAlwaysReturn('is_graph_allowed', true);

		$function(7);

		expect(thold_test_threshold_object_authorization_acknowledgmentUpdates())->toBe(0);
	
})->with(function () {
		return [
			'acknowledge' => ['thold_threshold_ack'],
			'suspend'     => ['thold_threshold_suspend_ack'],
			'resume'      => ['thold_threshold_resume_ack'],
		];
	
});

it('an empty graph id is not permitted', function ($graph_id) {
		CactiStubs::willAlwaysReturn('is_graph_allowed', true);

		expect(is_thold_allowed_graph($graph_id))->toBeFalse();
		expect(CactiStubs::callsTo('is_graph_allowed'))->toBe([]);
	
})->with(function () {
		return [
			'zero'         => [0],
			'null'         => [null],
			'empty string' => [''],
			'false'        => [false],
		];
	
});

it('new threshold on a forbidden graph is refused', function () {
		thold_test_threshold_object_authorization_saveRequest(['host_id' => '2', 'local_graph_id' => '6', 'thold_hi' => '90', 'thold_low' => '10']);
		thold_test_threshold_object_authorization_dataSourceOnGraphs(7, [6]);
		CactiStubs::willAlwaysReturn('is_graph_allowed', false);

		thold_test_threshold_object_authorization_assertSaveRefused('A new threshold on a forbidden graph must be rejected.');
	
});

it('existing threshold cannot rebind a forbidden data source', function () {
		// The threshold is on graph 2 (allowed); the chosen data source lives
		// on graph 6 only (forbidden).
		CactiStubs::$allowedGraphs = [2];
		thold_test_threshold_object_authorization_saveRequest(['id' => '1']);
		thold_test_threshold_object_authorization_thresholdRow(2);
		thold_test_threshold_object_authorization_dataSourceOnGraphs(7, [6]);

		thold_test_threshold_object_authorization_assertSaveRefused('Re-binding to a forbidden data source must be rejected.');
	
});

it('host id is derived from the data source not the request', function () {
		// Allowed to create on graph 2; the data source (local_data_id 2) lives
		// on device 1, while the request carries host_id = 2.
		CactiStubs::$allowedGraphs = [2];
		thold_test_threshold_object_authorization_saveRequest([
			'host_id'              => '2',
			'my_host_id'           => '2',
			'local_data_id'        => '2',
			'data_template_rrd_id' => '11',
			'thold_hi'             => '90',
			'thold_low'            => '10',
		]);
		thold_test_threshold_object_authorization_dataSourceOnGraphs(2, [2]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_local', 1);

		$return_url = null;

		expect(save_thold($return_url))->toBe(1);

		$saves = CactiStubs::callsTo('sql_save');

		expect($saves)->toHaveCount(1);
		expect((int) $saves[0]['params']['host_id'])->toBe(1);
	
});

it('new threshold with no requested graph is saved for a permitted data source', function () {
		CactiStubs::$allowedGraphs = [2];
		thold_test_threshold_object_authorization_saveRequest(['local_graph_id' => '0']);
		thold_test_threshold_object_authorization_dataSourceOnGraphs(7, [2]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_local', 1);
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT DISTINCT local_graph_id, graph_template_id', [
			'local_graph_id'    => 2,
			'graph_template_id' => 5,
		]);

		$return_url = null;

		expect(save_thold($return_url))->toBe(1);
		expect(CactiStubs::callsTo('sql_save'))->toHaveCount(1);
	
});

it('existing threshold is checked against its stored graph', function () {
		// The caller may see graph 2 but not graph 6; threshold 2 is stored on
		// graph 6.
		CactiStubs::$allowedGraphs = [2];
		thold_test_threshold_object_authorization_saveRequest(['id' => '2', 'local_data_id' => '2', 'data_template_rrd_id' => '11']);
		thold_test_threshold_object_authorization_thresholdRow(6);
		thold_test_threshold_object_authorization_dataSourceOnGraphs(2, [2]);

		thold_test_threshold_object_authorization_assertSaveRefused('A threshold on a forbidden graph must not be writable.');
	
});

it('existing threshold with no graph is refused', function () {
		CactiStubs::willAlwaysReturn('is_graph_allowed', true);
		thold_test_threshold_object_authorization_saveRequest(['id' => '3']);
		thold_test_threshold_object_authorization_thresholdRow(0, 0);
		thold_test_threshold_object_authorization_dataSourceOnGraphs(7, [2]);

		thold_test_threshold_object_authorization_assertSaveRefused('A stored threshold with no graph must not be writable.');
	
});

it('new threshold cannot bind a forbidden data source', function () {
		CactiStubs::$allowedGraphs = [2];
		thold_test_threshold_object_authorization_saveRequest();
		thold_test_threshold_object_authorization_dataSourceOnGraphs(7, [6]);

		thold_test_threshold_object_authorization_assertSaveRefused('A new threshold on a forbidden data source must be rejected.');
	
});

it('a data source posted without its rrd id is still checked', function () {
		CactiStubs::$allowedGraphs = [2];
		thold_test_threshold_object_authorization_saveRequest(['data_template_rrd_id' => '']);
		thold_test_threshold_object_authorization_dataSourceOnGraphs(7, [6]);

		thold_test_threshold_object_authorization_assertSaveRefused('A data source on a forbidden graph must be rejected without its rrd id too.');
	
});

it('edit form for a new threshold is allowed on a permitted graph', function () {
		CactiStubs::$allowedGraphs = [2];
		thold_test_threshold_object_authorization_dataSourceItemIsOnGraph2();

		expect(thold_edit_allowed(thold_test_threshold_object_authorization_editFormThreshold()))->toBeTrue();
	
});

it('edit form for a new threshold is refused on a forbidden graph', function () {
		CactiStubs::$allowedGraphs = [2];
		thold_test_threshold_object_authorization_dataSourceItemIsOnGraph2();

		expect(thold_edit_allowed(thold_test_threshold_object_authorization_editFormThreshold(['local_graph_id' => 6])))->toBeFalse();
	
});

it('edit form for a new threshold is refused for a data source off the graph', function () {
		CactiStubs::$allowedGraphs = [2, 6];
		thold_test_threshold_object_authorization_dataSourceItemIsOnGraph2();

		expect(thold_edit_allowed(thold_test_threshold_object_authorization_editFormThreshold(['local_graph_id' => 6])))->toBeFalse();
	
});

it('edit form for a new threshold is refused for an item of another data source', function () {
		CactiStubs::$allowedGraphs = [2];
		thold_test_threshold_object_authorization_dataSourceItemIsOnGraph2(9);

		expect(thold_edit_allowed(thold_test_threshold_object_authorization_editFormThreshold()))->toBeFalse();
	
});

it('edit form for a new threshold uses the data source graph when none is given', function () {
		CactiStubs::$allowedGraphs = [2];
		thold_test_threshold_object_authorization_dataSourceItemIsOnGraph2();
		thold_test_threshold_object_authorization_dataSourceDisplayedOn(2);

		expect(thold_edit_allowed(thold_test_threshold_object_authorization_editFormThreshold(['local_graph_id' => 0])))->toBeTrue();

		thold_test_threshold_object_authorization_resetWithNoDataSourceGraph();

		expect(thold_edit_allowed(thold_test_threshold_object_authorization_editFormThreshold(['local_graph_id' => 0, 'local_data_id' => 0])))->toBeFalse();
	
});

it('edit form for an existing threshold is checked against its own graph', function () {
		CactiStubs::$allowedGraphs = [2];

		expect(thold_edit_allowed(thold_test_threshold_object_authorization_editFormThreshold(['id' => 5])))->toBeTrue();
		expect(thold_edit_allowed(thold_test_threshold_object_authorization_editFormThreshold(['id' => 5, 'local_graph_id' => 6])))->toBeFalse();
		expect(CactiStubs::callsTo('db_fetch_cell_prepared'))->toBe([]);
	
});

it('edit form for an existing threshold with no graph uses the data source graph', function () {
		CactiStubs::$allowedGraphs = [9];
		thold_test_threshold_object_authorization_dataSourceDisplayedOn(9);

		expect(thold_edit_allowed(thold_test_threshold_object_authorization_editFormThreshold(['id' => 5, 'local_graph_id' => 0])))->toBeTrue();

		thold_test_threshold_object_authorization_resetWithNoDataSourceGraph();

		expect(thold_edit_allowed(thold_test_threshold_object_authorization_editFormThreshold(['id' => 5, 'local_graph_id' => 0])))->toBeFalse();
	
});

it('single graph template add is refused for a forbidden graph', function () {
		CactiStubs::$allowedGraphs = [2];

		thold_test_threshold_object_authorization_addFromTemplateForGraph(6);

		expect(CactiStubs::callsTo('sql_save'))->toBe([]);
		expect(CactiStubs::callsTo('db_fetch_row_prepared'))->toBe([]);
		expect(array_column(array_column(CactiStubs::callsTo('raise_message'), 'params'), 0))->toBe(['Permission Denied']);
	
});

it('single graph template add proceeds for a permitted graph', function () {
		CactiStubs::$allowedGraphs = [2];
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_template', thold_test_threshold_object_authorization_thresholdTemplate());
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT dtr.local_data_id', ['data_template_id' => 2, 'local_data_id' => 7, 'host_id' => 1, 'graph_template_id' => 5]);

		thold_test_threshold_object_authorization_addFromTemplateForGraph(2);

		expect(CactiStubs::callsTo('db_fetch_row_prepared'))->not->toBe([]);
		expect(array_column(array_column(CactiStubs::callsTo('raise_message'), 'params'), 0))->not->toContain('Permission Denied');
	
});

it('the created message escapes the template names', function () {
		CactiStubs::$allowedGraphs = [2];
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_template', thold_test_threshold_object_authorization_thresholdTemplate());
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT dtr.local_data_id', ['data_template_id' => 2, 'local_data_id' => 7, 'host_id' => 1, 'graph_template_id' => 5]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT id, data_input_field_id', [['id' => 18, 'data_input_field_id' => 4]]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_template WHERE', 'Load <b>');
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_input_fields', 'in & out');

		thold_test_threshold_object_authorization_addFromTemplateForGraph(2);

		$messages = array_values(array_filter(CactiStubs::callsTo('raise_message'), static fn ($call) => $call['sql'] === 'thold_created'));

		expect($messages)->toHaveCount(1);
		expect($messages[0]['params'][0])->toBe("Created Threshold for the Graph 'Load &lt;b&gt;' using the Data Source 'in &amp; out'<br>");
	
});

it('single graph template add does nothing on get', function () {
		CactiStubs::$allowedGraphs = [2];
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_template', thold_test_threshold_object_authorization_thresholdTemplate());

		thold_test_threshold_object_authorization_addFromTemplateForGraph(2, 'GET');

		expect(CactiStubs::callsTo('db_fetch_row_prepared'))->toBe([]);
		expect(CactiStubs::callsTo('db_execute_prepared'))->toBe([]);
	
});

it('new graphs selection refuses non numeric ids', function () {
		expect(thold_new_graphs_selection_allowed(1, ['cg' => ['1 OR 1=1' => [1 => true]]]))->toBeFalse();
		expect(thold_new_graphs_selection_allowed(1, ['sg' => [0 => [1 => true]]]))->toBeFalse();
		expect(array_filter(CactiStubs::callsTo('db_fetch_cell_prepared'), fn ($call) => strpos($call['sql'], 'host_graph') !== false))->toBe([]);
	
});

it('template create is refused for a graph the user may not view', function () {
		thold_test_threshold_object_authorization_loggedInUserWhoMayViewGraph2([6 => 2]);

		$message = '';

		expect(thold_create_from_template(7, 6, 18, thold_test_threshold_object_authorization_thresholdTemplate(), $message))->toBeFalse();
		expect(CactiStubs::callsTo('sql_save'))->toBe([]);
		expect($message)->toBe('');
		expect(array_column(CactiStubs::callsTo('raise_message'), 'sql'))->toBe(['thold_denied']);
	
});

it('template create succeeds for a graph the user may view', function () {
		thold_test_threshold_object_authorization_loggedInUserWhoMayViewGraph2([2 => 1]);

		$message = '';

		expect(thold_create_from_template(2, 2, 11, thold_test_threshold_object_authorization_thresholdTemplate(), $message))->toBeTrue();
		expect(thold_test_threshold_object_authorization_createdOnGraphs())->toBe([2]);
		expect(CactiStubs::callsTo('raise_message'))->toBe([]);
	
});

it('autocreate creates nothing for a device the user may not view', function () {
		thold_test_threshold_object_authorization_loggedInUserWhoMayViewGraph2([6 => 2]);
		thold_test_threshold_object_authorization_deviceWithMappedTemplate([
			['id' => 18, 'local_graph_id' => 6, 'local_data_id' => 7],
		]);

		expect(autocreate(2))->toBe(0);
		expect(CactiStubs::callsTo('sql_save'))->toBe([]);
	
});

it('autocreate still creates for a device the user may view', function () {
		thold_test_threshold_object_authorization_loggedInUserWhoMayViewGraph2([2 => 1]);
		thold_test_threshold_object_authorization_deviceWithMappedTemplate([
			['id' => 11, 'local_graph_id' => 2, 'local_data_id' => 2],
		]);

		expect(autocreate(1))->toBe(1);
		expect(thold_test_threshold_object_authorization_createdOnGraphs())->toBe([2]);
	
});

it('autocreate creates only for the graphs the user may view', function () {
		thold_test_threshold_object_authorization_loggedInUserWhoMayViewGraph2([2 => 1, 6 => 1, 8 => 1]);
		thold_test_threshold_object_authorization_deviceWithMappedTemplate([
			['id' => 18, 'local_graph_id' => 6, 'local_data_id' => 7],
			['id' => 11, 'local_graph_id' => 2, 'local_data_id' => 2],
			['id' => 21, 'local_graph_id' => 8, 'local_data_id' => 9],
		]);

		expect(autocreate(1))->toBe(1);
		expect(thold_test_threshold_object_authorization_createdOnGraphs())->toBe([2]);

		$denials = array_keys(array_column(CactiStubs::callsTo('raise_message'), 'sql'), 'thold_denied', true);

		expect($denials)->toHaveCount(2);
	
});

it('autocreate without a logged in user is not restricted', function () {
		unset($_SESSION['sess_user_id']);
		CactiStubs::$allowedGraphs = [];
		thold_test_threshold_object_authorization_graphsForTemplateCreation([2 => 1, 6 => 1]);
		thold_test_threshold_object_authorization_deviceWithMappedTemplate([
			['id' => 11, 'local_graph_id' => 2, 'local_data_id' => 2],
			['id' => 18, 'local_graph_id' => 6, 'local_data_id' => 7],
		]);

		expect(autocreate(1))->toBe(2);
		expect(thold_test_threshold_object_authorization_createdOnGraphs())->toBe([2, 6]);
		expect(array_keys(array_column(CactiStubs::callsTo('raise_message'), 'sql'), 'thold_denied', true))->toBe([]);
	
});

it('edit form for a new threshold with no item is allowed on a permitted graph', function () {
		CactiStubs::$allowedGraphs = [2];
		thold_test_threshold_object_authorization_dataSourceItemIsOnGraph2();

		expect(thold_edit_allowed(thold_test_threshold_object_authorization_editFormThreshold(['data_template_rrd_id' => ''])))->toBeTrue();
		expect(array_values(array_filter(CactiStubs::callsTo('db_fetch_cell_prepared'),
			fn($call) => strpos($call['sql'], 'FROM data_template_rrd') !== false)))->toBe([]);
	
});

it('edit form for a new threshold checks the graph for the data source', function () {
		CactiStubs::$allowedGraphs = [2];
		thold_test_threshold_object_authorization_dataSourceItemIsOnGraph2();

		expect(thold_edit_allowed(thold_test_threshold_object_authorization_editFormThreshold(['data_template_rrd_id' => 19])))->toBeTrue();

		$on_graph = array_values(array_filter(CactiStubs::callsTo('db_fetch_cell_prepared'),
			fn($call) => strpos($call['sql'], 'SELECT COUNT(*)') !== false));

		expect($on_graph[0]['params'])->toBe([7, 2]);
	
});

it('save accepts a graph that shows another item of the data source', function () {
		CactiStubs::$allowedGraphs = [2];
		thold_test_threshold_object_authorization_saveRequest(['data_template_rrd_id' => '19']);
		thold_test_threshold_object_authorization_dataSourceOnGraphs(7, [2]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_local', 1);

		$return_url = null;

		expect(save_thold($return_url))->toBe(1);

		$lookups = array_values(array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'),
			fn($call) => strpos($call['sql'], 'FROM graph_templates_item') !== false));

		expect($lookups[0]['params'])->toBe([7]);
	
});

it('save refuses a posted graph the user may not view', function () {
		CactiStubs::$allowedGraphs = [2];
		thold_test_threshold_object_authorization_saveRequest(['local_graph_id' => '6']);
		thold_test_threshold_object_authorization_dataSourceOnGraphs(7, [2, 6]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_local', 1);

		thold_test_threshold_object_authorization_assertSaveRefused('A threshold may not be saved against a forbidden graph.');
	
});

it('no data source or graph is never on a graph', function () {
		expect(thold_data_source_on_graph(0, 2))->toBeFalse();
		expect(thold_data_source_on_graph(7, 0))->toBeFalse();
		expect(thold_data_source_graph_ids(0))->toBe([]);
		expect(CactiStubs::callsTo('db_fetch_cell_prepared'))->toBe([]);
		expect(CactiStubs::callsTo('db_fetch_assoc_prepared'))->toBe([]);
	
});

it('bulk action confirmation lists only permitted thresholds', function () {
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/thold.php');
		$start  = strpos($source, 'function do_actions(');

		expect($start)->not->toBeFalse();
		expect(preg_match('/\n\tforeach \(\$_POST as \$var => \$val\) \{\n(.*?)\n\t\}\n/s', substr($source, $start), $loop))->toBe(1);

		if (!function_exists('input_validate_input_number')) {
			thold_require_extracted_code('function input_validate_input_number($value) { return $value; }');
		}

		CactiStubs::$allowedGraphs = [2];
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT local_graph_id, local_data_id', function () {
			$calls = CactiStubs::callsTo('db_fetch_row_prepared');

			return ['local_graph_id' => (int) end($calls)['params'][0] === 5 ? 2 : 6, 'local_data_id' => 0];
		});
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT name, name_cache', function () {
			$calls = CactiStubs::callsTo('db_fetch_row_prepared');

			return ['name' => '', 'name_cache' => 'Threshold ' . end($calls)['params'][0]];
		});

		$saved_post = $_POST;
		$_POST      = ['chk_5' => 'on', 'chk_9' => 'on'];

		$tholds      = [];
		$tholds_list = [];
		$collect     = thold_require_extracted_code('return function (array &$tholds, array &$tholds_list): void {' . $loop[0] . '};');

		try {
			$collect($tholds, $tholds_list);
		} finally {
			$_POST = $saved_post;
		}

		expect($tholds)->toBe([5 => 'Threshold 5']);
		expect(array_map('strval', $tholds_list))->toBe(['5']);
	
});

it('missing template or source does not create a threshold', function () {
		CactiStubs::$allowedGraphs = [2];
		CactiStubs::willReturn('db_fetch_row_prepared', false);
		thold_test_threshold_object_authorization_addFromTemplateForGraph(2);
		expect(CactiStubs::callsTo('sql_save'))->toBe([]);

		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_template', thold_test_threshold_object_authorization_thresholdTemplate());
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT dtr.local_data_id', false);
		thold_test_threshold_object_authorization_addFromTemplateForGraph(2);
		expect(CactiStubs::callsTo('sql_save'))->toBe([]);
		$reads = CactiStubs::callsTo('db_fetch_row_prepared');
		expect(end($reads)['params'])->toBe(['2', 2, 'load_1min']);
	
});
