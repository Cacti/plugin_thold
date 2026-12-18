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
final class UnassignedVariableTest extends TestCase {
	/**
	 * $config['is_web'] as it was before the test, or null when unset.
	 *
	 * @var mixed
	 */
	private $savedIsWeb;

	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
	}

	/**
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->savedIsWeb = $GLOBALS['config']['is_web'] ?? null;
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void {
		if ($this->savedIsWeb === null) {
			unset($GLOBALS['config']['is_web']);
		} else {
			$GLOBALS['config']['is_web'] = $this->savedIsWeb;
		}

		parent::tearDown();
	}

	/**
	 * A device event with no notification list has no format file.
	 *
	 * @return void
	 */
	public function testDeviceFormatFileWithoutAListIsEmpty(): void {
		$this->assertSame('', thold_get_device_notification_format_file(7, 0));
		$this->assertCount(0, CactiStubs::callsTo('db_fetch_cell_prepared'));
	}

	/**
	 * @return void
	 */
	public function testDeviceFormatFileComesFromTheList(): void {
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM plugin_notification_lists', 'list.format');

		$this->assertSame('list.format', thold_get_device_notification_format_file(7, 3));
	}

	/**
	 * A sender passed in by the caller goes out without a display name.
	 *
	 * @return void
	 */
	public function testCallerSuppliedSenderHasNoDisplayName(): void {
		$host = ['id' => 2];

		thold_mail('ops@example.org', '', 'alerts@example.org', 'ALERT: CPU', 'CPU is high', [], [], 0, $host);

		$this->assertSame(['alerts@example.org', ''], CactiStubs::$mail[0]['from']);
	}

	/**
	 * Without a sender, the configured address and name are used.
	 *
	 * @return void
	 */
	public function testConfiguredSenderKeepsItsDisplayName(): void {
		CactiStubs::$configOptions['thold_from_email'] = 'cacti@example.org';
		CactiStubs::$configOptions['thold_from_name']  = 'Cacti Alerts';

		$host = ['id' => 2];

		thold_mail('ops@example.org', '', '', 'ALERT: CPU', 'CPU is high', [], [], 0, $host);

		$this->assertSame(['cacti@example.org', 'Cacti Alerts'], CactiStubs::$mail[0]['from']);
	}

	/**
	 * Each imported template is reported under its own name, not the name of
	 * the template imported before it.
	 *
	 * @return void
	 */
	public function testTemplateImportDoesNotReuseThePreviousTemplateName(): void {
		$GLOBALS['config']['is_web'] = false;

		CactiStubs::willReturn('xml2array', [
			'thold_template_1' => ['hash' => 'aaa', 'name' => 'First', 'thold_type' => '0'],
			'thold_template_2' => ['hash' => 'bbb', 'thold_type' => '0'],
		]);

		$result = thold_template_import('<xml/>');

		$this->assertSame([
			"Threshold Template 'First' Imported!",
			"Threshold Template '' Imported!",
		], $result['success']);
	}

	/**
	 * A template without a hash has no id to update, so it is reported as an
	 * import in every message variant, without reading a missing id key.
	 *
	 * @return void
	 */
	public function testTemplateWithoutAHashIsReportedAsAnImport(): void {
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

			$this->assertSame([$message], thold_template_import('<xml/>')[$key]);
		}
	}

	/**
	 * @return void
	 */
	public function testTemplateWithAKnownHashIsReportedAsAnUpdate(): void {
		$GLOBALS['config']['is_web'] = false;

		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'FROM thold_template', 5);
		CactiStubs::willReturn('xml2array', ['thold_template_1' => ['hash' => 'aaa', 'name' => 'T', 'thold_type' => '0']]);

		$this->assertSame(["Threshold Template 'T' Updated!"], thold_template_import('<xml/>')['success']);
	}
}
