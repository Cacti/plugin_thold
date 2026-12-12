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
 * Feature: a notification list's name reads as written in its page titles.
 *
 * notify_lists.php is a page script, so the label function and the box titles
 * are read from its source: the label is escaped once when it is built, and
 * each box title prints it as it is.
 */

uses(TestCase::class);

/**
 * The source of get_notification_header_label(), taken from the page script.
 *
 * The page cannot be included without running it, so the test requires only
 * this function from the repository's own file.
 *
 * @return string
 */
function bdd_header_label_source() {
	$source = (string) file_get_contents(dirname(__DIR__, 2) . '/notify_lists.php');
	$start  = strpos($source, 'function get_notification_header_label(');
	$end    = strpos($source, "\n}\n", (int) $start);

	return substr($source, (int) $start, (int) $end + 2 - (int) $start);
}

/**
 * The box titles notify_lists.php builds around the header label.
 *
 * @return array<int, string>
 */
function bdd_header_label_titles() {
	$source = (string) file_get_contents(dirname(__DIR__, 2) . '/notify_lists.php');

	preg_match_all("/html_start_box\\(__\\('[^']+', 'thold'\\) \\. ' ' \\. ([^,]+?)\\s*,/", $source, $matches);

	return $matches[1];
}

describe('Feature: a notification list name reads as written in its page titles', function () {
	test('the label escapes the list name once and every box title prints it as it is', function () {
		// Given a notification list named with an ampersand and angle brackets
		if (!function_exists('get_notification_header_label')) {
			$this::requireExtractedCode(bdd_header_label_source());
		}

		CactiStubs::$requestVars = ['id' => '3'];
		CactiStubs::willReturn('db_fetch_row_prepared', ['name' => 'R&D <ops>']);

		// When the edit page builds its label and titles
		$label  = get_notification_header_label();
		$titles = bdd_header_label_titles();

		// Then the name is escaped once, and the four box titles add no second escape
		expect($label)->toBe('[edit: R&amp;D &lt;ops&gt;]')
			->and($titles)->toBe(['$header_label', '$header_label', '$header_label', '$header_label']);
	});
});
