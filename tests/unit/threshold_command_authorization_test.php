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

uses(TestCase::class);

function threshold_command_authorization_settingsRealmDenied() : void {
	CactiStubs::willReturnFor('api_user_realm_auth', 'settings.php', false);
}

function threshold_command_authorization_postedCommands() : array {
	return [
		'trigger_cmd_high' => '/opt/evil high',
		'trigger_cmd_low'  => '/opt/evil low',
		'trigger_cmd_norm' => '/opt/evil norm',
	];
}

function threshold_command_authorization_tables() : array {
	return [
		'threshold' => ['thold_data'],
		'template'  => ['thold_template'],
	];
}

function threshold_command_authorization_importedTemplate() : array {
	return ['tmpl1' => ['hash' => 'abc', 'name' => 'CPU', 'thold_hi' => '90'] + threshold_command_authorization_postedCommands()];
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

beforeEach(function (): void {
	$this->savedIsWeb = $GLOBALS['config']['is_web'] ?? null;

	$GLOBALS['config']['is_web'] = true;
	CactiStubs::$configOptions['thold_enable_scripts'] = 'on';
});

afterEach(function (): void {
	if ($this->savedIsWeb === null) {
		unset($GLOBALS['config']['is_web']);
	} else {
		$GLOBALS['config']['is_web'] = $this->savedIsWeb;
	}

});

test('only asettings user may manage commands while they are enabled', function (): void {
	expect(thold_user_can_manage_commands())->toBeTrue();

	CactiStubs::$configOptions['thold_enable_scripts'] = '';
	expect(thold_user_can_manage_commands())->toBeFalse();

	CactiStubs::$configOptions['thold_enable_scripts'] = 'on';
	threshold_command_authorization_settingsRealmDenied();
	expect(thold_user_can_manage_commands())->toBeFalse();
});

test('the command line may always manage commands', function (): void {
	$GLOBALS['config']['is_web'] = false;
	CactiStubs::$configOptions['thold_enable_scripts'] = '';
	threshold_command_authorization_settingsRealmDenied();

	expect(thold_user_can_manage_commands())->toBeTrue();
});

test('an authorized user saves the posted commands', function (string $table): void {
	CactiStubs::$requestVars = threshold_command_authorization_postedCommands();

	$save = thold_apply_command_columns(['id' => 5], $table);

	expect($save['trigger_cmd_high'])->toBe('/opt/evil high');
	expect($save['trigger_cmd_norm'])->toBe('/opt/evil norm');
	expect(CactiStubs::callsTo('db_fetch_row_prepared'))->toBe([]);
})->with(threshold_command_authorization_tables());

test('an unauthorized user keeps the stored commands of an existing row', function (string $table): void {
	threshold_command_authorization_settingsRealmDenied();
	CactiStubs::$requestVars = threshold_command_authorization_postedCommands();
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT trigger_cmd_high', [
		'trigger_cmd_high' => '/usr/bin/page-oncall',
		'trigger_cmd_low'  => '',
		'trigger_cmd_norm' => '/usr/bin/clear',
	]);

	$save = thold_apply_command_columns(['id' => 5], $table);

	expect($save['trigger_cmd_high'])->toBe('/usr/bin/page-oncall');
	expect($save['trigger_cmd_low'])->toBe('');
	expect($save['trigger_cmd_norm'])->toBe('/usr/bin/clear');

	$lookup = CactiStubs::callsTo('db_fetch_row_prepared');

	expect($lookup)->toHaveCount(1);
	expect($lookup[0]['sql'])->toContain('FROM ' . $table);
	expect($lookup[0]['params'])->toBe([5]);
})->with(threshold_command_authorization_tables());

test('commands are ignored while command execution is disabled', function (): void {
	CactiStubs::$configOptions['thold_enable_scripts'] = '';
	CactiStubs::$requestVars = threshold_command_authorization_postedCommands();

	$save = thold_apply_command_columns(['id' => 0], 'thold_data');

	expect([$save['trigger_cmd_high'], $save['trigger_cmd_low'], $save['trigger_cmd_norm']])->toBe(['', '', '']);
});

test('an unauthorized user keeps the seeded commands of anew row', function (): void {
	threshold_command_authorization_settingsRealmDenied();
	CactiStubs::$requestVars = threshold_command_authorization_postedCommands();

	$save = thold_apply_command_columns(['id' => '0', 'trigger_cmd_high' => '/usr/bin/from-template'], 'thold_data');

	expect($save['trigger_cmd_high'])->toBe('/usr/bin/from-template');
	expect($save['trigger_cmd_low'])->toBe('');
	expect(CactiStubs::callsTo('db_fetch_row_prepared'))->toBe([]);
});

test('an unauthorized import drops the commands and says so', function (): void {
	threshold_command_authorization_settingsRealmDenied();
	CactiStubs::willReturn('xml2array', threshold_command_authorization_importedTemplate());

	$result = thold_template_import('<xml/>');

	$saved = CactiStubs::callsTo('sql_save');

	expect($saved)->toHaveCount(1);
	expect($saved[0]['params']['thold_hi'])->toBe('90');

	foreach (thold_command_columns() as $column) {
		expect($saved[0]['params'])->not->toHaveKey($column);
	}

	expect($result['errors'])->toHaveCount(1);
	expect($result['errors'][0])->toContain('CPU');
	expect($result['success'])->toHaveCount(1);
	expect(implode("\n", CactiStubs::$log))->toContain('were not imported');
});

test('an authorized or command line import keeps the commands', function (): void {
	foreach ([true, false] as $is_web) {
		CactiStubs::reset();
		CactiStubs::$configOptions['thold_enable_scripts'] = 'on';
		CactiStubs::willReturn('xml2array', threshold_command_authorization_importedTemplate());
		$GLOBALS['config']['is_web'] = $is_web;

		$result = thold_template_import('<xml/>');
		$saved  = CactiStubs::callsTo('sql_save');

		expect($saved[0]['params']['trigger_cmd_low'])->toBe('/opt/evil low');
		expect($result)->not->toHaveKey('errors');
	}
});

test('save paths and forms use the command check', function (): void {
	$plugin = dirname(__DIR__, 2);

	foreach (['includes/threshold_api.php', 'thold_templates.php', 'thold.php'] as $file) {
		$source = (string) file_get_contents($plugin . '/' . $file);

		expect($source)->not->toMatch("/get_nfilter_request_var\\('trigger_cmd_/");
	}

	expect((string) file_get_contents($plugin . '/includes/threshold_api.php'))->toContain("thold_apply_command_columns(\$save, 'thold_data')");
	expect((string) file_get_contents($plugin . '/thold_templates.php'))->toContain("thold_apply_command_columns(\$save, 'thold_template')");

	foreach (['thold.php', 'thold_templates.php'] as $file) {
		$source = (string) file_get_contents($plugin . '/' . $file);

		expect($source)->toMatch("/if \\(thold_user_can_manage_commands\\(\\)\\) \\{\\s*\\\$extra = \\[\\s*'event_trigger'/");
	}
});
