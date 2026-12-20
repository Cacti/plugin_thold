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
 * Paths that read a variable only some branches assign.
 *
 * Each one raised an undefined-variable warning in the poller or UI, and the
 * template import also reported the previous template's name for a template
 * that had none.
 */

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

beforeEach(function () {
		$this->savedIsWeb = $GLOBALS['config']['is_web'] ?? null;
	
});

afterEach(function () {
		if ($this->savedIsWeb === null) {
			unset($GLOBALS['config']['is_web']);
		} else {
			$GLOBALS['config']['is_web'] = $this->savedIsWeb;
		}

		
});

it('device format file without a list is empty', function () {
		expect(thold_get_device_notification_format_file(7, 0))->toBe('');
		expect(CactiStubs::callsTo('db_fetch_cell_prepared'))->toHaveCount(0);
	
});

it('device format file comes from the list', function () {
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM plugin_notification_lists', 'list.format');

		expect(thold_get_device_notification_format_file(7, 3))->toBe('list.format');
	
});

it('caller supplied sender has no display name', function () {
		$host = ['id' => 2];

		thold_mail('ops@example.org', '', 'alerts@example.org', 'ALERT: CPU', 'CPU is high', [], [], 0, $host);

		expect(CactiStubs::$mail[0]['from'])->toBe(['alerts@example.org', '']);
	
});

it('configured sender keeps its display name', function () {
		CactiStubs::$configOptions['thold_from_email'] = 'cacti@example.org';
		CactiStubs::$configOptions['thold_from_name']  = 'Cacti Alerts';

		$host = ['id' => 2];

		thold_mail('ops@example.org', '', '', 'ALERT: CPU', 'CPU is high', [], [], 0, $host);

		expect(CactiStubs::$mail[0]['from'])->toBe(['cacti@example.org', 'Cacti Alerts']);
	
});

it('template import does not reuse the previous template name', function () {
		$GLOBALS['config']['is_web'] = false;

		CactiStubs::willReturn('xml2array', [
			'thold_template_1' => ['hash' => 'aaa', 'name' => 'First', 'thold_type' => '0'],
			'thold_template_2' => ['hash' => 'bbb', 'thold_type' => '0'],
		]);

		$result = thold_template_import('<xml/>');

		expect($result['success'])->toBe([
			"Threshold Template 'First' Imported!",
			"Threshold Template '' Imported!",
		]);
	
});

it('template without a hash is reported as an import', function () {
		$cases = [
			[false, 1, 'success', "Threshold Template 'T' Imported!"],
			[true, 1, 'success', 'Threshold Template &#039;T&#039; Imported!'],
			[false, 0, 'failure', "Threshold Template 'T' Import Failed!"],
			[true, 0, 'failure', 'Threshold Template &#039;T&#039; Import Failed!'],
		];

		foreach ($cases as [$is_web, $saved, $key, $message]) {
			CactiStubs::reset();
			$GLOBALS['config']['is_web'] = $is_web;

			CactiStubs::willReturn('xml2array', ['thold_template_1' => ['name' => 'T', 'thold_type' => '0']]);
			CactiStubs::willReturn('sql_save', $saved);

			expect(thold_template_import('<xml/>')[$key])->toBe([$message]);
		}
	
});

it('template with a known hash is reported as an update', function () {
		$GLOBALS['config']['is_web'] = false;

		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM thold_template', 5);
		CactiStubs::willReturn('xml2array', ['thold_template_1' => ['hash' => 'aaa', 'name' => 'T', 'thold_type' => '0']]);

		expect(thold_template_import('<xml/>')['success'])->toBe(["Threshold Template 'T' Updated!"]);
	
});
