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
 * The threshold creation wizard applies the per-graph permission check that
 * the create step applies before it reads a graph or its data sources, both
 * when it is opened for one graph and when a graph is chosen in its
 * non-templated path. It applies Cacti's device permission check before it
 * reads anything for a chosen device.
 */

// Cacti core page and form helpers the wizard draws with; the unit bootstrap has no stand-in for them.
if (!function_exists('top_header')) {
	function top_header() {
		CactiStubs::record('top_header');
	}
}

if (!function_exists('bottom_footer')) {
	function bottom_footer() {
		CactiStubs::record('bottom_footer');
	}
}

if (!function_exists('draw_edit_form')) {
	function draw_edit_form($array) {
		CactiStubs::record('draw_edit_form', '', $array['fields'] ?? []);
	}
}

if (!function_exists('is_device_allowed')) {
	function is_device_allowed($device_id, $user_id = 0) {
		CactiStubs::record('is_device_allowed', (string) $device_id);

		return CactiStubs::nextReturn('is_device_allowed', true);
	}
}

// Cacti core helpers the wizard's graph creation step draws with. These match the stand-ins in
// tests/behaviour/graph_wizard_test.php, so whichever file loads first serves both.
if (!function_exists('html_graph_custom_data')) {
	function html_graph_custom_data($host_id, $host_template_id, $snmp_query_id, $form_type, $form_id1, $form_array2) {
		CactiStubs::record('html_graph_custom_data', (string) $form_type, [$host_id, $host_template_id, $form_id1, $form_array2]);

		return [];
	}
}

if (!function_exists('encode_data_query_index')) {
	function encode_data_query_index($index) {
		return 'enc-' . $index;
	}
}

if (!function_exists('form_hidden_box')) {
	function form_hidden_box($form_name, $form_previous_value, $form_default_value, $in_form = false) {
		CactiStubs::record('form_hidden_box', $form_name, [$form_previous_value]);
	}
}

if (!function_exists('form_save_button')) {
	function form_save_button($cancel_url, $force_type = '', $key_field = 'id', $ajax = true) {
		CactiStubs::record('form_save_button', (string) $cancel_url);
	}
}

if (!function_exists('load_current_session_value')) {
	function load_current_session_value($request_var_name, $session_var_name, $default_value) {
		CactiStubs::record('load_current_session_value', $request_var_name);
	}
}

if (!function_exists('get_allowed_graphs')) {
	function get_allowed_graphs($sql_where = '', $sql_order = 'gtg.title_cache', $sql_limit = '', &$total_rows = 0, $user_id = 0, $graph_id = 0) {
		CactiStubs::record('get_allowed_graphs', (string) $sql_where);

		return CactiStubs::nextReturn('get_allowed_graphs', []);
	}
}

function thold_test_threshold_wizard_authorization_wizardRoot() {
		return sys_get_temp_dir() . '/thold-wizard-auth-' . getmypid();

}

function thold_test_threshold_wizard_authorization_drawWizard() {
		ob_start();
	
		try {
			thold_wizard();
		} finally {
			$output = (string) ob_get_clean();
		}
	
		return $output;

}

function thold_test_threshold_wizard_authorization_queries($fn) {
		return implode("\n", array_column(CactiStubs::callsTo($fn), 'sql'));

}

function thold_test_threshold_wizard_authorization_messages() {
		return array_column(array_column(CactiStubs::callsTo('raise_message'), 'params'), 0);

}

function thold_test_threshold_wizard_authorization_readsForDevice($device_id) {
		$reads = [];
	
		foreach (CactiStubs::$calls as $call) {
			if (strpos($call['fn'], 'db_fetch_') === 0 && in_array((string) $device_id, array_map('strval', $call['params']), true)) {
				$reads[] = $call['fn'] . ': ' . preg_replace('/\s+/', ' ', $call['sql']);
			}
	
			if (preg_match('/host_id\s*=\s*' . $device_id . '\b/', $call['sql'])) {
				$reads[] = $call['fn'] . ': ' . preg_replace('/\s+/', ' ', $call['sql']);
			}
		}
	
		return $reads;

}

function thold_test_threshold_wizard_authorization_deviceThree() {
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT sort_field', 'ifName');
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM host_snmp_cache', [['id' => '1', 'name' => 'eth0']]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT host_template_id FROM host WHERE', 6);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT description FROM host WHERE', 'core-router');

}

function thold_test_threshold_wizard_authorization_lastFormFields() {
		$calls = CactiStubs::callsTo('draw_edit_form');
	
		return $calls[count($calls) - 1]['params'];

}

function thold_test_threshold_wizard_authorization_customDataDevices() {
		return array_map(static function ($call) {
			return array_slice($call['params'], 0, 2);
		}, CactiStubs::callsTo('html_graph_custom_data'));

}

function thold_test_threshold_wizard_authorization_graphNineOnDeviceThree() {
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM graph_local', [
			'id'                  => 9,
			'host_id'             => 3,
			'snmp_query_id'       => 0,
			'snmp_query_graph_id' => 0,
			'graph_template_id'   => 4,
			'snmp_index'          => '',
		]);
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT DISTINCT id, data_source_name', [['id' => 41, 'name' => 'traffic_in']]);

}

function thold_test_threshold_wizard_authorization_dataQueryTemplate() {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT DISTINCT gt.id, gt.name', [['id' => 7, 'name' => 'Interface Traffic']]);
		CactiStubs::willReturnFor('db_fetch_cell', 'SELECT snmp_query_id', 4);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM host_template_snmp_query', [['id' => 6]]);

}

function thold_test_threshold_wizard_authorization_graphTemplateOnDevicesTwoAndThree() {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT DISTINCT gt.id, gt.name', [['id' => 7, 'name' => 'CPU Usage']]);
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT DISTINCT rs.id', [['id' => 2], ['id' => 3]]);

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
		thold_load_source('includes/webapi.php');
	
});

beforeEach(function () {
		CactiStubs::reset();

		$root = thold_test_threshold_wizard_authorization_wizardRoot();

		if (!is_dir($root . '/lib')) {
			mkdir($root . '/lib', 0777, true);
		}

		file_put_contents($root . '/lib/html_graph.php', "<?php\n");

		$GLOBALS['config']['base_path'] = $root;
	
});

afterEach(function () {
		$GLOBALS['config']['base_path'] = $GLOBALS['__test_original_base_path'];
		unset($GLOBALS['thold_test_selected_theme']);

		$root = thold_test_threshold_wizard_authorization_wizardRoot();

		@unlink($root . '/lib/html_graph.php');
		@rmdir($root . '/lib');
		@rmdir($root);

		
});

it('wizard for one graph is refused for a forbidden graph', function () {
		CactiStubs::$allowedGraphs = [2];
		CactiStubs::$requestVars   = ['usetemplate' => '1', 'local_graph_id' => '9'];
		thold_test_threshold_wizard_authorization_graphNineOnDeviceThree();

		$output = thold_test_threshold_wizard_authorization_drawWizard();

		expect(CactiStubs::callsTo('db_fetch_row_prepared'))->toBe([]);
		expect(CactiStubs::callsTo('db_fetch_cell_prepared'))->toBe([]);
		expect(CactiStubs::callsTo('draw_edit_form'))->toBe([]);
		expect($output)->not->toContain('local_graph_id=9');
		expect(thold_test_threshold_wizard_authorization_messages())->toBe(['Permission Denied']);
	
});

it('wizard for one graph proceeds for a permitted graph', function () {
		CactiStubs::$allowedGraphs = [9];
		CactiStubs::$requestVars   = ['usetemplate' => '1', 'local_graph_id' => '9'];
		thold_test_threshold_wizard_authorization_graphNineOnDeviceThree();

		thold_test_threshold_wizard_authorization_drawWizard();

		expect(thold_test_threshold_wizard_authorization_queries('db_fetch_row_prepared'))->toContain('FROM graph_local');
		expect(thold_test_threshold_wizard_authorization_queries('db_fetch_cell_prepared'))->toContain('FROM data_local');
		expect(thold_test_threshold_wizard_authorization_messages())->not->toContain('Permission Denied');
	
});

it('chosen graph is refused for a forbidden graph', function () {
		CactiStubs::$allowedGraphs = [2];
		CactiStubs::$requestVars   = ['type_id' => 'thold', 'my_host_id' => '3', 'local_graph_id' => '9'];
		thold_test_threshold_wizard_authorization_graphNineOnDeviceThree();

		$output = thold_test_threshold_wizard_authorization_drawWizard();

		expect(thold_test_threshold_wizard_authorization_queries('db_fetch_cell') . thold_test_threshold_wizard_authorization_queries('db_fetch_assoc'))->not->toContain('data_template_rrd');
		expect($output)->not->toContain('local_graph_id=9');

		$calls  = CactiStubs::callsTo('draw_edit_form');
		$fields = $calls[count($calls) - 1]['params'];

		expect($fields)->not->toHaveKey('data_template_rrd_id');
		expect(thold_test_threshold_wizard_authorization_messages())->toBe(['Permission Denied']);
	
});

it('templated path does not show a forbidden graph', function () {
		CactiStubs::$allowedGraphs = [2];
		CactiStubs::$requestVars   = ['type_id' => 'template', 'thold_template_id' => '5', 'my_host_id' => '3', 'data_query_id' => '4', 'local_graph_id' => '9'];

		$output = thold_test_threshold_wizard_authorization_drawWizard();

		expect($output)->not->toContain('local_graph_id=9');
		expect(thold_test_threshold_wizard_authorization_messages())->toBe(['Permission Denied']);
	
});

it('chosen graph proceeds for a permitted graph', function () {
		CactiStubs::$allowedGraphs = [9];
		CactiStubs::$requestVars   = ['type_id' => 'thold', 'my_host_id' => '3', 'local_graph_id' => '9'];
		thold_test_threshold_wizard_authorization_graphNineOnDeviceThree();

		$output = thold_test_threshold_wizard_authorization_drawWizard();

		$calls  = CactiStubs::callsTo('draw_edit_form');
		$fields = $calls[count($calls) - 1]['params'];

		expect($fields['data_template_rrd_id']['array'])->toBe([41 => 'traffic_in']);
		expect($output)->toContain('local_graph_id=9');
		expect(thold_test_threshold_wizard_authorization_messages())->not->toContain('Permission Denied');
	
});

it('ready non templated wizard renders a plain title', function () {
		CactiStubs::$allowedGraphs = [9];
		CactiStubs::$requestVars = [
			'type_id' => 'thold',
			'my_host_id' => '3',
			'local_graph_id' => '9',
			'data_template_rrd_id' => '41'
		];
		thold_test_threshold_wizard_authorization_graphNineOnDeviceThree();

		$output = thold_test_threshold_wizard_authorization_drawWizard();
		$boxes = CactiStubs::callsTo('html_start_box');

		expect($boxes[0]['params'][0])->toBe("Threshold Creation Wizard [ Press 'Create' to Create your Threshold ]");
		expect($output)->not->toContain('<font');
	
});

it('templated data query path reads nothing for a forbidden device', function () {
		CactiStubs::willAlwaysReturn('is_device_allowed', false);
		CactiStubs::$requestVars = ['type_id' => 'template', 'thold_template_id' => '5', 'graph_template_id' => '7', 'my_host_id' => '3', 'data_query_id' => '4', 'snmp_index' => '1'];
		thold_test_threshold_wizard_authorization_deviceThree();

		thold_test_threshold_wizard_authorization_drawWizard();

		expect(thold_test_threshold_wizard_authorization_readsForDevice(3))->toBe([]);
		expect(thold_test_threshold_wizard_authorization_lastFormFields())->not->toHaveKey('snmp_index');
		expect(CactiStubs::callsTo('html_graph_custom_data'))->toBe([]);
		expect(thold_test_threshold_wizard_authorization_messages())->toBe(['Permission Denied']);
	
});

it('templated data query path proceeds for a permitted device', function () {
		CactiStubs::$requestVars = ['type_id' => 'template', 'thold_template_id' => '5', 'graph_template_id' => '7', 'my_host_id' => '3', 'data_query_id' => '4', 'snmp_index' => '1'];
		thold_test_threshold_wizard_authorization_deviceThree();

		thold_test_threshold_wizard_authorization_drawWizard();

		expect(array_column(CactiStubs::callsTo('is_device_allowed'), 'sql'))->toBe(['3']);
		expect(thold_test_threshold_wizard_authorization_lastFormFields()['snmp_index']['array'])->toBe(['noneselected' => 'Select an Available Item', '1' => 'eth0']);
		expect(thold_test_threshold_wizard_authorization_customDataDevices())->toBe([['3', 6]]);
		expect(thold_test_threshold_wizard_authorization_messages())->not->toContain('Permission Denied');
	
});

it('templated graph template path reads nothing for a forbidden device', function () {
		CactiStubs::willAlwaysReturn('is_device_allowed', false);
		CactiStubs::$requestVars = ['type_id' => 'template', 'thold_template_id' => '5', 'graph_template_id' => '7', 'my_host_id' => '3', 'data_query_id' => '0'];
		thold_test_threshold_wizard_authorization_deviceThree();

		thold_test_threshold_wizard_authorization_drawWizard();

		expect(thold_test_threshold_wizard_authorization_readsForDevice(3))->toBe([]);
		expect(CactiStubs::callsTo('html_graph_custom_data'))->toBe([]);
		expect(thold_test_threshold_wizard_authorization_messages())->toBe(['Permission Denied']);
	
});

it('templated graph template path proceeds for a permitted device', function () {
		CactiStubs::$requestVars = ['type_id' => 'template', 'thold_template_id' => '5', 'graph_template_id' => '7', 'my_host_id' => '3', 'data_query_id' => '0'];
		thold_test_threshold_wizard_authorization_deviceThree();

		thold_test_threshold_wizard_authorization_drawWizard();

		expect(thold_test_threshold_wizard_authorization_customDataDevices())->toBe([['3', 6]]);
		expect(thold_test_threshold_wizard_authorization_messages())->not->toContain('Permission Denied');
	
});

it('non templated path reads nothing for a forbidden device', function () {
		CactiStubs::willAlwaysReturn('is_device_allowed', false);
		CactiStubs::$requestVars = ['type_id' => 'thold', 'graph_template_id' => '7', 'my_host_id' => '3'];
		thold_test_threshold_wizard_authorization_deviceThree();

		thold_test_threshold_wizard_authorization_drawWizard();

		$fields = thold_test_threshold_wizard_authorization_lastFormFields();

		expect(thold_test_threshold_wizard_authorization_readsForDevice(3))->toBe([]);
		expect($fields['my_host_id']['id'])->toBe('');
		expect($fields)->not->toHaveKey('local_graph_id');
		expect(thold_test_threshold_wizard_authorization_messages())->toBe(['Permission Denied']);
	
});

it('non templated path proceeds for a permitted device', function () {
		CactiStubs::$requestVars = ['type_id' => 'thold', 'graph_template_id' => '7', 'my_host_id' => '3'];
		thold_test_threshold_wizard_authorization_deviceThree();

		thold_test_threshold_wizard_authorization_drawWizard();

		$fields = thold_test_threshold_wizard_authorization_lastFormFields();

		expect($fields['my_host_id']['id'])->toBe('3');
		expect($fields['my_host_id']['value'])->toBe('core-router');
		expect($fields)->toHaveKey('local_graph_id');
		expect(array_column(CactiStubs::callsTo('get_allowed_graphs'), 'sql'))->toBe(['gl.host_id=3']);
		expect(thold_test_threshold_wizard_authorization_messages())->not->toContain('Permission Denied');
	
});

it('templated data query picker offers only permitted devices', function () {
		CactiStubs::$requestVars = ['type_id' => 'template', 'thold_template_id' => '5', 'graph_template_id' => '7'];
		thold_test_threshold_wizard_authorization_dataQueryTemplate();
		// Device 2 may be viewed; device 3, of the same device template, may not.
		CactiStubs::willAlwaysReturn('get_allowed_devices', [['id' => 2, 'description' => 'edge-router']]);

		thold_test_threshold_wizard_authorization_drawWizard();

		$picker = thold_test_threshold_wizard_authorization_lastFormFields()['my_host_id'];

		expect($picker['array'])->toBe([2 => 'edge-router']);
		expect($picker)->not->toHaveKey('sql');
		// The wizard's unfiltered device lookup at its start draws nothing, so only the picker's filter is checked.
		expect(array_column(CactiStubs::callsTo('get_allowed_devices'), 'sql'))->toContain('h.host_template_id IN(6)');
	
});

it('templated graph template picker offers only permitted devices', function () {
		CactiStubs::$requestVars = ['type_id' => 'template', 'thold_template_id' => '5', 'graph_template_id' => '7'];
		thold_test_threshold_wizard_authorization_graphTemplateOnDevicesTwoAndThree();
		CactiStubs::willAlwaysReturn('get_allowed_devices', [['id' => 2, 'description' => 'edge-router']]);

		thold_test_threshold_wizard_authorization_drawWizard();

		$picker = thold_test_threshold_wizard_authorization_lastFormFields()['my_host_id'];

		expect($picker['array'])->toBe([2 => 'edge-router']);
		expect($picker)->not->toHaveKey('sql');
		// The wizard's unfiltered device lookup at its start draws nothing, so only the picker's filter is checked.
		expect(array_column(CactiStubs::callsTo('get_allowed_devices'), 'sql'))->toContain('h.id IN (2, 3)');
	
});

it('templated picker without a template filter offers only permitted devices', function () {
		CactiStubs::$requestVars = ['type_id' => 'template', 'thold_template_id' => '5', 'graph_template_id' => '7'];
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT DISTINCT gt.id, gt.name', [['id' => 7, 'name' => 'Interface Traffic']]);
		CactiStubs::willReturnFor('db_fetch_cell', 'SELECT snmp_query_id', 4);
		CactiStubs::willAlwaysReturn('get_allowed_devices', [['id' => 2, 'description' => 'edge-router']]);

		thold_test_threshold_wizard_authorization_drawWizard();

		$picker = thold_test_threshold_wizard_authorization_lastFormFields()['my_host_id'];

		expect($picker['array'])->toBe([2 => 'edge-router']);
		expect($picker)->not->toHaveKey('sql');
		expect(array_column(CactiStubs::callsTo('get_allowed_devices'), 'sql'))->toBe(['', '']);
	
});

it('classic theme device list filters by device template', function () {
		$GLOBALS['thold_test_selected_theme'] = 'classic';
		CactiStubs::$requestVars = ['type_id' => 'thold', 'graph_template_id' => '7'];
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM host_template_graph', [['host_template_id' => 6], ['host_template_id' => 9]]);
		CactiStubs::willAlwaysReturn('get_allowed_devices', [['id' => 2, 'description' => 'edge-router']]);

		thold_test_threshold_wizard_authorization_drawWizard();

		expect(thold_test_threshold_wizard_authorization_lastFormFields()['my_host_id']['array'])->toBe([2 => 'edge-router']);
		expect(array_column(CactiStubs::callsTo('get_allowed_devices'), 'sql'))->toContain('h.host_template_id IN (6, 9)');
	
});

it('classic theme device list without device templates is unfiltered', function () {
		$GLOBALS['thold_test_selected_theme'] = 'classic';
		CactiStubs::$requestVars = ['type_id' => 'thold', 'graph_template_id' => '7'];
		CactiStubs::willAlwaysReturn('get_allowed_devices', [['id' => 2, 'description' => 'edge-router']]);

		thold_test_threshold_wizard_authorization_drawWizard();

		$filters = array_column(CactiStubs::callsTo('get_allowed_devices'), 'sql');

		expect(thold_test_threshold_wizard_authorization_lastFormFields()['my_host_id']['array'])->toBe([2 => 'edge-router']);
		expect($filters)->not->toBeEmpty();
		expect(array_values(array_unique($filters)))->toBe(['']);
	
});
