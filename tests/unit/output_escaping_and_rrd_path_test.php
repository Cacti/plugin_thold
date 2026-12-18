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
 * A data source RRD path whose file name holds whitespace or quote
 * characters must not be placed in an rrdtool command line, where it would
 * split into several arguments.
 */

function output_escaping_and_rrd_path_pathProvider() : array {
	return [
		'plain'                    => ['/var/lib/cacti/rra/host_1.rrd', true],
		'space in directory only'  => ['/var/lib/cacti/my rra/host_1.rrd', true],
		'quote in directory'       => ['/var/lib/cacti/a"b/host.rrd', false],
		'newline in directory'     => ["/var/lib/cacti/test\nrra/host.rrd", false],
		'windows directory space'  => ['C:\\cacti data\\host.rrd', true],
		'space in file'            => ['/var/lib/cacti/rra/host 1.rrd', false],
		'tab in file'              => ["/var/lib/cacti/rra/host\t1.rrd", false],
		'newline in file'          => ["/var/lib/cacti/rra/host\n1.rrd", false],
		'apostrophe in file'       => ["/var/lib/cacti/rra/a'b.rrd", false],
		'double quote in file'     => ['/var/lib/cacti/rra/a"b.rrd', false],
		'backtick in file'         => ['/var/lib/cacti/rra/a`b.rrd', false],
		'windows path with space'  => ['C:\\rra\\host 1.rrd', false],
		'empty'                    => ['', false],
	];
}

function output_escaping_and_rrd_path_escapedCellProvider() : array {
	return [
		'thold.php external id'                 => ['thold.php', "form_selectable_ecell(\$thold_data['external_id'],"],
		'thold.php data source'                 => ['thold.php', 'form_selectable_ecell($data_source,'],
		'thold_graph.php external id'           => ['thold_graph.php', "form_selectable_ecell(\$thold_data['external_id'],"],
		'thold_graph.php log device'            => ['thold_graph.php', "form_selectable_ecell(\$l['hdescription'],"],
		'thold_templates.php external id'       => ['thold_templates.php', "form_selectable_ecell(\$template['external_id'],"],
		'thold_templates.php data source name'  => ['thold_templates.php', "form_selectable_ecell(\$template['data_source_name'],"],
	];
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

test('path safety', function (string $path, bool $expected): void {
	$this->assertSame($expected, thold_rrd_path_is_safe($path));
})->with(output_escaping_and_rrd_path_pathProvider());

test('statistics skips an unsafe path without calling rrdtool', function (): void {
	CactiStubs::willReturn('db_fetch_cell_prepared', "/var/lib/cacti/rra/a 'b.rrd");

	$this->assertFalse(thold_get_rrd_statistics(4, 1700000300, 1700000000, 'AVERAGE'));
	$this->assertSame([], CactiStubs::callsTo('rrdtool_execute'));
});

test('last update skips afile name with spaces', function (): void {
	CactiStubs::willReturn('get_data_source_path', '/var/lib/cacti/rra/router 4.rrd');

	$this->assertSame('', thold_rrd_last(4));
	$this->assertSame([], CactiStubs::callsTo('rrdtool_execute'));
});

test('directory spaces stay inside one rrdtool argument', function (): void {
	$path = '/var/lib/cacti/my rra/router.rrd';
	CactiStubs::$configOptions['storage_location'] = '1';
	CactiStubs::willReturn('get_data_source_path', $path);
	CactiStubs::willReturn('db_fetch_cell_prepared', $path);
	CactiStubs::willReturn('rrdtool_execute', "1700000300\n");
	CactiStubs::willReturn('rrdtool_execute', true);
	CactiStubs::willReturn('rrdtool_execute', '');

	$this->assertSame('1700000300', thold_rrd_last(4));
	thold_get_rrd_statistics(4, 1700000300, 1700000000, '');

	$this->assertSame([
		'last "' . $path . '"',
		'file_exists "' . $path . '"',
		'info "' . $path . '"',
	], array_column(CactiStubs::callsTo('rrdtool_execute'), 'sql'));
});

test('notify list template option escapes the name', function (): void {
	$source = file_get_contents(__DIR__ . '/../../notify_lists.php');

	$this->assertStringContainsString("'>' . html_escape(\$row['name']) . '</option>'", $source);
	$this->assertStringNotContainsString("'>' . \$row['name'] . '</option>'", $source);
});

test('notify list id is an integer in java script', function (): void {
	$source = (string) file_get_contents(__DIR__ . '/../../notify_lists.php');

	$this->assertStringNotContainsString("<?php print get_request_var('id'); ?>", $source);
	$this->assertSame(6, substr_count($source, "<?php print intval(get_request_var('id')); ?>"));
});

test('stored strings are escaped in list cells', function (string $file, string $needle): void {
	$source = (string) file_get_contents(__DIR__ . '/../../' . $file);

	$this->assertStringContainsString($needle, $source);
	$this->assertDoesNotMatchRegularExpression('/form_selectable_cell\((\$thold_data\[\'external_id\'\]|\$data_source,|\$l\[\'hdescription\'\]|\$template\[\'(external_id|data_source_name)\'\])/', $source);
})->with(output_escaping_and_rrd_path_escapedCellProvider());

test('the units suffix is escaped on the pages', function (): void {
	foreach (['thold.php', 'thold_graph.php'] as $file) {
		$source = (string) file_get_contents(__DIR__ . '/../../' . $file);

		$this->assertSame(2, substr_count($source, '$units_suffix = html_escape('), $file);
	}
});

test('notification queue escapes suspension and unknown topic labels', function (): void {
	$source = (string) file_get_contents(__DIR__ . '/../../notify_queue.php');

	$this->assertStringContainsString("html_start_box(__esc('Event Notifications [", $source);
	$this->assertStringContainsString("form_selectable_ecell(\$thold_notification_topics[\$n['topic']] ?? \$n['topic'],", $source);
	$this->assertStringContainsString("if (!isset(\$actions[get_request_var('drp_action')]))", $source);
});

test('raise message html passes the markup through', function (): void {
	if (function_exists('raise_message_html')) {
		$this->markTestSkipped('raise_message_html() is defined in this runtime.');
	}

	thold_raise_message_html('duplicate_email', 'invalid<br>&lt;b&gt;', MESSAGE_LEVEL_WARN);

	$calls = CactiStubs::callsTo('raise_message');

	$this->assertCount(1, $calls);
	$this->assertSame('invalid<br>&lt;b&gt;', $calls[0]['params'][0]);
});
