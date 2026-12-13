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

/*
 * Feature: paging a filtered list keeps the filter.
 *
 * The pager links append "&page=N" to the base URL a page hands it, so a
 * filter value in that URL has to be encoded. The pages are scripts, so the
 * base URL expression is read from each page's source and run.
 */

uses(TestCase::class);

/**
 * The base URL expression a page passes to html_nav_bar().
 *
 * The page cannot be included without running it, so the test requires only
 * this expression from the repository's own file.
 *
 * @param string $file The page script.
 *
 * @return string
 */
function bdd_pager_base_url_source($file) {
	$source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);

	preg_match('/html_nav_bar\((.+?), MAX_DISPLAY_PAGES/', $source, $match);

	return 'return ' . $match[1] . ';';
}

describe('Feature: paging a filtered list keeps the filter', function () {
	test('the filter in a pager link survives an ampersand, a hash and a space', function ($file) {
		// Given a list filtered on text with URL delimiters in it
		CactiStubs::$requestVars = ['filter' => 'R&D #1'];

		// When the next page link is built from the base URL
		parse_str((string) parse_url($this::requireExtractedCode(bdd_pager_base_url_source($file)) . '&page=2', PHP_URL_QUERY), $query);

		// Then the next page asks for the same filter and that page
		expect($query)->toBe(['filter' => 'R&D #1', 'page' => '2']);
	})->with([
		'notification queue'  => ['notify_queue.php'],
		'threshold templates' => ['thold_templates.php'],
	]);
});
