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
final class GraphTholdTagTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('setup.php');
		self::loadPluginSource('includes/functions.php');
	}

	/**
	 * Render $item for a threshold of $thold_type on data source 'cpu'.
	 *
	 * @param string $thold_type
	 * @param string $item
	 *
	 * @return string The rewritten graph items.
	 */
	private function render($thold_type, $item) {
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

	/**
	 * @return void
	 */
	public function testTimeBasedAlertTagUsesTheTimeBound(): void {
		$this->assertSame('HRULE:95#FF0000:Alert', $this->render('2', 'HRULE:|thold\:hi\:cpu|#FF0000:Alert'));
	}

	/**
	 * @return void
	 */
	public function testTimeBasedWarningTagUsesTheTimeBound(): void {
		$this->assertSame('HRULE:85#FFA500:Warn', $this->render('2', 'HRULE:|thold\:warning_hi\:cpu|#FFA500:Warn'));
	}

	/**
	 * @return void
	 */
	public function testHiLowTagStillUsesTheTholdBound(): void {
		$this->assertSame('HRULE:90#FF0000:Alert', $this->render('0', 'HRULE:|thold\:hi\:cpu|#FF0000:Alert'));
	}
}
