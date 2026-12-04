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
 * page; every threshold write must also honour the per-graph permission that
 * governs the device the threshold belongs to, exactly as the acknowledgment
 * actions already do. These tests pin that contract for the enable/disable
 * actions and for creating a brand new threshold.
 */
final class ThresholdObjectAuthorizationTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
	}

	/**
	 * @return void
	 */
	protected function setUp(): void {
		CactiStubs::reset();
		CactiStubs::willAlwaysReturn('api_user_realm_auth', true);
	}

	/**
	 * The threshold's owning graph, resolved by is_thold_allowed().
	 *
	 * @param int $graph_id
	 *
	 * @return void
	 */
	private function thresholdOnGraph($graph_id) {
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT local_graph_id', $graph_id);
	}

	/**
	 * How many writes set the per-threshold enable flag.
	 *
	 * @return int
	 */
	private function enableFlagUpdates(): int {
		$count = 0;

		foreach (CactiStubs::callsTo('db_execute_prepared') as $call) {
			if (strpos($call['sql'], 'thold_per_enabled') !== false) {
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
	 * A user who may not see the threshold's graph cannot toggle it.
	 *
	 * @dataProvider toggleActions
	 *
	 * @param string $function
	 *
	 * @return void
	 */
	public function testToggleIsRefusedForAForbiddenGraph($function): void {
		$this->thresholdOnGraph(42);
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
		$this->thresholdOnGraph(42);
		CactiStubs::willAlwaysReturn('is_graph_allowed', true);

		$function(7);

		$this->assertSame(1, $this->enableFlagUpdates(),
			'A permitted threshold must be updated.');
	}
	/**
	 * The edit form posts local_graph_id for a new threshold; creating one on a
	 * graph the user cannot access must be refused before it is written.
	 *
	 * @return void
	 */
	public function testNewThresholdOnAForbiddenGraphIsRefused(): void {
		CactiStubs::$requestVars = [
			'id'                   => '0',
			'host_id'              => '2',
			'local_data_id'        => '7',
			'local_graph_id'       => '6',
			'data_template_rrd_id' => '18',
			'thold_type'           => '0',
			'thold_hi'             => '90',
			'thold_low'            => '10',
			'name'                 => 'PWNED',
		];

		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM graph_templates_item', [
			['local_graph_id' => 6],
		]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT local_data_id', 7);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT data_source_name', 'load_1min');
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT data_template_id, data_source_name', [
			'data_template_id' => 2,
			'data_source_name' => 'load_1min',
		]);

		CactiStubs::willAlwaysReturn('is_graph_allowed', false);

		$return_url = null;

		$this->assertFalse(save_thold($return_url), 'A new threshold on a forbidden graph must be rejected.');
		$this->assertSame([], CactiStubs::callsTo('sql_save'), 'Nothing may be written for a forbidden graph.');
	}

	/**
	 * Editing a threshold the caller owns must not let them re-bind it to a
	 * data source that lives only on graphs they cannot access.
	 *
	 * @return void
	 */
	public function testExistingThresholdCannotRebindAForbiddenDataSource(): void {
		// The caller owns threshold id=1 on graph 2 (allowed), but points it at
		// a data source (rrd 18) that lives on graph 6 (forbidden).
		CactiStubs::$allowedGraphs = [2];

		CactiStubs::$requestVars = [
			'id'                   => '1',
			'host_id'              => '1',
			'local_data_id'        => '7',
			'local_graph_id'       => '2',
			'data_template_rrd_id' => '18',
			'thold_type'           => '0',
			'thold_hi'             => '1',
			'thold_low'            => '',
			'name'                 => 'rebind',
		];

		// is_thold_allowed(1) resolves the stored graph (2, allowed).
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT local_graph_id', 2);
		// The forbidden data source lives only on graph 6.
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM graph_templates_item', [
			['local_graph_id' => 6],
		]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT local_data_id', 7);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT data_source_name', 'load_1min');
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT data_template_id, data_source_name', [
			'data_template_id' => 2,
			'data_source_name' => 'load_1min',
		]);

		$return_url = null;

		$this->assertFalse(save_thold($return_url), 'Re-binding to a forbidden data source must be rejected.');
		$this->assertSame([], CactiStubs::callsTo('sql_save'), 'Nothing may be written when the data source is forbidden.');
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

		CactiStubs::$requestVars = [
			'id'                   => '0',
			'host_id'              => '2',
			'my_host_id'           => '2',
			'local_data_id'        => '2',
			'local_graph_id'       => '2',
			'data_template_rrd_id' => '11',
			'thold_type'           => '0',
			'thold_hi'             => '90',
			'thold_low'            => '10',
			'name'                 => 'mismatched device',
		];

		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM graph_templates_item', [
			['local_graph_id' => 2],
		]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_local', 1);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT local_data_id', 2);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT data_source_name', 'load_1min');
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT data_template_id, data_source_name', [
			'data_template_id' => 2,
			'data_source_name' => 'load_1min',
		]);

		$return_url = null;

		$this->assertSame(1, save_thold($return_url), 'A legitimate create must still succeed.');

		$saves = CactiStubs::callsTo('sql_save');

		$this->assertCount(1, $saves);
		$this->assertSame(1, (int) $saves[0]['params']['host_id'],
			'host_id must come from the data source (device 1), not the request value.');
	}

	/**
	 * An existing threshold is authorized by the graph it actually belongs to,
	 * not by a graph id supplied in the request. Posting a forbidden
	 * threshold's id with a graph the caller is allowed to see must not let
	 * the caller edit (or re-home) that threshold.
	 *
	 * @return void
	 */
	public function testExistingThresholdIsAuthorizedByItsStoredGraph(): void {
		// The caller may see graph 2 but not graph 6; the target threshold id=2
		// is stored on graph 6.
		CactiStubs::$allowedGraphs = [2];

		CactiStubs::$requestVars = [
			'id'                   => '2',
			'host_id'              => '1',
			'local_data_id'        => '2',
			'local_graph_id'       => '2',
			'data_template_rrd_id' => '11',
			'thold_type'           => '0',
			'thold_hi'             => '1',
			'thold_low'            => '',
			'name'                 => 'HIJACKED',
		];

		// is_thold_allowed($id) resolves the threshold's real graph (6).
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT local_graph_id', 6);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT local_data_id', 2);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT data_source_name', 'load_1min');
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT data_template_id, data_source_name', [
			'data_template_id' => 2,
			'data_source_name' => 'load_1min',
		]);

		$return_url = null;

		$this->assertFalse(save_thold($return_url), 'A threshold on a forbidden graph must not be writable.');
		$this->assertSame([], CactiStubs::callsTo('sql_save'), 'Nothing may be written for a forbidden threshold.');
	}

	/**
	 * A new threshold may not bind a data source that lives only on graphs the
	 * caller cannot access, even when the posted local_graph_id is allowed.
	 *
	 * @return void
	 */
	public function testNewThresholdCannotBindAForbiddenDataSource(): void {
		// Allowed to see graph 2, but the chosen data source (rrd 18) lives on
		// graph 6 only.
		CactiStubs::$allowedGraphs = [2];

		CactiStubs::$requestVars = [
			'id'                   => '0',
			'host_id'              => '1',
			'local_data_id'        => '7',
			'local_graph_id'       => '2',
			'data_template_rrd_id' => '18',
			'thold_type'           => '0',
			'thold_hi'             => '1',
			'thold_low'            => '',
			'name'                 => 'XSRC',
		];

		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM graph_templates_item', [
			['local_graph_id' => 6],
		]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT local_data_id', 7);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT data_source_name', 'load_1min');
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT data_template_id, data_source_name', [
			'data_template_id' => 2,
			'data_source_name' => 'load_1min',
		]);

		$return_url = null;

		$this->assertFalse(save_thold($return_url), 'A new threshold on a forbidden data source must be rejected.');
		$this->assertSame([], CactiStubs::callsTo('sql_save'), 'Nothing may be written for a forbidden data source.');
	}
}
