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
 * The threshold log CSV export quotes its cells and neutralizes values a
 * spreadsheet would run as formulas (GHSA-rhxg-7f38-97r7).
 */
final class TholdCsvExportTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
	}

	/**
	 * @return array<string, array{0: mixed, 1: mixed}>
	 */
	public static function cellProvider(): array {
		return [
			'formula'           => ['=HYPERLINK("http://x","y")', '\'=HYPERLINK("http://x","y")'],
			'plus'              => ['+cmd|\' /C calc\'!A0', '\'+cmd|\' /C calc\'!A0'],
			'minus text'        => ['-2+3+cmd', '\'-2+3+cmd'],
			'at'                => ['@SUM(A1)', '\'@SUM(A1)'],
			'tab'               => ["\t=1", "'\t=1"],
			'carriage return'   => ["\r=1", "'\r=1"],
			'negative integer'  => ['-5', '-5'],
			'negative decimal'  => ['-1.2', '-1.2'],
			'integer value'     => [-7, -7],
			'plain text'        => ['Threshold breached', 'Threshold breached'],
			'empty'             => ['', ''],
			'null'              => [null, null],
		];
	}

	/**
	 * @dataProvider cellProvider
	 *
	 * @param mixed $value    Cell value.
	 * @param mixed $expected Value written to the CSV.
	 *
	 * @return void
	 */
	public function testFormulaCellsAreNeutralized(mixed $value, mixed $expected): void {
		$this->assertSame($expected, thold_csv_safe_cell($value));
	}

	/**
	 * @return void
	 */
	public function testRowsAreQuotedCsv(): void {
		$handle = fopen('php://memory', 'w+');

		thold_csv_write_row($handle, ['a,b', 'say "hi"', '=1+1', '-3', "two\nlines"]);

		rewind($handle);
		$line = stream_get_contents($handle);
		fclose($handle);

		$this->assertSame("\"a,b\",\"say \"\"hi\"\"\",'=1+1,-3,\"two\nlines\"\n", $line);
	}

	/**
	 * @return void
	 */
	public function testLogExportWritesThroughTheCsvHelper(): void {
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/thold_graph.php');

		$this->assertMatchesRegularExpression('/function thold_export_log\(\).*?thold_csv_write_row\(/s', $source);
		$this->assertStringNotContainsString("implode(',', array_values(\$log))", $source);
	}
}
