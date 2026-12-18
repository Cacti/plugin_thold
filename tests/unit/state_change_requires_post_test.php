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
	$this->assertTrue(thold_state_change_blocked('disable', $actions));

	$_SERVER['REQUEST_METHOD'] = 'GET';
	$this->assertTrue(thold_state_change_blocked('enable', $actions));
	$this->assertFalse(thold_state_change_blocked('edit', $actions));
	$this->assertFalse(thold_state_change_blocked(['disable'], $actions));

	$_SERVER['REQUEST_METHOD'] = 'post';
	$this->assertFalse(thold_state_change_blocked('disable', $actions));
});

test('device association is not changed on get', function (string $fn): void {
	$_SERVER['REQUEST_METHOD'] = 'GET';

	$this->assertFalse($fn(5, 7));
	$this->assertSame(0, state_change_requires_post_writes());
})->with(state_change_requires_post_deviceAssociationActions());

test('device association is changed on post for an allowed device', function (string $fn): void {
	$_SERVER['REQUEST_METHOD'] = 'POST';

	$this->assertTrue($fn(5, 7));
	$this->assertSame(1, state_change_requires_post_writes());
	$this->assertStringContainsString('plugin_thold_host', CactiStubs::callsTo('db_execute_prepared')[0]['sql']);
	$this->assertSame(['5'], array_column(CactiStubs::callsTo('is_device_allowed'), 'sql'));
})->with(state_change_requires_post_deviceAssociationActions());

test('device association is refused for adenied device', function (string $fn): void {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	CactiStubs::willAlwaysReturn('is_device_allowed', false);

	$this->assertFalse($fn(5, 7));
	$this->assertSame(0, state_change_requires_post_writes());
})->with(state_change_requires_post_deviceAssociationActions());

test('device association is refused without adevice id', function (): void {
	$_SERVER['REQUEST_METHOD'] = 'POST';

	$this->assertFalse(thold_template_host_add('', 7));
	$this->assertSame(0, state_change_requires_post_writes());
});

test('device template association changes only on post', function (string $fn): void {
	$_SERVER['REQUEST_METHOD'] = 'GET';

	$this->assertFalse($fn(3, 7));
	$this->assertSame(0, state_change_requires_post_writes());

	$_SERVER['REQUEST_METHOD'] = 'POST';

	$this->assertTrue($fn(3, 7));
	$this->assertSame(1, state_change_requires_post_writes());
	$this->assertStringContainsString('plugin_thold_host_template', CactiStubs::callsTo('db_execute_prepared')[0]['sql']);
})->with(state_change_requires_post_deviceTemplateAssociationActions());

test('edit page hook ignores get', function (string $hook, string $action, string $parent): void {
	$_SERVER['REQUEST_METHOD'] = 'GET';
	CactiStubs::$requestVars   = ['action' => $action, 'id' => '7', 'thold_template_id' => '7', $parent => '5'];

	// Fail here rather than let the hook reach its exit() after writing.
	CactiStubs::willReturnFor('db_execute_prepared', 'plugin_thold_host', function () {
		throw new RuntimeException('The association was changed on GET');
	});

	$hook();

	$this->assertSame(0, state_change_requires_post_writes());
	$this->assertSame('edit', get_request_var('action'));
	$this->assertSame('5', get_request_var('id'));
})->with(state_change_requires_post_editPageHooks());

test('page refuses state changing get', function (string $file, array $actions): void {
	$source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);

	$this->assertMatchesRegularExpression('/thold_state_change_blocked\([^,]+,\s*\[([^\]]*)\]\)/', $source);
	preg_match('/thold_state_change_blocked\([^,]+,\s*\[([^\]]*)\]\)/', $source, $guard);

	$guard_at  = strpos($source, 'thold_state_change_blocked(');
	$switch_at = (int) preg_match('/\nswitch\s*\(/', $source, $match, PREG_OFFSET_CAPTURE) ? $match[0][1] : -1;

	$this->assertGreaterThan($guard_at, $switch_at, "$file dispatches before it checks the request method");

	foreach ($actions as $action) {
		$this->assertStringContainsString("'$action'", $guard[1], "$file runs $action on GET");
	}
})->with(state_change_requires_post_pageStateActions());

test('triggers do not use get links', function (): void {
	$plugin = dirname(__DIR__, 2);

	$graph = (string) file_get_contents($plugin . '/thold_graph.php');
	$this->assertDoesNotMatchRegularExpression('/href=.{0,8}html_escape\([^)]*action=(disable|enable|reset_ack|resume_ack)&/', $graph);

	$queue = (string) file_get_contents($plugin . '/notify_queue.php');
	$this->assertDoesNotMatchRegularExpression('/loadPage\w*\([^)]*action=(suspend|resume|purge)/', $queue);
	$this->assertDoesNotMatchRegularExpression("/strURL = 'notify_queue\\.php\\?action=(suspend|resume|purge)/", $queue);

	$setup = (string) file_get_contents($plugin . '/setup.php');
	$this->assertDoesNotMatchRegularExpression('/href=.{0,8}html_escape\([^)]*action=autocreate/', $setup);
});

test('post action script sends the csrf token', function (): void {
	$script = thold_post_action_script();

	$this->assertStringContainsString("method: 'post'", $script);
	$this->assertStringContainsString('csrfMagicToken', $script);
});

test('bulk action is blocked unless posted', function (): void {
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$this->assertFalse(thold_bulk_action_blocked());

	CactiStubs::$requestVars = ['drp_action' => '1'];
	$this->assertTrue(thold_bulk_action_blocked());

	unset($_SERVER['REQUEST_METHOD']);
	$this->assertTrue(thold_bulk_action_blocked());

	$_SERVER['REQUEST_METHOD'] = 'POST';
	$this->assertFalse(thold_bulk_action_blocked());
});

test('page refuses bulk action on get', function (string $file): void {
	$source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);

	$guard_at   = strpos($source, "\nif (thold_bulk_action_blocked()) {");
	$actions_at = strpos($source, "\n\tdo_actions();");

	$this->assertNotFalse($guard_at, "$file runs its bulk actions on GET");
	$this->assertNotFalse($actions_at);
	$this->assertLessThan($actions_at, $guard_at, "$file runs its bulk actions before it checks the request method");
})->with(state_change_requires_post_bulkActionPages());

test('core list bulk action does nothing on get', function (string $hook, string $action): void {
	$_SERVER['REQUEST_METHOD'] = 'GET';
	CactiStubs::$requestVars   = ['selected_items' => serialize([2]), 'thold_template_id' => '3'];

	$this->assertSame($action, $hook($action));
	$this->assertSame([], CactiStubs::callsTo('db_fetch_cell_prepared'));
	$this->assertSame([], CactiStubs::callsTo('db_fetch_row_prepared'));
	$this->assertSame(0, state_change_requires_post_writes());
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

	$this->assertSame(1, state_change_requires_post_writes());
	$this->assertStringContainsString(trim($table), CactiStubs::callsTo('db_execute_prepared')[0]['sql']);
})->with(state_change_requires_post_editPageChanges());

test('remove confirm dialog posts the removal', function (string $fn, string $parent, string $page, string $prefix): void {
	CactiStubs::$requestVars = ['action' => 'item_remove_tt_confirm', 'id' => '7', $parent => '5'];
	CactiStubs::willReturnFor('db_fetch_row_prepared', 'FROM thold_template', ['name' => 'Disk <b>']);

	ob_start();
	$fn();
	$html = (string) ob_get_clean();

	$this->assertStringContainsString("\$.post('$page?action=item_remove_tt', {", $html);
	$this->assertStringContainsString('__csrf_magic: csrfMagicToken,', $html);
	$this->assertStringContainsString("loadPageNoHeader('$page?action=edit&header=false&id=5')", $html);
	$this->assertStringContainsString("id='{$prefix}_cancel'", $html);
	$this->assertStringContainsString("\$('#{$prefix}_cancel').on('click', function() {", $html);
	$this->assertStringContainsString("\$('#{$prefix}_continue').click(function(data) {", $html);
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
