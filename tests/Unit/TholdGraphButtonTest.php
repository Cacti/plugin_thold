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
 * thold_graph_button() renders this plugin's graph-page drilldown action
 * icons. This covers the VRULE toggle button's markup, including the
 * 'Toggle Threshold VRULES On'/'Off' title that shows as a label in Cacti's
 * graph action menu.
 */
final class TholdGraphButtonTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('setup.php');
	}

	/**
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		CactiStubs::reset();
	}

	/**
	 * @return void
	 */
	public function test_it_prints_the_vrule_button_with_the_shortened_title(): void {
		// A threshold exists for the graph, so the VRULE toggle is shown; the
		// aggregate lookup returns a row so the Create Threshold branch is skipped.
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'thold_data', 123);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'aggregate_graphs', 5);

		$_SERVER['REQUEST_URI'] = '/cacti/graph_view.php?action=preview';
		$_SESSION               = [];

		ob_start();
		thold_graph_button([1 => ['local_graph_id' => 10, 'rra' => 5]]);
		$html = ob_get_clean();

		$this->assertStringContainsString('iconLink tholdVRule', $html);
		$this->assertStringContainsString('tholdVRules far fa-chart-bar', $html);
		// Default state (no session/request var) resolves to the 'On' action and
		// keeps the Thold-specific 'Threshold' reference.
		$this->assertStringContainsString('Toggle Threshold VRULES On', $html);
		$this->assertStringNotContainsString('Toggle VRULES', $html);
	}

	/**
	 * @return void
	 */
	public function test_it_shows_the_off_title_when_vrules_are_enabled(): void {
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'thold_data', 123);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'aggregate_graphs', 5);

		$_SERVER['REQUEST_URI'] = '/cacti/graph_view.php?action=preview';
		// VRULEs already drawing (session on) resolves to the 'Off' action title.
		$_SESSION               = ['sess_config_array' => ['thold_draw_vrules' => 'on']];

		ob_start();
		thold_graph_button([1 => ['local_graph_id' => 10, 'rra' => 5]]);
		$html = ob_get_clean();

		$this->assertStringContainsString('Toggle Threshold VRULES Off', $html);
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function toggleLinkProvider(): array {
		return [
			'page with a query string'    => ['/cacti/graph_view.php?action=preview', '/cacti/graph_view.php?action=preview&amp;thold_vrule=off'],
			'page without a query string' => ['/cacti/graph_view.php', '/cacti/graph_view.php?thold_vrule=off'],
			'earlier toggle is replaced'  => ['/cacti/graph_view.php?action=preview&thold_vrule=off', '/cacti/graph_view.php?action=preview&amp;thold_vrule=off'],
			'markup characters'           => ['/graph_view.php?a="><b>', '/graph_view.php?a=&quot;&gt;&lt;b&gt;&amp;thold_vrule=off'],
			'doubled leading slash'       => ['//other.example/graph_view.php?action=preview', '/other.example/graph_view.php?action=preview&amp;thold_vrule=off'],
			'leading backslash'           => ['/\\other.example/graph_view.php', '/other.example/graph_view.php?thold_vrule=off'],
			'slashes joined by removal'   => ['/&thold_vrule=on/other.example/graph_view.php', '/other.example/graph_view.php?thold_vrule=off'],
			'backslash left by removal'   => ['/&thold_vrule=off\\other.example/graph_view.php', '/other.example/graph_view.php?thold_vrule=off'],
			'absolute request target'     => ['http://other.example/graph_view.php', '/http://other.example/graph_view.php?thold_vrule=off'],
			'tab between the slashes'     => ["/\t/other.example/graph_view.php", '/other.example/graph_view.php?thold_vrule=off'],
			'empty request target'        => ['', '/?thold_vrule=off'],
		];
	}

	/**
	 * The toggle link is fetched by the page script, so it has to stay a
	 * path on the serving host whatever shape the request target had.
	 *
	 * @dataProvider toggleLinkProvider
	 *
	 * @param string $request_uri
	 * @param string $expected_href
	 *
	 * @return void
	 */
	public function test_the_toggle_link_is_a_path_on_the_serving_host(string $request_uri, string $expected_href): void {
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'thold_data', 123);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'aggregate_graphs', 5);

		$_SERVER['REQUEST_URI'] = $request_uri;
		$_SESSION               = [];

		ob_start();
		thold_graph_button([1 => ['local_graph_id' => 10, 'rra' => 5]]);
		$html = ob_get_clean();

		$this->assertStringContainsString('<a class="iconLink tholdVRule" href="' . $expected_href . '" title=', $html);
	}

	/**
	 * @return void
	 */
	public function test_the_create_link_carries_the_graph_id_as_an_integer(): void {
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'thold_data', 0);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'aggregate_graphs', 0);

		$_SERVER['REQUEST_URI'] = '/cacti/graph_view.php';
		$_SESSION               = [];

		ob_start();
		thold_graph_button([1 => ['local_graph_id' => '10"><b>', 'rra' => 5]]);
		$html = ob_get_clean();

		$this->assertStringContainsString('thold.php?action=add&amp;usetemplate=1&amp;local_graph_id=10" title=', $html);
		$this->assertStringNotContainsString('<b>', $html);
	}
}
