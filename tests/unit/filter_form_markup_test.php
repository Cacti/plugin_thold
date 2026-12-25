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

function thold_test_filter_form_markup_pageSources(): array {
		$sources = [];
	
		foreach (glob(dirname(__DIR__, 2) . '/*.php') ?: [] as $file) {
			$sources[basename($file)] = (string) file_get_contents($file);
		}
	
		return $sources;

}

it('every filter table is marked as layout', function () {
		$found = 0;

		foreach (thold_test_filter_form_markup_pageSources() as $name => $source) {
			preg_match_all("/<table\\b[^>]*class='filterTable'[^>]*>/", $source, $matches);

			foreach ($matches[0] as $tag) {
				$found++;

				expect($tag)->toContain("role='presentation'");
			}
		}

		expect($found)->toBeGreaterThan(0);
	
});

it('every literal text input and select has a label', function () {
		$found = 0;

		foreach (thold_test_filter_form_markup_pageSources() as $name => $source) {
			preg_match_all("/<(?:select\\b|input type='text')[^>]*\\bid='([A-Za-z_]+)'/", $source, $matches);

			// An id repeats across the filter functions of one file, so each use needs its own label.
			foreach (array_count_values($matches[1]) as $id => $controls) {
				$found += $controls;

				expect(substr_count($source, "<label for='$id'>"))->toBe($controls);
			}
		}

		expect($found)->toBeGreaterThan(0);
	
});

it('template add rows use layout tables', function () {
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/setup.php');

		expect(substr_count($source, "<table role='presentation'>"))->toBe(2);
		expect($source)->not->toMatch('/^\t+<table>$/m');
	
});

it('notify accounts uses only the editors multi select', function () {
		$pages = thold_test_filter_form_markup_pageSources();

		foreach (['thold.php', 'thold_templates.php'] as $page) {
			expect(preg_match("/'notify_accounts'\s*=>\s*\[([^\]]+)]/", $pages[$page], $field))->toBe(1);
			expect($field[1])->toMatch("/'class'\s*=>\s*'multiselect'/");
		}
	
});

it('threshold list has no center element', function () {
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/thold.php');

		expect($source)->not->toContain('<center>');
	
});

it('empty threshold list cell is centred by class and spans all columns', function () {
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/thold.php');

		expect($source)->toContain("<td class='center' colspan='\" . (cacti_sizeof(\$display_text) + 1) . \"'>\" . __('No Thresholds', 'thold') . '</td>");
	
});
