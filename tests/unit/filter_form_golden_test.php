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

if (!function_exists('html_escape_request_var')) {
	function html_escape_request_var($name, $default = '') {
		return html_escape(get_request_var($name, $default));
	}
}

if (!function_exists('html_host_filter')) {
	function html_host_filter($host_id = '-1') {
		print "<td class='host-filter' data-host='" . html_escape($host_id) . "'></td>";
	}
}

/*
 * Read the recording switch when the file loads: threshold commands run by
 * earlier tests clear the THOLD_* environment, this variable included.
 */
if (!defined('THOLD_TEST_RECORD_GOLDEN')) {
	define('THOLD_TEST_RECORD_GOLDEN', getenv('THOLD_RECORD_GOLDEN') === '1');
}

/**
 * Byte-for-byte record of every filter form the list pages print.
 *
 * The page functions query the database and print whole screens, so the
 * form markup is cut out of each function's source (from its <form> to the
 * matching </form>) and run as a template with the request state the page
 * would have. The fixtures were recorded before the repeated filter cells
 * moved into includes/display.php; the same cut keeps working after the move
 * because the cells are still inside the form. Set THOLD_RECORD_GOLDEN=1 to
 * rewrite the fixtures after an intended markup change.
 */

function filter_form_golden_forms() : array {
	return [
		'thold list'        => ['thold.php', 'list_tholds'],
		'graph thresholds'  => ['thold_graph.php', 'form_thold_filter'],
		'graph devices'     => ['thold_graph.php', 'form_host_filter'],
		'graph log'         => ['thold_graph.php', 'form_thold_log_filter'],
		'notify hosts'      => ['notify_lists.php', 'thold_notify_list_hosts'],
		'notify thresholds' => ['notify_lists.php', 'thold_notify_list_tholds'],
		'notify templates'  => ['notify_lists.php', 'thold_notify_list_templates'],
		'notify lists'      => ['notify_lists.php', 'lists'],
		'template list'     => ['thold_templates.php', 'templates'],
		'notify queue'      => ['notify_queue.php', 'notify_queue'],
	];
}

function filter_form_golden_formsAndStates() : array {
	$cases = [];

	foreach (filter_form_golden_forms() as $label => [$file, $function]) {
		foreach (['defaults', 'selected', 'edge'] as $state) {
			$cases["$label, $state"] = [$file, $function, $state];
		}
	}

	return $cases;
}

function filter_form_golden_render(string $file, string $function, string $state) : string {
	$source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);
	$start  = strpos($source, "function $function(");

	PHPUnit\Framework\Assert::assertNotFalse($start, "$file: function $function");

	$open = strpos($source, '<form', $start);
	$end  = strpos($source, '</form>', (int) $open);

	PHPUnit\Framework\Assert::assertNotFalse($open, "$file: $function has a form");
	PHPUnit\Framework\Assert::assertNotFalse($end, "$file: $function closes its form");

	$template = substr($source, (int) $open, (int) $end + 7 - (int) $open);

	CactiStubs::$matchedReturns['db_fetch_assoc'] = [
		['FROM sites', [['id' => '1', 'name' => 'Site <One>'], ['id' => '2', 'name' => 'Site Two']]],
		['FROM host_template', [['id' => '5', 'name' => 'Cisco & Co'], ['id' => '7', 'name' => 'Linux']]],
		['FROM thold_template', [['id' => '3', 'name' => 'Template <3>'], ['id' => '4', 'name' => 'Template 4']]],
		['SELECT DISTINCT data_template.id', [['id' => '4', 'name' => 'Traffic'], ['id' => '6', 'name' => 'Errors & Drops']]],
	];

	// The threshold log filter lists the thresholds through get_allowed_thresholds()
	CactiStubs::$matchedReturns['db_fetch_assoc_prepared'] = [
		['FROM thold_data AS td', [['id' => '9', 'name_cache' => 'Threshold <9>'], ['id' => '10', 'name_cache' => 'Threshold 10']]],
	];

	if ($state === 'selected') {
		CactiStubs::$requestVars = [
			'rfilter'           => 'a<b>&"c',
			'filter'            => 'q<>&',
			'site_id'           => '2',
			'host_id'           => '5',
			'host_template_id'  => '7',
			'thold_template_id' => '3',
			'data_template_id'  => '4',
			'template'          => '3',
			'threshold_id'      => '9',
			'state'             => '101',
			'status'            => '4',
			'host_status'       => '3',
			'topic'             => 'thold_mail',
			'processed'         => '1',
			'associated'        => 'true',
			'rows'              => '30',
			'auto_refresh'      => '60',
			'page'              => '2',
			'id'                => '4',
		];
	}

	if ($state === 'edge') {
		CactiStubs::$requestVars = [
			'site_id'           => '0',
			'host_template_id'  => '0',
			'thold_template_id' => '-2',
			'data_template_id'  => '-1',
			'state'             => '0',
			'host_status'       => '-1',
			'rows'              => '-1',
			'auto_refresh'      => '0',
		];
	}

	$item_rows = [-1 => 'All', 10 => '10', 30 => '30', 40 => 'A&B <40>'];

	return filter_form_golden_evaluate($template, $item_rows, [
		'thold_templates'           => [['id' => '3', 'name' => 'Template <3>'], ['id' => '4', 'name' => 'Template 4']],
		'state'                     => $state === 'selected' ? 1 : 0,
		'thold_log_states'          => ['4' => ['display' => 'Alert & Co'], '5' => ['display' => 'Restoral']],
		'thold_notification_topics' => ['thold_mail' => 'Mail <T>', 'thold_cmd' => 'Cmd'],
		'data_templates'            => [['id' => '4', 'name' => 'Traffic'], ['id' => '6', 'name' => 'Errors & Drops']],
	]);
}

function filter_form_golden_evaluate(string $template, array $item_rows, array $locals) : string {
	extract($locals);

	// The template is this repository's own page source, never request data.
	// It is run from a temporary file so the page's PHP blocks see these locals.
	$file = (string) tempnam(sys_get_temp_dir(), 'thold-form-');
	file_put_contents($file, $template);
	ob_start();

	try {
		include $file;
	} finally {
		$output = (string) ob_get_clean();
		unlink($file);
	}

	return $output;
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

test('form markup is unchanged', function (string $file, string $function, string $state): void {
	$actual = filter_form_golden_render($file, $function, $state);

	$name   = preg_replace('/[^a-z0-9]+/', '-', strtolower("$file-$function-$state"));
	$golden = dirname(__DIR__) . "/Fixtures/filter-markup/$name.golden";

	if (THOLD_TEST_RECORD_GOLDEN) {
		@mkdir(dirname($golden), 0777, true);
		file_put_contents($golden, $actual);
	}

	$this->assertFileExists($golden);
	$this->assertSame((string) file_get_contents($golden), $actual);
	$this->assertStringContainsString('<form', $actual);
})->with(filter_form_golden_formsAndStates());
