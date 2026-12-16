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
 * The source of a notification list page helper.
 *
 * The page cannot be included without running it, so the test requires only
 * this function from the repository's own file.
 *
 * @param string $function The helper to load.
 *
 * @return string
 */
function bdd_notify_list_source(string $function) {
	$source = (string) file_get_contents(dirname(__DIR__, 2) . '/notify_lists.php');
	$start  = strpos($source, 'function ' . $function . '(');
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
			$this::requireExtractedCode(bdd_notify_list_source('get_notification_header_label'));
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

describe('Feature: editing and duplicating a notification list', function () {
	beforeEach(function () {
		thold_test_load(dirname(__DIR__, 2) . '/includes/functions.php');

		foreach (['thold_notify_list_check_addresses', 'thold_notify_list_duplicate'] as $helper) {
			if (!function_exists($helper)) {
				$this::requireExtractedCode(bdd_notify_list_source($helper));
			}
		}
	});

	afterEach(function () {
		unset($_SESSION['sess_error_fields']['bcc_emails']);
	});

	test('empty addresses are ignored in either field', function ($to, $bcc) {
		thold_notify_list_check_addresses($to, $bcc);

		expect(CactiStubs::callsTo('raise_message'))->toBe([])
			->and(isset($_SESSION['sess_error_fields']['bcc_emails']))->toBeFalse();
	})->with([
		['', ''],
		['one@example.org, ', 'two@example.org, '],
		[', ', ', three@example.org'],
	]);

	test('a duplicate with spaces in both fields is flagged once and escaped in the message', function () {
		thold_notify_list_check_addresses('ops@example.org, <name>@example.org ', 'audit@example.org, <name>@example.org ');

		$messages = CactiStubs::callsTo('raise_message');
		expect($messages)->toHaveCount(1)
			->and($messages[0]['sql'])->toBe('duplicate_email')
			->and($messages[0]['params'][0])->toContain('&lt;name&gt;@example.org')
			->and($_SESSION['sess_error_fields']['bcc_emails'])->toBe('bcc_emails');
	});

	test('a copy preserves the recipients and settings and skips occupied suffixes', function ($enabled) {
		$list = [
			'enabled'     => $enabled,
			'description' => 'Operations',
			'emails'      => 'ops@example.org',
			'bcc_emails'  => 'audit@example.org',
			'format_file' => 'ops.html',
		];
		CactiStubs::willReturn('db_fetch_row_prepared', $list);
		CactiStubs::willReturn('db_fetch_cell_prepared', '1');
		CactiStubs::willReturn('db_fetch_cell_prepared', '1');
		CactiStubs::willReturn('db_fetch_cell_prepared', '0');

		expect(thold_notify_list_duplicate(3, 'Ops'))->toBeTrue()
			->and(array_column(CactiStubs::callsTo('db_fetch_cell_prepared'), 'params'))->toBe([['Ops'], ['Ops (1)'], ['Ops (2)']])
			->and(CactiStubs::callsTo('sql_save')[0]['params'])->toBe($list + ['id' => 0, 'name' => 'Ops (2)']);
	})->with(['on', '']);

	test('a bulk copy reserves space for suffixes without retrying earlier names', function () {
		$name = str_repeat('é', 128);
		$next = 0;

		foreach ([3, 4] as $id) {
			CactiStubs::willReturn('db_fetch_row_prepared', ['enabled' => 'on']);
			CactiStubs::willReturn('db_fetch_cell_prepared', '0');
			expect(thold_notify_list_duplicate($id, $name, $next))->toBeTrue();
		}

		expect(array_column(CactiStubs::callsTo('db_fetch_cell_prepared'), 'params'))->toBe([
			[$name], [str_repeat('é', 124) . ' (1)'],
		]);
	});

	test('a duplicate needs a new list ID', function ($result) {
		CactiStubs::willReturn('db_fetch_row_prepared', ['enabled' => 'on']);
		CactiStubs::willReturn('db_fetch_cell_prepared', '0');
		CactiStubs::willReturn('sql_save', $result);

		expect(thold_notify_list_duplicate(3, 'Ops'))->toBeFalse();
	})->with([false, '0']);

	test('a deleted list cannot be duplicated', function () {
		CactiStubs::willReturn('db_fetch_row_prepared', false);

		expect(thold_notify_list_duplicate(4, 'Ops'))->toBeFalse()
			->and(CactiStubs::callsTo('sql_save'))->toBe([]);
	});
});
