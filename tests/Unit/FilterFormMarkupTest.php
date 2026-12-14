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
 * The filter rows of the plugin pages are layout tables holding form
 * controls. Screen readers need each control tied to its caption by a
 * <label for>, and need the layout tables marked as presentation so they
 * are not announced as data tables without headers.
 */
final class FilterFormMarkupTest extends TestCase {
	/**
	 * @return array<string, string>
	 */
	private function pageSources(): array {
		$sources = [];

		foreach (glob(dirname(__DIR__, 2) . '/*.php') ?: [] as $file) {
			$sources[basename($file)] = (string) file_get_contents($file);
		}

		return $sources;
	}

	/**
	 * @return void
	 */
	public function testEveryFilterTableIsMarkedAsLayout(): void {
		$found = 0;

		foreach ($this->pageSources() as $name => $source) {
			preg_match_all("/<table\\b[^>]*class='filterTable'[^>]*>/", $source, $matches);

			foreach ($matches[0] as $tag) {
				$found++;

				$this->assertStringContainsString("role='presentation'", $tag, "$name: $tag");
			}
		}

		$this->assertGreaterThan(0, $found);
	}

	/**
	 * @return void
	 */
	public function testEveryLiteralTextInputAndSelectHasALabel(): void {
		$found = 0;

		foreach ($this->pageSources() as $name => $source) {
			preg_match_all("/<(?:select\\b|input type='text')[^>]*\\bid='([A-Za-z_]+)'/", $source, $matches);

			// An id repeats across the filter functions of one file, so each use needs its own label.
			foreach (array_count_values($matches[1]) as $id => $controls) {
				$found += $controls;

				$this->assertSame($controls, substr_count($source, "<label for='$id'>"), "$name: control $id has $controls uses");
			}
		}

		$this->assertGreaterThan(0, $found);
	}

	/**
	 * @return void
	 */
	public function testTemplateAddRowsUseLayoutTables(): void {
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/setup.php');

		$this->assertSame(2, substr_count($source, "<table role='presentation'>"));
		$this->assertDoesNotMatchRegularExpression('/^\t+<table>$/m', $source);
	}

	/**
	 * Core applies Select2 to drop_multi fields unless they opt into MultiSelect.
	 * Both editors already initialize their own filterable account picker.
	 *
	 * @return void
	 */
	public function testNotifyAccountsUsesOnlyTheEditorsMultiSelect(): void {
		$pages = $this->pageSources();

		foreach (['thold.php', 'thold_templates.php'] as $page) {
			$this->assertSame(1, preg_match("/'notify_accounts'\s*=>\s*\[([^\]]+)]/", $pages[$page], $field), $page);
			$this->assertMatchesRegularExpression("/'class'\s*=>\s*'multiselect'/", $field[1], $page);
		}
	}

	/**
	 * @return void
	 */
	public function testThresholdListHasNoCenterElement(): void {
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/thold.php');

		$this->assertStringNotContainsString('<center>', $source);
	}

	/**
	 * Without the center element the empty-list message is centred by the class,
	 * and its cell still spans every column plus the checkbox column.
	 *
	 * @return void
	 */
	public function testEmptyThresholdListCellIsCentredByClassAndSpansAllColumns(): void {
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/thold.php');

		$this->assertStringContainsString(
			"<td class='center' colspan='\" . (cacti_sizeof(\$display_text) + 1) . \"'>\" . __('No Thresholds', 'thold') . '</td>",
			$source
		);
	}
}
