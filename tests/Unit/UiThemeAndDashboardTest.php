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
 * Verifies theme stylesheet coverage, legend colour uniqueness, contrast
 * rules, and dashboard trend chart rendering.
 */
final class UiThemeAndDashboardTest extends TestCase {
	private const THEMES = [
		'classic',
		'dark',
		'deepness',
		'emerald',
		'linklight',
		'midwinter',
		'modern',
		'paper-plane',
		'paw',
		'sunrise',
	];

	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
		self::loadPluginSource('includes/dashboard_common.php');
		self::loadPluginSourceAlways('includes/arrays.php');
	}

	/**
	 * @return void
	 */
	public function test_every_cacti_theme_has_a_stylesheet(): void {
		$css_dir = dirname(__DIR__, 2) . '/css';

		foreach (self::THEMES as $theme) {
			$this->assertFileExists($css_dir . '/' . $theme . '.css');
		}
	}

	/**
	 * @return void
	 */
	public function test_midwinter_defines_high_contrast_pills_and_table_scroll(): void {
		$css = (string) file_get_contents(dirname(__DIR__, 2) . '/css/midwinter.css');

		$this->assertStringContainsString('.thold-pill.tholdAlert', $css);
		$this->assertStringContainsString('.thold-pill.deviceDownFull', $css);
		$this->assertStringContainsString('color: #ffffff;', $css);
		$this->assertMatchesRegularExpression('/div\.cactiTable:has\(\.thold-pill\)\s*\{[^}]*overflow-x:\s*auto;/s', $css);
	}

	/**
	 * @return void
	 */
	public function test_paper_plane_and_sunrise_style_graph_data_and_rows(): void {
		$css_dir     = dirname(__DIR__, 2) . '/css';
		$paper_plane = (string) file_get_contents($css_dir . '/paper-plane.css');
		$sunrise     = (string) file_get_contents($css_dir . '/sunrise.css');

		$this->assertStringContainsString('td.textArea:has(#local_graph_id)', $paper_plane);
		$this->assertStringContainsString('tr.tableRow:has(.thold-pill):not(.even):not(.odd)', $paper_plane);
		$this->assertStringContainsString('td.textArea:has(#local_graph_id)', $sunrise);
		$this->assertMatchesRegularExpression('/div\.cactiTable:has\(\.thold-pill\)\s*\{[^}]*overflow-x:\s*auto;/s', $sunrise);
	}

	/**
	 * @return void
	 */
	public function test_dashboard_css_clears_toolbar_and_sizes_trend_chart(): void {
		$css = (string) file_get_contents(dirname(__DIR__, 2) . '/css/dashboard.css');

		$this->assertMatchesRegularExpression('/\.tholdDashToolbar\s*\{[^}]*clear:\s*both;/s', $css);
		$this->assertMatchesRegularExpression('/\.ccSpark\.tholdDashTrendChart\s*\{[^}]*height:\s*120px;/s', $css);
		$this->assertStringContainsString('.tholdDashTrendChart .ccSparkLine--s3', $css);
	}

	/**
	 * @return void
	 */
	public function test_legend_classes_have_distinct_colors_per_legend(): void {
		$css_dir = dirname(__DIR__, 2) . '/css';

		foreach (self::THEMES as $theme) {
			$css    = (string) file_get_contents($css_dir . '/' . $theme . '.css');
			$colors = [];

			if (preg_match_all('/([^\{\}]+)\{\s*background-color:\s*(#[0-9a-fA-F]{6})\s*;/m', $css, $matches, PREG_SET_ORDER)) {
				foreach ($matches as $match) {
					foreach (explode(',', $match[1]) as $selector) {
						if (preg_match('/\.tholdLegend\s+\.([A-Za-z0-9_-]+)/', trim($selector), $sel)) {
							$colors[$sel[1]] = strtolower($match[2]);
						}
					}
				}
			}

			foreach (['deviceDownFull', 'deviceErrorFull', 'deviceRecoveringFull', 'deviceUpFull', 'deviceUnknownFull', 'deviceDisabledFull', 'deviceNotMonFull'] as $cls) {
				$this->assertArrayHasKey($cls, $colors, "$theme missing legend color for $cls");
			}

			$host_colors = array_intersect_key($colors, array_flip(['deviceDownFull', 'deviceErrorFull', 'deviceRecoveringFull', 'deviceUpFull', 'deviceUnknownFull', 'deviceDisabledFull', 'deviceNotMonFull']));
			$this->assertCount(7, array_unique(array_values($host_colors)), "$theme shares host legend colors");

			$log_classes = ['tholdAlertNotify', 'tholdAlert2Warn', 'tholdWarningNotify', 'tholdReTriggerEvent', 'tholdRestoralNotify', 'tholdTriggerEvent', 'tholdWarnTrigger', 'tholdRestoralEvent', 'tholdAcknowledgment'];
			$log_colors  = array_intersect_key($colors, array_flip($log_classes));
			$this->assertCount(9, array_unique(array_values($log_colors)), "$theme shares log legend colors");
		}
	}

	/**
	 * @return void
	 */
	public function test_dashboard_multiline_uses_trend_chart_class(): void {
		$html = thold_dash_multiline([
			['values' => [1, 2, 1], 'label' => 'Alerts'],
			['values' => [0, 1, 0], 'label' => 'Warnings'],
			['values' => [1, 2, 1], 'label' => 'Restorals'],
		], 'Alerts, warnings and restorals per interval');

		$this->assertStringContainsString('<div class="ccSpark tholdDashTrendChart">', $html);
		$this->assertStringContainsString('ccSparkLine--s1', $html);
		$this->assertStringContainsString('ccSparkLine--s3', $html);
	}
}
