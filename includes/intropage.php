<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Intropage integration: every Threshold Dashboard card is registered as an
 * Intropage panel through Intropage's registration API. Panels register on
 * install, re-sync from the poller (hash-checked, so cheap when unchanged) and
 * unregister on uninstall. Intropage includes this file to call
 * thold_intropage_update(), which renders the card body for the panel. Every
 * panel declares the 'site' request variable, so Intropage's dashboard Site
 * filter scopes it exactly as the dashboard's own Site filter does.
 * Everything here is a no-op when Intropage is not installed.
 */

include_once(__DIR__ . '/functions.php');
include_once(__DIR__ . '/dashboard.php');

/* The per-user session caches cleared around each panel render: the keys
 * core's auth_clear_session_caches() clears (not in every supported release)
 * plus the permissions key, as intropage_panel_render() does. User settings
 * such as hide_disabled are cached in sess_user_config_array. */
const THOLD_INTROPAGE_SESSION_KEYS = [
	'sess_user_realms',
	'sess_user_config_array',
	'sess_config_array',
	'sess_auth_names',
	'sess_tree_perms',
	'sess_simple_perms',
	'sess_simple_template_perms',
	'selected_theme',
	'sess_user_language',
	'sess_user_perms_key',
];
/**
 * The request variable type of the panels' 'site' variable: numeric_list when
 * the installed Intropage supports it, otherwise string, which older
 * Intropage versions require (they reject unknown types).
 *
 * @return string
 */
function thold_intropage_site_var_type(): string {
	return (function_exists('intropage_registration_request_var_types') && isset(intropage_registration_request_var_types()['numeric_list'])) ? 'numeric_list' : 'string';
}

/**
 * The Intropage panel definitions, one per dashboard card.
 *
 * @return array<int, array<string, mixed>>
 */
function thold_intropage_panels(): array {
	$panels = [];

	foreach (thold_dash_card_catalog() as $key => $card) {
		$panels[] = [
			'panel_id'     => 'thold_dash_' . $key,
			'plugin'       => 'thold',
			// Intropage caps these in bytes; a longer translation would be refused, so it is cut on a character boundary.
			'name'         => mb_strcut($card['title'], 0, 30, 'UTF-8'),
			'description'  => mb_strcut(__('The %s card of the Threshold Dashboard.', $card['title'], 'thold'), 0, 200, 'UTF-8'),
			'class'        => 'thold',
			// PANEL_USER: each user's panel is rendered for that user, so the
			// View Thresholds realm and graph permissions apply per user.
			'level'        => 1,
			'width'        => $card['span'] > 4 ? 'half-panel' : 'quarter-panel',
			'height'       => 'normal',
			'refresh'      => 300,
			'trefresh'     => 0,
			'update_func'  => 'thold_intropage_update',
			'include_file' => 'plugins/thold/includes/intropage.php',
			'enabled'      => true,
			'request_vars' => [
				['name' => 'site', 'type' => thold_intropage_site_var_type(), 'required' => false, 'default' => '-1'],
			],
		];
	}

	return $panels;
}

/**
 * The installed plugin version, as Cacti recorded it.
 *
 * @return string
 */
function thold_intropage_version(): string {
	return (string) db_fetch_cell_prepared('SELECT version
		FROM plugin_config
		WHERE directory = ?',
		['thold']);
}

/**
 * The sync state of a set of panel definitions: a hash of the definitions
 * and the installed plugin version.
 *
 * @param array<int, array<string, mixed>> $panels The panel definitions.
 *
 * @return string
 */
function thold_intropage_hash(array $panels): string {
	return hash('sha256', (string) json_encode($panels) . '|' . thold_intropage_version());
}

/**
 * Load Intropage's registration API from its plugin directory when it is not
 * loaded yet: Intropage's setup.php provides it only when it was included,
 * which a poller run or a disabled Intropage may not have done.
 *
 * @param bool $enabled_only Load it only while Intropage is enabled.
 *
 * @return bool Whether the API is available.
 */
function thold_intropage_load_api(bool $enabled_only): bool {
	global $config;

	$file = $config['base_path'] . '/plugins/intropage/includes/registration.php';

	if (!function_exists('intropage_register_panel') && (!$enabled_only || api_plugin_is_enabled('intropage')) && file_exists($file)) {
		include_once($file);
	}

	return function_exists('intropage_register_panel');
}

/**
 * Register the panels with Intropage when their definitions changed since the
 * last sync, the registered panel ids differ from the defined ones or $force
 * is set, and withdraw panels this plugin registered that are no longer
 * defined. A panel an administrator disabled in Intropage stays disabled.
 *
 * @param bool $force Re-register even when nothing changed.
 *
 * @return void
 */
function thold_intropage_sync(bool $force = false): void {
	if (!thold_intropage_load_api(true)) {
		return;
	}

	$panels     = thold_intropage_panels();
	$hash       = thold_intropage_hash($panels);
	$registered = intropage_get_panel_registrations('thold');
	$defined    = array_column($panels, 'panel_id');
	$present    = array_column($registered, 'panel_id');

	sort($defined);
	sort($present);

	if (!$force && read_config_option('thold_intropage_sync', true) === $hash && $present === $defined) {
		return;
	}

	$synced  = true;
	$enabled = array_column($registered, 'enabled', 'panel_id');

	foreach ($panels as $panel) {
		$panel_id = $panel['panel_id'];

		// Registering a disabled panel again would delete its retained data and
		// dashboard placements, so its definition is updated in place.
		if (isset($enabled[$panel_id]) && !$enabled[$panel_id]) {
			unset($panel['panel_id'], $panel['enabled']);

			$result = intropage_update_panel_registration($panel_id, $panel);
		} else {
			$result = intropage_register_panel($panel);
		}

		if ($result !== true) {
			$synced = false;

			cacti_log('WARNING: Unable to register the Intropage panel ' . $panel_id . ': ' . implode(' ', (array) $result), false, 'THOLD');
		}
	}

	foreach ($registered as $row) {
		if (!in_array($row['panel_id'], $defined, true)) {
			intropage_unregister_panel($row['panel_id']);
		}
	}

	if ($synced) {
		set_config_option('thold_intropage_sync', $hash);
	}
}

/**
 * Withdraw every panel this plugin registered with Intropage and forget the
 * sync state.
 *
 * @return void
 */
function thold_intropage_unregister(): void {
	// A disabled Intropage still keeps the registrations, so withdraw them anyway.
	if (thold_intropage_load_api(false) && function_exists('intropage_unregister_plugin_panels')) {
		intropage_unregister_plugin_panels('thold');
	}

	db_execute_prepared('DELETE FROM settings
		WHERE name = ?',
		['thold_intropage_sync']);
}

/**
 * The dashboard card a panel renders, or '' for an unknown panel.
 *
 * @param string $panel_id The Intropage panel id.
 *
 * @return string
 */
function thold_intropage_card_key(string $panel_id): string {
	$prefix = 'thold_dash_';

	if (strncmp($panel_id, $prefix, strlen($prefix)) !== 0) {
		return '';
	}

	$key = substr($panel_id, strlen($prefix));

	return array_key_exists($key, thold_dash_card_catalog()) ? $key : '';
}

/**
 * Map a card severity to an Intropage alarm color.
 *
 * @param string $state The card severity ('up', 'warn', 'down', ...).
 *
 * @return string 'red', 'yellow', 'green' or 'grey'.
 */
function thold_intropage_alarm(string $state): string {
	switch (thold_dash_sev($state)) {
		case 'down':
			return 'red';
		case 'warn':
			return 'yellow';
		case 'up':
			return 'green';
	}

	return 'grey';
}

/**
 * The link to the dashboard stylesheet: Intropage loads only the shared Card
 * API stylesheets, and css/dashboard.css scopes every rule to tholdDash*
 * classes, so it is safe on the Intropage page.
 *
 * @return string
 */
function thold_intropage_css_link(): string {
	global $config;

	return "<link rel='stylesheet' href='" . html_escape($config['url_path'] . 'plugins/thold/css/dashboard.css?v=' . rawurlencode(thold_intropage_version())) . "'>";
}

/**
 * A short panel notice.
 *
 * @param string $message The message.
 *
 * @return string
 */
function thold_intropage_notice(string $message): string {
	return thold_intropage_css_link() . thold_dash_empty($message);
}

/**
 * The Threshold Dashboard URL for a Site scope.
 *
 * @param int[] $sites The Site scope.
 *
 * @return string
 */
function thold_intropage_dashboard_url(array $sites): string {
	global $config;

	return $config['url_path'] . 'plugins/thold/thold_graph.php?action=dashboard&site=' . thold_dash_site_value($sites);
}

/**
 * The rows a panel may show, sized like Intropage's own panels: the user's
 * "Number of lines" setting, doubled or tripled for taller panels, or 5 when
 * Intropage does not provide it.
 *
 * @param array $panel   The Intropage panel (height, ...).
 * @param int   $user_id The Intropage user.
 *
 * @return int
 */
function thold_intropage_lines(array $panel, int $user_id): int {
	return function_exists('get_panel_lines_count') ? (int) get_panel_lines_count((string) ($panel['height'] ?? 'normal'), $user_id) : 5;
}

/**
 * Render a panel: the card's hint and body (no card chrome) fitted to the
 * panel's rows, ending in a "+N more" link to the dashboard when rows were
 * left out, and its alarm. A card too large for Intropage's data column is
 * replaced by a link to the dashboard.
 *
 * @param string $key   The card identifier ('' when unknown).
 * @param int[]  $sites The Site scope.
 * @param int    $lines The rows the panel may show.
 *
 * @return array{data: string, alarm: string}
 */
function thold_intropage_render(string $key, array $sites, int $lines = 5): array {
	if ($key === '') {
		return ['data' => thold_intropage_notice(__('This Threshold panel is no longer available.', 'thold')), 'alarm' => 'grey'];
	}

	if (!thold_dash_card_available($key)) {
		return ['data' => thold_intropage_notice(__('You do not have permission to view this Threshold panel.', 'thold')), 'alarm' => 'grey'];
	}

	$url = html_escape(thold_intropage_dashboard_url($sites));

	thold_dash_cut(0, true);

	$body = thold_dash_card_body($key, $sites, $lines);
	$more = thold_dash_cut();

	if ($more > 0) {
		$body .= '<p class="tholdDashNote"><a href="' . $url . '">' . __esc('+%s more', number_format_i18n($more, 0), 'thold') . '</a></p>';
	}

	$html = thold_intropage_css_link() . '<div class="tholdIntropagePanel"><p class="tholdDashHint">' . html_escape(thold_dash_card_hint($key)) . '</p>' . $body . '</div>';

	if (strlen($html) >= 60000) {
		$html = thold_intropage_css_link() . '<p class="tholdDashNote">' . __esc('This card holds too much data to show here.', 'thold')
			. ' <a href="' . $url . '">' . __esc('Open the Threshold Dashboard', 'thold') . '</a></p>';
	}

	return ['data' => $html, 'alarm' => thold_intropage_alarm(thold_dash_card_state($key, $sites))];
}

/**
 * Intropage update function for every Threshold panel. The Site scope comes
 * from the panel's 'site' variable, the timespan is the last day and the row
 * limit follows the panel's height. A user without the View Thresholds realm
 * gets a short permission notice instead.
 *
 * @param array $panel   The Intropage panel (panel_id, id, vars, ...).
 * @param int   $user_id The user the panel is rendered for.
 *
 * @return void
 */
function thold_intropage_update(array $panel, int $user_id): void {
	/* Intropage's poller renders every user's panels in one process and only
	 * switches sess_user_id, so permissions and settings that older cores
	 * cache in the session must not carry over from the previous user. */
	$saved = $_SESSION ?? [];

	foreach (THOLD_INTROPAGE_SESSION_KEYS as $key) {
		unset($_SESSION[$key]);
	}

	try {
		if ($user_id <= 0 || !thold_dash_realm_allowed('thold_graph.php', $user_id)) {
			$result = ['data' => thold_intropage_notice(__('You do not have permission to view the Threshold Dashboard.', 'thold')), 'alarm' => 'grey'];
		} else {
			thold_dash_user($user_id);

			$now = time();

			thold_dash_window(['begin' => $now - 86400, 'end' => $now, 'custom' => false, 'preset' => GT_LAST_DAY]);

			$sites  = thold_dash_known_sites(thold_dash_site_list($panel['vars']['site'] ?? '-1'));
			$result = thold_intropage_render(thold_intropage_card_key((string) ($panel['panel_id'] ?? '')), $sites, thold_intropage_lines($panel, $user_id));
		}
	} finally {
		thold_dash_user(0);

		$_SESSION = $saved;
	}

	$panel['data']  = $result['data'];
	$panel['alarm'] = $result['alarm'];

	save_panel_result($panel, $user_id);
}
