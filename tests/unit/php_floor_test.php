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
 * The plugin's minimum PHP version. includes/*.php, setup.php and the
 * command line scripts use native union types, nullable and mixed types and
 * the never return type, so they do not parse (or, for never, are not valid)
 * on older interpreters; setup.php loads on every Cacti page. Cacti's plugin
 * API has no PHP requirement field, but it does honour a false return from
 * plugin_thold_install() (the plugin is left needing configuration with its
 * hooks disabled) and from plugin_thold_check_config() (enable is refused).
 */

require_once dirname(__DIR__, 2) . '/setup.php';

beforeEach(function () {
	CactiStubs::reset();

	$GLOBALS['config']['cacti_version'] = '1.2.31';
});

it('reports every PHP release below 8.1 as unsupported', function (int $version_id) {
	expect(thold_php_supported($version_id))->toBeFalse();
})->with([
	'PHP 7.4.33' => [70433],
	'PHP 8.0.30' => [80030],
	'PHP 8.0.99' => [80099],
]);

it('reports PHP 8.1 and later as supported', function (int $version_id) {
	expect(thold_php_supported($version_id))->toBeTrue();
})->with([
	'PHP 8.1.0'  => [80100],
	'PHP 8.2.36' => [80236],
	'PHP 8.6.0'  => [80600],
]);

it('checks the running interpreter when no version is given', function () {
	expect(thold_php_supported())->toBe(PHP_VERSION_ID >= 80100);
});

it('names the required and running versions in the message', function () {
	$message = thold_php_unsupported_message(80030);

	expect($message)->toContain('8.1')->toContain('8.0.30');
});

it('declares the same minimum in INFO as the code enforces', function () {
	$info = parse_ini_file(dirname(__DIR__, 2) . '/INFO', true);

	expect($info['info']['php'] ?? null)->toBe('8.1');
	expect(thold_php_supported(80100))->toBeTrue();
	expect(thold_php_supported(80099))->toBeFalse();
});

it('refuses to install on an unsupported PHP before touching anything', function () {
	expect(plugin_thold_install(false, 80030))->toBeFalse();
	expect(CactiStubs::callsTo('api_plugin_register_hook'))->toBeEmpty();
	expect(CactiStubs::callsTo('db_fetch_cell'))->toBeEmpty();
	expect(CactiStubs::$log)->not->toBeEmpty();
});

it('refuses to be enabled on an unsupported PHP without running an upgrade', function () {
	expect(plugin_thold_check_config(70433))->toBeFalse();
	expect(CactiStubs::callsTo('get_current_page'))->toBeEmpty();
});

it('reports its dependencies as unmet on an unsupported PHP', function () {
	expect(thold_check_dependencies(80030))->toBeFalse();
	expect(thold_check_dependencies(80100))->toBeTrue();
});
