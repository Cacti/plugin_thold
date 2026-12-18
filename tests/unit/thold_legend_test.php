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

uses(TestCase::class);

/**
 * Rendering of the three status legends: thold_legend(), host_legend() and
 * log_legend().
 *
 * Each renderer walks its state-definition global and prints one
 * .tholdLegendItem chip per state, carrying the state's own CSS class and its
 * display label. The state arrays live in includes/arrays.php; html_start_box()
 * and html_end_box() are no-op stubs from the bootstrap, so only the chip
 * markup reaches the output buffer.
 */

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');

	// Publishes $thold_states, $thold_host_states and $thold_log_states.
	TestCase::loadPluginSourceAlways('includes/arrays.php');
});

test('thold legend renders one chip per threshold state', function (): void {
	ob_start();
	thold_legend();
	$output = ob_get_clean();

	$states = $GLOBALS['thold_states'];

	$expected = 0;
	foreach ($states as $state) {
		$expected = max($expected, mb_strlen($state['display']));
	}

	$this->assertStringContainsString('<div class="tholdLegend" style="--thold-chip-min: calc(' . $expected . 'ch + 1.5rem)">', $output);
	$this->assertSame(count($states), substr_count($output, 'tholdLegendItem'));

	foreach ($states as $state) {
		$this->assertStringContainsString('<div class="tholdLegendItem ' . $state['class'] . '">' . $state['display'] . '</div>', $output);
	}
});

test('host legend renders one chip per device state', function (): void {
	ob_start();
	host_legend();
	$output = ob_get_clean();

	$states = $GLOBALS['thold_host_states'];

	$expected = 0;
	foreach ($states as $state) {
		$expected = max($expected, mb_strlen($state['display']));
	}

	$this->assertStringContainsString('<div class="tholdLegend" style="--thold-chip-min: calc(' . $expected . 'ch + 1.5rem)">', $output);
	$this->assertSame(count($states), substr_count($output, 'tholdLegendItem'));

	foreach ($states as $state) {
		$this->assertStringContainsString('<div class="tholdLegendItem ' . $state['class'] . '">' . $state['display'] . '</div>', $output);
	}
});

test('log legend renders one chip per log state using short labels', function (): void {
	ob_start();
	log_legend();
	$output = ob_get_clean();

	$states = $GLOBALS['thold_log_states'];

	$expected = 0;
	foreach ($states as $state) {
		$expected = max($expected, mb_strlen($state['display_short']));
	}

	$this->assertStringContainsString('<div class="tholdLegend" style="--thold-chip-min: calc(' . $expected . 'ch + 1.5rem)">', $output);
	$this->assertSame(count($states), substr_count($output, 'tholdLegendItem'));

	foreach ($states as $state) {
		$this->assertStringContainsString('<div class="tholdLegendItem ' . $state['class'] . '">' . $state['display_short'] . '</div>', $output);
	}
});
