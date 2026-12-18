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

// Cacti core's get_order_string(), returning whatever the test put in the session.
if (!function_exists('get_order_string')) {
	function get_order_string() {
		return $GLOBALS['__thold_test_order_string'] ?? '';
	}
}

/**
 * ORDER BY clauses built from sort_column/sort_direction only accept the
 * page's sortable columns and ASC/DESC (GHSA-xpfv-h4p7-gv24).
 */

if (!defined('THOLD_ORDER_BY_ALLOWED')) {
	define('THOLD_ORDER_BY_ALLOWED', ['name_cache', 'id', 'h.hostname']);
}

function thold_order_by_injectionProvider() : array {
	return [
		'subquery column'      => ['(SELECT SLEEP(5))', 'ASC', '`id` ASC'],
		'stacked column'       => ['name_cache, (SELECT 1)', 'ASC', '`id` ASC'],
		'unknown column'       => ['password', 'ASC', '`id` ASC'],
		'injected direction'   => ['name_cache', 'ASC, (SELECT SLEEP(5))', '`name_cache` ASC'],
		'comment direction'    => ['name_cache', 'DESC -- ', '`name_cache` ASC'],
		'array column'         => [['name_cache'], 'ASC', '`id` ASC'],
	];
}

function thold_order_by_unsafeOrderStringProvider() : array {
	return [
		'expression'         => ['ORDER BY (SELECT SLEEP(5)) ASC'],
		'unknown column'     => ['ORDER BY `password` ASC'],
		'one bad term'       => ['ORDER BY `name_cache` ASC, IF(1,SLEEP(5),0) ASC'],
		'no direction'       => ['ORDER BY `name_cache`'],
		'trailing statement' => ['ORDER BY `name_cache` ASC; DROP TABLE thold_data'],
	];
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
});

afterEach(function (): void {
	unset($GLOBALS['__thold_test_order_string']);

});

test('allowed column and direction are quoted', function (): void {
	$this->assertSame('`name_cache` DESC', thold_sanitize_order_by('name_cache', 'desc', THOLD_ORDER_BY_ALLOWED, 'id'));
	$this->assertSame('`h`.`hostname` ASC', thold_sanitize_order_by('h.hostname', 'ASC', THOLD_ORDER_BY_ALLOWED, 'id'));
});

test('injected sort input falls back to the defaults', function (mixed $column, mixed $direction, string $expected): void {
	$this->assertSame($expected, thold_sanitize_order_by($column, $direction, THOLD_ORDER_BY_ALLOWED, 'id'));
})->with(thold_order_by_injectionProvider());

test('multi column session sort is rebuilt from the allowlist', function (): void {
	$GLOBALS['__thold_test_order_string'] = 'ORDER BY `name_cache` DESC, `h`.`hostname` ASC, INET_ATON(h.hostname) DESC';

	$this->assertSame('`name_cache` DESC, `h`.`hostname` ASC, INET_ATON(`h`.`hostname`) DESC', thold_get_order_by(THOLD_ORDER_BY_ALLOWED, 'id'));
});

test('unsafe order string falls back to the validated request', function (string $order): void {
	$GLOBALS['__thold_test_order_string'] = $order;

	set_request_var('sort_column', '(SELECT SLEEP(5))');
	set_request_var('sort_direction', 'DESC');

	$this->assertSame('`id` DESC', thold_get_order_by(THOLD_ORDER_BY_ALLOWED, 'id'));
})->with(thold_order_by_unsafeOrderStringProvider());

test('empty order string uses the requested sort', function (): void {
	set_request_var('sort_column', 'name_cache');
	set_request_var('sort_direction', 'sideways');

	$this->assertSame('`name_cache` DESC', thold_get_order_by(THOLD_ORDER_BY_ALLOWED, 'id', 'DESC'));
});

test('list pages use the allowlisted order by', function (): void {
	$plugin = dirname(__DIR__, 2);

	foreach (['thold.php', 'thold_graph.php', 'thold_templates.php', 'notify_lists.php', 'notify_queue.php'] as $file) {
		$source = (string) file_get_contents($plugin . '/' . $file);

		$this->assertStringNotContainsString('get_order_string()', $source, "$file builds ORDER BY from get_order_string()");
		$this->assertDoesNotMatchRegularExpression(
			"/=\s*get_request_var\('sort_column'\)\s*\./",
			$source,
			"$file concatenates sort_column into SQL"
		);
	}
});
