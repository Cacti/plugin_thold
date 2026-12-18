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
 * The filter rows of the plugin pages are layout tables holding form
 * controls. Screen readers need each control tied to its caption by a
 * <label for>, and need the layout tables marked as presentation so they
 * are not announced as data tables without headers.
 */

function filter_form_markup_pageSources() : array {
	$sources = [];

	foreach (glob(dirname(__DIR__, 2) . '/*.php') ?: [] as $file) {
		$sources[basename($file)] = (string) file_get_contents($file);
	}

	return $sources;
}

test('every filter table is marked as layout', function (): void {
	$found = 0;

	foreach (filter_form_markup_pageSources() as $name => $source) {
		preg_match_all("/<table\\b[^>]*class='filterTable'[^>]*>/", $source, $matches);

		foreach ($matches[0] as $tag) {
			$found++;

			$this->assertStringContainsString("role='presentation'", $tag, "$name: $tag");
		}
	}

	$this->assertGreaterThan(0, $found);
});

test('every literal text input and select has alabel', function (): void {
	$found = 0;

	foreach (filter_form_markup_pageSources() as $name => $source) {
		preg_match_all("/<(?:select\\b|input type='text')[^>]*\\bid='([A-Za-z_]+)'/", $source, $matches);

		// An id repeats across the filter functions of one file, so each use needs its own label.
		foreach (array_count_values($matches[1]) as $id => $controls) {
			$found += $controls;

			$this->assertSame($controls, substr_count($source, "<label for='$id'>"), "$name: control $id has $controls uses");
		}
	}

	$this->assertGreaterThan(0, $found);
});

test('template add rows use layout tables', function (): void {
	$source = (string) file_get_contents(dirname(__DIR__, 2) . '/setup.php');

	$this->assertSame(2, substr_count($source, "<table role='presentation'>"));
	$this->assertDoesNotMatchRegularExpression('/^\t+<table>$/m', $source);
});

test('notify accounts uses only the editors multi select', function (): void {
	$pages = filter_form_markup_pageSources();

	foreach (['thold.php', 'thold_templates.php'] as $page) {
		$this->assertSame(1, preg_match("/'notify_accounts'\s*=>\s*\[([^\]]+)]/", $pages[$page], $field), $page);
		$this->assertMatchesRegularExpression("/'class'\s*=>\s*'multiselect'/", $field[1], $page);
	}
});

test('threshold list has no center element', function (): void {
	$source = (string) file_get_contents(dirname(__DIR__, 2) . '/thold.php');

	$this->assertStringNotContainsString('<center>', $source);
});

test('empty threshold list cell is centred by class and spans all columns', function (): void {
	$source = (string) file_get_contents(dirname(__DIR__, 2) . '/thold.php');

	$this->assertStringContainsString(
		"<td class='center' colspan='\" . (cacti_sizeof(\$display_text) + 1) . \"'>\" . __('No Thresholds', 'thold') . '</td>",
		$source
	);
});
