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
 * includes/functions.php is the one file callers include; it loads the
 * function library, which is split into files by function (#906).
 */
final class FunctionLibraryLoaderTest extends TestCase {
	/**
	 * @return void
	 */
	public function testTheLoaderLoadsEveryLibraryFile(): void {
		$includes = dirname(__DIR__, 2) . '/includes';

		// A second plain include re-runs only include_once statements, so nothing is redeclared
		include $includes . '/functions.php';

		$loaded = array_map('realpath', get_included_files());
		$listed = [];

		preg_match_all("/include_once\\(__DIR__ \\. '\\/([a-z_]+\\.php)'\\);/", (string) file_get_contents($includes . '/functions.php'), $matches);

		foreach ($matches[1] as $file) {
			$listed[] = $file;

			$this->assertContains(realpath($includes . '/' . $file), $loaded, "$file is listed but was not loaded");
		}

		$this->assertSame('constants.php', $listed[0], 'constants must load first');

		foreach (glob($includes . '/*.php') ?: [] as $path) {
			if (strpos((string) file_get_contents($path), 'Loaded by includes/functions.php') !== false) {
				$this->assertContains(basename($path), $listed, basename($path) . ' is part of the library but functions.php does not load it');
			}
		}
	}
}
