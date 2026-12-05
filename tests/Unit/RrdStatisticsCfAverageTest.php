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
 * The baseline CF average is computed for every data source of a multi-DS
 * RRDfile, and each PRINT value is decoded into the data source it belongs to
 * (#899, item 3).
 */
final class RrdStatisticsCfAverageTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
	}

	/**
	 * Two data sources with AVERAGE and MAX RRAs; the graph command answers
	 * with $values in PRINT order.
	 *
	 * @param array<int, string> $values
	 *
	 * @return void
	 */
	private function twoDataSourceRrd(array $values): void {
		CactiStubs::$configOptions['storage_location'] = 1;

		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT rrd_path', '/var/lib/cacti/rra/test.rrd');
		CactiStubs::willReturnFor('rrdtool_execute', 'file_exists', true);
		CactiStubs::willReturnFor('rrdtool_execute', 'info ', implode("\n", [
			'ds[traffic_in].type = "COUNTER"',
			'ds[traffic_out].type = "COUNTER"',
			'rra[0].cf = "AVERAGE"',
			'rra[1].cf = "MAX"',
			'step = 300',
		]));
		CactiStubs::willReturnFor('rrdtool_execute', 'graph x --start', implode("\n", array_merge(['0x0'], $values, ['OK u:0.01 s:0.00 r:0.01'])));
	}

	/**
	 * @return string
	 */
	private function graphCommand(): string {
		foreach (CactiStubs::callsTo('rrdtool_execute') as $call) {
			if (strpos($call['sql'], 'graph x --start') === 0) {
				return $call['sql'];
			}
		}

		$this->fail('No rrdtool graph command was run');
	}

	/**
	 * @return void
	 */
	public function testEachDataSourceGetsItsOwnCfAverage(): void {
		$this->twoDataSourceRrd(['1', '2', '3', '4', '5', '6']);

		$stats = thold_get_rrd_statistics(4, 1700000300, 1700000000, 'MAX');

		$this->assertSame(['AVG' => '1', 'MAX' => '2', 'MIN' => 0, 'LAST' => 0, 'CFA' => '3'], $stats['traffic_in']);
		$this->assertSame(['AVG' => '4', 'MAX' => '5', 'MIN' => 0, 'LAST' => 0, 'CFA' => '6'], $stats['traffic_out']);

		$command = $this->graphCommand();

		$this->assertSame(2, substr_count($command, '_cfa='));
		$this->assertSame(2, substr_count($command, ':traffic_in:MAX '));
		$this->assertSame(2, substr_count($command, ':traffic_out:MAX '));
	}

	/**
	 * Without an RRA for the requested CF nothing is printed for it, so no
	 * position may be reserved for it either, and no CF average is returned
	 * (a 0 there would read as a real reference value, #960).
	 *
	 * @return void
	 */
	public function testMissingCfRraDoesNotShiftLaterValues(): void {
		$this->twoDataSourceRrd(['1', '2', '4', '5']);

		$stats = thold_get_rrd_statistics(4, 1700000300, 1700000000, 'LAST');

		$this->assertSame(['AVG' => '1', 'MAX' => '2', 'MIN' => 0, 'LAST' => 0], $stats['traffic_in']);
		$this->assertSame(['AVG' => '4', 'MAX' => '5', 'MIN' => 0, 'LAST' => 0], $stats['traffic_out']);
		$this->assertStringNotContainsString('_cfa=', $this->graphCommand());
	}
}
