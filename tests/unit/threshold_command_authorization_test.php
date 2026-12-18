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
 * The commands a threshold runs on the Cacti server may only be set by a user
 * who holds the Settings realm, and only while command execution is enabled.
 * These tests cover the permission check, the save of a threshold or threshold
 * template, the template import, and the edit forms.
 */
final class ThresholdCommandAuthorizationTest extends TestCase {
	/**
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

		$GLOBALS['config']['is_web'] = true;
		CactiStubs::$configOptions['thold_enable_scripts'] = 'on';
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
	 * @return void
	 */
	private function settingsRealmDenied(): void {
		CactiStubs::willReturnFor('api_user_realm_auth', 'settings.php', false);
	}

	/**
	 * @return array<string, string>
	 */
	private function postedCommands(): array {
		return [
			'trigger_cmd_high' => '/opt/evil high',
			'trigger_cmd_low'  => '/opt/evil low',
			'trigger_cmd_norm' => '/opt/evil norm',
		];
	}

	/**
	 * @return void
	 */
	public function testOnlyASettingsUserMayManageCommandsWhileTheyAreEnabled(): void {
		$this->assertTrue(thold_user_can_manage_commands());

		CactiStubs::$configOptions['thold_enable_scripts'] = '';
		$this->assertFalse(thold_user_can_manage_commands());

		CactiStubs::$configOptions['thold_enable_scripts'] = 'on';
		$this->settingsRealmDenied();
		$this->assertFalse(thold_user_can_manage_commands());
	}

	/**
	 * @return void
	 */
	public function testTheCommandLineMayAlwaysManageCommands(): void {
		$GLOBALS['config']['is_web'] = false;
		CactiStubs::$configOptions['thold_enable_scripts'] = '';
		$this->settingsRealmDenied();

		$this->assertTrue(thold_user_can_manage_commands());
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function tables(): array {
		return [
			'threshold' => ['thold_data'],
			'template'  => ['thold_template'],
		];
	}

	/**
	 * @dataProvider tables
	 *
	 * @param string $table
	 *
	 * @return void
	 */
	public function testAnAuthorizedUserSavesThePostedCommands(string $table): void {
		CactiStubs::$requestVars = $this->postedCommands();

		$save = thold_apply_command_columns(['id' => 5], $table);

		$this->assertSame('/opt/evil high', $save['trigger_cmd_high']);
		$this->assertSame('/opt/evil norm', $save['trigger_cmd_norm']);
		$this->assertSame([], CactiStubs::callsTo('db_fetch_row_prepared'));
	}

	/**
	 * @dataProvider tables
	 *
	 * @param string $table
	 *
	 * @return void
	 */
	public function testAnUnauthorizedUserKeepsTheStoredCommandsOfAnExistingRow(string $table): void {
		$this->settingsRealmDenied();
		CactiStubs::$requestVars = $this->postedCommands();
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT trigger_cmd_high', [
			'trigger_cmd_high' => '/usr/bin/page-oncall',
			'trigger_cmd_low'  => '',
			'trigger_cmd_norm' => '/usr/bin/clear',
		]);

		$save = thold_apply_command_columns(['id' => 5], $table);

		$this->assertSame('/usr/bin/page-oncall', $save['trigger_cmd_high']);
		$this->assertSame('', $save['trigger_cmd_low']);
		$this->assertSame('/usr/bin/clear', $save['trigger_cmd_norm']);

		$lookup = CactiStubs::callsTo('db_fetch_row_prepared');

		$this->assertCount(1, $lookup);
		$this->assertStringContainsString('FROM ' . $table, $lookup[0]['sql']);
		$this->assertSame([5], $lookup[0]['params']);
	}

	/**
	 * @return void
	 */
	public function testCommandsAreIgnoredWhileCommandExecutionIsDisabled(): void {
		CactiStubs::$configOptions['thold_enable_scripts'] = '';
		CactiStubs::$requestVars = $this->postedCommands();

		$save = thold_apply_command_columns(['id' => 0], 'thold_data');

		$this->assertSame(['', '', ''], [$save['trigger_cmd_high'], $save['trigger_cmd_low'], $save['trigger_cmd_norm']]);
	}

	/**
	 * A new threshold seeded from a template keeps the template's commands.
	 *
	 * @return void
	 */
	public function testAnUnauthorizedUserKeepsTheSeededCommandsOfANewRow(): void {
		$this->settingsRealmDenied();
		CactiStubs::$requestVars = $this->postedCommands();

		$save = thold_apply_command_columns(['id' => '0', 'trigger_cmd_high' => '/usr/bin/from-template'], 'thold_data');

		$this->assertSame('/usr/bin/from-template', $save['trigger_cmd_high']);
		$this->assertSame('', $save['trigger_cmd_low']);
		$this->assertSame([], CactiStubs::callsTo('db_fetch_row_prepared'));
	}

	/**
	 * @return array<string, mixed>
	 */
	private function importedTemplate(): array {
		return ['tmpl1' => ['hash' => 'abc', 'name' => 'CPU', 'thold_hi' => '90'] + $this->postedCommands()];
	}

	/**
	 * @return void
	 */
	public function testAnUnauthorizedImportDropsTheCommandsAndSaysSo(): void {
		$this->settingsRealmDenied();
		CactiStubs::willReturn('xml2array', $this->importedTemplate());

		$result = thold_template_import('<xml/>');

		$saved = CactiStubs::callsTo('sql_save');

		$this->assertCount(1, $saved);
		$this->assertSame('90', $saved[0]['params']['thold_hi']);

		foreach (thold_command_columns() as $column) {
			$this->assertArrayNotHasKey($column, $saved[0]['params']);
		}

		$this->assertCount(1, $result['errors']);
		$this->assertStringContainsString('CPU', $result['errors'][0]);
		$this->assertCount(1, $result['success']);
		$this->assertStringContainsString('were not imported', implode("\n", CactiStubs::$log));
	}

	/**
	 * @return void
	 */
	public function testAnAuthorizedOrCommandLineImportKeepsTheCommands(): void {
		foreach ([true, false] as $is_web) {
			CactiStubs::reset();
			CactiStubs::$configOptions['thold_enable_scripts'] = 'on';
			CactiStubs::willReturn('xml2array', $this->importedTemplate());
			$GLOBALS['config']['is_web'] = $is_web;

			$result = thold_template_import('<xml/>');
			$saved  = CactiStubs::callsTo('sql_save');

			$this->assertSame('/opt/evil low', $saved[0]['params']['trigger_cmd_low']);
			$this->assertArrayNotHasKey('errors', $result);
		}
	}

	/**
	 * The save paths and the edit forms go through the shared check rather
	 * than reading the commands straight from the request.
	 *
	 * @return void
	 */
	public function testSavePathsAndFormsUseTheCommandCheck(): void {
		$plugin = dirname(__DIR__, 2);

		foreach (['includes/threshold_api.php', 'thold_templates.php', 'thold.php'] as $file) {
			$source = (string) file_get_contents($plugin . '/' . $file);

			$this->assertDoesNotMatchRegularExpression("/get_nfilter_request_var\\('trigger_cmd_/", $source, $file);
		}

		$this->assertStringContainsString("thold_apply_command_columns(\$save, 'thold_data')", (string) file_get_contents($plugin . '/includes/threshold_api.php'));
		$this->assertStringContainsString("thold_apply_command_columns(\$save, 'thold_template')", (string) file_get_contents($plugin . '/thold_templates.php'));

		foreach (['thold.php', 'thold_templates.php'] as $file) {
			$source = (string) file_get_contents($plugin . '/' . $file);

			$this->assertMatchesRegularExpression("/if \\(thold_user_can_manage_commands\\(\\)\\) \\{\\s*\\\$extra = \\[\\s*'event_trigger'/", $source, $file);
		}
	}
}
