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

function thold_test_thold_validate_new_threshold_save(array $overrides = []) {
		return $overrides + [
			'id'                => 0,
			'thold_type'        => 0,
			'thold_hi'          => '90',
			'thold_low'         => '10',
			'thold_warning_hi'  => '',
			'thold_warning_low' => '',
		];

}

function thold_test_thold_validate_new_threshold_postNewThreshold(array $overrides = []) {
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

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

it('new threshold with impossible limits is rejected', function () {
		expect(thold_validate_save(thold_test_thold_validate_new_threshold_save(['thold_hi' => '10', 'thold_low' => '50']), 'thold'))->toBeFalse();
		expect($_SESSION['sess_error_fields']['thold_hi'])->toBe('thold_hi');
		expect(CactiStubs::callsTo('raise_message'))->toHaveCount(1);
	
});

it('new threshold without any alert limit is rejected', function () {
		expect(thold_validate_save(thold_test_thold_validate_new_threshold_save(['thold_hi' => '', 'thold_low' => '']), 'thold'))->toBeFalse();
	
});

it('new threshold with valid limits is accepted', function () {
		expect(thold_validate_save(thold_test_thold_validate_new_threshold_save(), 'thold'))->toBeTrue();
		expect(CactiStubs::callsTo('raise_message'))->toBe([]);
	
});

it('skip lets only a new threshold through', function () {
		$invalid = ['thold_hi' => '10', 'thold_low' => '50'];

		expect(thold_validate_save(thold_test_thold_validate_new_threshold_save($invalid), 'thold', true))->toBeTrue();
		expect(thold_validate_save(thold_test_thold_validate_new_threshold_save($invalid + ['id' => 12]), 'thold', true))->toBeFalse();
	
});

it('skip does not apply to templates', function () {
		expect(thold_validate_save(thold_test_thold_validate_new_threshold_save(['thold_hi' => '10', 'thold_low' => '50']), 'thold_template', true))->toBeFalse();
	
});

it('saved threshold reopens by id', function () {
		expect(thold_edit_url(['id' => '12']))->toBe('thold.php?action=edit&header=false&id=12');
	
});

it('new threshold reopens from its data source', function () {
		$url = thold_edit_url([
			'id'                   => '0',
			'local_data_id'        => 4,
			'local_graph_id'       => 7,
			'host_id'              => 3,
			'data_template_id'     => 9,
			'data_template_rrd_id' => 5,
		]);

		expect($url)->toBe('thold.php?action=edit&header=false&local_data_id=4&local_graph_id=7&host_id=3'
			. '&data_template_id=9&data_template_rrd_id=5&thold_template_id=0');
	
});

it('save thold rejects an impossible new threshold', function () {
		thold_test_thold_validate_new_threshold_postNewThreshold();

		$return_url = null;

		expect(save_thold($return_url))->toBeFalse();
		expect(CactiStubs::callsTo('sql_save'))->toBe([]);
		expect($return_url)->toBe('thold.php?action=edit&header=false&local_data_id=4&local_graph_id=7&host_id=3'
			. '&data_template_id=9&data_template_rrd_id=5&thold_template_id=0');
	
});

it('save thold still saves the wizards empty threshold', function () {
		thold_test_thold_validate_new_threshold_postNewThreshold(['thold_hi' => '', 'thold_low' => '']);
		unset(CactiStubs::$requestVars['thold_type']);

		$return_url = null;

		expect(save_thold($return_url))->toBe(1);
		expect($return_url)->toBeNull();
		expect(CactiStubs::callsTo('sql_save'))->toHaveCount(1);
	
});

it('save thold rejects limits posted without a type', function () {
		thold_test_thold_validate_new_threshold_postNewThreshold();
		unset(CactiStubs::$requestVars['thold_type']);

		$return_url = null;

		expect(save_thold($return_url))->toBeFalse();
		expect(CactiStubs::callsTo('sql_save'))->toBe([]);
		expect($return_url)->not->toBeNull();
	
});

it('missing type is rejected when validated', function () {
		$save = thold_test_thold_validate_new_threshold_save();
		unset($save['thold_type']);

		expect(thold_validate_save($save, 'thold'))->toBeFalse();
		expect(thold_validate_save(['thold_type' => ''] + $save, 'thold'))->toBeFalse();
	
});
