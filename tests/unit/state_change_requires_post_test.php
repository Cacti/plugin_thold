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

/**
 * State-changing actions must arrive by POST (GHSA-jp2m-wqx8-5fph).
 *
 * Cacti's CSRF guard only checks the token on POST requests, so an action
 * that runs on GET can be triggered from another site. These tests cover the
 * POST gate, the per-device check on threshold template associations, the
 * device and device template edit page hooks, and the page dispatchers and
 * links that used to run or trigger the actions on GET.
 */

function state_change_requires_post_writes() : int {
	return count(CactiStubs::callsTo('db_execute_prepared'));
}

function state_change_requires_post_deviceAssociationActions() : array {
	return [
		'add'    => ['thold_template_host_add'],
		'remove' => ['thold_template_host_remove'],
	];
}

function state_change_requires_post_deviceTemplateAssociationActions() : array {
	return [
		'add'    => ['thold_template_host_template_add'],
		'remove' => ['thold_template_host_template_remove'],
	];
}

function state_change_requires_post_editPageHooks() : array {
	return [
		'device add'             => ['thold_device_top', 'item_add_tt', 'host_id'],
		'device remove'          => ['thold_device_top', 'item_remove_tt', 'host_id'],
		'device template add'    => ['thold_device_template_top', 'item_add_tt', 'host_template_id'],
		'device template remove' => ['thold_device_template_top', 'item_remove_tt', 'host_template_id'],
	];
}

function state_change_requires_post_pageStateActions() : array {
	return [
		'thold.php'           => ['thold.php', ['autocreate', 'disable', 'enable', 'save']],
		'thold_graph.php'     => ['thold_graph.php', ['ack_confirm', 'reset_ack', 'resume_ack', 'disable', 'enable']],
		'thold_templates.php' => ['thold_templates.php', ['add_tt', 'tt_remove', 'save']],
		'notify_queue.php'    => ['notify_queue.php', ['actions', 'suspend', 'resume', 'purge']],
		'notify_lists.php'    => ['notify_lists.php', ['actions', 'save']],
	];
}

function state_change_requires_post_bulkActionPages() : array {
	return [
		'thold.php'           => ['thold.php'],
		'thold_templates.php' => ['thold_templates.php'],
	];
}

function state_change_requires_post_bulkActionHooks() : array {
	return [
		'device list'      => ['thold_device_action_execute', 'thold'],
		'data source list' => ['thold_data_source_action_execute', 'plugin_thold_create'],
		'graph list'       => ['thold_graphs_action_execute', 'plugin_thold_create'],
	];
}

function state_change_requires_post_editPageChanges() : array {
	return [
		'device add'             => ['thold_device_tt_change', 'item_add_tt', 'host_id', 'plugin_thold_host '],
		'device remove'          => ['thold_device_tt_change', 'item_remove_tt', 'host_id', 'plugin_thold_host '],
		'device template add'    => ['thold_device_template_tt_change', 'item_add_tt', 'host_template_id', 'plugin_thold_host_template'],
		'device template remove' => ['thold_device_template_tt_change', 'item_remove_tt', 'host_template_id', 'plugin_thold_host_template'],
	];
}

function state_change_requires_post_removeConfirmDialogs() : array {
	return [
		'device'          => ['thold_device_remove_tt_confirm', 'host_id', 'host.php', 'thold_device_tt'],
		'device template' => ['thold_device_template_remove_tt_confirm', 'host_template_id', 'host_templates.php', 'thold_device_template_tt'],
	];
}

beforeAll(function (): void {
	TestCase::loadPluginSource('includes/functions.php');
	TestCase::loadPluginSource('setup.php');
});

afterEach(function (): void {
	unset($_SERVER['REQUEST_METHOD']);

});

test('state change is blocked unless posted', function (): void {
	$actions = ['disable', 'enable'];

	unset($_SERVER['REQUEST_METHOD']);
	expect(thold_state_change_blocked('disable', $actions))->toBeTrue();

	$_SERVER['REQUEST_METHOD'] = 'GET';
	expect(thold_state_change_blocked('enable', $actions))->toBeTrue();
	expect(thold_state_change_blocked('edit', $actions))->toBeFalse();
	expect(thold_state_change_blocked(['disable'], $actions))->toBeFalse();

	$_SERVER['REQUEST_METHOD'] = 'post';
	expect(thold_state_change_blocked('disable', $actions))->toBeFalse();
});

test('device association is not changed on get', function (string $fn): void {
	$_SERVER['REQUEST_METHOD'] = 'GET';

	expect($fn(5, 7))->toBeFalse();
	expect(state_change_requires_post_writes())->toBe(0);
})->with(state_change_requires_post_deviceAssociationActions());

test('device association is changed on post for an allowed device', function (string $fn): void {
	$_SERVER['REQUEST_METHOD'] = 'POST';

	expect($fn(5, 7))->toBeTrue();
	expect(state_change_requires_post_writes())->toBe(1);
	expect(CactiStubs::callsTo('db_execute_prepared')[0]['sql'])->toContain('plugin_thold_host');
	expect(array_column(CactiStubs::callsTo('is_device_allowed'), 'sql'))->toBe(['5']);
})->with(state_change_requires_post_deviceAssociationActions());

test('device association is refused for adenied device', function (string $fn): void {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	CactiStubs::willAlwaysReturn('is_device_allowed', false);

	expect($fn(5, 7))->toBeFalse();
	expect(state_change_requires_post_writes())->toBe(0);
})->with(state_change_requires_post_deviceAssociationActions());

test('device association is refused without adevice id', function (): void {
	$_SERVER['REQUEST_METHOD'] = 'POST';

	expect(thold_template_host_add('', 7))->toBeFalse();
	expect(state_change_requires_post_writes())->toBe(0);
});

test('device template association changes only on post', function (string $fn): void {
	$_SERVER['REQUEST_METHOD'] = 'GET';

	expect($fn(3, 7))->toBeFalse();
	expect(state_change_requires_post_writes())->toBe(0);

	$_SERVER['REQUEST_METHOD'] = 'POST';

	expect($fn(3, 7))->toBeTrue();
	expect(state_change_requires_post_writes())->toBe(1);
	expect(CactiStubs::callsTo('db_execute_prepared')[0]['sql'])->toContain('plugin_thold_host_template');
})->with(state_change_requires_post_deviceTemplateAssociationActions());

test('edit page hook ignores get', function (string $hook, string $action, string $parent): void {
	$_SERVER['REQUEST_METHOD'] = 'GET';
	CactiStubs::$requestVars   = ['action' => $action, 'id' => '7', 'thold_template_id' => '7', $parent => '5'];

	// Fail here rather than let the hook reach its exit() after writing.
	CactiStubs::willReturnFor('db_execute_prepared', 'plugin_thold_host', function () {
		throw new RuntimeException('The association was changed on GET');
	});

	$hook();

	expect(state_change_requires_post_writes())->toBe(0);
	expect(get_request_var('action'))->toBe('edit');
	expect(get_request_var('id'))->toBe('5');
})->with(state_change_requires_post_editPageHooks());

test('page refuses state changing get', function (string $file, array $actions): void {
	$source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);

	expect($source)->toMatch('/thold_state_change_blocked\([^,]+,\s*\[([^\]]*)\]\)/');
	preg_match('/thold_state_change_blocked\([^,]+,\s*\[([^\]]*)\]\)/', $source, $guard);

	$guard_at  = strpos($source, 'thold_state_change_blocked(');
	$switch_at = (int) preg_match('/\nswitch\s*\(/', $source, $match, PREG_OFFSET_CAPTURE) ? $match[0][1] : -1;

	expect($switch_at)->toBeGreaterThan($guard_at);

	foreach ($actions as $action) {
		expect($guard[1])->toContain("'$action'");
	}
})->with(state_change_requires_post_pageStateActions());

test('triggers do not use get links', function (): void {
	$plugin = dirname(__DIR__, 2);

	$graph = (string) file_get_contents($plugin . '/thold_graph.php');
	expect($graph)->not->toMatch('/href=.{0,8}html_escape\([^)]*action=(disable|enable|reset_ack|resume_ack)&/');

	$queue = (string) file_get_contents($plugin . '/notify_queue.php');
	expect($queue)->not->toMatch('/loadPage\w*\([^)]*action=(suspend|resume|purge)/');
	expect($queue)->not->toMatch("/strURL = 'notify_queue\\.php\\?action=(suspend|resume|purge)/");

	$setup = (string) file_get_contents($plugin . '/setup.php');
	expect($setup)->not->toMatch('/href=.{0,8}html_escape\([^)]*action=autocreate/');
});

test('post action script sends the csrf token', function (): void {
	$script = thold_post_action_script();

	expect($script)->toContain("method: 'post'");
	expect($script)->toContain('csrfMagicToken');
});

test('bulk action is blocked unless posted', function (): void {
	$_SERVER['REQUEST_METHOD'] = 'GET';
	expect(thold_bulk_action_blocked())->toBeFalse();

	CactiStubs::$requestVars = ['drp_action' => '1'];
	expect(thold_bulk_action_blocked())->toBeTrue();

	unset($_SERVER['REQUEST_METHOD']);
	expect(thold_bulk_action_blocked())->toBeTrue();

	$_SERVER['REQUEST_METHOD'] = 'POST';
	expect(thold_bulk_action_blocked())->toBeFalse();
});

test('page refuses bulk action on get', function (string $file): void {
	$source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);

	$guard_at   = strpos($source, "\nif (thold_bulk_action_blocked()) {");
	$actions_at = strpos($source, "\n\tdo_actions();");

	expect($guard_at)->not->toBeFalse("$file runs its bulk actions on GET");
	expect($actions_at)->not->toBeFalse();
	expect($guard_at)->toBeLessThan($actions_at);
})->with(state_change_requires_post_bulkActionPages());

test('core list bulk action does nothing on get', function (string $hook, string $action): void {
	$_SERVER['REQUEST_METHOD'] = 'GET';
	CactiStubs::$requestVars   = ['selected_items' => serialize([2]), 'thold_template_id' => '3'];

	expect($hook($action))->toBe($action);
	expect(CactiStubs::callsTo('db_fetch_cell_prepared'))->toBe([]);
	expect(CactiStubs::callsTo('db_fetch_row_prepared'))->toBe([]);
	expect(state_change_requires_post_writes())->toBe(0);
})->with(state_change_requires_post_bulkActionHooks());

test('edit page change runs on post', function (string $fn, string $action, string $parent, string $table): void {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	CactiStubs::$requestVars   = ['action' => $action, 'id' => '7', 'thold_template_id' => '7', $parent => '5'];

	ob_start();

	try {
		$fn();
	} finally {
		ob_end_clean();
	}

	expect(state_change_requires_post_writes())->toBe(1);
	expect(CactiStubs::callsTo('db_execute_prepared')[0]['sql'])->toContain(trim($table));
})->with(state_change_requires_post_editPageChanges());

test('remove confirm dialog posts the removal', function (string $fn, string $parent, string $page, string $prefix): void {
	CactiStubs::$requestVars = ['action' => 'item_remove_tt_confirm', 'id' => '7', $parent => '5'];
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_template', ['name' => 'Disk <b>']);

	ob_start();
	$fn();
	$html = (string) ob_get_clean();

	expect($html)->toContain("\$.post('$page?action=item_remove_tt', {");
	expect($html)->toContain('__csrf_magic: csrfMagicToken,');
	expect($html)->toContain("loadPageNoHeader('$page?action=edit&header=false&id=5')");
	expect($html)->toContain("id='{$prefix}_cancel'");
	expect($html)->toContain("\$('#{$prefix}_cancel').on('click', function() {");
	expect($html)->toContain("\$('#{$prefix}_continue').click(function(data) {");
})->with(state_change_requires_post_removeConfirmDialogs());

test('acknowledgment prompt binds cancel without an inline handler', function (): void {
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT local_graph_id, local_data_id', ['local_graph_id' => 3, 'local_data_id' => 1]);
	CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT name_cache', 'CPU <load>');

	ob_start();
	thold_threshold_ack_prompt(5);
	$html = (string) ob_get_clean();

	expect($html)->toContain('CPU &lt;load&gt;')
		->and(CactiStubs::callsTo('general_header'))->toHaveCount(1)
		->and($html)->toContain("id='thold_ack_cancel'")
		->and($html)->toContain("\$('#thold_ack_cancel').on('click', function() {")
		->and($html)->toContain("name='action' value='ack_confirm'")
		->and($html)->not->toContain('onClick');
});

test('acknowledgment prompt without an authorized threshold', function (): void {
	CactiStubs::willAlwaysReturn('api_user_realm_auth', false);

	ob_start();
	thold_threshold_ack_prompt(5);
	$html = (string) ob_get_clean();

	expect($html)->toContain('Threshold unavailable.')
		->not->toContain('ack_confirm')
		->and(CactiStubs::callsTo('db_fetch_cell_prepared'))->toBe([]);
});
