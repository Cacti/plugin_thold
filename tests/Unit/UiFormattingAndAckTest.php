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
 * Verifies baseline percentage formatting, stale device-count cache guard,
 * graph-side acknowledge prompt rendering, and removal of invalid inline styles
 * and typos.
 */
final class UiFormattingAndAckTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
		self::loadPluginSource('includes/baseline.php');
		self::loadPluginSource('includes/queries.php');
		self::loadPluginSource('includes/threshold_api.php');
		self::loadPluginSource('tests/Fixtures/optional-core-functions.php');

		foreach (['get_simple_device_perms', 'get_policies', 'get_policy_where', 'general_header', 'thold_tabs', 'top_header', 'form_start', 'form_end', 'plugin_thold_csp_nonce', 'load_current_session_value'] as $fn) {
			if (!function_exists($fn)) {
				eval('function ' . $fn . '(...$args) { CactiStubs::record(' . var_export($fn, true) . ', "", $args); return CactiStubs::nextReturn(' . var_export($fn, true) . ', true); }');
			}
		}
	}

	/**
	 * @return void
	 */
	public function test_baseline_is_percent_matches_percentage_types_only(): void {
		foreach ([0, 1, 4, 5] as $pct_type) {
			$this->assertTrue(thold_baseline_is_percent($pct_type), "bl_type $pct_type should be percent");
		}

		foreach ([2, 3, 6, 7] as $abs_type) {
			$this->assertFalse(thold_baseline_is_percent($abs_type), "bl_type $abs_type should be absolute");
		}
	}

	/**
	 * @return void
	 */
	public function test_format_baseline_bound_adds_percent_for_percentage_types_only(): void {
		foreach ([0, 1, 4, 5] as $pct_type) {
			$out = thold_format_baseline_bound($pct_type, 100, 20, 2, 1024, true, false, '');
			$this->assertSame('100.00 [ 20.00 % ]', $out);
		}

		foreach ([2, 3, 6, 7] as $abs_type) {
			$out = thold_format_baseline_bound($abs_type, 100, 20, 2, 1024, true, false, '');
			$this->assertSame('100.00 [ 20.00 ]', $out);
		}

		$this->assertSame('-', thold_format_baseline_bound(0, '', 20, 2, 1024, true, false, ''));
		$this->assertSame('N/A', thold_format_baseline_bound(0, '', 20, 2, 1024, true, false, '', 'N/A'));
	}

	/**
	 * @return void
	 */
	public function test_thold_get_allowed_devices_refetches_count_when_cache_is_stale_zero(): void {
		CactiStubs::reset();
		$_SESSION['sess_user_id'] = 1;

		CactiStubs::willReturn('read_config_option', 0);
		CactiStubs::willReturn('get_simple_device_perms', true);
		CactiStubs::willReturn('read_user_setting', '');
		CactiStubs::willReturn('read_config_option', 1);
		CactiStubs::willReturn('read_config_option', 300);
		CactiStubs::willReturn('get_policies', []);
		CactiStubs::willReturn('db_column_exists', true);
		CactiStubs::willReturn('db_fetch_assoc', [
			['id' => 42, 'description' => 'Down Host'],
		]);
		CactiStubs::willReturn('get_total_row_data', 0);
		CactiStubs::willReturn('db_fetch_cell', 1);

		$total_rows = 0;
		$hosts      = thold_get_allowed_devices('', 'description', '0,30', $total_rows, 1, 0);

		$this->assertCount(1, $hosts);
		$this->assertSame(1, $total_rows);
	}

	/**
	 * @return void
	 */
	public function test_ack_prompt_uses_graph_header_and_lists_escaped_threshold(): void {
		CactiStubs::reset();
		CactiStubs::willReturn('api_user_realm_auth', true);
		CactiStubs::willReturn('db_fetch_row_prepared', [
			'id'             => 7,
			'host_id'        => 3,
			'local_graph_id' => 9,
			'local_data_id'  => 5,
		]);
		CactiStubs::willReturn('is_graph_allowed', true);
		CactiStubs::willReturn('db_fetch_row_prepared', [
			'id'          => 7,
			'name_cache'  => 'CPU <script>alert(1)</script>',
			'name'        => 'CPU',
			'description' => 'core-router',
		]);

		ob_start();
		thold_threshold_ack_prompt(7);
		$html = (string) ob_get_clean();

		$this->assertNotEmpty(CactiStubs::callsTo('general_header'));
		$this->assertStringContainsString("<div class='tabs'>", $html);
		$this->assertSame([], CactiStubs::callsTo('top_header'));
		$this->assertStringContainsString('<ul><li>core-router - CPU &lt;script&gt;alert(1)&lt;/script&gt;</li></ul>', $html);
		$this->assertStringNotContainsString('<script>alert(1)</script>', $html);
	}

	/**
	 * @return void
	 */
	public function test_no_invalid_warning_color_font_tags_or_known_typos_remain(): void {
		$root = dirname(__DIR__, 2);

		$thold_php = (string) file_get_contents($root . '/thold.php');
		$this->assertStringNotContainsString("case THOLD_SEVERITY_WARNING:\n\t\t\t\t\t\t\t\$color = 'warning';", $thold_php);
		$this->assertStringNotContainsString('Percentable', $thold_php);

		$thold_graph = (string) file_get_contents($root . '/thold_graph.php');
		$this->assertStringNotContainsString('Ascknowledged', $thold_graph);

		$thold_templates = (string) file_get_contents($root . '/thold_templates.php');
		$this->assertStringNotContainsString('Percentable', $thold_templates);

		$settings = (string) file_get_contents($root . '/includes/settings.php');
		$this->assertStringNotContainsString('repipients', $settings);

		$webapi = (string) file_get_contents($root . '/includes/webapi.php');
		$this->assertStringNotContainsString('<font color=', $webapi);
	}
}
