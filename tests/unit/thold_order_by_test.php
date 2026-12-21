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

define('thold_test_thold_order_by_ALLOWED', ['name_cache', 'id', 'h.hostname']);

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

afterEach(function () {
		unset($GLOBALS['__thold_test_order_string']);

		
});

it('allowed column and direction are quoted', function () {
		expect(thold_sanitize_order_by('name_cache', 'desc', thold_test_thold_order_by_ALLOWED, 'id'))->toBe('`name_cache` DESC');
		expect(thold_sanitize_order_by('h.hostname', 'ASC', thold_test_thold_order_by_ALLOWED, 'id'))->toBe('`h`.`hostname` ASC');
	
});

it('injected sort input falls back to the defaults', function (mixed $column, mixed $direction, string $expected) {
		expect(thold_sanitize_order_by($column, $direction, thold_test_thold_order_by_ALLOWED, 'id'))->toBe($expected);
	
})->with(function () {
		return [
			'subquery column'      => ['(SELECT SLEEP(5))', 'ASC', '`id` ASC'],
			'stacked column'       => ['name_cache, (SELECT 1)', 'ASC', '`id` ASC'],
			'unknown column'       => ['password', 'ASC', '`id` ASC'],
			'injected direction'   => ['name_cache', 'ASC, (SELECT SLEEP(5))', '`name_cache` ASC'],
			'comment direction'    => ['name_cache', 'DESC -- ', '`name_cache` ASC'],
			'array column'         => [['name_cache'], 'ASC', '`id` ASC'],
		];
	
});

it('multi column session sort is rebuilt from the allowlist', function () {
		$GLOBALS['__thold_test_order_string'] = 'ORDER BY `name_cache` DESC, `h`.`hostname` ASC, INET_ATON(h.hostname) DESC';

		expect(thold_get_order_by(thold_test_thold_order_by_ALLOWED, 'id'))->toBe('`name_cache` DESC, `h`.`hostname` ASC, INET_ATON(`h`.`hostname`) DESC');
	
});

it('unsafe order string falls back to the validated request', function (string $order) {
		$GLOBALS['__thold_test_order_string'] = $order;

		set_request_var('sort_column', '(SELECT SLEEP(5))');
		set_request_var('sort_direction', 'DESC');

		expect(thold_get_order_by(thold_test_thold_order_by_ALLOWED, 'id'))->toBe('`id` DESC');
	
})->with(function () {
		return [
			'expression'         => ['ORDER BY (SELECT SLEEP(5)) ASC'],
			'unknown column'     => ['ORDER BY `password` ASC'],
			'one bad term'       => ['ORDER BY `name_cache` ASC, IF(1,SLEEP(5),0) ASC'],
			'no direction'       => ['ORDER BY `name_cache`'],
			'trailing statement' => ['ORDER BY `name_cache` ASC; DROP TABLE thold_data'],
		];
	
});

it('empty order string uses the requested sort', function () {
		set_request_var('sort_column', 'name_cache');
		set_request_var('sort_direction', 'sideways');

		expect(thold_get_order_by(thold_test_thold_order_by_ALLOWED, 'id', 'DESC'))->toBe('`name_cache` DESC');
	
});

it('list pages use the allowlisted order by', function () {
		$plugin = dirname(__DIR__, 2);

		foreach (['thold.php', 'thold_graph.php', 'thold_templates.php', 'notify_lists.php', 'notify_queue.php'] as $file) {
			$source = (string) file_get_contents($plugin . '/' . $file);

			expect($source)->not->toContain('get_order_string()');
			expect($source)->not->toMatch("/=\s*get_request_var\('sort_column'\)\s*\./");
		}
	
});
