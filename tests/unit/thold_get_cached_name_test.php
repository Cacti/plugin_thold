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
 * thold_get_cached_name() resolves a threshold's display name, filling the
 * cache column from the data source description the first time it is needed.
 */

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

it('cached name is returned without querying the database', function () {
		$thold = ['name' => '|data_source_description|', 'name_cache' => 'CPU load', 'local_data_id' => 4];

		expect(thold_get_cached_name($thold))->toBe('CPU load');
		expect(CactiStubs::callsTo('db_fetch_cell_prepared'))->toBe([]);
	
});

it('empty cache is filled from the data source description', function () {
		CactiStubs::willReturn('db_fetch_cell_prepared', 'Router - Traffic');

		$thold = ['name' => '|data_source_description|', 'name_cache' => '', 'local_data_id' => 4];

		expect(thold_get_cached_name($thold))->toBe('Router - Traffic');
		expect($thold['name_cache'])->toBe('Router - Traffic');
	
});

it('name is kept when the data source has no description', function () {
		$thold = ['name' => 'Manual name', 'name_cache' => '', 'local_data_id' => 4];

		expect(thold_get_cached_name($thold))->toBe('Manual name');
	
});
