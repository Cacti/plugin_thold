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
 * Interval labels and the binary value suffix state what they mean (#947).
 *
 * Option 8 on a five minute step is 40 minutes but was labelled 45, and the
 * polling-count labels for 2 and 48 were rendered with the wrong argument.
 * A base 1024 value that was never scaled carried a bare "i" instead of a
 * prefix to attach it to.
 */
final class IntervalLabelsAndNumberFormatTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
		self::loadPluginSourceAlways('includes/arrays.php');
		self::loadPluginConstants();
	}

	/**
	 * The repeat, alert and time arrays includes/arrays.php builds for a data
	 * source step.
	 *
	 * @param int $step
	 *
	 * @return array<string, array<int, string>>
	 */
	private function labels($step) {
		global $config;

		CactiStubs::$configOptions['poller_interval'] = $step;

		unset($GLOBALS['step']);

		include dirname(__DIR__, 2) . '/includes/arrays.php';

		return compact('repeatarray', 'alertarray', 'timearray');
	}

	/**
	 * @return void
	 */
	public function testOptionEightOnAFiveMinuteStepIsFortyMinutes(): void {
		$labels = $this->labels(300);

		$this->assertSame('Every 40 Minutes', $labels['repeatarray'][8]);
		$this->assertSame('40 Minutes', $labels['alertarray'][8]);
		$this->assertSame('40 Minutes', $labels['timearray'][8]);
	}

	/**
	 * @return void
	 */
	public function testPollingLabelsNameTheirOwnCount(): void {
		$labels = $this->labels(120);

		$this->assertSame('Every 2 Pollings', $labels['repeatarray'][2]);
		$this->assertSame('48 Pollings', $labels['alertarray'][48]);
	}

	/**
	 * @return void
	 */
	public function testAnUnscaledBinaryValueHasNoBareI(): void {
		$this->assertSame('900.00', thold_format_number(900, 2, 1024, true, true));
	}

	/**
	 * @return void
	 */
	public function testAScaledBinaryValueKeepsItsPrefixI(): void {
		$this->assertSame('1.50 Ki', thold_format_number(1536, 2, 1024, true, true));
		$this->assertSame('1.50 K', thold_format_number(1536, 2, 1024, false, true));
	}

	/**
	 * @return array<string, array{0: float|int, 1: int, 2: string}>
	 */
	public static function prefixTiers(): array {
		return [
			'kibi'  => [1024, 1024, '1.00 Ki'],
			'mebi'  => [1024 ** 2, 1024, '1.00 Mi'],
			'gibi'  => [1024 ** 3, 1024, '1.00 Gi'],
			'tebi'  => [1024 ** 4, 1024, '1.00 Ti'],
			'pebi'  => [1024 ** 5, 1024, '1.00 Pi'],
			'kilo'  => [1000, 1000, '1.00 K'],
			'peta'  => [1000 ** 5, 1000, '1.00 P'],
			'milli' => [0.5, 1000, '500.00 m'],
			'micro' => [0.0005, 1000, '500.00 &#181;'],
			'nano'  => [5e-7, 1000, '500.00 n'],
			'pico'  => [5e-10, 1000, '500.00 p'],
		];
	}

	/**
	 * Each magnitude prefix is kept, with the binary "i" only on base 1024.
	 *
	 * @dataProvider prefixTiers
	 *
	 * @param float|int $value
	 * @param int       $base
	 * @param string    $expected
	 *
	 * @return void
	 */
	public function testEachPrefixTierIsFormatted($value, $base, $expected): void {
		$this->assertSame($expected, thold_format_number($value, 2, $base, true, true));
	}

	/**
	 * A fixed units suffix replaces the binary prefix, scaled or not.
	 *
	 * @return void
	 */
	public function testAFixedUnitsSuffixStillReplacesTheBinaryPrefix(): void {
		$this->assertSame('900.00 bps', thold_format_number(900, 2, 1024, true, false, 'bps'));
		$this->assertSame('1.50 K bps', thold_format_number(1536, 2, 1024, true, true, 'bps'));
	}
}
