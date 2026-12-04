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
 * A new threshold is validated before it is first saved (#691).
 *
 * thold_validate_save() used to pass every threshold with an empty id, so
 * one created from Console > Data Sources could be saved with a High Alert
 * below its Low Alert, or with no limits at all. Only the wizard's empty
 * first save, which posts no threshold values, may now skip validation.
 */
final class TholdValidateNewThresholdTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
	}

	/**
	 * A Hi / Low threshold save array.
	 *
	 * @param array<string, mixed> $overrides
	 *
	 * @return array<string, mixed>
	 */
	private function save(array $overrides = []) {
		return $overrides + [
			'id'                => 0,
			'thold_type'        => 0,
			'thold_hi'          => '90',
			'thold_low'         => '10',
			'thold_warning_hi'  => '',
			'thold_warning_low' => '',
		];
	}

	/**
	 * The edit form's post for a new threshold on one data source.
	 *
	 * @param array<string, mixed> $overrides
	 *
	 * @return void
	 */
	private function postNewThreshold(array $overrides = []) {
		CactiStubs::$requestVars = $overrides + [
			'id'                   => '0',
			'host_id'              => '3',
			'local_data_id'        => '4',
			'local_graph_id'       => '7',
			'data_template_rrd_id' => '5',
			'thold_type'           => '0',
			'thold_hi'             => '10',
			'thold_low'            => '50',
			'name'                 => 'Traffic',
		];

		// The data source behind data_template_rrd_id lives on the posted graph,
		// which save_thold() now authorizes before writing.
		CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'FROM graph_templates_item', [
			['local_graph_id' => 7],
		]);

		// save_thold() re-reads the data source behind data_template_rrd_id.
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT local_data_id', 4);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT data_source_name', 'traffic_in');
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT data_template_id, data_source_name', [
			'data_template_id' => 9,
			'data_source_name' => 'traffic_in',
		]);
	}

	/**
	 * @return void
	 */
	public function testNewThresholdWithImpossibleLimitsIsRejected() {
		$this->assertFalse(thold_validate_save($this->save(['thold_hi' => '10', 'thold_low' => '50']), 'thold'));
		$this->assertSame('thold_hi', $_SESSION['sess_error_fields']['thold_hi']);
		$this->assertCount(1, CactiStubs::callsTo('raise_message'));
	}

	/**
	 * @return void
	 */
	public function testNewThresholdWithoutAnyAlertLimitIsRejected() {
		$this->assertFalse(thold_validate_save($this->save(['thold_hi' => '', 'thold_low' => '']), 'thold'));
	}

	/**
	 * @return void
	 */
	public function testNewThresholdWithValidLimitsIsAccepted() {
		$this->assertTrue(thold_validate_save($this->save(), 'thold'));
		$this->assertSame([], CactiStubs::callsTo('raise_message'));
	}

	/**
	 * @return void
	 */
	public function testSkipLetsOnlyANewThresholdThrough() {
		$invalid = ['thold_hi' => '10', 'thold_low' => '50'];

		$this->assertTrue(thold_validate_save($this->save($invalid), 'thold', true));
		$this->assertFalse(thold_validate_save($this->save($invalid + ['id' => 12]), 'thold', true));
	}

	/**
	 * @return void
	 */
	public function testSkipDoesNotApplyToTemplates() {
		$this->assertFalse(thold_validate_save($this->save(['thold_hi' => '10', 'thold_low' => '50']), 'thold_template', true));
	}

	/**
	 * @return void
	 */
	public function testSavedThresholdReopensById() {
		$this->assertSame('thold.php?action=edit&header=false&id=12', thold_edit_url(['id' => '12']));
	}

	/**
	 * @return void
	 */
	public function testNewThresholdReopensFromItsDataSource() {
		$url = thold_edit_url([
			'id'                   => '0',
			'local_data_id'        => 4,
			'local_graph_id'       => 7,
			'host_id'              => 3,
			'data_template_id'     => 9,
			'data_template_rrd_id' => 5,
		]);

		$this->assertSame('thold.php?action=edit&header=false&local_data_id=4&local_graph_id=7&host_id=3'
			. '&data_template_id=9&data_template_rrd_id=5&thold_template_id=0', $url);
	}

	/**
	 * @return void
	 */
	public function testSaveTholdRejectsAnImpossibleNewThreshold() {
		$this->postNewThreshold();

		$return_url = null;

		$this->assertFalse(save_thold($return_url));
		$this->assertSame([], CactiStubs::callsTo('sql_save'));
		$this->assertSame('thold.php?action=edit&header=false&local_data_id=4&local_graph_id=7&host_id=3'
			. '&data_template_id=9&data_template_rrd_id=5&thold_template_id=0', $return_url);
	}

	/**
	 * The wizard's 'Create' step posts no threshold values at all.
	 *
	 * @return void
	 */
	public function testSaveTholdStillSavesTheWizardsEmptyThreshold() {
		$this->postNewThreshold(['thold_hi' => '', 'thold_low' => '']);
		unset(CactiStubs::$requestVars['thold_type']);

		$return_url = null;

		$this->assertSame(1, save_thold($return_url));
		$this->assertNull($return_url);
		$this->assertCount(1, CactiStubs::callsTo('sql_save'));
	}

	/**
	 * Dropping thold_type must not turn a post with limits into the wizard's empty save.
	 *
	 * @return void
	 */
	public function testSaveTholdRejectsLimitsPostedWithoutAType() {
		$this->postNewThreshold();
		unset(CactiStubs::$requestVars['thold_type']);

		$return_url = null;

		$this->assertFalse(save_thold($return_url));
		$this->assertSame([], CactiStubs::callsTo('sql_save'));
		$this->assertNotNull($return_url);
	}

	/**
	 * @return void
	 */
	public function testMissingTypeIsRejectedWhenValidated() {
		$save = $this->save();
		unset($save['thold_type']);

		$this->assertFalse(thold_validate_save($save, 'thold'));
		$this->assertFalse(thold_validate_save(['thold_type' => ''] + $save, 'thold'));
	}
}
