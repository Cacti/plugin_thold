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
 * State-changing actions must arrive by POST (GHSA-jp2m-wqx8-5fph).
 *
 * Cacti's CSRF guard only checks the token on POST requests, so an action
 * that runs on GET can be triggered from another site. These tests cover the
 * POST gate, the per-device check on threshold template associations, the
 * device and device template edit page hooks, and the page dispatchers and
 * links that used to run or trigger the actions on GET.
 */
final class StateChangeRequiresPostTest extends TestCase {
	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		self::loadPluginSource('includes/functions.php');
		self::loadPluginSource('setup.php');
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void {
		unset($_SERVER['REQUEST_METHOD']);

		parent::tearDown();
	}

	/**
	 * @return int
	 */
	private function writes(): int {
		return count(CactiStubs::callsTo('db_execute_prepared'));
	}

	/**
	 * @return void
	 */
	public function testStateChangeIsBlockedUnlessPosted(): void {
		$actions = ['disable', 'enable'];

		unset($_SERVER['REQUEST_METHOD']);
		$this->assertTrue(thold_state_change_blocked('disable', $actions));

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->assertTrue(thold_state_change_blocked('enable', $actions));
		$this->assertFalse(thold_state_change_blocked('edit', $actions));
		$this->assertFalse(thold_state_change_blocked(['disable'], $actions));

		$_SERVER['REQUEST_METHOD'] = 'post';
		$this->assertFalse(thold_state_change_blocked('disable', $actions));
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function deviceAssociationActions(): array {
		return [
			'add'    => ['thold_template_host_add'],
			'remove' => ['thold_template_host_remove'],
		];
	}

	/**
	 * @dataProvider deviceAssociationActions
	 *
	 * @param string $fn
	 *
	 * @return void
	 */
	public function testDeviceAssociationIsNotChangedOnGet(string $fn): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';

		$this->assertFalse($fn(5, 7));
		$this->assertSame(0, $this->writes());
	}

	/**
	 * @dataProvider deviceAssociationActions
	 *
	 * @param string $fn
	 *
	 * @return void
	 */
	public function testDeviceAssociationIsChangedOnPostForAnAllowedDevice(string $fn): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';

		$this->assertTrue($fn(5, 7));
		$this->assertSame(1, $this->writes());
		$this->assertStringContainsString('plugin_thold_host', CactiStubs::callsTo('db_execute_prepared')[0]['sql']);
		$this->assertSame(['5'], array_column(CactiStubs::callsTo('is_device_allowed'), 'sql'));
	}

	/**
	 * @dataProvider deviceAssociationActions
	 *
	 * @param string $fn
	 *
	 * @return void
	 */
	public function testDeviceAssociationIsRefusedForADeniedDevice(string $fn): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		CactiStubs::willAlwaysReturn('is_device_allowed', false);

		$this->assertFalse($fn(5, 7));
		$this->assertSame(0, $this->writes());
	}

	/**
	 * @return void
	 */
	public function testDeviceAssociationIsRefusedWithoutADeviceId(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';

		$this->assertFalse(thold_template_host_add('', 7));
		$this->assertSame(0, $this->writes());
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function deviceTemplateAssociationActions(): array {
		return [
			'add'    => ['thold_template_host_template_add'],
			'remove' => ['thold_template_host_template_remove'],
		];
	}

	/**
	 * @dataProvider deviceTemplateAssociationActions
	 *
	 * @param string $fn
	 *
	 * @return void
	 */
	public function testDeviceTemplateAssociationChangesOnlyOnPost(string $fn): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';

		$this->assertFalse($fn(3, 7));
		$this->assertSame(0, $this->writes());

		$_SERVER['REQUEST_METHOD'] = 'POST';

		$this->assertTrue($fn(3, 7));
		$this->assertSame(1, $this->writes());
		$this->assertStringContainsString('plugin_thold_host_template', CactiStubs::callsTo('db_execute_prepared')[0]['sql']);
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function editPageHooks(): array {
		return [
			'device add'             => ['thold_device_top', 'item_add_tt', 'host_id'],
			'device remove'          => ['thold_device_top', 'item_remove_tt', 'host_id'],
			'device template add'    => ['thold_device_template_top', 'item_add_tt', 'host_template_id'],
			'device template remove' => ['thold_device_template_top', 'item_remove_tt', 'host_template_id'],
		];
	}

	/**
	 * A GET to the edit page hooks shows the edit page instead of changing the association.
	 *
	 * @dataProvider editPageHooks
	 *
	 * @param string $hook
	 * @param string $action
	 * @param string $parent
	 *
	 * @return void
	 */
	public function testEditPageHookIgnoresGet(string $hook, string $action, string $parent): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		CactiStubs::$requestVars   = ['action' => $action, 'id' => '7', 'thold_template_id' => '7', $parent => '5'];

		// Fail here rather than let the hook reach its exit() after writing.
		CactiStubs::willReturnFor('db_execute_prepared', 'plugin_thold_host', function () {
			throw new RuntimeException('The association was changed on GET');
		});

		$hook();

		$this->assertSame(0, $this->writes());
		$this->assertSame('edit', get_request_var('action'));
		$this->assertSame('5', get_request_var('id'));
	}

	/**
	 * @return array<string, array{0: string, 1: array<int, string>}>
	 */
	public static function pageStateActions(): array {
		return [
			'thold.php'           => ['thold.php', ['autocreate', 'disable', 'enable', 'save']],
			'thold_graph.php'     => ['thold_graph.php', ['ack_confirm', 'reset_ack', 'resume_ack', 'disable', 'enable']],
			'thold_templates.php' => ['thold_templates.php', ['add_tt', 'tt_remove', 'save']],
			'notify_queue.php'    => ['notify_queue.php', ['actions', 'suspend', 'resume', 'purge']],
			'notify_lists.php'    => ['notify_lists.php', ['actions', 'save']],
		];
	}

	/**
	 * Each page refuses its state-changing actions on GET before it dispatches them.
	 *
	 * @dataProvider pageStateActions
	 *
	 * @param string        $file
	 * @param array<string> $actions
	 *
	 * @return void
	 */
	public function testPageRefusesStateChangingGet(string $file, array $actions): void {
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);

		$this->assertMatchesRegularExpression('/thold_state_change_blocked\([^,]+,\s*\[([^\]]*)\]\)/', $source);
		preg_match('/thold_state_change_blocked\([^,]+,\s*\[([^\]]*)\]\)/', $source, $guard);

		$guard_at  = strpos($source, 'thold_state_change_blocked(');
		$switch_at = (int) preg_match('/\nswitch\s*\(/', $source, $match, PREG_OFFSET_CAPTURE) ? $match[0][1] : -1;

		$this->assertGreaterThan($guard_at, $switch_at, "$file dispatches before it checks the request method");

		foreach ($actions as $action) {
			$this->assertStringContainsString("'$action'", $guard[1], "$file runs $action on GET");
		}
	}

	/**
	 * The links and buttons that trigger the actions post them rather than load them.
	 *
	 * @return void
	 */
	public function testTriggersDoNotUseGetLinks(): void {
		$plugin = dirname(__DIR__, 2);

		$graph = (string) file_get_contents($plugin . '/thold_graph.php');
		$this->assertDoesNotMatchRegularExpression('/href=.{0,8}html_escape\([^)]*action=(disable|enable|reset_ack|resume_ack)&/', $graph);

		$queue = (string) file_get_contents($plugin . '/notify_queue.php');
		$this->assertDoesNotMatchRegularExpression('/loadPage\w*\([^)]*action=(suspend|resume|purge)/', $queue);
		$this->assertDoesNotMatchRegularExpression("/strURL = 'notify_queue\\.php\\?action=(suspend|resume|purge)/", $queue);

		$setup = (string) file_get_contents($plugin . '/setup.php');
		$this->assertDoesNotMatchRegularExpression('/href=.{0,8}html_escape\([^)]*action=autocreate/', $setup);
	}

	/**
	 * @return void
	 */
	public function testPostActionScriptSendsTheCsrfToken(): void {
		$script = thold_post_action_script();

		$this->assertStringContainsString("method: 'post'", $script);
		$this->assertStringContainsString('csrfMagicToken', $script);
	}

	/**
	 * @return void
	 */
	public function testBulkActionIsBlockedUnlessPosted(): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->assertFalse(thold_bulk_action_blocked());

		CactiStubs::$requestVars = ['drp_action' => '1'];
		$this->assertTrue(thold_bulk_action_blocked());

		unset($_SERVER['REQUEST_METHOD']);
		$this->assertTrue(thold_bulk_action_blocked());

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->assertFalse(thold_bulk_action_blocked());
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function bulkActionPages(): array {
		return [
			'thold.php'           => ['thold.php'],
			'thold_templates.php' => ['thold_templates.php'],
		];
	}

	/**
	 * The pages that run a bulk action whenever drp_action is present refuse it on GET first.
	 *
	 * @dataProvider bulkActionPages
	 *
	 * @param string $file
	 *
	 * @return void
	 */
	public function testPageRefusesBulkActionOnGet(string $file): void {
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);

		$guard_at   = strpos($source, "\nif (thold_bulk_action_blocked()) {");
		$actions_at = strpos($source, "\n\tdo_actions();");

		$this->assertNotFalse($guard_at, "$file runs its bulk actions on GET");
		$this->assertNotFalse($actions_at);
		$this->assertLessThan($actions_at, $guard_at, "$file runs its bulk actions before it checks the request method");
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function bulkActionHooks(): array {
		return [
			'device list'      => ['thold_device_action_execute', 'thold'],
			'data source list' => ['thold_data_source_action_execute', 'plugin_thold_create'],
			'graph list'       => ['thold_graphs_action_execute', 'plugin_thold_create'],
		];
	}

	/**
	 * The bulk actions the plugin adds to Cacti's device, data source and graph lists do nothing on GET.
	 *
	 * @dataProvider bulkActionHooks
	 *
	 * @param string $hook
	 * @param string $action
	 *
	 * @return void
	 */
	public function testCoreListBulkActionDoesNothingOnGet(string $hook, string $action): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		CactiStubs::$requestVars   = ['selected_items' => serialize([2]), 'thold_template_id' => '3'];

		$this->assertSame($action, $hook($action));
		$this->assertSame([], CactiStubs::callsTo('db_fetch_cell_prepared'));
		$this->assertSame([], CactiStubs::callsTo('db_fetch_row_prepared'));
		$this->assertSame(0, $this->writes());
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
	 */
	public static function editPageChanges(): array {
		return [
			'device add'             => ['thold_device_tt_change', 'item_add_tt', 'host_id', 'plugin_thold_host '],
			'device remove'          => ['thold_device_tt_change', 'item_remove_tt', 'host_id', 'plugin_thold_host '],
			'device template add'    => ['thold_device_template_tt_change', 'item_add_tt', 'host_template_id', 'plugin_thold_host_template'],
			'device template remove' => ['thold_device_template_tt_change', 'item_remove_tt', 'host_template_id', 'plugin_thold_host_template'],
		];
	}

	/**
	 * A POST to the edit page hooks changes the association it names.
	 *
	 * @dataProvider editPageChanges
	 *
	 * @param string $fn
	 * @param string $action
	 * @param string $parent
	 * @param string $table
	 *
	 * @return void
	 */
	public function testEditPageChangeRunsOnPost(string $fn, string $action, string $parent, string $table): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		CactiStubs::$requestVars   = ['action' => $action, 'id' => '7', 'thold_template_id' => '7', $parent => '5'];

		ob_start();

		try {
			$fn();
		} finally {
			ob_end_clean();
		}

		$this->assertSame(1, $this->writes());
		$this->assertStringContainsString(trim($table), CactiStubs::callsTo('db_execute_prepared')[0]['sql']);
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
	 */
	public static function removeConfirmDialogs(): array {
		return [
			'device'          => ['thold_device_remove_tt_confirm', 'host_id', 'host.php', 'thold_device_tt'],
			'device template' => ['thold_device_template_remove_tt_confirm', 'host_template_id', 'host_templates.php', 'thold_device_template_tt'],
		];
	}

	/**
	 * The remove confirmation posts the removal with the CSRF token and returns
	 * to the edit page of the same device or device template.
	 *
	 * @dataProvider removeConfirmDialogs
	 *
	 * @param string $fn
	 * @param string $parent
	 * @param string $page
	 * @param string $prefix
	 *
	 * @return void
	 */
	public function testRemoveConfirmDialogPostsTheRemoval(string $fn, string $parent, string $page, string $prefix): void {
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
	}

	/**
	 * The acknowledgment prompt binds its Cancel button from a nonced script
	 * and posts the acknowledgment.
	 *
	 * @return void
	 */
	public function testAcknowledgmentPromptBindsCancelWithoutAnInlineHandler(): void {
		CactiStubs::willReturnFor('db_fetch_row_prepared', 'SELECT local_graph_id, local_data_id', ['local_graph_id' => 3, 'local_data_id' => 1]);
		CactiStubs::willReturnFor('db_fetch_cell_prepared', 'SELECT name_cache', 'CPU <load>');

		ob_start();
		thold_threshold_ack_prompt(5);
		$html = (string) ob_get_clean();

		$this->assertStringContainsString('CPU &lt;load&gt;', $html);
		$this->assertCount(1, CactiStubs::callsTo('general_header'));
		$this->assertStringContainsString("id='thold_ack_cancel'", $html);
		$this->assertStringContainsString("\$('#thold_ack_cancel').on('click', function() {", $html);
		$this->assertStringContainsString("name='action' value='ack_confirm'", $html);
		$this->assertStringNotContainsString('onClick', $html);
	}
	/**
	 * A viewer who cannot acknowledge a threshold receives a read-only message.
	 *
	 * @return void
	 */
	public function testAcknowledgmentPromptWithoutAnAuthorizedThreshold(): void {
		CactiStubs::willAlwaysReturn('api_user_realm_auth', false);

		ob_start();
		thold_threshold_ack_prompt(5);
		$html = (string) ob_get_clean();

		$this->assertStringContainsString('Threshold unavailable.', $html);
		$this->assertStringNotContainsString('ack_confirm', $html);
		$this->assertSame([], CactiStubs::callsTo('db_fetch_cell_prepared'));
	}

}
