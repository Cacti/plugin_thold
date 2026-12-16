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
final class ThresholdObjectAuthorizationTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
		self::loadPluginSource('includes/webapi.php');
	}

	/**
	 * @return void
	 */
	protected function setUp(): void {
		CactiStubs::reset();
		CactiStubs::willAlwaysReturn('api_user_realm_auth', true);
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void {
		unset($_SESSION['sess_user_id']);

		parent::tearDown();
	}

	/**
	 * The stored row of an existing threshold, as is_thold_allowed() reads it.
	 *
	 * @param int $graph_id The graph stored on the row.
	 * @param int $data_id  The data source stored on the row.
	 *
	 * @return void
	 */
	private function thresholdRow($graph_id, $data_id = 0) {
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT local_graph_id, local_data_id', [
			'local_graph_id' => $graph_id,
			'local_data_id'  => $data_id,
		]);
	}

	/**
	 * The graph that displays a data source, when the row stores none.
	 *
	 * @param int $graph_id
	 *
	 * @return void
	 */
	private function dataSourceDisplayedOn($graph_id) {
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT gti.local_graph_id', $graph_id);
	}

	/**
	 * How many writes set the per-threshold enable flag.
	 *
	 * @return int
	 */
	private function enableFlagUpdates(): int {
		return $this->writesMentioning('thold_per_enabled');
	}

	/**
	 * How many writes touch the acknowledgment flag.
	 *
	 * @return int
	 */
	private function acknowledgmentUpdates(): int {
		return $this->writesMentioning('acknowledgment');
	}

	/**
	 * @param string $column
	 *
	 * @return int
	 */
	private function writesMentioning($column): int {
		$count = 0;

		foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
			if (strpos($call['sql'], $column) !== false) {
				$count++;
			}
		}

		return $count;
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function toggleActions(): array {
		return [
			'disable' => ['thold_threshold_disable'],
			'enable'  => ['thold_threshold_enable'],
		];
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function acknowledgeActions(): array {
		return [
			'acknowledge' => ['thold_threshold_ack'],
			'suspend'     => ['thold_threshold_suspend_ack'],
			'resume'      => ['thold_threshold_resume_ack'],
		];
	}

	/**
	 * A user who may not see the threshold's graph cannot toggle it.
	 *
	 * @dataProvider toggleActions
	 *
	 * @param string $function
	 *
	 * @return void
	 */
	public function testToggleIsRefusedForAForbiddenGraph($function): void {
		$this->thresholdRow(42);
		CactiStubs::willAlwaysReturn('is_graph_allowed', false);

		$function(7);

		$this->assertSame(0, $this->enableFlagUpdates(),
			'A forbidden threshold must not be updated.');
	}

	/**
	 * The same action still works on a permitted graph.
	 *
	 * @dataProvider toggleActions
	 *
	 * @param string $function
	 *
	 * @return void
	 */
	public function testToggleIsAppliedForAPermittedGraph($function): void {
		$this->thresholdRow(42);
		CactiStubs::willAlwaysReturn('is_graph_allowed', true);

		$function(7);

		$this->assertSame(1, $this->enableFlagUpdates(),
			'A permitted threshold must be updated.');
	}

	/**
	 * A threshold with no graph on its row and none for its data source has no
	 * graph to check, so it is refused for every user.
	 *
	 * @dataProvider toggleActions
	 *
	 * @param string $function
	 *
	 * @return void
	 */
	public function testToggleIsRefusedForAThresholdWithNoGraph($function): void {
		$this->thresholdRow(0, 7);
		$this->dataSourceDisplayedOn(0);
		CactiStubs::willAlwaysReturn('is_graph_allowed', true);

		$function(7);

		$this->assertSame(0, $this->enableFlagUpdates());
	}

	/**
	 * A threshold with no graph on its row is checked against the graph that
	 * displays its data source.
	 *
	 * @dataProvider toggleActions
	 *
	 * @param string $function
	 *
	 * @return void
	 */
	public function testToggleChecksTheDataSourceGraphWhenTheRowHasNone($function): void {
		$this->thresholdRow(0, 7);
		$this->dataSourceDisplayedOn(9);

		CactiStubs::$allowedGraphs = [9];
		$function(7);
		$this->assertSame(1, $this->enableFlagUpdates(), 'A permitted data source graph allows the action.');

		CactiStubs::$allowedGraphs = [2];
		$function(7);
		$this->assertSame(1, $this->enableFlagUpdates(), 'A forbidden data source graph must not allow it.');
	}

	/**
	 * An unknown threshold id has no graph to check.
	 *
	 * @return void
	 */
	public function testToggleIsRefusedForAnUnknownThreshold(): void {
		CactiStubs::willAlwaysReturn('is_graph_allowed', true);

		thold_threshold_enable(99);

		$this->assertSame(0, $this->enableFlagUpdates());
	}

	/**
	 * Acknowledgment actions apply the same check to a threshold with no graph.
	 *
	 * @dataProvider acknowledgeActions
	 *
	 * @param string $function
	 *
	 * @return void
	 */
	public function testAcknowledgeIsRefusedForAThresholdWithNoGraph($function): void {
		$this->thresholdRow(0, 0);
		CactiStubs::willAlwaysReturn('is_graph_allowed', true);

		$function(7);

		$this->assertSame(0, $this->acknowledgmentUpdates());
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function emptyGraphIds(): array {
		return [
			'zero'         => [0],
			'null'         => [null],
			'empty string' => [''],
			'false'        => [false],
		];
	}

	/**
	 * An empty graph id is not permitted, whatever the framework answers.
	 *
	 * @dataProvider emptyGraphIds
	 *
	 * @param mixed $graph_id
	 *
	 * @return void
	 */
	public function testAnEmptyGraphIdIsNotPermitted($graph_id): void {
		CactiStubs::willAlwaysReturn('is_graph_allowed', true);

		$this->assertFalse(is_thold_allowed_graph($graph_id));
		$this->assertSame([], CactiStubs::callsTo('is_graph_allowed'));
	}

	/**
	 * Request values of the threshold edit form, with the given overrides.
	 *
	 * @param array<string, string> $overrides
	 *
	 * @return void
	 */
	private function saveRequest(array $overrides = []) {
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

	/**
	 * The lookups save_thold() makes about the chosen data source.
	 *
	 * @param int            $local_data_id The data source's local data id.
	 * @param array<int,int> $owner_graphs  The graphs that display it.
	 *
	 * @return void
	 */
	private function dataSourceOnGraphs($local_data_id, array $owner_graphs) {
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

	/**
	 * Run save_thold() and assert that it refused without writing.
	 *
	 * @param string $reason
	 *
	 * @return void
	 */
	private function assertSaveRefused($reason) {
		$return_url = null;

		$this->assertFalse(save_thold($return_url), $reason);
		$this->assertSame([], CactiStubs::callsTo('sql_save'), 'Nothing may be written when the save is refused.');
	}

	/**
	 * A new threshold on a graph the user may not view is refused before
	 * anything is written.
	 *
	 * @return void
	 */
	public function testNewThresholdOnAForbiddenGraphIsRefused(): void {
		$this->saveRequest(['host_id' => '2', 'local_graph_id' => '6', 'thold_hi' => '90', 'thold_low' => '10']);
		$this->dataSourceOnGraphs(7, [6]);
		CactiStubs::willAlwaysReturn('is_graph_allowed', false);

		$this->assertSaveRefused('A new threshold on a forbidden graph must be rejected.');
	}

	/**
	 * A threshold on a permitted graph is refused when the chosen data source is
	 * displayed only on graphs the user may not view.
	 *
	 * @return void
	 */
	public function testExistingThresholdCannotRebindAForbiddenDataSource(): void {
		// The threshold is on graph 2 (allowed); the chosen data source lives
		// on graph 6 only (forbidden).
		CactiStubs::$allowedGraphs = [2];
		$this->saveRequest(['id' => '1']);
		$this->thresholdRow(2);
		$this->dataSourceOnGraphs(7, [6]);

		$this->assertSaveRefused('Re-binding to a forbidden data source must be rejected.');
	}

	/**
	 * The saved host_id is derived from the authorized data source, not taken
	 * from the request, so it always matches the device of the data the
	 * threshold watches.
	 *
	 * @return void
	 */
	public function testHostIdIsDerivedFromTheDataSourceNotTheRequest(): void {
		// Allowed to create on graph 2; the data source (local_data_id 2) lives
		// on device 1, while the request carries host_id = 2.
		CactiStubs::$allowedGraphs = [2];
		$this->saveRequest([
			'host_id'              => '2',
			'my_host_id'           => '2',
			'local_data_id'        => '2',
			'data_template_rrd_id' => '11',
			'thold_hi'             => '90',
			'thold_low'            => '10',
		]);
		$this->dataSourceOnGraphs(2, [2]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_local', 1);

		$return_url = null;

		$this->assertSame(1, save_thold($return_url), 'A legitimate create must still succeed.');

		$saves = CactiStubs::callsTo('sql_save');

		$this->assertCount(1, $saves);
		$this->assertSame(1, (int) $saves[0]['params']['host_id'],
			'host_id must come from the data source (device 1), not the request value.');
	}

	/**
	 * A new threshold saved with no graph in the request (the first save from
	 * the threshold wizard) is checked against the graph of its data source.
	 *
	 * @return void
	 */
	public function testNewThresholdWithNoRequestedGraphIsSavedForAPermittedDataSource(): void {
		CactiStubs::$allowedGraphs = [2];
		$this->saveRequest(['local_graph_id' => '0']);
		$this->dataSourceOnGraphs(7, [2]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_local', 1);
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT DISTINCT local_graph_id, graph_template_id', [
			'local_graph_id'    => 2,
			'graph_template_id' => 5,
		]);

		$return_url = null;

		$this->assertSame(1, save_thold($return_url));
		$this->assertCount(1, CactiStubs::callsTo('sql_save'));
	}

	/**
	 * An existing threshold is checked against the graph stored on its row; the
	 * graph in the request is not used for that check.
	 *
	 * @return void
	 */
	public function testExistingThresholdIsCheckedAgainstItsStoredGraph(): void {
		// The caller may see graph 2 but not graph 6; threshold 2 is stored on
		// graph 6.
		CactiStubs::$allowedGraphs = [2];
		$this->saveRequest(['id' => '2', 'local_data_id' => '2', 'data_template_rrd_id' => '11']);
		$this->thresholdRow(6);
		$this->dataSourceOnGraphs(2, [2]);

		$this->assertSaveRefused('A threshold on a forbidden graph must not be writable.');
	}

	/**
	 * A stored row with no graph and no data source graph has nothing to check,
	 * so saving it is refused.
	 *
	 * @return void
	 */
	public function testExistingThresholdWithNoGraphIsRefused(): void {
		CactiStubs::willAlwaysReturn('is_graph_allowed', true);
		$this->saveRequest(['id' => '3']);
		$this->thresholdRow(0, 0);
		$this->dataSourceOnGraphs(7, [2]);

		$this->assertSaveRefused('A stored threshold with no graph must not be writable.');
	}

	/**
	 * A new threshold is refused when its data source is displayed only on
	 * graphs the user may not view, even if the requested graph is permitted.
	 *
	 * @return void
	 */
	public function testNewThresholdCannotBindAForbiddenDataSource(): void {
		CactiStubs::$allowedGraphs = [2];
		$this->saveRequest();
		$this->dataSourceOnGraphs(7, [6]);

		$this->assertSaveRefused('A new threshold on a forbidden data source must be rejected.');
	}

	/**
	 * Leaving out data_template_rrd_id does not skip the data source check: the
	 * posted data source must still be on a graph the user may view.
	 *
	 * @return void
	 */
	public function testADataSourcePostedWithoutItsRrdIdIsStillChecked(): void {
		CactiStubs::$allowedGraphs = [2];
		$this->saveRequest(['data_template_rrd_id' => '']);
		$this->dataSourceOnGraphs(7, [6]);

		$this->assertSaveRefused('A data source on a forbidden graph must be rejected without its rrd id too.');
	}

	/**
	 * What the edit form checks for a threshold, as thold_edit() builds it.
	 *
	 * @param array<string, int> $overrides
	 *
	 * @return array<string, int>
	 */
	private function editFormThreshold(array $overrides = []): array {
		return $overrides + [
			'id'                   => 0,
			'local_data_id'        => 7,
			'local_graph_id'       => 2,
			'data_template_rrd_id' => 18,
		];
	}

	/**
	 * The data source item belongs to a data source (by default 7, the one the
	 * form requests) and is displayed on graph 2 and on no other.
	 *
	 * @param int $item_data_id The local data source id the item belongs to.
	 *
	 * @return void
	 */
	private function dataSourceItemIsOnGraph2(int $item_data_id = 7) {
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_template_rrd', $item_data_id);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT COUNT(*)', function () {
			$calls = CactiStubs::callsTo('db_fetch_cell_prepared');

			return (int) end($calls)['params'][1] === 2 ? 1 : 0;
		});
	}

	/**
	 * Discard programmed answers and let the framework allow any graph, with no
	 * graph displaying the data source.
	 *
	 * @return void
	 */
	private function resetWithNoDataSourceGraph() {
		CactiStubs::reset();
		CactiStubs::willAlwaysReturn('is_graph_allowed', true);
		$this->dataSourceDisplayedOn(0);
	}

	/**
	 * Opening the form for a new threshold is allowed on a permitted graph the
	 * data source is displayed on.
	 *
	 * @return void
	 */
	public function testEditFormForANewThresholdIsAllowedOnAPermittedGraph(): void {
		CactiStubs::$allowedGraphs = [2];
		$this->dataSourceItemIsOnGraph2();

		$this->assertTrue(thold_edit_allowed($this->editFormThreshold()));
	}

	/**
	 * Opening the form for a new threshold is refused on a graph the user may
	 * not view.
	 *
	 * @return void
	 */
	public function testEditFormForANewThresholdIsRefusedOnAForbiddenGraph(): void {
		CactiStubs::$allowedGraphs = [2];
		$this->dataSourceItemIsOnGraph2();

		$this->assertFalse(thold_edit_allowed($this->editFormThreshold(['local_graph_id' => 6])));
	}

	/**
	 * Opening the form for a new threshold is refused when the chosen data
	 * source is not displayed on the permitted graph.
	 *
	 * @return void
	 */
	public function testEditFormForANewThresholdIsRefusedForADataSourceOffTheGraph(): void {
		CactiStubs::$allowedGraphs = [2, 6];
		$this->dataSourceItemIsOnGraph2();

		$this->assertFalse(thold_edit_allowed($this->editFormThreshold(['local_graph_id' => 6])));
	}

	/**
	 * Opening the form for a new threshold is refused when the chosen data
	 * source item belongs to a different data source than the one requested.
	 *
	 * @return void
	 */
	public function testEditFormForANewThresholdIsRefusedForAnItemOfAnotherDataSource(): void {
		CactiStubs::$allowedGraphs = [2];
		$this->dataSourceItemIsOnGraph2(9);

		$this->assertFalse(thold_edit_allowed($this->editFormThreshold()));
	}

	/**
	 * With no graph in the request, the form uses the data source's graph.
	 *
	 * @return void
	 */
	public function testEditFormForANewThresholdUsesTheDataSourceGraphWhenNoneIsGiven(): void {
		CactiStubs::$allowedGraphs = [2];
		$this->dataSourceItemIsOnGraph2();
		$this->dataSourceDisplayedOn(2);

		$this->assertTrue(thold_edit_allowed($this->editFormThreshold(['local_graph_id' => 0])));

		$this->resetWithNoDataSourceGraph();

		$this->assertFalse(thold_edit_allowed($this->editFormThreshold(['local_graph_id' => 0, 'local_data_id' => 0])),
			'No graph for the request means nothing to check.');
	}

	/**
	 * An existing threshold is checked against its own graph.
	 *
	 * @return void
	 */
	public function testEditFormForAnExistingThresholdIsCheckedAgainstItsOwnGraph(): void {
		CactiStubs::$allowedGraphs = [2];

		$this->assertTrue(thold_edit_allowed($this->editFormThreshold(['id' => 5])));
		$this->assertFalse(thold_edit_allowed($this->editFormThreshold(['id' => 5, 'local_graph_id' => 6])));
		$this->assertSame([], CactiStubs::callsTo('db_fetch_cell_prepared'),
			'An existing threshold is not matched to a data source again.');
	}

	/**
	 * An existing threshold with no stored graph is checked against its data
	 * source's graph, and refused when there is none.
	 *
	 * @return void
	 */
	public function testEditFormForAnExistingThresholdWithNoGraphUsesTheDataSourceGraph(): void {
		CactiStubs::$allowedGraphs = [9];
		$this->dataSourceDisplayedOn(9);

		$this->assertTrue(thold_edit_allowed($this->editFormThreshold(['id' => 5, 'local_graph_id' => 0])));

		$this->resetWithNoDataSourceGraph();

		$this->assertFalse(thold_edit_allowed($this->editFormThreshold(['id' => 5, 'local_graph_id' => 0])));
	}

	/**
	 * Run the single-graph "create from template" action for a graph.
	 *
	 * @param int $local_graph_id
	 *
	 * @return void
	 */
	private function addFromTemplateForGraph($local_graph_id, $method = 'POST') {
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

	/**
	 * Creating thresholds from a template for one graph is refused for a graph
	 * the user may not view.
	 *
	 * @return void
	 */
	public function testSingleGraphTemplateAddIsRefusedForAForbiddenGraph(): void {
		CactiStubs::$allowedGraphs = [2];

		$this->addFromTemplateForGraph(6);

		$this->assertSame([], CactiStubs::callsTo('sql_save'), 'Nothing may be written for a graph the user may not view.');
		$this->assertSame([], CactiStubs::callsTo('db_fetch_row_prepared'), 'The graph is checked before the template is read.');
		$this->assertSame(['Permission Denied'], array_column(array_column(CactiStubs::callsTo('raise_message'), 'params'), 0));
	}

	/**
	 * The same action goes on to read the template for a graph the user may
	 * view.
	 *
	 * @return void
	 */
	public function testSingleGraphTemplateAddProceedsForAPermittedGraph(): void {
		CactiStubs::$allowedGraphs = [2];
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_template', $this->thresholdTemplate());
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT dtr.local_data_id', ['data_template_id' => 2, 'local_data_id' => 7, 'host_id' => 1, 'graph_template_id' => 5]);

		$this->addFromTemplateForGraph(2);

		$this->assertNotSame([], CactiStubs::callsTo('db_fetch_row_prepared'));
		$this->assertNotContains('Permission Denied', array_column(array_column(CactiStubs::callsTo('raise_message'), 'params'), 0));
	}

	/**
	 * The data template and field names are template settings, so the success
	 * message escapes them before it is shown as HTML.
	 *
	 * @return void
	 */
	public function testTheCreatedMessageEscapesTheTemplateNames(): void {
		CactiStubs::$allowedGraphs = [2];
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_template', $this->thresholdTemplate());
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT dtr.local_data_id', ['data_template_id' => 2, 'local_data_id' => 7, 'host_id' => 1, 'graph_template_id' => 5]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'SELECT id, data_input_field_id', [['id' => 18, 'data_input_field_id' => 4]]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_template WHERE', 'Load <b>');
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_input_fields', 'in & out');

		$this->addFromTemplateForGraph(2);

		$messages = array_values(array_filter(CactiStubs::callsTo('raise_message'), static fn ($call) => $call['sql'] === 'thold_created'));

		$this->assertCount(1, $messages);
		$this->assertSame("Created Threshold for the Graph 'Load &lt;b&gt;' using the Data Source 'in &amp; out'<br>", $messages[0]['params'][0]);
	}

	/**
	 * Creating thresholds from a template changes state, so a GET does nothing,
	 * even for a graph the user may view.
	 *
	 * @return void
	 */
	public function testSingleGraphTemplateAddDoesNothingOnGet(): void {
		CactiStubs::$allowedGraphs = [2];
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_template', $this->thresholdTemplate());

		$this->addFromTemplateForGraph(2, 'GET');

		$this->assertSame([], CactiStubs::callsTo('db_fetch_row_prepared'));
		$this->assertSame([], CactiStubs::callsTo('db_execute_prepared'));
	}

	/**
	 * The wizard's graph selection must name graph templates and data queries
	 * by positive numeric id; anything else is refused before a query runs.
	 *
	 * @return void
	 */
	public function testNewGraphsSelectionRefusesNonNumericIds(): void {
		$this->assertFalse(thold_new_graphs_selection_allowed(1, ['cg' => ['1 OR 1=1' => [1 => true]]]));
		$this->assertFalse(thold_new_graphs_selection_allowed(1, ['sg' => [0 => [1 => true]]]));
		$this->assertSame([], array_filter(CactiStubs::callsTo('db_fetch_cell_prepared'), fn ($call) => strpos($call['sql'], 'host_graph') !== false));
	}

	/**
	 * A threshold template row carrying every column that creating a threshold
	 * from it copies.
	 *
	 * @return array<string, mixed>
	 */
	private function thresholdTemplate(): array {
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

	/**
	 * Program the lookups thold_create_from_template() makes: the data source
	 * name matches the template and each graph resolves to its own row.
	 *
	 * @param array<int, int> $graph_hosts Device id keyed by local graph id.
	 *
	 * @return void
	 */
	private function graphsForTemplateCreation(array $graph_hosts): void {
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

	/**
	 * A logged in user who may view graph 2 only, with the template lookups
	 * for the given graphs.
	 *
	 * @param array<int, int> $graph_hosts Device id keyed by local graph id.
	 *
	 * @return void
	 */
	private function loggedInUserWhoMayViewGraph2(array $graph_hosts): void {
		$_SESSION['sess_user_id']  = 4;
		CactiStubs::$allowedGraphs = [2];
		$this->graphsForTemplateCreation($graph_hosts);
	}

	/**
	 * Program autocreate()'s own lookups for one device: a mapped threshold
	 * template and the data sources it matches.
	 *
	 * @param array<int, array{id: int, local_graph_id: int, local_data_id: int}> $data_sources
	 *
	 * @return void
	 */
	private function deviceWithMappedTemplate(array $data_sources): void {
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'INNER JOIN plugin_thold_host', [$this->thresholdTemplate()]);
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM data_template_rrd AS dtr', array_map(function ($data_source) {
			return $data_source + ['snmp_query_id' => 0];
		}, $data_sources));
	}

	/**
	 * The graphs that thresholds were written for.
	 *
	 * @return array<int, int>
	 */
	private function createdOnGraphs(): array {
		return array_map(function ($call) {
			return (int) $call['params']['local_graph_id'];
		}, CactiStubs::callsTo('sql_save'));
	}

	/**
	 * Creating a threshold from a template is refused for a graph the logged
	 * in user may not view.
	 *
	 * @return void
	 */
	public function testTemplateCreateIsRefusedForAGraphTheUserMayNotView(): void {
		$this->loggedInUserWhoMayViewGraph2([6 => 2]);

		$message = '';

		$this->assertFalse(thold_create_from_template(7, 6, 18, $this->thresholdTemplate(), $message));
		$this->assertSame([], CactiStubs::callsTo('sql_save'), 'Nothing may be written for a graph the user may not view.');
		$this->assertSame('', $message);
		$this->assertSame(['thold_denied'], array_column(CactiStubs::callsTo('raise_message'), 'sql'));
	}

	/**
	 * The same user can still create one on a graph they may view.
	 *
	 * @return void
	 */
	public function testTemplateCreateSucceedsForAGraphTheUserMayView(): void {
		$this->loggedInUserWhoMayViewGraph2([2 => 1]);

		$message = '';

		$this->assertTrue(thold_create_from_template(2, 2, 11, $this->thresholdTemplate(), $message));
		$this->assertSame([2], $this->createdOnGraphs());
		$this->assertSame([], CactiStubs::callsTo('raise_message'));
	}

	/**
	 * autocreate skips graphs the user may not view: nothing is created for a
	 * device whose graphs are all outside the user's permissions.
	 *
	 * @return void
	 */
	public function testAutocreateCreatesNothingForADeviceTheUserMayNotView(): void {
		$this->loggedInUserWhoMayViewGraph2([6 => 2]);
		$this->deviceWithMappedTemplate([
			['id' => 18, 'local_graph_id' => 6, 'local_data_id' => 7],
		]);

		$this->assertSame(0, autocreate(2));
		$this->assertSame([], CactiStubs::callsTo('sql_save'));
	}

	/**
	 * The same user can still autocreate on a device they may view.
	 *
	 * @return void
	 */
	public function testAutocreateStillCreatesForADeviceTheUserMayView(): void {
		$this->loggedInUserWhoMayViewGraph2([2 => 1]);
		$this->deviceWithMappedTemplate([
			['id' => 11, 'local_graph_id' => 2, 'local_data_id' => 2],
		]);

		$this->assertSame(1, autocreate(1));
		$this->assertSame([2], $this->createdOnGraphs());
	}

	/**
	 * When only some of a device's graphs are viewable, thresholds are created
	 * for those and the rest are skipped, with a single denial message.
	 *
	 * @return void
	 */
	public function testAutocreateCreatesOnlyForTheGraphsTheUserMayView(): void {
		$this->loggedInUserWhoMayViewGraph2([2 => 1, 6 => 1, 8 => 1]);
		$this->deviceWithMappedTemplate([
			['id' => 18, 'local_graph_id' => 6, 'local_data_id' => 7],
			['id' => 11, 'local_graph_id' => 2, 'local_data_id' => 2],
			['id' => 21, 'local_graph_id' => 8, 'local_data_id' => 9],
		]);

		$this->assertSame(1, autocreate(1));
		$this->assertSame([2], $this->createdOnGraphs());

		$denials = array_keys(array_column(CactiStubs::callsTo('raise_message'), 'sql'), 'thold_denied', true);

		$this->assertCount(2, $denials, 'Each skipped graph reuses the one denial message id.');
	}

	/**
	 * Device automation, the poller and the command line run with no logged in
	 * user, for whom Cacti reports every graph as not allowed. They are not
	 * restricted.
	 *
	 * @return void
	 */
	public function testAutocreateWithoutALoggedInUserIsNotRestricted(): void {
		unset($_SESSION['sess_user_id']);
		CactiStubs::$allowedGraphs = [];
		$this->graphsForTemplateCreation([2 => 1, 6 => 1]);
		$this->deviceWithMappedTemplate([
			['id' => 11, 'local_graph_id' => 2, 'local_data_id' => 2],
			['id' => 18, 'local_graph_id' => 6, 'local_data_id' => 7],
		]);

		$this->assertSame(2, autocreate(1));
		$this->assertSame([2, 6], $this->createdOnGraphs());
		$this->assertSame([], array_keys(array_column(CactiStubs::callsTo('raise_message'), 'sql'), 'thold_denied', true));
	}

	/**
	 * The Data Sources page links to the form with an empty item id; the form then
	 * picks the data source's first item. The link is allowed on a permitted graph
	 * that shows the data source.
	 *
	 * @return void
	 */
	public function testEditFormForANewThresholdWithNoItemIsAllowedOnAPermittedGraph(): void {
		CactiStubs::$allowedGraphs = [2];
		$this->dataSourceItemIsOnGraph2();

		$this->assertTrue(thold_edit_allowed($this->editFormThreshold(['data_template_rrd_id' => ''])));
		$this->assertSame([], array_values(array_filter(CactiStubs::callsTo('db_fetch_cell_prepared'),
			fn($call) => strpos($call['sql'], 'FROM data_template_rrd') !== false)), 'No item to look up.');
	}

	/**
	 * The form offers every graph of the data source, so the graph is checked for
	 * the data source, not for the chosen item: a graph that draws only another
	 * item of the same data source is allowed.
	 *
	 * @return void
	 */
	public function testEditFormForANewThresholdChecksTheGraphForTheDataSource(): void {
		CactiStubs::$allowedGraphs = [2];
		$this->dataSourceItemIsOnGraph2();

		$this->assertTrue(thold_edit_allowed($this->editFormThreshold(['data_template_rrd_id' => 19])));

		$on_graph = array_values(array_filter(CactiStubs::callsTo('db_fetch_cell_prepared'),
			fn($call) => strpos($call['sql'], 'SELECT COUNT(*)') !== false));

		$this->assertSame([7, 2], $on_graph[0]['params']);
	}

	/**
	 * Saving accepts a graph that draws another item of the chosen data source,
	 * as the form offers it; the graph lookup is bound to the data source.
	 *
	 * @return void
	 */
	public function testSaveAcceptsAGraphThatShowsAnotherItemOfTheDataSource(): void {
		CactiStubs::$allowedGraphs = [2];
		$this->saveRequest(['data_template_rrd_id' => '19']);
		$this->dataSourceOnGraphs(7, [2]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_local', 1);

		$return_url = null;

		$this->assertSame(1, save_thold($return_url));

		$lookups = array_values(array_filter(CactiStubs::callsTo('db_fetch_assoc_prepared'),
			fn($call) => strpos($call['sql'], 'FROM graph_templates_item') !== false));

		$this->assertSame([7], $lookups[0]['params']);
	}

	/**
	 * A posted graph must itself be one the user may view, even when the data
	 * source is also on a graph they may view.
	 *
	 * @return void
	 */
	public function testSaveRefusesAPostedGraphTheUserMayNotView(): void {
		CactiStubs::$allowedGraphs = [2];
		$this->saveRequest(['local_graph_id' => '6']);
		$this->dataSourceOnGraphs(7, [2, 6]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_local', 1);

		$this->assertSaveRefused('A threshold may not be saved against a forbidden graph.');
	}

	/**
	 * With no data source or no graph there is nothing to look up.
	 *
	 * @return void
	 */
	public function testNoDataSourceOrGraphIsNeverOnAGraph(): void {
		$this->assertFalse(thold_data_source_on_graph(0, 2));
		$this->assertFalse(thold_data_source_on_graph(7, 0));
		$this->assertSame([], thold_data_source_graph_ids(0));
		$this->assertSame([], CactiStubs::callsTo('db_fetch_cell_prepared'));
		$this->assertSame([], CactiStubs::callsTo('db_fetch_assoc_prepared'));
	}

	/**
	 * The confirmation step of the bulk actions lists only the thresholds the
	 * user may act on, as the action itself does, so the names of others are
	 * not disclosed.
	 *
	 * @return void
	 */
	public function testBulkActionConfirmationListsOnlyPermittedThresholds(): void {
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/thold.php');
		$start  = strpos($source, 'function do_actions(');

		$this->assertNotFalse($start);
		$this->assertSame(1, preg_match('/\n\tforeach \(\$_POST as \$var => \$val\) \{\n(.*?)\n\t\}\n/s', substr($source, $start), $loop));

		if (!function_exists('input_validate_input_number')) {
			self::requireExtractedCode('function input_validate_input_number($value) { return $value; }');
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
		$collect     = self::requireExtractedCode('return function (array &$tholds, array &$tholds_list): void {' . $loop[0] . '};');

		try {
			$collect($tholds, $tholds_list);
		} finally {
			$_POST = $saved_post;
		}

		$this->assertSame([5 => 'Threshold 5'], $tholds);
		$this->assertSame(['5'], array_map('strval', $tholds_list));
	}

	/**
	 * @return void
	 */
	public function testMissingTemplateOrSourceDoesNotCreateAThreshold(): void {
		CactiStubs::$allowedGraphs = [2];
		CactiStubs::willReturn('db_fetch_row_prepared', false);
		$this->addFromTemplateForGraph(2);
		$this->assertSame([], CactiStubs::callsTo('sql_save'));

		CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_template', $this->thresholdTemplate());
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT dtr.local_data_id', false);
		$this->addFromTemplateForGraph(2);
		$this->assertSame([], CactiStubs::callsTo('sql_save'));
		$reads = CactiStubs::callsTo('db_fetch_row_prepared');
		$this->assertSame(['2', 2, 'load_1min'], end($reads)['params']);
	}
}
