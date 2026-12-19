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
 * Feature: an administrator creates thresholds from the graph pages.
 *
 * The graph list offers a "Create Threshold from Template" action, the
 * wizard walks the administrator through the choices, and the graphs the
 * wizard creates are saved together with the threshold. Adding a template to
 * a graph that already exists is covered by the template and permission
 * features; these scenarios cover the wizard around it.
 */

uses(TestCase::class);

thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');
thold_test_load(dirname(__DIR__, 2) . '/includes/webapi.php');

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

if (!function_exists('get_allowed_graphs')) {
	function get_allowed_graphs($sql_where = '', $sql_order = 'gtg.title_cache', $sql_limit = '', &$total_rows = 0, $user_id = 0, $graph_id = 0) {
		CactiStubs::record('get_allowed_graphs', (string) $sql_where);

		return CactiStubs::nextReturn('get_allowed_graphs', []);
	}
}

// Matches the stand-in in tests/unit/threshold_wizard_authorization_test.php, so whichever file loads first serves both.
if (!function_exists('is_device_allowed')) {
	function is_device_allowed($device_id, $user_id = 0) {
		CactiStubs::record('is_device_allowed', (string) $device_id);

		return CactiStubs::nextReturn('is_device_allowed', true);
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

if (!function_exists('html_graph_custom_data')) {
	function html_graph_custom_data($host_id, $host_template_id, $snmp_query_id, $form_type, $form_id1, $form_array2) {
		CactiStubs::record('html_graph_custom_data', (string) $form_type, [$host_id, $host_template_id, $form_id1, $form_array2]);

		return [];
	}
}

if (!function_exists('load_current_session_value')) {
	function load_current_session_value($name, $session_name, $default) {
		CactiStubs::record('load_current_session_value', $name);
	}
}

if (!function_exists('kill_session_var')) {
	function kill_session_var($var_name) {
		unset($_SESSION[$var_name]);
	}
}

if (!function_exists('debug_log_clear')) {
	function debug_log_clear($type = '') {
		CactiStubs::record('debug_log_clear', (string) $type);
	}
}

if (!function_exists('input_validate_input_number')) {
	function input_validate_input_number($value) {
		return $value;
	}
}

if (!function_exists('get_best_data_query_index_type')) {
	function get_best_data_query_index_type($host_id, $data_query_id) {
		return CactiStubs::nextReturn('get_best_data_query_index_type', 'ifIndex');
	}
}

if (!function_exists('decode_data_query_index')) {
	function decode_data_query_index($encoded_index, $data_query_id, $host_id) {
		return 'idx-' . $encoded_index;
	}
}

if (!function_exists('encode_data_query_index')) {
	function encode_data_query_index($index) {
		// Any reversible, distinct encoding will do; decode_data_query_index() above is the inverse shape
		return 'enc-' . $index;
	}
}

if (!function_exists('create_complete_graph_from_template')) {
	function create_complete_graph_from_template($graph_template_id, $host_id, $snmp_query_array, &$suggested_vals) {
		CactiStubs::record('create_complete_graph_from_template', (string) $graph_template_id, [$host_id, $snmp_query_array, $suggested_vals]);

		return CactiStubs::nextReturn('create_complete_graph_from_template', []);
	}
}

if (!function_exists('push_out_host')) {
	function push_out_host($host_id, $local_data_id = 0, $data_template_id = 0) {
		CactiStubs::record('push_out_host', (string) $host_id, [$local_data_id]);
	}
}

afterAll(function () {
	$root = sys_get_temp_dir() . '/bdd-wizard-' . getmypid();

	@unlink($root . '/lib/html_graph.php');
	@rmdir($root . '/lib');
	@rmdir($root);
});

afterEach(function () {
	unset($_SESSION['graph_return'], $_SESSION['sess_user_id'], $_POST, $_SERVER['HTTP_HOST'], $GLOBALS['bdd_wizard_messages']);

	$_POST = [];

	http_response_code(200);
});

/**
 * Run a page function with its output captured.
 *
 * @param callable $callable
 *
 * @return string What the function printed.
 */
function bdd_wizard_output(callable $callable) {
	ob_start();

	try {
		$callable();
	} finally {
		$output = (string) ob_get_clean();
	}

	return $output;
}

/**
 * Point the Cacti root at a throw-away directory whose lib/html_graph.php is empty, so the wizard's
 * include of Cacti's graph helper library defines nothing (the form helpers are doubles here).
 *
 * @return void
 */
function bdd_wizard_isolate_cacti_root() {
	$root = sys_get_temp_dir() . '/bdd-wizard-' . getmypid();

	if (!is_dir($root . '/lib')) {
		mkdir($root . '/lib', 0777, true);
	}

	file_put_contents($root . '/lib/html_graph.php', "<?php\n");

	$GLOBALS['config']['base_path'] = $root;
}

/**
 * The fields the wizard drew in its last form, by name.
 *
 * @return array<string, mixed>
 */
function bdd_wizard_fields() {
	$calls = CactiStubs::callsTo('draw_edit_form');

	return $calls ? $calls[count($calls) - 1]['params'] : [];
}

/**
 * The hidden values the new-graphs form carries, by field name.
 *
 * @return array<string, mixed>
 */
function bdd_wizard_hidden() {
	$hidden = [];

	foreach (CactiStubs::callsTo('form_hidden_box') as $call) {
		$hidden[$call['sql']] = $call['params'][0];
	}

	return $hidden;
}

describe('Feature: the graph list offers to create thresholds from a template', function () {
	test('the graph actions gain a Create Threshold from Template entry and keep the others', function () {
		// Given the actions Cacti already offers on the graph list
		$actions = ['1' => 'Delete', '2' => 'Change Graph Template'];

		// When the plugin adds its action
		$actions = thold_add_graphs_action_array($actions);

		// Then its entry is added under its own key and the existing ones are untouched
		expect($actions)->toBe([
			'1'                   => 'Delete',
			'2'                   => 'Change Graph Template',
			'plugin_thold_create' => 'Create Threshold from Template',
		]);
	});

	test('after the action the remembered page is forgotten and the browser is sent on', function () {
		// Given the graph list remembered where the administrator came from
		http_response_code(200);
		$_SESSION['graph_return'] = 'graphs.php?action=view';

		// When the action is finished
		thold_add_graphs_action_return();

		// Then a redirect is issued and the page is not remembered for the next action
		expect(http_response_code())->toBe(302)
			->and(isset($_SESSION['graph_return']))->toBeFalse();
	});

	test('the graphs offered for a device are the ones of that device the user may view', function () {
		// Given a plain threshold being created on device 3 and a user who may view two of its graphs
		bdd_wizard_isolate_cacti_root();
		CactiStubs::$requestVars = ['type_id' => 'thold', 'my_host_id' => '3'];
		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM thold_template', []);
		CactiStubs::willAlwaysReturn('get_allowed_graphs', [
			['local_graph_id' => 8, 'title_cache' => 'Traffic - eth0'],
			['local_graph_id' => 9, 'title_cache' => 'Load average'],
		]);

		// When the wizard is drawn
		bdd_wizard_output('thold_wizard');

		// Then Cacti is asked for the graphs of that device only and each is offered under its title
		$asked = CactiStubs::callsTo('get_allowed_graphs');

		expect($asked)->toHaveCount(1)
			->and($asked[0]['sql'])->toBe('gl.host_id=3')
			->and(bdd_wizard_fields()['local_graph_id']['array'])->toBe([8 => 'Traffic - eth0', 9 => 'Load average']);
	});
});

describe('Feature: the wizard walks the administrator to a new threshold', function () {
	test('the wizard opens inside the page frame and offers templated thresholds once a template exists', function () {
		// Given nothing has been chosen yet and one threshold template is enabled
		bdd_wizard_isolate_cacti_root();
		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM thold_template', [['id' => 3, 'name' => 'CPU load']]);

		// When the action page is opened
		$output = bdd_wizard_output('thold_add_graphs_action_prepare');

		// Then the page header comes first and the footer last
		$frame = array_values(array_filter(CactiStubs::callSequence(), function ($fn) {
			return in_array($fn, ['top_header', 'bottom_footer'], true);
		}));

		expect($frame[0])->toBe('top_header')
			->and(end($frame))->toBe('bottom_footer');

		// And the administrator may create a plain threshold or one from the template
		expect(array_keys(bdd_wizard_fields()['type_id']['array']))->toBe(['none', 'thold', 'template'])
			->and($output)->toContain("thold.php?action=add&header=false");
	});

	test('a template, a graph template and a device hand the new graph on to the graph creation form', function () {
		// Given the administrator picked threshold template 3, graph template 5 and device 2
		bdd_wizard_isolate_cacti_root();
		CactiStubs::$requestVars = [
			'type_id'           => 'template',
			'thold_template_id' => '3',
			'graph_template_id' => '5',
			'my_host_id'        => '2',
		];
		CactiStubs::willReturnFor('db_fetch_assoc', 'FROM thold_template', [['id' => 3, 'name' => 'CPU load']]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM graph_templates AS gt', [['id' => 5, 'name' => 'Load']]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT host_template_id FROM host', 7);

		// When the wizard is drawn
		bdd_wizard_output('thold_wizard');

		// Then the graph creation form is drawn for that graph template on that device
		$custom = CactiStubs::callsTo('html_graph_custom_data');

		expect($custom)->toHaveCount(1)
			->and($custom[0]['sql'])->toBe('cg')
			->and($custom[0]['params'][0])->toBe('2')
			->and($custom[0]['params'][1])->toBe(7);

		// And the form carries the choice to the save step
		$hidden = bdd_wizard_hidden();

		expect($hidden['host_id'])->toBe('2')
			->and($hidden['host_template_id'])->toBe(7)
			->and($hidden['save_component_new_graphs'])->toBe('1')
			->and(unserialize($hidden['selected_graphs_array']))->toBe(['cg' => [5 => [5 => true]]]);
	});

	test('a user who may not view a graph is not offered its details by the wizard', function () {
		// Given a user who may view graph 2 only, and a link into the wizard for graph 9 on device 3
		bdd_wizard_isolate_cacti_root();
		CactiStubs::$allowedGraphs = [2];
		CactiStubs::$requestVars   = ['usetemplate' => '1', 'local_graph_id' => '9'];
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM graph_local', [
			'id' => 9, 'host_id' => 3, 'snmp_query_id' => 0, 'snmp_query_graph_id' => 0, 'graph_template_id' => 4, 'snmp_index' => '',
		]);
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT DISTINCT id, data_source_name', [['id' => 41, 'name' => 'secret_ds']]);

		// When the wizard is drawn
		$output = bdd_wizard_output('thold_wizard');

		// Then neither the data sources of that graph nor its picture are offered
		$queries = array_column(CactiStubs::callsTo('db_fetch_assoc'), 'sql');

		expect(implode("\n", $queries))->not->toContain('data_source_name')
			->and($output)->not->toContain('local_graph_id=9');
	});
});

describe('Feature: the graphs created by the wizard are saved with the threshold', function () {
	test('a tampered graph selection creates nothing', function () {
		// Given selections that are not made only of graph templates and data query rows
		$_POST = [];
		CactiStubs::willAlwaysReturn('create_complete_graph_from_template', ['local_graph_id' => 31, 'local_data_id' => [501]]);

		$mixed = serialize(['cg' => [5 => [5 => true]], 'zz' => [1 => [1 => true]]]);

		foreach ([$mixed, 'O:8:"stdClass":0:{}', 'not serialized'] as $raw) {
			CactiStubs::$requestVars = ['selected_graphs_array' => $raw];

			// When the new graphs are saved
			$result = thold_new_graphs_save(2);

			// Then it is refused without asking Cacti to create anything
			expect($result)->toBeFalse();
		}

		expect(CactiStubs::callsTo('create_complete_graph_from_template'))->toBe([])
			->and(CactiStubs::callsTo('push_out_host'))->toBe([]);
	});

	test('the wizard\'s nested selection is read even though core only accepts a flat list', function () {
		// Given the selection the wizard posts back: graph templates and data query rows nested by id
		$_POST                   = [];
		CactiStubs::$requestVars = ['selected_graphs_array' => serialize(['cg' => [5 => [5 => true]]])];
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT host_template_id', 7);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM host_template_graph', 1);
		CactiStubs::willAlwaysReturn('create_complete_graph_from_template', ['local_graph_id' => 31, 'local_data_id' => [501]]);

		// When the new graphs are saved
		$result = thold_new_graphs_save(2);

		// Then the graph is created; core's flat-list sanitizer is not the one reading it
		$created = CactiStubs::callsTo('create_complete_graph_from_template');

		expect($result['local_graph_id'])->toBe(31)
			->and($created)->toHaveCount(1)
			->and(sanitize_unserialize_selected_graphs(serialize(['cg' => [5 => [5 => true]]])))->toBeFalse();

		// And a graph template, which has no data query, is passed as an empty array: develop types that argument as array
		expect($created[0]['params'][1])->toBe([]);
	});

	test('a selection that is not exactly the wizard\'s shape creates nothing', function ($raw) {
		// Given a selection that is malformed, or that carries more than the wizard sends
		$_POST                   = [];
		CactiStubs::$requestVars = ['selected_graphs_array' => $raw];
		CactiStubs::willAlwaysReturn('create_complete_graph_from_template', ['local_graph_id' => 31, 'local_data_id' => [501]]);

		// When the new graphs are saved
		$result = thold_new_graphs_save(2);

		// Then it is refused before the device is checked and nothing is created
		expect($result)->toBeFalse()
			->and(CactiStubs::callsTo('db_fetch_cell_prepared'))->toBe([])
			->and(CactiStubs::callsTo('create_complete_graph_from_template'))->toBe([])
			->and(CactiStubs::callsTo('push_out_host'))->toBe([]);
	})->with([
		'bytes after the array'                    => [serialize(['cg' => [5 => [5 => true]]]) . 'x'],
		'no selection at all'                      => [serialize([])],
		'a type with nothing under it'             => [serialize(['cg' => []])],
		'a list instead of the two types'          => [serialize([5, 6])],
		'a graph template id of zero'              => [serialize(['cg' => [0 => [0 => true]]])],
		'a graph template id that is not a number' => [serialize(['cg' => ['abc' => ['abc' => true]]])],
		'a negative data query id'                 => [serialize(['sg' => [-4 => [10 => ['1f5708cd5afeeb0e3a67f26c8bdc6db1' => true]]]])],
		'a data query graph id of zero'            => [serialize(['sg' => [4 => [0 => ['1f5708cd5afeeb0e3a67f26c8bdc6db1' => true]]]])],
		'a data query graph without rows'          => [serialize(['sg' => [4 => [10 => true]]])],
		'a value that is not true'                 => [serialize(['cg' => [5 => [5 => '1']]])],
		'a value that is false'                    => [serialize(['cg' => [5 => [5 => false]]])],
		'a graph template given as a scalar'       => [serialize(['cg' => [5 => 5]])],
		'a data query row that is not an index'    => [serialize(['sg' => [4 => [10 => ['1 OR 1=1' => true]]]])],
		'a data query row nested one level more'   => [serialize(['sg' => [4 => [10 => ['1f5708cd5afeeb0e3a67f26c8bdc6db1' => [true]]]]])],
		'an object in place of a type'             => ['a:1:{s:2:"cg";O:8:"stdClass":0:{}}'],
		'an object for the whole selection'        => ['O:8:"stdClass":0:{}'],
		'an empty string'                          => [''],
	]);

	test('saves each selected graph type under the same data query', function () {
		$_POST = ['g_4_10_title' => 'Uplink', 'g_4_11_title' => 'Errors'];
		$first = '1f5708cd5afeeb0e3a67f26c8bdc6db1';
		$second = '916edb1c6c9d1d43d736c9999ee39c64';
		CactiStubs::$requestVars = ['selected_graphs_array' => serialize(['sg' => [4 => [10 => [$first => true], 11 => [$second => true]]]])];
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM host_snmp_query', 1);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM snmp_query_graph', 77);
		CactiStubs::willAlwaysReturn('create_complete_graph_from_template', ['local_graph_id' => 31, 'local_data_id' => [501]]);

		thold_new_graphs_save(2);

		$calls = CactiStubs::callsTo('create_complete_graph_from_template');
		$queries = array_column(array_column($calls, 'params'), 1);

		expect(array_column($queries, 'snmp_query_graph_id'))->toBe([10, 11])
			->and(array_column($queries, 'snmp_index'))->toBe(['idx-' . $first, 'idx-' . $second]);
	});

	test('every selected data query row becomes a graph on the device and is reported', function () {
		// Given two rows of data query 4 chosen for graph template 10 on device 2, with a custom graph title
		$_POST                   = ['g_4_10_title' => 'Uplink'];
		CactiStubs::$requestVars = ['selected_graphs_array' => serialize(['sg' => [4 => [10 => ['1f5708cd5afeeb0e3a67f26c8bdc6db1' => true, '916edb1c6c9d1d43d736c9999ee39c64' => true]]]])];
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM host_snmp_query', 1);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM snmp_query_graph', 77);
		CactiStubs::willAlwaysReturn('create_complete_graph_from_template', ['local_graph_id' => 31, 'local_data_id' => [501]]);

		// When the new graphs are saved
		$result = thold_new_graphs_save(2);

		// Then a graph is created from the graph template for each row, on the device
		$created = CactiStubs::callsTo('create_complete_graph_from_template');

		expect($created)->toHaveCount(2)
			->and($created[0]['sql'])->toBe('77')
			->and($created[0]['params'][0])->toBe(2)
			->and($created[0]['params'][1]['snmp_query_id'])->toBe(4)
			->and($created[0]['params'][1]['snmp_query_graph_id'])->toBe(10)
			->and(array_column(array_column($created, 'params'), 1))->toHaveCount(2)
			->and($created[0]['params'][2][10]['graph_template']['title'])->toBe('Uplink');

		// And each row is its own snmp index, the device settings are pushed to the new data source, and the administrator is told
		expect(array_column(array_column($created, 'params'), 1)[0]['snmp_index'])->toBe('idx-1f5708cd5afeeb0e3a67f26c8bdc6db1')
			->and(array_column(array_column($created, 'params'), 1)[1]['snmp_index'])->toBe('idx-916edb1c6c9d1d43d736c9999ee39c64')
			->and(array_column(CactiStubs::callsTo('push_out_host'), 'sql'))->toBe(['2', '2'])
			->and(array_column(array_column(CactiStubs::callsTo('raise_message'), 'params'), 0))->toBe(['Created graph: Traffic - eth0', 'Created graph: Traffic - eth0'])
			->and($result['local_graph_id'])->toBe(31);
	});
});

describe('Feature: the wizard only creates graphs the user may create on the device', function () {
	test('a graph template of the device template is created on the device', function () {
		// Given graph template 5 chosen for device 2, whose device template offers it
		$_POST                   = [];
		CactiStubs::$requestVars = ['selected_graphs_array' => serialize(['cg' => [5 => [5 => true]]])];
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT host_template_id', 7);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM host_template_graph', 1);
		CactiStubs::willAlwaysReturn('create_complete_graph_from_template', ['local_graph_id' => 31, 'local_data_id' => [501]]);

		// When the new graphs are saved
		$result = thold_new_graphs_save(2);

		// Then the association was checked against the device and its template, and the graph is created
		$check = array_values(array_filter(CactiStubs::callsTo('db_fetch_cell_prepared'), function ($call) {
			return strpos($call['sql'], 'host_template_graph') !== false;
		}));

		expect($check[0]['params'])->toBe([2, 5, 7, 5])
			->and(CactiStubs::callsTo('create_complete_graph_from_template'))->toHaveCount(1)
			->and($result['local_graph_id'])->toBe(31);
	});

	test('a selection the user may not create on the device creates nothing', function ($selection, $refuse) {
		// Given a selection for device 2 that fails one of the checks
		$_POST                   = [];
		CactiStubs::$requestVars = ['selected_graphs_array' => serialize($selection)];
		// The refusal is programmed first so that it wins over the associations below
		$refuse();
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM host_template_graph', 1);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM host_snmp_query', 1);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM snmp_query_graph', 1);
		CactiStubs::willAlwaysReturn('create_complete_graph_from_template', ['local_graph_id' => 31, 'local_data_id' => [501]]);

		// When the new graphs are saved
		$result = thold_new_graphs_save(2);

		// Then nothing is created and the user is told
		expect($result)->toBeFalse()
			->and(CactiStubs::callsTo('create_complete_graph_from_template'))->toBe([])
			->and(CactiStubs::callsTo('push_out_host'))->toBe([])
			->and(array_column(array_column(CactiStubs::callsTo('raise_message'), 'params'), 0))->toBe(['Permission Denied']);
	})->with([
		'a device the user may not manage' => [['cg' => [5 => [5 => true]]], function () {
			CactiStubs::willAlwaysReturn('is_device_allowed', false);
		}],
		'a user without the New Graphs realm' => [['cg' => [5 => [5 => true]]], function () {
			CactiStubs::willReturnFor('api_user_realm_auth', 'graphs_new.php', false);
		}],
		'a graph template not on the device' => [['cg' => [5 => [5 => true]]], function () {
			CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM host_graph', 0);
		}],
		'a data query not on the device' => [['sg' => [4 => [10 => ['1f5708cd5afeeb0e3a67f26c8bdc6db1' => true]]]], function () {
			CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM host_snmp_query', 0);
		}],
		'a graph row of another data query' => [['sg' => [4 => [10 => ['1f5708cd5afeeb0e3a67f26c8bdc6db1' => true]]]], function () {
			CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM snmp_query_graph', 0);
		}],
	]);

	test('a graph and threshold are not created for a device the user may not manage', function () {
		// Given the one-step form for a device the user may not manage
		CactiStubs::$requestVars = [
			'save_component_new_graphs' => '1',
			'host_id'                   => '2',
			'thold_template_id'         => '3',
			'selected_graphs_array'     => serialize(['cg' => [5 => [5 => true]]]),
		];
		CactiStubs::willAlwaysReturn('is_device_allowed', false);

		// When it is saved
		$return_url = null;
		$result     = save_thold($return_url);

		// Then it is refused before anything is read or created
		expect($result)->toBeFalse()
			->and(CactiStubs::callsTo('db_fetch_row_prepared'))->toBe([])
			->and(CactiStubs::callsTo('create_complete_graph_from_template'))->toBe([])
			->and(CactiStubs::callsTo('sql_save'))->toBe([])
			->and(array_column(array_column(CactiStubs::callsTo('raise_message'), 'params'), 0))->toBe(['Permission Denied']);
	});
});