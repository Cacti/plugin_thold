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

/*
 * Pins the navigation and settings arrays built by includes/settings.php.
 *
 * The expected arrays were captured from the hand-written literals before they
 * were rebuilt by helpers. toBe() compares with ===, so key order, value types
 * and every translated string must match exactly.
 */

require_once dirname(__DIR__, 2) . '/includes/settings.php';

/**
 * Load an expected array captured as JSON under tests/fixtures/settings.
 *
 * @param string $name Fixture file name without extension.
 *
 * @return array
 */
function thold_settings_fixture($name) {
	return json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/settings/' . $name . '.json'), true);
}

beforeEach(function () {
	CactiStubs::reset();
});

it('registers the same breadcrumb entries, in the same order', function () {
	$nav = thold_draw_navigation_text(['index.php:' => ['title' => 'Console']]);

	expect($nav)->toBe(['index.php:' => ['title' => 'Console']] + thold_settings_fixture('navigation'));
});

it('registers breadcrumbs only for pages the plugin ships', function () {
	$missing = [];

	foreach (thold_draw_navigation_text([]) as $entry) {
		if (!is_file(dirname(__DIR__, 2) . '/' . $entry['url'])) {
			$missing[$entry['url']] = true;
		}
	}

	expect(array_keys($missing))->toBe([]);
});

it('builds the same Alerting/Thold settings tab', function () {
	global $settings, $tabs;

	$settings = ['alerts' => ['extra_setting' => ['method' => 'checkbox']]];
	$tabs     = [];

	CactiStubs::willReturn('get_current_page', 'settings.php');
	CactiStubs::$configOptions['concurrent_processes'] = '4';
	CactiStubs::$configOptions['settings_from_email']  = 'cacti@example.org';
	CactiStubs::$configOptions['settings_from_name']   = 'Cacti';

	thold_config_settings();

	expect($tabs)->toBe(['alerts' => 'Alerting/Thold']);
	expect($settings['alerts'])->toBe(thold_settings_fixture('alerts'));
});

it('leaves the settings untouched outside settings.php', function () {
	global $settings;

	$settings = ['alerts' => []];

	CactiStubs::willReturn('get_current_page', 'thold.php');

	thold_config_settings();

	expect($settings)->toBe(['alerts' => []]);
});
