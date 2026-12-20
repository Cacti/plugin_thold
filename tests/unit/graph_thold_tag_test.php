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
 * Graph items can carry |thold\:hi\:<ds>| style tags that
 * thold_rrd_graph_graph_options() replaces with the threshold's bound.
 *
 * Time-based thresholds (thold_type 2) keep their bounds in the time_*
 * columns, but the lookup for them tested thold_type == 1 a second time,
 * so it never ran: the value was undefined and the graph item was dropped.
 */

function thold_test_graph_thold_tag_render($thold_type, $item) {
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM data_template_rrd', 55);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT thold_type', $thold_type);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM thold_data', static function ($sql) {
			$bounds = [
				'thold_hi'         => '90',
				'thold_warning_hi' => '80',
				'time_hi'          => '95',
				'time_warning_hi'  => '85',
			];
	
			return preg_match('/SELECT (\w+)/', $sql, $column) ? ($bounds[$column[1]] ?? '') : '';
		});
	
		$graph = [
			'graph_id'        => 0,
			'start'           => -3600,
			'end'             => -1,
			'graph_defs'      => "DEF:a='/var/www/rra/host_cpu_10.rrd':'cpu':AVERAGE \\\n",
			'txt_graph_items' => $item,
		];
	
		return thold_rrd_graph_graph_options($graph)['txt_graph_items'];

}

beforeAll(function () {
		thold_load_source('setup.php');
		thold_load_source('includes/functions.php');
	
});

it('time based alert tag uses the time bound', function () {
		expect(thold_test_graph_thold_tag_render('2', 'HRULE:|thold\:hi\:cpu|#FF0000:Alert'))->toBe('HRULE:95#FF0000:Alert');
	
});

it('time based warning tag uses the time bound', function () {
		expect(thold_test_graph_thold_tag_render('2', 'HRULE:|thold\:warning_hi\:cpu|#FFA500:Warn'))->toBe('HRULE:85#FFA500:Warn');
	
});

it('hi low tag still uses the thold bound', function () {
		expect(thold_test_graph_thold_tag_render('0', 'HRULE:|thold\:hi\:cpu|#FF0000:Alert'))->toBe('HRULE:90#FF0000:Alert');
	
});
