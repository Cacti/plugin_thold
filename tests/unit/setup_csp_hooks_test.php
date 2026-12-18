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

// Coverage for the CSP-nonce/asset lines added to setup.php's page_head and
// device-edit hook callbacks. Each hook is invoked with output buffered so the
// nonce/get_md5_include_* lines execute. thold_device_top() and
// thold_device_template_top() are not exercised here: their only nonce line
// lives in an item_remove_tt_confirm branch that unconditionally exit()s, so it
// is annotated @codeCoverageIgnore in setup.php instead of being run.

require_once dirname(__DIR__, 2) . '/setup.php';

test('host edit bottom emits a nonced inline script', function (): void {
	ob_start();
	thold_host_edit_bottom();
	$output = ob_get_clean();

	$this->assertStringContainsString("<script type='text/javascript'", $output);
	$this->assertStringContainsString('changeNotify', $output);
});

test('settings bottom emits a nonced inline script', function (): void {
	ob_start();
	thold_settings_bottom();
	$output = ob_get_clean();

	$this->assertStringContainsString("<script type='text/javascript'", $output);
	$this->assertStringContainsString('multiselect', $output);
});

test('page head emits theme css and a nonced inline script', function (): void {
	// Point base_path at the fixture tree so the theme-css file_exists()
	// branch (get_selected_theme() is 'modern' in the bootstrap) is taken.
	$GLOBALS['config']['base_path'] = dirname(__DIR__) . '/Fixtures/cacti-root';

	ob_start();
	thold_page_head();
	$output = ob_get_clean();

	$this->assertStringContainsString('css/modern.css', $output);
	$this->assertStringContainsString("<script type='text/javascript'", $output);
});

test('device edit pre bottom emits a nonced inline script', function (): void {
	CactiStubs::$requestVars['id'] = 1;
	// A non-empty "available templates" result reaches the Add-Template
	// panel that carries the nonced <script>.
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'tt.id NOT IN', [['id' => 1, 'name' => 'X']]);

	ob_start();
	thold_device_edit_pre_bottom();
	$output = ob_get_clean();

	$this->assertStringContainsString("<script type='text/javascript'", $output);
	$this->assertStringContainsString("$('#add_tt').off('click').on('click', addThresholdTemplate);", $output);
	$this->assertStringNotContainsStringIgnoringCase('onclick', $output);
});

test('device template edit emits a nonced inline script', function (): void {
	CactiStubs::$requestVars['id'] = 1;
	CactiStubs::willReturnFor('db_fetch_assoc_prepared', 'ptdt.host_template_id IS NULL', [['id' => 1, 'name' => 'X']]);

	ob_start();
	thold_device_template_edit();
	$output = ob_get_clean();

	$this->assertStringContainsString("<script type='text/javascript'", $output);
	$this->assertStringContainsString("$('#add_tt').off('click').on('click', addThresholdTemplate);", $output);
	$this->assertStringNotContainsStringIgnoringCase('onclick', $output);
});

test('csp nonce delegates to secure headers when available', function (): void {
	// The class-absent fallback is covered by CspNonceTest, which runs first
	// (alphabetical) and is the only test asserting the class is undefined.
	// Defining it here at runtime covers the delegation branch.
	if (!class_exists('CactiSecureHeaders')) {
		eval('class CactiSecureHeaders { public static function getNonceAttribute(): string { return "nonce=\"unit\""; } }');
	}

	$this->assertSame('nonce="unit"', plugin_thold_csp_nonce());
});

test('every inline script carries the csp nonce', function (): void {
	$root  = dirname(__DIR__, 2);
	$files = array_merge(glob($root . '/*.php'), glob($root . '/includes/*.php'));

	$missing = [];

	foreach ($files as $file) {
		$lines = file($file);

		foreach ($lines as $number => $line) {
			if (preg_match('/<script\b/i', $line) && strpos($line, 'plugin_thold_csp_nonce()') === false && !preg_match('#^\s*(\*|//|/\*)#', $line)) {
				$missing[] = basename($file) . ':' . ($number + 1);
			}
		}
	}

	$this->assertSame([], $missing);
});

test('remove template dialogs bind cancel without an inline handler', function (): void {
	$source = (string) file_get_contents(dirname(__DIR__, 2) . '/setup.php');

	$this->assertStringNotContainsString('onClick=\'$("#cdialog").dialog("close")\'', $source);
	$this->assertSame(1, substr_count($source, "\$('#thold_device_tt_cancel').on('click', function() {"));
	$this->assertSame(1, substr_count($source, "\$('#thold_device_template_tt_cancel').on('click', function() {"));
});

test('no inline event handlers are printed', function (): void {
	$root  = dirname(__DIR__, 2);
	$files = array_merge(glob($root . '/*.php'), glob($root . '/includes/*.php'), glob($root . '/cli/*.php'));

	$found = [];

	foreach ($files as $file) {
		foreach (file($file) as $number => $line) {
			if (preg_match('/\son[a-z]+\s*=\s*[\'"\\\\]/i', $line) && !preg_match('#^\s*(\*|//|/\*)#', $line)) {
				$found[] = basename($file) . ':' . ($number + 1);
			}
		}
	}

	$this->assertSame([], $found);
});

test('cancel buttons use the plugin bound return class', function (): void {
	$root  = dirname(__DIR__, 2);
	$found = [];

	foreach (['thold.php', 'thold_templates.php', 'notify_queue.php', 'notify_lists.php'] as $file) {
		$source = (string) file_get_contents($root . '/' . $file);

		if (preg_match("/class='[^']*\\bcactiReturnTo\\b/", $source)) {
			$found[] = $file;
		}

		$this->assertSame(substr_count($source, 'tholdReturnTo'), substr_count($source, 'thold_return_to_script()'), $file);
	}

	$this->assertSame([], $found);

	$script = thold_return_to_script();

	$this->assertStringContainsString("$('.tholdReturnTo').off('click').on('click'", $script);
	$this->assertStringContainsString('cactiReturnTo(', $script);
});
