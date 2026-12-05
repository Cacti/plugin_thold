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
 * non-templated path.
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

if (!function_exists('get_allowed_devices')) {
	function get_allowed_devices($sql_where = '', $sql_order = 'description', $sql_limit = '', &$total_rows = 0, $user_id = 0, $device_id = 0) {
		CactiStubs::record('get_allowed_devices', (string) $sql_where);

		return CactiStubs::nextReturn('get_allowed_devices', []);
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
}
