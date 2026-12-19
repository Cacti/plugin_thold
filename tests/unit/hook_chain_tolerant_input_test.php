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
 * Cacti's api_plugin_hook_function() hands each plugin the value the previous
 * plugin returned. A plugin earlier in the chain that returns nothing (the
 * hook then logs a warning) leaves null for everyone after it, so a callback
 * typed array throws a TypeError on a page every user loads. The callbacks
 * below must take whatever arrives: those that add entries start from an
 * empty array, and those that transform an existing payload hand anything
 * that is not an array back unchanged.
 */

require_once dirname(__DIR__, 2) . '/setup.php';
require_once dirname(__DIR__, 2) . '/includes/settings.php';

beforeEach(function () {
	CactiStubs::reset();
});

it('starts from an empty array when an earlier plugin returned a non-array', function (string $callback, mixed $input, string $key) {
	$result = $callback($input);

	expect($result)->toBeArray()->not->toBeEmpty();
	expect($result)->toHaveKey($key);
})->with(function () {
	foreach (['draw_navigation' => ['thold_draw_navigation_text', 'thold.php:'], 'device_actions' => ['thold_device_action_array', 'thold'], 'data_source_actions' => ['thold_data_source_action_array', 'plugin_thold_create'], 'graph_actions' => ['thold_graphs_action_array', 'plugin_thold_create']] as $name => [$callback, $key]) {
		foreach (['null' => null, 'false' => false, 'string' => 'x', 'int' => 7] as $kind => $input) {
			yield "$name given $kind" => [$callback, $input, $key];
		}
	}
});

it('adds the log viewer pattern to an empty list when an earlier plugin returned a non-array', function (mixed $input) {
	$result = thold_clog_regex_array($input);

	expect($result)->toBeArray()->toHaveCount(1);
	expect($result[0]['name'])->toBe('TH');
})->with([null, false, 'x', 7]);

it('still extends an existing array unchanged in shape', function () {
	expect(thold_device_action_array(['1' => 'Delete']))->toHaveKeys(['1', 'thold']);
	expect(thold_clog_regex_array([['name' => 'X']]))->toHaveCount(2);
	expect(thold_data_source_action_array(['1' => 'Delete']))->toHaveKeys(['1', 'plugin_thold_create']);
	expect(thold_graphs_action_array(['1' => 'Delete']))->toHaveKeys(['1', 'plugin_thold_create']);
	expect(thold_draw_navigation_text(['index.php:' => ['title' => 'Console']]))->toHaveKey('index.php:');
});

it('hands a non-array payload back unchanged', function (string $callback, mixed $input) {
	expect($callback($input))->toBe($input);
	expect(CactiStubs::callsTo('db_fetch_row_prepared'))->toBeEmpty();
	expect(CactiStubs::callsTo('db_fetch_assoc'))->toBeEmpty();
	expect(CactiStubs::callsTo('db_fetch_cell_prepared'))->toBeEmpty();
})->with(function () {
	foreach (['thold_data_sources_table', 'thold_rrd_graph_graph_options', 'thold_api_device_save', 'thold_user_admin_setup_sql_save', 'thold_data_source_remove', 'thold_device_template_change', 'thold_create_graph_thold'] as $callback) {
		foreach (['null' => null, 'false' => false, 'string' => 'x', 'int' => 7] as $kind => $input) {
			yield "$callback given $kind" => [$callback, $input];
		}
	}
});

it('looks nothing up when no data sources were removed', function () {
	expect(thold_data_source_remove([]))->toBe([]);
	expect(CactiStubs::callsTo('db_fetch_assoc'))->toBeEmpty();
	expect(CactiStubs::callsTo('db_fetch_assoc_prepared'))->toBeEmpty();
});

it('binds the removed data source ids instead of splicing them into the query', function () {
	expect(thold_data_source_remove(['a' => 5, 'b' => 6]))->toBe(['a' => 5, 'b' => 6]);

	$calls = CactiStubs::callsTo('db_fetch_assoc_prepared');

	expect($calls)->toHaveCount(1);
	expect(preg_replace('/\s+/', ' ', $calls[0]['sql']))->toContain('WHERE local_data_id IN (?, ?)');
	expect($calls[0]['params'])->toBe([5, 6]);
});

it('ignores a device template change payload without a device or template', function (array $input) {
	expect(thold_device_template_change($input))->toBe($input);
	expect(CactiStubs::callsTo('db_fetch_assoc_prepared'))->toBeEmpty();
})->with([
	'no device'   => [['device_template_id' => 3]],
	'no template' => [['device_id' => 4]],
]);

it('does not look up a graph for a create graph payload without an id', function () {
	CactiStubs::$configOptions['thold_autocreate'] = 'on';

	expect(thold_create_graph_thold([]))->toBe([]);
	expect(CactiStubs::callsTo('db_fetch_row_prepared'))->toBeEmpty();
});

it('passes an absent action or poller payload through the hook chain', function () {
	require_once dirname(__DIR__, 2) . '/includes/polling.php';

	$readings = null;

	expect(thold_poller_output($readings))->toBeNull()
		->and(thold_graphs_action_prepare(null))->toBeNull()
		->and(thold_data_source_action_prepare(null))->toBeNull()
		->and(thold_graphs_action_prepare([]))->toBe([])
		->and(thold_data_source_action_prepare([]))->toBe([])
		->and(CactiStubs::$calls)->toBeEmpty();
});
