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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Page chrome, legends, status and number formatting, and form field helpers.
 * Loaded by includes/functions.php; include that file rather than this one.
 */
/**
 * Return the CSP nonce attribute for inline <script> tags, safely across
 * Cacti versions. Newer Cacti releases enforce a Content-Security-Policy that
 * requires a per-request nonce on parser-inserted scripts; older releases lack
 * the CactiSecureHeaders class, so this returns an empty string there.
 *
 * @return string The nonce attribute when supported, otherwise empty string.
 */
function plugin_thold_csp_nonce(): string {
	if (class_exists('CactiSecureHeaders')) {
		return CactiSecureHeaders::getNonceAttribute();
	}

	return '';
}

/**
 * thold_return_to_script - returns the nonce-bearing script that binds the plugin's
 * `tholdReturnTo` Cancel buttons to cactiReturnTo(). Cacti 1.2.x binds its own
 * `cactiReturnTo` class, but Cacti 1.3 does not, so the plugin binds its own class
 * to work on both.
 *
 * @return string The script element to print after the Cancel button.
 */
function thold_return_to_script(): string {
	return '<script type="text/javascript" ' . plugin_thold_csp_nonce() . ">
	$(function() {
		$('.tholdReturnTo').off('click').on('click', function() {
			var url = $(this).data('url');

			cactiReturnTo(url ? String(url) : undefined);
		});
	});
	</script>";
}

/**
 * sanitize_thold_sort_string - cleans up a search string submitted by the user to be passed
 * to the database. NOTE: some of the code for this function came from the phpBB project.
 *
 * @param string $string The original raw search string.
 *
 * @return string The sanitized search string.
 */
function sanitize_thold_sort_string(string $string): string {
	static $drop_char_match   = ['^', '$', '<', '>', '`', '\'', '"', '|', '?', '+', '[', ']', '{', '}', '#', ';', '!', '=', '*'];
	static $drop_char_replace = [' ', ' ', ' ', ' ', '', '', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' ', ' '];

	// Replace line endings by a space
	$string = preg_replace('/[\n\r]/is', ' ', $string);

	// HTML entities like &nbsp;
	$string = preg_replace('/\b&[a-z]+;\b/', ' ', $string);

	// Remove URL's
	$string = preg_replace('/\b[a-z0-9]+:\/\/[a-z0-9\.\-]+(\/[a-z0-9\?\.%_\-\+=&\/]+)?/', ' ', $string);

	// Filter out strange characters like ^, $, &, change "it's" to "its"
	for ($i = 0; $i < cacti_count($drop_char_match); $i++) {
		$string =  str_replace($drop_char_match[$i], $drop_char_replace[$i], $string);
	}

	return $string;
}

/**
 * thold_csv_safe_cell - neutralizes a CSV cell that a spreadsheet would run as a formula. Text
 * starting with =, +, -, @, a tab or a carriage return gets a leading single quote; numbers such
 * as -5 or -1.2 are left as they are.
 *
 * @param mixed $value The cell value.
 *
 * @return mixed The value, prefixed with a quote when it would be read as a formula.
 */
function thold_csv_safe_cell(mixed $value): mixed {
	if (!is_string($value) || $value === '' || is_numeric($value)) {
		return $value;
	}

	if (strpbrk($value[0], "=+-@\t\r") !== false) {
		return "'" . $value;
	}

	return $value;
}

/**
 * thold_csv_write_row - writes one row of an export as RFC 4180 CSV, with every cell passed
 * through thold_csv_safe_cell().
 *
 * @param resource $handle The stream to write to, e.g. php://output.
 * @param array    $row    The cell values.
 *
 * @return void
 */
function thold_csv_write_row($handle, array $row): void {
	fputcsv($handle, array_map('thold_csv_safe_cell', $row), ',', '"', '');
}

/**
 * get_time_since_last_event - renders a human-readable elapsed-time string describing how long a
 * threshold has been in its current alert state.
 *
 * @param array $thold The threshold row, including 'instate' (state-change timestamp) and
 *   'thold_alert' (alert type).
 *
 * @return string The elapsed time (or 'Never'/'Since Created'/'< 1 Minute') as applicable.
 */
function get_time_since_last_event(array $thold): string {
	$local_data_id = $thold['local_data_id'];

	if (empty($thold['instate']) || $thold['instate'] < 60) {
		return __esc('< 1 Minute', 'thold');
	}

	if (time() - $thold['instate'] < 1000) {
		return __esc('Since Created', 'thold');
	}

	switch($thold['thold_alert']) {
		case '0':
			return get_daysfromtime($thold['instate']);
		case '1':
		case '2':
			return get_daysfromtime($thold['instate']);
		default:
			return __('Never', 'thold');
	}
}

/**
 * thold_tabs - renders the tabbed navigation bar (Thresholds/Log/Device Status, plus any
 * hook-registered tabs) shown at the top of thold_graph.php.
 *
 * @global array $config Cacti's global configuration array.
 *
 * @return void
 */
function thold_tabs(): void {
	global $config;

	// present a tabbed interface
	$tabs = [
		'dashboard' => __('Dashboard', 'thold'),
		'thold'     => __('Thresholds', 'thold'),
		'log'       => __('Log', 'thold'),
		'hoststat'  => __('Device Status', 'thold')
	];

	$tabs = api_plugin_hook_function('thold_graph_tabs', $tabs);

	get_filter_request_var('tab', FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '/^([a-zA-Z]+)$/']]);

	load_current_session_value('tab', 'sess_thold_graph_tab', 'general');
	$current_tab = get_request_var('action') == 'ack' ? 'thold' : get_request_var('action');

	// draw the tabs
	print "<div class='tabs'><nav><ul>\n";

	if (cacti_sizeof($tabs)) {
		foreach (array_keys($tabs) as $tab_short_name) {
			print "<li><a class='tab" . (($tab_short_name == $current_tab) ? " selected'" : "'") .
				" href='" . html_escape($config['url_path'] .
				'plugins/thold/thold_graph.php?' .
				'action=' . $tab_short_name) .
				"'>" . $tabs[$tab_short_name] . "</a></li>\n";
		}
	}

	print "</ul></nav></div>\n";
}

/**
 * thold_legend - renders a legend row showing every threshold state's display label styled with
 * its own CSS class.
 *
 * @global array $thold_states The threshold state definitions (class/display per state).
 *
 * @return void
 */
function thold_legend(): void {
	global $thold_states;

	html_start_box('', '100%', false, '3', 'center', '');

	$chip_min = 0;

	foreach ($thold_states as $state) {
		$chip_min = max($chip_min, mb_strlen($state['display']));
	}

	print '<tr class="tableRow"><td>';
	print '<div class="tholdLegend" style="--thold-chip-min: calc(' . $chip_min . 'ch + 1.5rem)">';

	foreach ($thold_states as $index => $state) {
		print '<div class="tholdLegendItem ' . $state['class'] . '">' . html_escape($state['display']) . '</div>';
	}

	print '</div>';
	print '</td></tr>';

	html_end_box(false);
}

/**
 * host_legend - renders a legend row showing every device-status state's display label styled
 * with its own CSS class.
 *
 * @global array $thold_host_states The device-status state definitions (class/display per state).
 *
 * @return void
 */
function host_legend(): void {
	global $thold_host_states;

	html_start_box('', '100%', false, '3', 'center', '');

	$chip_min = 0;

	foreach ($thold_host_states as $state) {
		$chip_min = max($chip_min, mb_strlen($state['display']));
	}

	print '<tr class="tableRow"><td>';
	print '<div class="tholdLegend" style="--thold-chip-min: calc(' . $chip_min . 'ch + 1.5rem)">';

	foreach ($thold_host_states as $index => $state) {
		print '<div class="tholdLegendItem ' . $state['class'] . '">' . html_escape($state['display']) . '</div>';
	}

	print '</div>';
	print '</td></tr>';

	html_end_box(false);
}

/**
 * log_legend - renders a legend row showing every log-state's short display label styled with
 * its own CSS class.
 *
 * @global array $thold_log_states The log state definitions (class/display_short per state).
 *
 * @return void
 */
function log_legend(): void {
	global $thold_log_states;

	html_start_box('', '100%', false, '3', 'center', '');

	$chip_min = 0;

	foreach ($thold_log_states as $state) {
		$chip_min = max($chip_min, mb_strlen($state['display_short']));
	}

	print '<tr class="tableRow"><td>';
	print '<div class="tholdLegend" style="--thold-chip-min: calc(' . $chip_min . 'ch + 1.5rem)">';

	foreach ($thold_log_states as $index => $state) {
		print '<div class="tholdLegendItem ' . $state['class'] . '">' . html_escape($state['display_short']) . '</div>';
	}

	print '</div>';
	print '</td></tr>';

	html_end_box(false);
}

/**
 * thold_recent_times - the choices for the Settings > Alerting/Thold "Recent Time" window that
 * decides how long a restored threshold is shown as Recovered.
 *
 * @return array seconds => display label.
 */
function thold_recent_times(): array {
	return [
		600   => __('%d Minutes', 10, 'thold'),
		1200  => __('%d Minutes', 20, 'thold'),
		1800  => __('%d Minutes', 30, 'thold'),
		3600  => __('1 Hour', 'thold'),
		7200  => __('%d Hours', 2, 'thold'),
		14400 => __('%d Hours', 4, 'thold'),
		28800 => __('%d Hours', 8, 'thold'),
	];
}

/**
 * thold_recent_seconds - the configured Recent Time window in seconds, falling back to 30 minutes
 * when the setting is unset or not one of thold_recent_times().
 *
 * @return int
 */
function thold_recent_seconds(): int {
	$seconds = (int) read_config_option('thold_recent_time');

	return array_key_exists($seconds, thold_recent_times()) ? $seconds : 1800;
}

/**
 * thold_refresh_intervals - the auto-refresh choices for the Threshold and Device Status views.
 *
 * @return array seconds => display label; 0 means never.
 */
function thold_refresh_intervals(): array {
	return [
		0   => __('Never', 'thold'),
		30  => __('%d Seconds', 30, 'thold'),
		60  => __('1 Minute', 'thold'),
		120 => __('%d Minutes', 2, 'thold'),
		300 => __('%d Minutes', 5, 'thold'),
		600 => __('%d Minutes', 10, 'thold'),
	];
}

/**
 * thold_filter_search_cells - the labelled Search text input shared by the filter rows. Prints two
 * table cells at the indentation the pages use, so their markup stays as it was when written inline.
 *
 * @param string $label The caption, already translated; printed as given.
 * @param string $id    The input id, which is also the request variable it is filled from.
 * @param int    $size  The input width in characters.
 * @param string $class Optional class attribute value for the input.
 *
 * @return void
 */
function thold_filter_search_cells(string $label, string $id, int $size, string $class = ''): void {
	print "<td>\n\t\t\t\t\t\t<label for='" . $id . "'>" . $label . "</label>\n\t\t\t\t\t</td>\n";
	print "\t\t\t\t\t<td>\n\t\t\t\t\t\t<input type='text'" . ($class !== '' ? " class='" . $class . "'" : '') . " id='" . $id . "' size='" . $size . "' value='" . html_escape_request_var($id) . "'>\n\t\t\t\t\t</td>\n";
}

/**
 * thold_filter_rows_cells - the labelled rows-per-page select shared by the filter rows.
 *
 * @param string $label     The caption, already translated; printed as given.
 * @param bool   $escape    Whether the option captions are HTML escaped. The pages that never
 *                          escaped them keep printing them as they are.
 * @param array  $item_rows The rows-per-page choices, value => caption.
 *
 * @return void
 */
function thold_filter_rows_cells(string $label, bool $escape, array $item_rows): void {
	print "<td>\n\t\t\t\t\t\t<label for='rows'>" . $label . "</label>\n\t\t\t\t\t</td>\n";
	print "\t\t\t\t\t<td>\n\t\t\t\t\t\t<select id='rows'>\n";
	print "\t\t\t\t\t\t\t<option value='-1'" . (get_request_var('rows') == '-1' ? ' selected' : '') . '>' . __('Default', 'thold') . "</option>\n\t\t\t\t\t\t\t";

	if (cacti_sizeof($item_rows)) {
		foreach ($item_rows as $key => $value) {
			print "<option value='" . $key . "'" . (get_request_var('rows') == $key ? ' selected' : '') . '>' . ($escape ? html_escape($value) : $value) . '</option>';
		}
	}

	print "\t\t\t\t\t\t</select>\n\t\t\t\t\t</td>\n";
}

/**
 * thold_filter_site_cells - the labelled Site select of the Threshold and Device Status filter rows.
 *
 * @param string $label The caption, already translated; printed as given.
 *
 * @return void
 */
function thold_filter_site_cells(string $label): void {
	$site_id = get_request_var('site_id');

	print "<td>\n\t\t\t\t\t\t<label for='site_id'>" . $label . "</label>\n\t\t\t\t\t</td>\n";
	print "\t\t\t\t\t<td>\n\t\t\t\t\t\t<select id='site_id'>\n";
	print "\t\t\t\t\t\t\t<option value='-1'" . ($site_id == '-1' ? ' selected' : '') . '>' . __('All', 'thold') . "</option>\n";
	print "\t\t\t\t\t\t\t<option value='0'" . ($site_id == '0' ? ' selected' : '') . '>' . __('None', 'thold') . "</option>\n\t\t\t\t\t\t\t";

	$sites = db_fetch_assoc('SELECT id, name
		FROM sites
		ORDER BY name');

	if (cacti_sizeof($sites)) {
		foreach ($sites as $site) {
			print "<option value='" . $site['id'] . "'" . ($site_id == $site['id'] ? ' selected' : '') . '>' . html_escape($site['name']) . '</option>';
		}
	}

	print "\t\t\t\t\t\t</select>\n\t\t\t\t\t</td>\n";
}

/**
 * thold_filter_state_cells - the labelled Status select of the Threshold list filter rows: the
 * breach and enablement states, then the severities under a By Status group.
 *
 * @param string $label The caption, already translated; printed as given.
 *
 * @return void
 */
function thold_filter_state_cells(string $label): void {
	$state  = get_request_var('state');
	$states = [
		'-1' => __('All', 'thold'),
		'0'  => __('Breached or Triggered', 'thold'),
		'8'  => __('Breached, Triggered or Recovered', 'thold'),
		'1'  => __('Breached', 'thold'),
		'3'  => __('Triggered', 'thold'),
		'2'  => __('Enabled', 'thold'),
		'6'  => __('Disabled', 'thold'),
		'7'  => __('Disabled at Template', 'thold'),
		'5'  => __('Disabled at Threshold', 'thold'),
		'4'  => __('Ack Required', 'thold'),
	];
	$severities = [101 => __('Alert', 'thold'), 102 => __('Baseline Alert', 'thold'), 103 => __('Warning', 'thold'), 104 => __('Notice', 'thold'), 105 => __('Ok', 'thold'), 108 => __('Recovered', 'thold'), 106 => __('Acknowledgment', 'thold'), 107 => __('Disabled', 'thold')];

	print "<td>\n\t\t\t\t\t\t<label for='state'>" . $label . "</label>\n\t\t\t\t\t</td>\n";
	print "\t\t\t\t\t<td>\n\t\t\t\t\t\t<select id='state'>\n";

	foreach ($states as $value => $caption) {
		print "\t\t\t\t\t\t\t<option value='" . $value . "'" . ($state == (string) $value ? ' selected' : '') . '>' . $caption . "</option>\n";
	}

	print "\t\t\t\t\t\t\t<optgroup label='" . html_escape(__('By Status', 'thold')) . "'>\n\t\t\t\t\t\t\t";

	foreach ($severities as $value => $caption) {
		print "\t\t\t\t\t\t\t\t<option value='" . $value . "'" . ($state == $value ? ' selected' : '') . '>' . html_escape($caption) . "</option>\n\t\t\t\t\t\t\t";
	}

	print "\t\t\t\t\t\t\t</optgroup>\n\t\t\t\t\t\t</select>\n\t\t\t\t\t</td>\n";
}

/**
 * thold_filter_refresh_cells - the labelled auto-refresh select of the Threshold and Device Status
 * filter rows.
 *
 * @param string $label The caption, already translated; printed as given.
 *
 * @return void
 */
function thold_filter_refresh_cells(string $label): void {
	print "<td>\n\t\t\t\t\t\t<label for='auto_refresh'>" . $label . "</label>\n\t\t\t\t\t</td>\n";
	print "\t\t\t\t\t<td>\n\t\t\t\t\t\t<select id='auto_refresh'>\n\t\t\t\t\t\t\t";

	foreach (thold_refresh_intervals() as $seconds => $caption) {
		print "<option value='" . $seconds . "'" . (get_request_var('auto_refresh') == $seconds ? ' selected' : '') . '>' . html_escape($caption) . '</option>';
	}

	print "\t\t\t\t\t\t</select>\n\t\t\t\t\t</td>\n";
}

/**
 * thold_auto_refresh_script - JavaScript that reloads a status view through its applyFilter() after
 * the interval chosen in its #auto_refresh select. The timer is page-local rather than Cacti's
 * global refreshMSeconds, so it stops once the form is gone; it waits while rows are selected, a
 * tooltip is open or the form's search text differs from what the page was loaded with, so a
 * reload never discards what the user is doing or applies a half-typed search.
 *
 * @param string $form The id of the filter form that owns the #auto_refresh select.
 *
 * @return string
 */
function thold_auto_refresh_script(string $form): string {
	$selector = json_encode('#' . $form . ' #auto_refresh');
	$search   = json_encode('#' . $form . ' #rfilter');

	return "function tholdScheduleRefresh() {
			if (typeof window.tholdRefreshTimer !== 'undefined') {
				clearTimeout(window.tholdRefreshTimer);
			}

			var seconds = parseInt($($selector).val(), 10);

			if (seconds > 0) {
				window.tholdRefreshTimer = setTimeout(function() {
					if ($($selector).length == 0) {
						return;
					}

					if ($('tr.selected').length || $('div.ui-tooltip').length || $($search).val() !== $($search).prop('defaultValue')) {
						tholdScheduleRefresh();
					} else {
						applyFilter();
					}
				}, seconds * 1000);
			}
		}";
}

/**
 * plugin_thold_duration_convert - converts a stored repeat/alert/time duration code into its
 * poller-interval-relative display label, using the data source's own rrd_step where applicable.
 *
 * @param int|string|null $rra The local_data_id (or, per $field, the referenced id) whose rrd_step to use.
 * @param mixed $data The raw stored duration code to convert.
 * @param string $type Which lookup array to use: 'repeat', 'alert', or 'time'.
 * @param string $field The column name to match $rra against (default 'local_data_id').
 *
 * @global array $config Cacti's global configuration array.
 * @global array $repeatarray Repeat-duration code => display label map (loaded from arrays.php).
 * @global array $alertarray Alert-duration code => display label map (loaded from arrays.php).
 * @global array $timearray Time-duration code => display label map (loaded from arrays.php).
 *
 * @return mixed The display label for the code, or the raw $data when unmapped or $type is
 *   unrecognized, or an empty string when $data is empty.
 */
function plugin_thold_duration_convert(int|string|null $rra, mixed $data, string $type, string $field = 'local_data_id'): mixed {
	global $config, $repeatarray, $alertarray, $timearray;

	// handle a null data value
	if ($data == '') {
		return '';
	}

	$step = db_fetch_cell_prepared("SELECT rrd_step
		FROM data_template_data
		WHERE $field = ?",
		[$rra]);

	include($config['base_path'] . '/plugins/thold/includes/arrays.php');

	switch ($type) {
		case 'repeat':
			return (isset($repeatarray[$data]) ? $repeatarray[$data] : $data);
		case 'alert':
			return (isset($alertarray[$data]) ? $alertarray[$data] : $data);
		case 'time':
			return (isset($timearray[$data]) ? $timearray[$data] : $data);
	}

	return $data;
}

/**
 * thold_baseline_range_label - returns the display label for a baseline threshold's reference
 * time range, expressed in steps of its data source, guarding against a missing or zero step.
 *
 * @param array $timearray Step-count => display label map (loaded from arrays.php).
 * @param int|string|null $range The baseline reference time range in seconds (bl_ref_time_range).
 * @param int|string|null $step The data source's rrd_step in seconds.
 *
 * @return string The matching label, or '-' when the step is not positive or no label matches.
 */
function thold_baseline_range_label(array $timearray, int|string|null $range, int|string|null $step): string {
	$step = intval($step);

	if ($step <= 0) {
		return '-';
	}

	$key = intdiv(intval($range), $step);

	return isset($timearray[$key]) ? (string) $timearray[$key] : '-';
}

/**
 * get_thold_severity - derives a threshold's display severity (normal, alert, warning, notice,
 * ack-required, disabled, or baseline) from its current hi/lo, time-based, or baseline fail
 * counters and trigger settings.
 *
 * @param array &$td The threshold row (thold_type, fail counts/triggers, hi/lo/time bounds,
 *   acknowledgment, enabled flags).
 *
 * @return int One of the THOLD_SEVERITY_* constants.
 */
function get_thold_severity(array &$td): int {
	$severity = THOLD_SEVERITY_NORMAL;

	if (($td['template_enabled'] == 'on' && $td['thold_enabled'] == 'off') || $td['thold_per_enabled'] == '') {
		return THOLD_SEVERITY_DISABLED;
	}

	if (!isset($td['thold_type'])) {
		return THOLD_SEVERITY_NORMAL;
	}

	switch($td['thold_type']) {
		case '0': // Hi/Low
			if ($td['thold_alert'] != 0) {
				if ($td['thold_hi'] != '' || $td['thold_low'] != '') {
					if ($td['thold_fail_count'] >= $td['thold_fail_trigger']) {
						$severity = THOLD_SEVERITY_ALERT;
					} elseif ($td['lastread'] > $td['thold_hi'] && $td['thold_fail_trigger'] == 0) {
						$severity = THOLD_SEVERITY_ALERT;
					} elseif ($td['lastread'] < $td['thold_low'] && $td['thold_fail_trigger'] == 0) {
						$severity = THOLD_SEVERITY_ALERT;
					} elseif ($td['thold_warning_hi'] != '' || $td['thold_warning_low'] != '') {
						if ($td['thold_warning_fail_count'] >= $td['thold_warning_fail_trigger']) {
							$severity = THOLD_SEVERITY_WARNING;
						} elseif ($td['lastread'] > $td['thold_warning_hi'] && $td['thold_warning_fail_trigger'] == 0) {
							$severity = THOLD_SEVERITY_WARNING;
						} elseif ($td['lastread'] < $td['thold_warning_low'] && $td['thold_warning_fail_trigger'] == 0) {
							$severity = THOLD_SEVERITY_WARNING;
						} else {
							$severity = THOLD_SEVERITY_NOTICE;
						}
					} else {
						$severity = THOLD_SEVERITY_NOTICE;
					}
				} elseif ($td['thold_warning_hi'] != '' || $td['thold_warning_low'] != '') {
					if ($td['thold_warning_fail_count'] >= $td['thold_warning_fail_trigger']) {
						$severity = THOLD_SEVERITY_WARNING;
					} elseif ($td['lastread'] > $td['thold_warning_hi'] && $td['thold_warning_fail_trigger'] == 0) {
						$severity = THOLD_SEVERITY_WARNING;
					} elseif ($td['lastread'] < $td['thold_warning_low'] && $td['thold_warning_fail_trigger'] == 0) {
						$severity = THOLD_SEVERITY_WARNING;
					} else {
						$severity = THOLD_SEVERITY_NOTICE;
					}
				}
			} elseif ($td['acknowledgment'] == 'on') {
				$severity = THOLD_SEVERITY_ACKREQ;
			}

			break;
		case '1': // Baseline
			if ($td['bl_alert'] == 1) {
				if ($td['bl_fail_count'] >= $td['bl_fail_trigger']) {
					$severity = THOLD_SEVERITY_BASELINE;
				} else {
					$severity = THOLD_SEVERITY_NOTICE;
				}
			} elseif ($td['bl_alert'] == 2) {
				if ($td['bl_fail_count'] >= $td['bl_fail_trigger']) {
					$severity = THOLD_SEVERITY_BASELINE;
				} else {
					$severity = THOLD_SEVERITY_NOTICE;
				}
			} elseif ($td['acknowledgment'] == 'on') {
				$severity = THOLD_SEVERITY_ACKREQ;
			}

			break;
		case '2': // Time Based
			if ($td['thold_alert'] != 0) {
				if ($td['time_hi'] != '' || $td['time_low'] != '') {
					if ($td['thold_fail_count'] >= $td['time_fail_trigger']) {
						$severity = THOLD_SEVERITY_ALERT;
					} elseif ($td['lastread'] > $td['time_hi'] && $td['time_fail_trigger'] == 0) {
						$severity = THOLD_SEVERITY_ALERT;
					} elseif ($td['lastread'] < $td['time_low'] && $td['time_fail_trigger'] == 0) {
						$severity = THOLD_SEVERITY_ALERT;
					} elseif ($td['time_warning_hi'] != '' || $td['time_warning_low']) {
						if ($td['thold_warning_fail_count'] >= $td['time_warning_fail_trigger']) {
							$severity = THOLD_SEVERITY_WARNING;
						} elseif ($td['lastread'] > $td['time_warning_hi'] && $td['time_warning_fail_trigger'] == 0) {
							$severity = THOLD_SEVERITY_WARNING;
						} elseif ($td['lastread'] < $td['time_warning_low'] && $td['time_warning_fail_trigger'] == 0) {
							$severity = THOLD_SEVERITY_WARNING;
						} else {
							$severity = THOLD_SEVERITY_NOTICE;
						}
					} else {
						$severity = THOLD_SEVERITY_NOTICE;
					}
				} elseif ($td['time_warning_hi'] != '' || $td['time_warning_low']) {
					if ($td['thold_warning_fail_count'] >= $td['time_warning_fail_trigger']) {
						$severity = THOLD_SEVERITY_WARNING;
					} elseif ($td['lastread'] > $td['time_warning_hi'] && $td['time_warning_fail_trigger'] == 0) {
						$severity = THOLD_SEVERITY_WARNING;
					} elseif ($td['lastread'] < $td['time_warning_low'] && $td['time_warning_fail_trigger'] == 0) {
						$severity = THOLD_SEVERITY_WARNING;
					} else {
						$severity = THOLD_SEVERITY_NOTICE;
					}
				}
			} elseif ($td['acknowledgment'] == 'on') {
				$severity = THOLD_SEVERITY_ACKREQ;
			}

			break;
		default:
			break;
	}

	return $severity;
}

/**
 * thold_format_number - formats a numeric value with locale-aware thousands separators and an
 * optional SI/binary magnitude suffix (m/u/n/p for sub-unit values, K/M/G/T/etc. for large ones)
 * or a fixed units suffix.
 *
 * @param mixed $value The numeric value to format.
 * @param int|string|null $digits The number of decimal digits to display.
 * @param int|float|string|false|null $baseu The magnitude base to scale by (1024 for binary, otherwise decimal/1000).
 * @param bool|string $show_suffix Whether to append the binary 'i' suffix (e.g. 'Ki') when $baseu is 1024.
 * @param bool $show_units Whether to auto-scale and append a magnitude suffix at all.
 * @param string|false|null $units_suffix A fixed unit suffix to append instead of auto-scaling.
 *
 * @return string The formatted value, or '-' when $value isn't numeric.
 */
function thold_format_number(mixed $value, int|string|null $digits = 2, int|float|string|false|null $baseu = 1024, bool|string $show_suffix = true, bool $show_units = false, string|false|null $units_suffix = ''): string {
	$units  = '';
	$suffix = '';

	// Only a scaled value has a binary prefix to mark, so 'i' rides on the prefix rather than the number.
	$binary = ($baseu == 1024 && $show_suffix) ? 'i' : '';

	if (!is_numeric($value)) {
		return '-';
	}

	if (empty($baseu)) {
		$baseu = 1000;
	}

	if ($value == '0') {
		return '0';
	}

	if (!$show_units && $units_suffix == '') {
		return number_format_i18n($value, $digits, $baseu);
	}

	if ($units_suffix != '') {
		$suffix = " $units_suffix";
		$binary = '';
	}

	if (abs($value) < 1) {
		$units = ' m' . $binary;
		$value *= $baseu;

		if (abs($value) < 1) {
			$units = ' &#181;' . $binary;
			$value *= $baseu;
		} else {
			return number_format_i18n($value, $digits, $baseu) . $units . $suffix;
		}

		if (abs($value) < 1) {
			$units = ' n' . $binary;
			$value *= $baseu;
		} else {
			return number_format_i18n($value, $digits, $baseu) . $units . $suffix;
		}

		if (abs($value) < 1) {
			$units = ' p' . $binary;
			$value *= $baseu;
		} else {
			return number_format_i18n($value, $digits, $baseu) . $units . $suffix;
		}
	} else {
		if (abs($value) >= $baseu) {
			$units  = ' K' . $binary;
			$value /= $baseu;
		} else {
			return number_format_i18n($value, $digits, $baseu) . $units . $suffix;
		}

		if (abs($value) >= $baseu) {
			$units  = ' M' . $binary;
			$value /= $baseu;
		} else {
			return number_format_i18n($value, $digits, $baseu) . $units . $suffix;
		}

		if (abs($value) >= $baseu) {
			$units  = ' G' . $binary;
			$value /= $baseu;
		} else {
			return number_format_i18n($value, $digits, $baseu) . $units . $suffix;
		}

		if (abs($value) >= $baseu) {
			$units  = ' T' . $binary;
			$value /= $baseu;
		} else {
			return number_format_i18n($value, $digits, $baseu) . $units . $suffix;
		}

		if (abs($value) >= $baseu) {
			$units  = ' P' . $binary;
			$value /= $baseu;
		} else {
			return number_format_i18n($value, $digits, $baseu) . $units . $suffix;
		}
	}

	return number_format_i18n($value, $digits, $baseu) . $units . $suffix;
}

/**
 * SI suffixes thold accepts on a threshold bound, smallest first.
 *
 * thold_display_to_raw() and thold_raw_to_display() are inverses of each
 * other, so they read the same table rather than each carrying their own
 * copy. They previously disagreed: 'p' scaled by 1e-9 on the way in while
 * 1e-12 rendered as 'f' on the way out, so a bound was divided by a thousand
 * every time its form was opened and saved.
 *
 * @return array<string, float> Suffix to the factor it multiplies by.
 */
function thold_unit_suffixes(): array {
	static $suffixes = [
		'y' => 1e-24,
		'z' => 1e-21,
		'a' => 1e-18,
		'f' => 1e-15,
		'p' => 1e-12,
		'n' => 1e-9,
		'u' => 1e-6,
		'm' => 1e-3,
		'K' => 1e3,
		'M' => 1e6,
		'G' => 1e9,
		'T' => 1e12,
		'P' => 1e15,
		'E' => 1e18,
		'Z' => 1e21,
		'Y' => 1e24,
	];

	return $suffixes;
}

/**
 * thold_display_to_raw - converts a displayed number with an optional SI-style unit suffix (e.g.
 * '100M') into its raw numeric value (e.g. 100000000), per thold_unit_suffixes()'s scale table.
 *
 * @param string $number The displayed value, optionally suffixed with a unit letter.
 * @param string $field_name The form field name, used to remember the raw entry and flag errors.
 *
 * @return string|float|false The raw numeric value, or false (raising a validation message) when
 *   the suffix is unrecognized.
 */
function thold_display_to_raw(string $number, string $field_name): string|float|false {
	$number = trim($number);

	$_SESSION['sess_field_values'][$field_name] = $number;

	$suffix = substr($number, -1);

	// if the number is numeric just return
	if (is_numeric($suffix)) {
		return $number;
	}

	$number   = trim(substr($number, 0, -1));
	$suffixes = thold_unit_suffixes();

	if (!is_numeric($number) || !isset($suffixes[$suffix])) {
		$_SESSION['sess_error_fields'][$field_name] = $field_name;
		raise_message(3);

		return false;
	}

	return $number * $suffixes[$suffix];
}

/**
 * thold_raw_to_display - converts a raw numeric value into a displayed number with the largest SI
 * suffix (per thold_unit_suffixes()'s scale table) that keeps its scaled magnitude at least one;
 * the inverse of thold_display_to_raw().
 *
 * @param int|float|string|null $number The raw numeric value to convert.
 *
 * @return string|false The scaled, suffixed display string, or false when $number isn't numeric.
 */
function thold_raw_to_display(int|float|string|null $number): string|false {
	if ($number != '') {
		$number = trim($number);
	}

	if (!is_numeric($number)) {
		return false;
	}

	if ($number == 0) {
		return trim($number);
	}

	$multiplier = $number > 0 ? 1 : -1;
	$number     = abs((float) $number);

	// The largest scale that still leaves a value of one or more, where the
	// empty suffix stands for a scale of one. Factors ascend, so the ratio
	// falls monotonically and the last match is the one wanted.
	$scales = thold_unit_suffixes();
	$scales[''] = 1.0;
	asort($scales, SORT_NUMERIC);

	$suffix = '';
	$factor = 1.0;

	foreach ($scales as $candidate => $candidate_factor) {
		if ($number / $candidate_factor >= 1) {
			$suffix = $candidate;
			$factor = $candidate_factor;
		}
	}

	return trim((($number / $factor) * $multiplier) . $suffix);
}

/**
 * thold_raise_message - raises a Cacti UI message and also records it (with a call stack) to the
 * Cacti log at debug verbosity, under a uniquely-numbered message id per request.
 *
 * @param string $message The message text to display/log.
 * @param int $level The message severity (one of the MESSAGE_LEVEL_* constants).
 *
 * @return void
 */
function thold_raise_message(string $message, int $level = MESSAGE_LEVEL_NONE): void {
	static $thold_message_count = 0;
	$message_id                 = 'thold_message_' . $thold_message_count;

	cacti_log("raise_message($message_id, $message, $level);" . cacti_debug_backtrace('', false, false), false, 'THOLD', POLLER_VERBOSITY_DEBUG);

	raise_message($message_id, $message, $level);
	$thold_message_count++;
}

/**
 * Raise a Cacti UI message whose text is trusted HTML.
 *
 * Cacti 1.3 escapes everything given to raise_message() and takes markup
 * through raise_message_html(); Cacti 1.2 has only raise_message(), which
 * prints the text as is. Either way the caller must escape every dynamic
 * value in $html.
 *
 * @param string $message_id The message id.
 * @param string $html       The message markup, with every dynamic value escaped.
 * @param int    $level      The message severity (one of the MESSAGE_LEVEL_* constants).
 *
 * @return void
 */
function thold_raise_message_html(string $message_id, string $html, int $level = MESSAGE_LEVEL_NONE): void {
	$raise = function_exists('raise_message_html') ? 'raise_message_html' : 'raise_message';

	$raise($message_id, $html, $level);
}

/**
 * Substitute one tag, rendering an absent value as an empty string.
 *
 * Only null and false count as absent. Zero is a legitimate reading, and
 * blanking it produced alert bodies reading "Current value is " for exactly
 * the case an operator most needs to see.
 *
 * @param string      $search  Tag to replace.
 * @param mixed       $replace Value to substitute.
 * @param string|null $subject Text containing the tag.
 */
function thold_str_replace(string $search, mixed $replace, ?string $subject): string {
	return str_replace($search, $replace ?? '', $subject ?? '');
}

/**
 * Build the Ack History tooltip table from a threshold's acknowledgement log rows.
 *
 * The operator comment is free text stored as typed, and the tooltip renders
 * the table as HTML, so the comment is escaped here.
 *
 * @param array<int, array<string, mixed>> $acks plugin_thold_log rows with description and time.
 *
 * @return string The table markup.
 */
function thold_ack_history_table(array $acks): string {
	$table = '<table class="cactiTable">
		<tr class="tableHeader">
			<th>' . __('Acknowledgement Message', 'thold') . '</th>
			<th>' . __('Date', 'thold') . '</th>
		</tr>';

	foreach ($acks as $a) {
		$parts = explode('Additional Comments:', $a['description']);

		if (isset($parts[1])) {
			$comment = trim($parts[1], '" ');
		} else {
			$comment = __('Comment Not Found', 'thold');
		}

		$table .= '<tr>
			<td>' . html_escape($comment) . '</td>
			<td>' . date('Y-m-d H:i:s', $a['time']) . '</td>
		</tr>';
	}

	return $table;
}

function thold_graph_timespan_form_field(array $graph_timespans, int|string|null $value): array {
	return [
		'friendly_name' => __('Graph Timespan'),
		'method'        => 'drop_array',
		'default'       => GT_LAST_DAY,
		'description'   => __('The Graph End time will be set at the time of triggering.  The Graph Start time will be the End Time minus the Graph Timespan.', 'thold'),
		'array'         => $graph_timespans,
		'value'         => $value,
	];
}

function thold_acknowledgment_form_field(string $acknowledgment): array {
	return [
		'friendly_name' => __('Acknowledgment Options', 'thold'),
		'description'   => __('There are three Acknowledgment levels that control how you must respond to a Threshold breach condition.  They are:<br><br><ul><li><i>None Required</i> - When you select this option, no Acknowledgment is required for a Threshold breach.</li><li><i>Suspendable Notification</i> - With this option, once you Acknowledge or Suspend Notifications on the Threshold, you will no longer receive notifications while it is breached.  You may subsequently, Resume Notifications while its breached.</li><li><i>Persistent Acknowledgment</i> - With this option, even after the Threshold has returned to normal, you must Acknowledge the Threshold and provide an optional Operator Message.</li></ul>', 'thold'),
		'method'        => 'radio',
		'value'         => $acknowledgment,
		'default'       => 'none',
		'items'         => [
			0 => [
				'radio_value'   => 'none',
				'radio_caption' => __('None Required', 'thold'),
			],
			1 => [
				'radio_value'   => 'reset_ack',
				'radio_caption' => __('Suspendable Notification', 'thold'),
			],
			2 => [
				'radio_value'   => 'persist_ack',
				'radio_caption' => __('Persistent Acknowledgment', 'thold'),
			],
		],
	];
}

function thold_cdef_form_field(array $thold_data): array {
	return [
		'friendly_name' => __('Threshold CDEF', 'thold'),
		'method'        => 'drop_array',
		'default'       => 'NULL',
		'description'   => __('Apply this CDEF before returning the data.', 'thold'),
		'value'         => isset($thold_data['cdef']) ? $thold_data['cdef'] : 0,
		'array'         => thold_cdef_select_usable_names(),
	];
}

/**
 * Render the baseline limits, trigger count and reference window in threshold lists.
 *
 * @param array $thold_data Threshold row.
 * @param int|string|null $decimals Decimal places.
 * @param int|float|string|false|null $baseu Number formatting base.
 * @param bool|string $suffix Whether to show the magnitude suffix.
 * @param bool $show_units Whether to display the configured units.
 * @param string|false|null $units_suffix Configured units.
 * @param array $timearray Baseline reference windows.
 *
 * @return void
 */
function thold_baseline_list_cells(array $thold_data, int|string|null $decimals, int|float|string|false|null $baseu, bool|string $suffix, bool $show_units, string|false|null $units_suffix, array $timearray): void {
	$hi      = thold_format_number($thold_data['thold_hi'], $decimals, $baseu, $suffix, $show_units, $units_suffix);
	$hi_var  = thold_format_baseline_deviation($thold_data['bl_pct_up'], $thold_data['bl_type'], $decimals, $baseu, $suffix, $show_units, $units_suffix);
	$low     = thold_format_number($thold_data['thold_low'], $decimals, $baseu, $suffix, $show_units, $units_suffix);
	$low_var = thold_format_baseline_deviation($thold_data['bl_pct_down'], $thold_data['bl_type'], $decimals, $baseu, $suffix, $show_units, $units_suffix);

	form_selectable_cell($hi != '' ? $hi . ' [ ' . $hi_var . ' ]' : '-', $thold_data['id'], '', 'right');
	form_selectable_cell($low != '' ? $low . ' [ ' . $low_var . ' ]' : '-', $thold_data['id'], '', 'right');

	form_selectable_cell('<i>' . plugin_thold_duration_convert($thold_data['local_data_id'], $thold_data['bl_fail_trigger'], 'alert') . '</i>', $thold_data['id'], '', 'right');
	form_selectable_cell(thold_baseline_range_label($timearray, $thold_data['bl_ref_time_range'], $thold_data['rrd_step']), $thold_data['id'], '', 'right');
}

/**
 * Format a baseline deviation for display.
 *
 * A percentage deviation is a plain number followed by '%': the data source's
 * units and magnitude prefixes describe the measured value, not the deviation.
 * An absolute deviation is in the data source's units, so it is formatted like
 * the limits.
 *
 * @param mixed $value The configured deviation.
 * @param int|string $type The configured baseline type.
 * @param int|string|null $decimals Decimal places.
 * @param int|float|string|false|null $baseu Number formatting base.
 * @param bool|string $suffix Whether to show the magnitude suffix.
 * @param bool $show_units Whether to display the configured units.
 * @param string|false|null $units_suffix Configured units.
 *
 * @return string The formatted deviation, or '-' when it is not numeric.
 */
function thold_format_baseline_deviation(mixed $value, int|string $type, int|string|null $decimals, int|float|string|false|null $baseu, bool|string $suffix, bool $show_units, string|false|null $units_suffix): string {
	if (!thold_baseline_uses_percent($type)) {
		return thold_format_number($value, $decimals, $baseu, $suffix, $show_units, $units_suffix);
	}

	$number = thold_format_number($value, $decimals, $baseu, false, false, '');

	return $number === '-' ? $number : $number . ' %';
}

/**
 * Build the baseline deviation fields shared by thresholds and templates.
 *
 * @param array $thold_data Threshold or template values.
 * @param mixed $default Default deviation for a new field.
 *
 * @return array
 */
function thold_baseline_deviation_fields(array $thold_data, mixed $default): array {
	$field = ['method' => 'textbox', 'max_length' => 12, 'size' => 15];

	return [
		'bl_pct_up' => $field + [
			'friendly_name' => __('Deviation UP', 'thold'),
			'description'   => __('Allowed deviation above the baseline. Leave blank to skip the upper bound check. Use an absolute value or a percentage according to the baseline type.', 'thold'),
			'value'         => $thold_data['bl_pct_up'] ?? $default
		],
		'bl_pct_down' => $field + [
			'friendly_name' => __('Deviation DOWN', 'thold'),
			'description'   => __('Allowed deviation below the baseline. Leave blank to skip the lower bound check. Use an absolute value or a percentage according to the baseline type.', 'thold'),
			'value'         => $thold_data['bl_pct_down'] ?? $default
		]
	];
}
