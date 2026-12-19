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
 * Pest configuration (compatible with Pest v2+ and PHP 8.1+).
 * The bootstrap is loaded via phpunit.xml's bootstrap attribute
 * (tests/bootstrap-unit.php).
 */

if (function_exists('uses')) {
	uses(TestCase::class)->in(
		__DIR__ . '/unit',
		__DIR__ . '/security',
		__DIR__ . '/integration',
		__DIR__ . '/behaviour'
	);
}

if (function_exists('expect')) {
	expect()->extend('toHaveRecordedDbCall', function (string $fn, string $sqlFragment = '') {
		$calls = array_values(array_filter(
			$this->value,
			static function ($call) use ($fn, $sqlFragment): bool {
				if (($call['fn'] ?? '') !== $fn) {
					return false;
				}

				return $sqlFragment === '' || strpos((string) ($call['sql'] ?? ''), $sqlFragment) !== false;
			}
		));

		expect($calls)->not->toBeEmpty("Expected at least one {$fn} call" . ($sqlFragment !== '' ? " matching '{$sqlFragment}'" : '') . '.');

		return $this;
	});
}

if (!function_exists('thold_load_source')) {
	/**
	 * Load a plugin source file once per process.
	 */
	function thold_load_source(string $file): void {
		thold_test_load(dirname(__DIR__) . '/' . $file);
	}
}

if (!function_exists('thold_load_source_always')) {
	/**
	 * Load a plugin source file that assigns file-scope variables, bypassing
	 * the include-once registry.
	 */
	function thold_load_source_always(string $file): void {
		thold_test_load_always(dirname(__DIR__) . '/' . $file);
	}
}

if (!function_exists('thold_load_constants')) {
	/**
	 * Define the plugin's own constants by running the function that owns them.
	 */
	function thold_load_constants(): void {
		thold_load_source('includes/settings.php');

		thold_config_insert();
	}
}

if (!function_exists('thold_require_extracted_code')) {
	/**
	 * Run PHP code that a test extracted from a plugin source file.
	 *
	 * @return mixed
	 */
	function thold_require_extracted_code(string $code) {
		$file = tempnam(sys_get_temp_dir(), 'thold-extract-');

		file_put_contents($file, "<?php\n" . $code . "\n");

		try {
			return require $file;
		} finally {
			unlink($file);
		}
	}
}
