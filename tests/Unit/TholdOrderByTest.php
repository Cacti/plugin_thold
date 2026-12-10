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
final class TholdOrderByTest extends TestCase {
	private const ALLOWED = ['name_cache', 'id', 'h.hostname'];

	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void {
		unset($GLOBALS['__thold_test_order_string']);

		parent::tearDown();
	}

	/**
	 * @return void
	 */
	public function testAllowedColumnAndDirectionAreQuoted(): void {
		$this->assertSame('`name_cache` DESC', thold_sanitize_order_by('name_cache', 'desc', self::ALLOWED, 'id'));
		$this->assertSame('`h`.`hostname` ASC', thold_sanitize_order_by('h.hostname', 'ASC', self::ALLOWED, 'id'));
	}

	/**
	 * @return array<string, array{0: mixed, 1: mixed, 2: string}>
	 */
	public static function injectionProvider(): array {
		return [
			'subquery column'      => ['(SELECT SLEEP(5))', 'ASC', '`id` ASC'],
			'stacked column'       => ['name_cache, (SELECT 1)', 'ASC', '`id` ASC'],
			'unknown column'       => ['password', 'ASC', '`id` ASC'],
			'injected direction'   => ['name_cache', 'ASC, (SELECT SLEEP(5))', '`name_cache` ASC'],
			'comment direction'    => ['name_cache', 'DESC -- ', '`name_cache` ASC'],
			'array column'         => [['name_cache'], 'ASC', '`id` ASC'],
		];
	}

	/**
	 * @dataProvider injectionProvider
	 *
	 * @param mixed  $column    Requested sort column.
	 * @param mixed  $direction Requested sort direction.
	 * @param string $expected  ORDER BY expression.
	 *
	 * @return void
	 */
	public function testInjectedSortInputFallsBackToTheDefaults(mixed $column, mixed $direction, string $expected): void {
		$this->assertSame($expected, thold_sanitize_order_by($column, $direction, self::ALLOWED, 'id'));
	}

	/**
	 * @return void
	 */
	public function testMultiColumnSessionSortIsRebuiltFromTheAllowlist(): void {
		$GLOBALS['__thold_test_order_string'] = 'ORDER BY `name_cache` DESC, `h`.`hostname` ASC, INET_ATON(h.hostname) DESC';

		$this->assertSame('`name_cache` DESC, `h`.`hostname` ASC, INET_ATON(`h`.`hostname`) DESC', thold_get_order_by(self::ALLOWED, 'id'));
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function unsafeOrderStringProvider(): array {
		return [
			'expression'         => ['ORDER BY (SELECT SLEEP(5)) ASC'],
			'unknown column'     => ['ORDER BY `password` ASC'],
			'one bad term'       => ['ORDER BY `name_cache` ASC, IF(1,SLEEP(5),0) ASC'],
			'no direction'       => ['ORDER BY `name_cache`'],
			'trailing statement' => ['ORDER BY `name_cache` ASC; DROP TABLE thold_data'],
		];
	}

	/**
	 * @dataProvider unsafeOrderStringProvider
	 *
	 * @param string $order The order string Cacti returned.
	 *
	 * @return void
	 */
	public function testUnsafeOrderStringFallsBackToTheValidatedRequest(string $order): void {
		$GLOBALS['__thold_test_order_string'] = $order;

		set_request_var('sort_column', '(SELECT SLEEP(5))');
		set_request_var('sort_direction', 'DESC');

		$this->assertSame('`id` DESC', thold_get_order_by(self::ALLOWED, 'id'));
	}

	/**
	 * @return void
	 */
	public function testEmptyOrderStringUsesTheRequestedSort(): void {
		set_request_var('sort_column', 'name_cache');
		set_request_var('sort_direction', 'sideways');

		$this->assertSame('`name_cache` DESC', thold_get_order_by(self::ALLOWED, 'id', 'DESC'));
	}

	/**
	 * The list pages must not hand Cacti's order string or the raw request
	 * variables to SQL.
	 *
	 * @return void
	 */
	public function testListPagesUseTheAllowlistedOrderBy(): void {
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
	}
}
