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
// tests/Behaviour/GraphWizardTest.php, so whichever file loads first serves both.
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

final class ThresholdWizardAuthorizationTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
		self::loadPluginSource('includes/webapi.php');
	}

	/**
	 * Point the Cacti root at a throw-away directory whose lib/html_graph.php
	 * is empty, so the wizard's include of Cacti's graph helper library
	 * defines nothing (the form helpers are doubles here).
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		CactiStubs::reset();

		$root = $this->wizardRoot();

		if (!is_dir($root . '/lib')) {
			mkdir($root . '/lib', 0777, true);
		}

		file_put_contents($root . '/lib/html_graph.php', "<?php\n");

		$GLOBALS['config']['base_path'] = $root;
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void {
		$GLOBALS['config']['base_path'] = $GLOBALS['__test_original_base_path'];
		unset($GLOBALS['thold_test_selected_theme']);

		$root = $this->wizardRoot();

		@unlink($root . '/lib/html_graph.php');
		@rmdir($root . '/lib');
		@rmdir($root);

		parent::tearDown();
	}

	/**
	 * @return string
	 */
	private function wizardRoot() {
		return sys_get_temp_dir() . '/thold-wizard-auth-' . getmypid();
	}

	/**
	 * Draw the wizard and return what it printed.
	 *
	 * @return string
	 */
	private function drawWizard() {
		ob_start();

		try {
			thold_wizard();
		} finally {
			$output = (string) ob_get_clean();
		}

		return $output;
	}

	/**
	 * The SQL of every query of the given kind the wizard ran.
	 *
	 * @param string $fn
	 *
	 * @return string
	 */
	private function queries($fn) {
		return implode("\n", array_column(CactiStubs::callsTo($fn), 'sql'));
	}

	/**
	 * The messages the wizard raised.
	 *
	 * @return array<int, string>
	 */
	private function messages() {
		return array_column(array_column(CactiStubs::callsTo('raise_message'), 'params'), 0);
	}

	/**
	 * Every read the wizard made that was keyed on the given device id, by
	 * query parameter or by an id written into the SQL.
	 *
	 * @param int $device_id
	 *
	 * @return array<int, string>
	 */
	private function readsForDevice($device_id) {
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

	/**
	 * Program device 3, the data query rows the wizard lists for it, its
	 * device template and its description.
	 *
	 * @return void
	 */
	private function deviceThree() {
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT sort_field', 'ifName');
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM host_snmp_cache', [['id' => '1', 'name' => 'eth0']]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT host_template_id FROM host WHERE', 6);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT description FROM host WHERE', 'core-router');
	}

	/**
	 * The fields of the last form the wizard drew.
	 *
	 * @return array<string, mixed>
	 */
	private function lastFormFields() {
		$calls = CactiStubs::callsTo('draw_edit_form');

		return $calls[count($calls) - 1]['params'];
	}

	/**
	 * The device and device template each graph creation form was drawn for.
	 *
	 * @return array<int, array<int, mixed>>
	 */
	private function customDataDevices() {
		return array_map(static function ($call) {
			return array_slice($call['params'], 0, 2);
		}, CactiStubs::callsTo('html_graph_custom_data'));
	}

	/**
	 * Program graph 9 on device 3, with one data source, as the wizard reads it.
	 *
	 * @return void
	 */
	private function graphNineOnDeviceThree() {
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

	/**
	 * Opening the wizard for a graph the user may not view reads nothing about
	 * the graph and reports the refusal.
	 *
	 * @return void
	 */
	public function testWizardForOneGraphIsRefusedForAForbiddenGraph(): void {
		CactiStubs::$allowedGraphs = [2];
		CactiStubs::$requestVars   = ['usetemplate' => '1', 'local_graph_id' => '9'];
		$this->graphNineOnDeviceThree();

		$output = $this->drawWizard();

		$this->assertSame([], CactiStubs::callsTo('db_fetch_row_prepared'), 'The graph is checked before it is read.');
		$this->assertSame([], CactiStubs::callsTo('db_fetch_cell_prepared'), 'The data sources of the graph are not read.');
		$this->assertSame([], CactiStubs::callsTo('draw_edit_form'));
		$this->assertStringNotContainsString('local_graph_id=9', $output);
		$this->assertSame(['Permission Denied'], $this->messages());
	}

	/**
	 * Opening the wizard for a graph the user may view reads the graph and its
	 * data sources.
	 *
	 * @return void
	 */
	public function testWizardForOneGraphProceedsForAPermittedGraph(): void {
		CactiStubs::$allowedGraphs = [9];
		CactiStubs::$requestVars   = ['usetemplate' => '1', 'local_graph_id' => '9'];
		$this->graphNineOnDeviceThree();

		$this->drawWizard();

		$this->assertStringContainsString('FROM graph_local', $this->queries('db_fetch_row_prepared'));
		$this->assertStringContainsString('FROM data_local', $this->queries('db_fetch_cell_prepared'));
		$this->assertNotContains('Permission Denied', $this->messages());
	}

	/**
	 * Choosing a graph the user may not view in the non-templated path offers
	 * none of its data sources and does not show it.
	 *
	 * @return void
	 */
	public function testChosenGraphIsRefusedForAForbiddenGraph(): void {
		CactiStubs::$allowedGraphs = [2];
		CactiStubs::$requestVars   = ['type_id' => 'thold', 'my_host_id' => '3', 'local_graph_id' => '9'];
		$this->graphNineOnDeviceThree();

		$output = $this->drawWizard();

		$this->assertStringNotContainsString('data_template_rrd', $this->queries('db_fetch_cell') . $this->queries('db_fetch_assoc'));
		$this->assertStringNotContainsString('local_graph_id=9', $output);

		$calls  = CactiStubs::callsTo('draw_edit_form');
		$fields = $calls[count($calls) - 1]['params'];

		$this->assertArrayNotHasKey('data_template_rrd_id', $fields);
		$this->assertSame(['Permission Denied'], $this->messages());
	}

	/**
	 * A graph the user may not view is not shown in the templated path for a
	 * data query device either.
	 *
	 * @return void
	 */
	public function testTemplatedPathDoesNotShowAForbiddenGraph(): void {
		CactiStubs::$allowedGraphs = [2];
		CactiStubs::$requestVars   = ['type_id' => 'template', 'thold_template_id' => '5', 'my_host_id' => '3', 'data_query_id' => '4', 'local_graph_id' => '9'];

		$output = $this->drawWizard();

		$this->assertStringNotContainsString('local_graph_id=9', $output);
		$this->assertSame(['Permission Denied'], $this->messages());
	}

	/**
	 * Choosing a graph the user may view in the non-templated path offers its
	 * data sources and shows it.
	 *
	 * @return void
	 */
	public function testChosenGraphProceedsForAPermittedGraph(): void {
		CactiStubs::$allowedGraphs = [9];
		CactiStubs::$requestVars   = ['type_id' => 'thold', 'my_host_id' => '3', 'local_graph_id' => '9'];
		$this->graphNineOnDeviceThree();

		$output = $this->drawWizard();

		$calls  = CactiStubs::callsTo('draw_edit_form');
		$fields = $calls[count($calls) - 1]['params'];

		$this->assertSame([41 => 'traffic_in'], $fields['data_template_rrd_id']['array']);
		$this->assertStringContainsString('local_graph_id=9', $output);
		$this->assertNotContains('Permission Denied', $this->messages());
	}

	/**
	 * The final non-templated step renders a plain title and explains both creation paths.
	 *
	 * @return void
	 */
	public function testReadyNonTemplatedWizardRendersAPlainTitle(): void {
		CactiStubs::$allowedGraphs = [9];
		CactiStubs::$requestVars = [
			'type_id' => 'thold',
			'my_host_id' => '3',
			'local_graph_id' => '9',
			'data_template_rrd_id' => '41'
		];
		$this->graphNineOnDeviceThree();

		$output = $this->drawWizard();
		$boxes = CactiStubs::callsTo('html_start_box');

		$this->assertSame("Threshold Creation Wizard [ Press 'Create' to Create your Threshold ]", $boxes[0]['params'][0]);
		$this->assertStringNotContainsString('<font', $output);
	}

	/**
	 * Choosing a device the user may not view in the templated path for a
	 * data query lists none of its data query rows and does not read its
	 * device template.
	 *
	 * @return void
	 */
	public function testTemplatedDataQueryPathReadsNothingForAForbiddenDevice(): void {
		CactiStubs::willAlwaysReturn('is_device_allowed', false);
		CactiStubs::$requestVars = ['type_id' => 'template', 'thold_template_id' => '5', 'graph_template_id' => '7', 'my_host_id' => '3', 'data_query_id' => '4', 'snmp_index' => '1'];
		$this->deviceThree();

		$this->drawWizard();

		$this->assertSame([], $this->readsForDevice(3));
		$this->assertArrayNotHasKey('snmp_index', $this->lastFormFields());
		$this->assertSame([], CactiStubs::callsTo('html_graph_custom_data'));
		$this->assertSame(['Permission Denied'], $this->messages());
	}

	/**
	 * Choosing a device the user may view in the templated path for a data
	 * query lists its data query rows and reads its device template.
	 *
	 * @return void
	 */
	public function testTemplatedDataQueryPathProceedsForAPermittedDevice(): void {
		CactiStubs::$requestVars = ['type_id' => 'template', 'thold_template_id' => '5', 'graph_template_id' => '7', 'my_host_id' => '3', 'data_query_id' => '4', 'snmp_index' => '1'];
		$this->deviceThree();

		$this->drawWizard();

		$this->assertSame(['3'], array_column(CactiStubs::callsTo('is_device_allowed'), 'sql'));
		$this->assertSame(['noneselected' => 'Select an Available Item', '1' => 'eth0'], $this->lastFormFields()['snmp_index']['array']);
		$this->assertSame([['3', 6]], $this->customDataDevices());
		$this->assertNotContains('Permission Denied', $this->messages());
	}

	/**
	 * Choosing a device the user may not view in the templated path for a
	 * graph template does not read its device template.
	 *
	 * @return void
	 */
	public function testTemplatedGraphTemplatePathReadsNothingForAForbiddenDevice(): void {
		CactiStubs::willAlwaysReturn('is_device_allowed', false);
		CactiStubs::$requestVars = ['type_id' => 'template', 'thold_template_id' => '5', 'graph_template_id' => '7', 'my_host_id' => '3', 'data_query_id' => '0'];
		$this->deviceThree();

		$this->drawWizard();

		$this->assertSame([], $this->readsForDevice(3));
		$this->assertSame([], CactiStubs::callsTo('html_graph_custom_data'));
		$this->assertSame(['Permission Denied'], $this->messages());
	}

	/**
	 * Choosing a device the user may view in the templated path for a graph
	 * template reads its device template for the graph to be created.
	 *
	 * @return void
	 */
	public function testTemplatedGraphTemplatePathProceedsForAPermittedDevice(): void {
		CactiStubs::$requestVars = ['type_id' => 'template', 'thold_template_id' => '5', 'graph_template_id' => '7', 'my_host_id' => '3', 'data_query_id' => '0'];
		$this->deviceThree();

		$this->drawWizard();

		$this->assertSame([['3', 6]], $this->customDataDevices());
		$this->assertNotContains('Permission Denied', $this->messages());
	}

	/**
	 * Choosing a device the user may not view in the non-templated path does
	 * not read its description or list its graphs.
	 *
	 * @return void
	 */
	public function testNonTemplatedPathReadsNothingForAForbiddenDevice(): void {
		CactiStubs::willAlwaysReturn('is_device_allowed', false);
		CactiStubs::$requestVars = ['type_id' => 'thold', 'graph_template_id' => '7', 'my_host_id' => '3'];
		$this->deviceThree();

		$this->drawWizard();

		$fields = $this->lastFormFields();

		$this->assertSame([], $this->readsForDevice(3));
		$this->assertSame('', $fields['my_host_id']['id']);
		$this->assertArrayNotHasKey('local_graph_id', $fields);
		$this->assertSame(['Permission Denied'], $this->messages());
	}

	/**
	 * Choosing a device the user may view in the non-templated path shows its
	 * description and lists its graphs.
	 *
	 * @return void
	 */
	public function testNonTemplatedPathProceedsForAPermittedDevice(): void {
		CactiStubs::$requestVars = ['type_id' => 'thold', 'graph_template_id' => '7', 'my_host_id' => '3'];
		$this->deviceThree();

		$this->drawWizard();

		$fields = $this->lastFormFields();

		$this->assertSame('3', $fields['my_host_id']['id']);
		$this->assertSame('core-router', $fields['my_host_id']['value']);
		$this->assertArrayHasKey('local_graph_id', $fields);
		$this->assertSame(['gl.host_id=3'], array_column(CactiStubs::callsTo('get_allowed_graphs'), 'sql'));
		$this->assertNotContains('Permission Denied', $this->messages());
	}

	/**
	 * Program threshold template 5 for graph template 7, which belongs to data
	 * query 4 on device template 6.
	 *
	 * @return void
	 */
	private function dataQueryTemplate() {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT DISTINCT gt.id, gt.name', [['id' => 7, 'name' => 'Interface Traffic']]);
		CactiStubs::willReturnFor('db_fetch_cell', 'SELECT snmp_query_id', 4);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM host_template_snmp_query', [['id' => 6]]);
	}

	/**
	 * Program threshold template 5 for graph template 7, not a data query
	 * graph, which devices 2 and 3 do not have yet.
	 *
	 * @return void
	 */
	private function graphTemplateOnDevicesTwoAndThree() {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT DISTINCT gt.id, gt.name', [['id' => 7, 'name' => 'CPU Usage']]);
		CactiStubs::willReturnFor('db_fetch_assoc', 'SELECT DISTINCT rs.id', [['id' => 2], ['id' => 3]]);
	}

	/**
	 * The templated path offers, for a data query graph template, only the
	 * devices of a matching device template that the user may view.
	 *
	 * @return void
	 */
	public function testTemplatedDataQueryPickerOffersOnlyPermittedDevices(): void {
		CactiStubs::$requestVars = ['type_id' => 'template', 'thold_template_id' => '5', 'graph_template_id' => '7'];
		$this->dataQueryTemplate();
		// Device 2 may be viewed; device 3, of the same device template, may not.
		CactiStubs::willAlwaysReturn('get_allowed_devices', [['id' => 2, 'description' => 'edge-router']]);

		$this->drawWizard();

		$picker = $this->lastFormFields()['my_host_id'];

		$this->assertSame([2 => 'edge-router'], $picker['array']);
		$this->assertArrayNotHasKey('sql', $picker);
		// The wizard's unfiltered device lookup at its start draws nothing, so only the picker's filter is checked.
		$this->assertContains('h.host_template_id IN(6)', array_column(CactiStubs::callsTo('get_allowed_devices'), 'sql'));
	}

	/**
	 * The templated path offers, for a graph template, only the devices still
	 * without the graph that the user may view.
	 *
	 * @return void
	 */
	public function testTemplatedGraphTemplatePickerOffersOnlyPermittedDevices(): void {
		CactiStubs::$requestVars = ['type_id' => 'template', 'thold_template_id' => '5', 'graph_template_id' => '7'];
		$this->graphTemplateOnDevicesTwoAndThree();
		CactiStubs::willAlwaysReturn('get_allowed_devices', [['id' => 2, 'description' => 'edge-router']]);

		$this->drawWizard();

		$picker = $this->lastFormFields()['my_host_id'];

		$this->assertSame([2 => 'edge-router'], $picker['array']);
		$this->assertArrayNotHasKey('sql', $picker);
		// The wizard's unfiltered device lookup at its start draws nothing, so only the picker's filter is checked.
		$this->assertContains('h.id IN (2, 3)', array_column(CactiStubs::callsTo('get_allowed_devices'), 'sql'));
	}

	/**
	 * A data query no device template carries leaves the templated list
	 * unfiltered by template, and it still offers only devices the user may
	 * view.
	 *
	 * @return void
	 */
	public function testTemplatedPickerWithoutATemplateFilterOffersOnlyPermittedDevices(): void {
		CactiStubs::$requestVars = ['type_id' => 'template', 'thold_template_id' => '5', 'graph_template_id' => '7'];
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT DISTINCT gt.id, gt.name', [['id' => 7, 'name' => 'Interface Traffic']]);
		CactiStubs::willReturnFor('db_fetch_cell', 'SELECT snmp_query_id', 4);
		CactiStubs::willAlwaysReturn('get_allowed_devices', [['id' => 2, 'description' => 'edge-router']]);

		$this->drawWizard();

		$picker = $this->lastFormFields()['my_host_id'];

		$this->assertSame([2 => 'edge-router'], $picker['array']);
		$this->assertArrayNotHasKey('sql', $picker);
		$this->assertSame(['', ''], array_column(CactiStubs::callsTo('get_allowed_devices'), 'sql'));
	}

	/**
	 * The classic theme's non-templated device list asks Cacti for the
	 * devices of the graph template's device templates in a filter Cacti can
	 * use: Cacti adds its own AND and names the host table h.
	 *
	 * @return void
	 */
	public function testClassicThemeDeviceListFiltersByDeviceTemplate(): void {
		$GLOBALS['thold_test_selected_theme'] = 'classic';
		CactiStubs::$requestVars = ['type_id' => 'thold', 'graph_template_id' => '7'];
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM host_template_graph', [['host_template_id' => 6], ['host_template_id' => 9]]);
		CactiStubs::willAlwaysReturn('get_allowed_devices', [['id' => 2, 'description' => 'edge-router']]);

		$this->drawWizard();

		$this->assertSame([2 => 'edge-router'], $this->lastFormFields()['my_host_id']['array']);
		$this->assertContains('h.host_template_id IN (6, 9)', array_column(CactiStubs::callsTo('get_allowed_devices'), 'sql'));
	}

	/**
	 * With no device template for the graph template, the classic theme's
	 * device list is not narrowed by template, as before.
	 *
	 * @return void
	 */
	public function testClassicThemeDeviceListWithoutDeviceTemplatesIsUnfiltered(): void {
		$GLOBALS['thold_test_selected_theme'] = 'classic';
		CactiStubs::$requestVars = ['type_id' => 'thold', 'graph_template_id' => '7'];
		CactiStubs::willAlwaysReturn('get_allowed_devices', [['id' => 2, 'description' => 'edge-router']]);

		$this->drawWizard();

		$filters = array_column(CactiStubs::callsTo('get_allowed_devices'), 'sql');

		$this->assertSame([2 => 'edge-router'], $this->lastFormFields()['my_host_id']['array']);
		$this->assertNotEmpty($filters);
		$this->assertSame([''], array_values(array_unique($filters)));
	}
}
