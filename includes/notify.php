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
 * Building and sending alert, warning and restoral notifications (mail, command, SNMP).
 * Loaded by includes/functions.php; include that file rather than this one.
 */

/**
 * thold_update_contacts - synchronizes the plugin_thold_contacts email entries from user_auth,
 * inserting/updating one contact row per user with an email address and removing contacts for
 * users that no longer exist or no longer have an email address.
 *
 * @return void
 */
function thold_update_contacts(): void {
	$users = db_fetch_assoc("SELECT id, 'email' AS type, email_address
		FROM user_auth
		WHERE email_address != ''");

	if (cacti_sizeof($users)) {
		foreach ($users as $u) {
			$cid = db_fetch_cell_prepared('SELECT id
				FROM plugin_thold_contacts
				WHERE type="email"
				AND user_id = ?',
				[$u['id']]);

			if ($cid) {
				db_execute_prepared('REPLACE INTO plugin_thold_contacts
					(id, user_id, type, data)
					VALUES (?, ?, "email", ?)',
					[$cid, $u['id'], $u['email_address']]);
			} else {
				db_execute_prepared('REPLACE INTO plugin_thold_contacts
					(user_id, type, data)
					VALUES (?, "email", ?)',
					[$u['id'], $u['email_address']]);
			}
		}
	}

	// cleanup old accounts
	db_execute('DELETE ptc
		FROM plugin_thold_contacts AS ptc
		LEFT JOIN user_auth AS ua
		ON ptc.user_id = ua.id
		WHERE ua.email_address = ""
		OR ua.id IS NULL');
}

/**
 * thold_get_thold_notification_format_file - resolves the notification format file to use for a
 * threshold, preferring the notification list's own format file over the threshold's own.
 *
 * @param int|string      $thold_id    The threshold id to look up a fallback format file for.
 * @param int|string|null $notify_list The notification list id to prefer a format file from, if set.
 *
 * @return string The resolved format file name, or an empty string when neither is set.
 */
function thold_get_thold_notification_format_file(int|string $thold_id, int|string|null $notify_list): string {
	$thold_format_file = db_fetch_cell_prepared('SELECT format_file
		FROM thold_data
		WHERE id = ?',
		[$thold_id]);

	$notify_format_file = '';

	if ($notify_list > 0) {
		$notify_format_file = db_fetch_cell_prepared('SELECT format_file
			FROM plugin_notification_lists
			WHERE id = ?',
			[$notify_list]);
	}

	if ($notify_format_file != '') {
		return $notify_format_file;
	}

	if ($thold_format_file != '') {
		return $thold_format_file;
	} else {
		return '';
	}
}

/**
 * thold_get_device_notification_format_file - resolves the notification format file to use for a
 * device-status event, preferring the notification list's own format file.
 *
 * @param int|string      $host_id     Unused directly (reserved for a future per-device format file); kept for
 *                                     call-site symmetry with thold_get_thold_notification_format_file().
 * @param int|string|null $notify_list The notification list id to look up a format file from, if set.
 *
 * @return string The resolved format file name, or an empty string when none is set.
 */
function thold_get_device_notification_format_file(int|string $host_id, int|string|null $notify_list): string {
	$device_format_file = '';
	$notify_format_file = '';

	if ($notify_list > 0) {
		$notify_format_file = db_fetch_cell_prepared('SELECT format_file
			FROM plugin_notification_lists
			WHERE id = ?',
			[$notify_list]);
	}

	if ($notify_format_file != '') {
		return $notify_format_file;
	}

	if ($device_format_file != '') {
		return $device_format_file;
	} else {
		return '';
	}
}

/**
 * get_email_subject - composes the alert/warning/restoral notification subject line for a
 * threshold, either from its built-in default wording or from its configured per-phase custom
 * subject template (with `<PHASE>`/`<THRESHOLDVALUE>`/`<CURRENTVALUE>`/etc. tokens substituted).
 *
 * @param string $phase       The notification phase: 'ALERT', 'WARNING', 'ALERT > WARNING', or 'NORMAL'.
 * @param bool   $trigger     Whether this is a repeat/re-alert ('TRIGGER' wording) rather than the
 *                            initial transition.
 * @param mixed  $lastread    The threshold's current sample value.
 * @param bool   $ra          Whether the threshold is still in a breached state (re-alert) rather than newly
 *                            transitioning.
 * @param bool   $breach_up   Whether the breach is above (true) or below (false) the bound.
 * @param array  &$thold_data The threshold row being notified about.
 *
 * @return string The composed subject line.
 */
function get_email_subject(string $phase, bool $trigger, mixed $lastread, bool $ra, bool $breach_up, array &$thold_data): string {
	$peralert = read_config_option('thold_enable_per_thold_body');

	// setup base units
	$baseu = db_fetch_cell_prepared('SELECT base_value
		FROM graph_templates_graph
		WHERE local_graph_id = ?',
		[$thold_data['local_graph_id']]);

	if ($thold_data['data_type'] == 2) {
		$suffix = false;
	} else {
		$suffix = true;
	}

	$show_datasource = thold_datasource_required(thold_get_cached_name($thold_data), $thold_data['data_source_name']);
	$show_units      = ($thold_data['show_units'] ? true : false);
	$units_suffix    = $thold_data['units_suffix'];
	$decimals        = $thold_data['decimals'] >= 0 ? $thold_data['decimals'] : 2;

	$hostname = db_fetch_cell_prepared('SELECT hostname
		FROM host
		WHERE id = ?',
		[$thold_data['host_id']]);

	$site = db_fetch_cell_prepared('SELECT s.name
		FROM sites AS s
		JOIN host AS h ON h.site_id = s.id
		WHERE h.id = ?',
		[$thold_data['host_id']]);

	if (!$site) {
		$site = __('Default', 'thold');
	}

	switch($thold_data['thold_type']) {
		case '0': // High Low
			if ($phase == 'ALERT') {
				if ($breach_up) {
					$value = $thold_data['thold_hi'];
				} else {
					$value = $thold_data['thold_low'];
				}
			} elseif ($phase == 'WARNING') {
				if ($breach_up) {
					$value = $thold_data['thold_warning_hi'];
				} else {
					$value = $thold_data['thold_warning_low'];
				}
			} elseif ($phase == 'ALERT > WARNING') {
				if ($breach_up) {
					$value = $thold_data['thold_warning_hi'];
				} else {
					$value = $thold_data['thold_warning_low'];
				}
			}

			break;
		case '1': // Baseline
			if ($breach_up) {
				$value = $thold_data['thold_hi'];
			} else {
				$value = $thold_data['thold_low'];
			}

			break;
		case '2': // Time Based
			if ($phase == 'ALERT') {
				if ($breach_up) {
					$value = $thold_data['time_hi'];
				} else {
					$value = $thold_data['time_low'];
				}
			} elseif ($phase == 'WARNING') {
				if ($breach_up) {
					$value = $thold_data['time_warning_hi'];
				} else {
					$value = $thold_data['time_warning_low'];
				}
			} elseif ($phase == 'ALERT > WARNING') {
				if ($breach_up) {
					$value = $thold_data['time_warning_hi'];
				} else {
					$value = $thold_data['time_warning_low'];
				}
			}

			break;
	}

	if (!isset($value)) {
		$value = $thold_data['lastread'];
	}

	if ($phase == 'NORMAL') {
		if ($thold_data['email_subject_restoral'] == '' || $peralert == '') {
			return 'NORMAL: ' . thold_get_cached_name($thold_data) .
				($show_datasource ? ' [' . $thold_data['data_source_name'] . ']' : '') .
				' restored to Normal Threshold with value ' .
				thold_format_number($thold_data['lastread'], $decimals, $baseu, $suffix, $show_units, $units_suffix);
		} else {
			$find = [
				'<PHASE>',
				'<THOLDVALUE>',
				'<THRESHOLDVALUE>',
				'<CURRENTVALUE>',
				'<THRESHOLDNAME>',
				'<DSNAME>',
				'<HOSTNAME>',
				'<BREACHUP>',
				'<REALERT>',
				'<LOCATION>',
				'<SITE>'
			];

			$replace = [
				$phase,
				$value,
				$value,
				$lastread,
				thold_get_cached_name($thold_data),
				$thold_data['data_source_name'],
				$hostname,
				($breach_up ? 'above' : 'below'),
				($ra ? 'is still' : 'went'),
				$thold_data['location'],
				$site
			];

			return str_replace($find, $replace, $thold_data['email_subject_restoral']);
		}
	} elseif ($phase == 'WARNING' || $phase == 'ALERT > WARNING') {
		if ($trigger) {
			$phase = 'TRIGGER';
		}

		if ($thold_data['email_subject_warn'] == '' || $peralert == '') {
			if ($phase == 'ALERT > WARNING') {
				return $phase . ': ' . thold_get_cached_name($thold_data) .
					($show_datasource ? ' [' . $thold_data['data_source_name'] . ']' : '') .
					' changed to Warning Threshold with value ' .
					thold_format_number($thold_data['lastread'], $decimals, $baseu, $suffix, $show_units, $units_suffix);
			} else {
				return $phase . ': ' . thold_get_cached_name($thold_data) .
					($show_datasource ? ' [' . $thold_data['data_source_name'] . ']' : '') . ' ' .
					($ra ? 'is still' : 'went') . ' ' .
					($breach_up ? 'above' : 'below') .
					($thold_data['thold_type'] == 1 ? ' Baseline Threshold of ' : ' Threshold of ') .
					thold_format_number($value, $decimals, $baseu, $suffix, $show_units, $units_suffix) . ' with ' .
					thold_format_number($lastread, $decimals, $baseu, $suffix, $show_units, $units_suffix);
			}
		} else {
			$find = [
				'<PHASE>',
				'<THRESHOLDVALUE>',
				'<CURRENTVALUE>',
				'<THRESHOLDNAME>',
				'<DSNAME>',
				'<HOSTNAME>',
				'<BREACHUP>',
				'<REALERT>',
				'<LOCATION>',
				'<SITE>'
			];

			$replace = [
				$phase,
				$value,
				$lastread,
				thold_get_cached_name($thold_data),
				$thold_data['data_source_name'],
				$hostname,
				($breach_up ? 'above' : 'below'),
				($ra ? 'is still' : 'went'),
				$thold_data['location'],
				$site
			];

			return str_replace($find, $replace, $thold_data['email_subject_warn']);
		}
	} else {
		if ($trigger) {
			$phase = 'TRIGGER';
		}

		if ($thold_data['email_subject'] == '' || $peralert == '') {
			return $phase . ': ' . thold_get_cached_name($thold_data) .
				($show_datasource ? ' [' . $thold_data['data_source_name'] . ']' : '') . ' ' .
				($ra ? 'is still' : 'went') . ' ' .
				($breach_up ? 'above' : 'below') .
				($thold_data['thold_type'] == 1 ? ' Baseline Threshold of ' : ' Threshold of ') .
				thold_format_number($value, $decimals, $baseu, $suffix, $show_units, $units_suffix) . ' with ' .
				thold_format_number($lastread, $decimals, $baseu, $suffix, $show_units, $units_suffix);
		} else {
			$find = [
				'<PHASE>',
				'<THRESHOLDVALUE>',
				'<CURRENTVALUE>',
				'<THRESHOLDNAME>',
				'<DSNAME>',
				'<HOSTNAME>',
				'<BREACHUP>',
				'<REALERT>',
				'<LOCATION>',
				'<SITE>'
			];

			$replace = [
				$phase,
				$value,
				$lastread,
				thold_get_cached_name($thold_data),
				$thold_data['data_source_name'],
				$hostname,
				($breach_up ? 'above' : 'below'),
				($ra ? 'is still' : 'went'),
				$thold_data['location'],
				$site
			];

			return str_replace($find, $replace, $thold_data['email_subject']);
		}
	}
}

/**
 * get_thold_snmp_data - assembles the CACTI-THOLD-MIB varbind data (with `<TAG>` tokens in the
 * event description expanded) used to send an SNMP trap for a threshold event.
 *
 * @param string $data_source_name The data source name the event pertains to.
 * @param array  $thold            The threshold row the event is for.
 * @param array  $h                The device row the threshold belongs to.
 * @param mixed  $currentval       The threshold's current sample value.
 *
 * @global array $thold_types Threshold-type code => display label map, used to validate the
 *   threshold's configured type.
 *
 * @return array The assembled varbind name => value map for thold_snmptrap().
 */
function get_thold_snmp_data(string $data_source_name, array $thold, array $h, mixed $currentval): array {
	global $thold_types;

	// Do some replacement of variables
	$thold_snmp_data = [
		'eventDateRFC822'			       => date(DATE_RFC822),
		'eventClass'				           => 3,						// default - see CACTI-THOLD-MIB
		'eventSeverity'				        => 3,						// default - see CACTI-THOLD-MIB
		'eventCategory'				        => ($thold['snmp_event_category'] ? $thold['snmp_event_category'] : ''),
		'eventSource'				          => $thold['name_cache'],
		'eventDescription'			      => '',						// default - see CACTI-THOLD-MIB
		'eventDevice'				          => $h['hostname'],
		'eventDataSource'			       => $data_source_name,
		'eventCurrentValue'			     => $currentval,
		'eventHigh'					           => ($thold['thold_type'] == 0 ? $thold['thold_hi'] : ($thold['thold_type'] == 2 ? $thold['time_hi'] : '')),
		'eventLow'					            => ($thold['thold_type'] == 0 ? $thold['thold_low'] : ($thold['thold_type'] == 2 ? $thold['time_low'] : '')),
		'eventNotificationType'		  => 5,						// default - see CACTI-THOLD-MIB
		'eventStatus'				          => 3,						// default - see CACTI-THOLD-MIB
		'eventRealertStatus'		     => 1,						// default - see CACTI-THOLD-MIB
		'eventFailDuration'			     => 0,						// default - see CACTI-THOLD-MIB
		'eventFailCount'			        => 0,						// default - see CACTI-THOLD-MIB
		'eventFailDurationTrigger'	=> 0,						// default - see CACTI-THOLD-MIB
		'eventFailCountTrigger'		  => 0,						// default - see CACTI-THOLD-MIB
	];

	if (isset($thold_types[$thold['thold_type']])) {
		$thold_snmp_data['eventThresholdType'] = $thold['thold_type'];
	} else {
		$thold_snmp_data['eventThresholdType'] = 1;
	}

	// substitute snmp query data
	$snmp_event_description = thold_expand_string($thold, $thold['snmp_event_description']);

	$snmp_event_description              = thold_str_replace('<THRESHOLDNAME>', $thold_snmp_data['eventSource'], $snmp_event_description);
	$snmp_event_description              = thold_str_replace('<HOSTNAME>', $thold_snmp_data['eventDevice'], $snmp_event_description);
	$snmp_event_description              = thold_str_replace('<TEMPLATE_ID>', ($thold['thold_template_id'] ? $thold['thold_template_id'] : 'none'), $snmp_event_description);
	$snmp_event_description              = thold_str_replace('<TEMPLATE_NAME>', (isset($thold['name_cache']) ? $thold['name_cache'] : 'none'), $snmp_event_description);
	$snmp_event_description              = thold_str_replace('<THR_TYPE>', $thold_snmp_data['eventThresholdType'], $snmp_event_description);
	$snmp_event_description              = thold_str_replace('<DS_NAME>', $thold_snmp_data['eventDataSource'], $snmp_event_description);
	$snmp_event_description              = thold_str_replace('<HI>', $thold_snmp_data['eventHigh'], $snmp_event_description);
	$snmp_event_description              = thold_str_replace('<LOW>', $thold_snmp_data['eventLow'], $snmp_event_description);
	$snmp_event_description              = thold_str_replace('<EVENT_CATEGORY>', $thold_snmp_data['eventCategory'], $snmp_event_description);
	$thold_snmp_data['eventDescription'] = $snmp_event_description;

	return $thold_snmp_data;
}

/**
 * thold_expand_string - resolves a threshold's data-source/graph/host/query/custom-data tokens
 * (`|graph_title|`, `|data_source_name|`, `|data_source_description|`, `|host_*|`, `|query_*|`,
 * `|custom_*|`) in a string, falling back to the threshold template's or the default suggested
 * name when given an empty string.
 *
 * @param array                     $thold_data The threshold row providing the substitution context.
 * @param string|false|null         $string     The raw string containing tokens to resolve (a failed
 *                                              name lookup may pass false, which is treated like an empty string).
 * @param bool                      $shell      When true, the text is a command: substituted values are deferred via
 *                                              thold_defer_placeholder() until every substitution phase has run.
 * @param array<string, mixed>|null &$deferred  Shared placeholder => value map; pass null to have
 *                                              this call resolve its own placeholders before returning.
 *
 * @param-out array<string, mixed> $deferred
 *
 * @global array $config Cacti's global configuration array.
 *
 * @return string The string with all resolvable tokens substituted.
 */
function thold_expand_string(array $thold_data, string|false|null $string, bool $shell = false, ?array &$deferred = null): string {
	global $config;

	include_once($config['library_path'] . '/variables.php');

	$defer_internally = $deferred === null;

	if ($defer_internally) {
		$deferred = [];
	}

	// Values substituted below (data source names/descriptions, graph
	// titles, and host/data-query fields sourced from the polled device
	// itself) are not admin-controlled, so in $shell mode they must stay
	// data, same as thold_replace_threshold_tags()'s $q(). The value is
	// deferred behind an opaque placeholder rather than inserted
	// immediately: TholdCommand decides how it reaches the command, and a
	// later phase's token scan can never mistake it for real token syntax.
	$q = function (mixed $value) use ($shell, &$deferred): mixed {
		if (!$shell) {
			return $value;
		}

		$placeholder             = thold_defer_placeholder();
		$deferred[$placeholder]  = (string) $value;

		return $placeholder;
	};

	$str = $string;

	// Handle the blank string case
	if ($str == '') {
		if (isset($thold_data['thold_template_id']) && $thold_data['thold_template_id'] > 0) {
			$str = db_fetch_cell_prepared('SELECT suggested_name
				FROM thold_template
				WHERE id = ?',
				[$thold_data['thold_template_id']]);

			if ($str == '') {
				$str = '|data_source_description| [|data_source_name|]';
			}
		} elseif (isset($thold_data['data_source_name']) && strlen($thold_data['data_source_name']) > 0) {
			$str = thold_get_default_suggested_name(['data_source_name' => $thold_data['data_source_name']], 0);
		}
	}

	// Do core replacements
	if (cacti_sizeof($thold_data) && isset($thold_data['local_graph_id']) && isset($thold_data['local_data_id'])) {
		$lg = db_fetch_row_prepared('SELECT *
			FROM graph_local
			WHERE id = ?',
			[$thold_data['local_graph_id']]);

		if (cacti_sizeof($lg)) {
			// Handle speed queries replacements first
			if (strpos($str, '|query_ifHighSpeed|') !== false) {
				$value = thold_substitute_snmp_query_data('|query_ifHighSpeed|', $lg['host_id'], $lg['snmp_query_id'], $lg['snmp_index'], read_config_option('max_data_query_field_length'));

				// if we are trying to replace 10GE of some odd data
				if (!is_numeric($value) || $value == 0) {
					$value = read_config_option('thold_empty_if_speed_default');
				}

				$str = str_replace('|query_ifHighSpeed|', $q($value), $str);
			} elseif (strpos($str, '|query_ifSpeed|') !== false) {
				$value = thold_substitute_snmp_query_data('|query_ifSpeed|', $lg['host_id'], $lg['snmp_query_id'], $lg['snmp_index'], read_config_option('max_data_query_field_length'));

				if (!is_numeric($value) || $value == 0) {
					$value = read_config_option('thold_empty_if_speed_default');
				}

				$str = str_replace('|query_ifSpeed|', $q($value), $str);
			}

			if ($shell) {
				// expand_title() (Cacti core) substitutes |host_*|/|query_*|
				// tokens with raw values -- hostname, SNMP community/
				// password, sysDescr/sysContact/sysLocation, polled data
				// query fields, etc -- with no shell escaping, and any of
				// them can be set by the polled device itself. Resolve each
				// token in isolation through the same core helpers so the
				// substituted value matches what expand_title() would have
				// produced, but defer it.
				preg_match_all('/\|(?:host|query)_[A-Za-z0-9_]+\|/', $str, $host_query_tokens);

				$host_query_replacements = [];

				foreach (array_unique($host_query_tokens[0]) as $token) {
					if ($lg['snmp_query_id'] != '0' && $lg['snmp_index'] != '') {
						$resolved = substitute_snmp_query_data(
							null_out_substitutions(substitute_host_data($token, '|', '|', $lg['host_id'])),
							$lg['host_id'], $lg['snmp_query_id'], $lg['snmp_index'],
							intval(read_config_option('max_data_query_field_length'))
						);
					} else {
						$resolved = null_out_substitutions(substitute_host_data($token, '|', '|', $lg['host_id']));
					}

					if ($resolved !== $token) {
						$host_query_replacements[$token] = $q($resolved);
					}
				}

				// A single strtr() pass replaces against the original string only and
				// never re-scans inserted values, so a resolved host/query value that
				// happens to contain another token's literal text can't be substituted
				// a second time.
				$str = strtr($str, $host_query_replacements);
				$str = null_out_substitutions($str);
			} else {
				$str = expand_title($lg['host_id'], $lg['snmp_query_id'], $lg['snmp_index'], $str);
			}

			$str = thold_substitute_custom_data($str, '|', '|', $thold_data['local_data_id'], $shell, $deferred);

			$hook = function (string $text) use ($thold_data, $lg): string {
				$data = [
					'str'         => $text,
					'thold_data'  => $thold_data,
					'local_graph' => $lg
				];

				$data = api_plugin_hook_function('thold_substitute_custom_data', $data);

				return isset($data['str']) ? (string) $data['str'] : $text;
			};

			$str = $shell ? thold_hook_command_tags($str, $hook, $deferred) : $hook($str);

			if (strpos($str, '|query_') !== false) {
				cacti_log("WARNING: Expression Replacement for '$str' in THold '" . $thold_data['name'] . "' Failed, A Reindex may be required!");
			}
		}

		// Core's lib/variables.php does not set $device_id: leftover tokens come from the threshold's own device
		$device_id = $device_id ?? ($thold_data['host_id'] ?? ($lg['host_id'] ?? 0));

		if (strpos($str, '|host_') !== false && !empty($device_id)) {
			$str = thold_substitute_host_data($str, '|', '|', $device_id, $shell, $deferred);
		}

		// Replace |graph_title|, |data_source_description|, and |data_source_name|
		// in a single strtr() pass so a resolved value containing another
		// token's literal text can't be substituted a second time outside of
		// its own quoting.
		$direct_replacements = [];

		if (strpos($str, '|graph_title|') !== false) {
			$direct_replacements['|graph_title|'] = $q(get_graph_title($thold_data['local_graph_id']));
		}

		if (strpos($str, '|data_source_description|') !== false) {
			$data_source_desc = db_fetch_cell_prepared('SELECT name_cache
				FROM data_template_data
				WHERE local_data_id = ?',
				[$thold_data['local_data_id']]);

			$direct_replacements['|data_source_description|'] = $q($data_source_desc);
		}

		if (strpos($str, '|data_source_name|') !== false) {
			$direct_replacements['|data_source_name|'] = $q($thold_data['data_source_name']);
		}

		$str = strtr($str, $direct_replacements);
	}

	if ($defer_internally) {
		$str = strtr($str, thold_shell_quote_values($deferred));
	}

	return trim($str);
}

/**
 * Reports whether cmd.exe runs the commands on this server.
 *
 * @global array $config Cacti's global configuration array.
 *
 * @return bool True on Windows.
 */
function thold_is_windows(): bool {
	global $config;

	return ($config['cacti_server_os'] ?? 'unix') == 'win32';
}

/**
 * Puts a mark in place of every replacement tag that stands for text from a device or a user, so
 * that a command can be checked before there are values.
 *
 * @param string $command The command as the administrator wrote it.
 * @param bool   $plugins Whether everything that looks like a tag counts, because a plugin can add tags.
 *
 * @return TholdCommand The command. Only its problem() and isPlain() are of use.
 */
function thold_check_command(string $command, bool $plugins = false): TholdCommand {
	$marks = [];

	$command = (string) preg_replace_callback(
		$plugins ? TholdCommand::PLUGIN_TAG : '/<(?:DESCRIPTION|HOSTNAME|LOCATION|SITE|THRESHOLDNAME|DSNAME|NOTES|DNOTES|DEVICENOTE|EXTERNALID|URL)>' .
		'|\|(?:host|query)_[A-Za-z0-9_]+\||\|custom_[^|]+\||\|(?:graph_title|data_source_description|data_source_name)\|/',
		static function () use (&$marks): string {
			$mark         = thold_defer_placeholder();
			$marks[$mark] = null;

			return $mark;
		},
		$command
	);

	return new TholdCommand($command, $marks, thold_is_windows());
}

/**
 * Describes, for the trigger command fields, where a replacement tag can stand.
 *
 * @return string The description.
 */
function thold_command_help(): string {
	return __('The value of a tag is always passed as text, with or without quotes around the tag.  A tag cannot be the name of the program, and cannot stand in text that another program reads as code, for example after sh -c, eval, ssh or awk.  Such a command is not saved and not run; use the THOLD_ variables in a script instead.', 'thold');
}

/**
 * Explains why a command is not run, and what to change.
 *
 * @param string $problem The problem, from TholdCommand::problem().
 *
 * @return string The explanation.
 */
function thold_command_problem_text(string $problem): string {
	$reasons = [
		'program'  => __('a replacement tag stands where the name of a program or script belongs.', 'thold'),
		'code'     => __('a replacement tag or a THOLD_ variable stands in text that another program reads as code, for example after sh -c, eval, ssh or awk, or in the output that goes by | or <<< to a program such as mysql or sh.  Put the whole pipe into a script, and call the script with the tag or the variable as an argument.', 'thold'),
		'document' => __('a replacement tag stands in a here-document whose delimiter is quoted.', 'thold'),
		'format'   => __('a replacement tag or a THOLD_ variable stands in the format of printf.  Write %s there, and put the tag behind the format.', '%s', 'thold'),
		'position' => __('a replacement tag or a THOLD_ variable stands where it cannot be passed as text, for example in the name of a file behind > or <, in ${ }, $(( )) or [[ ]], where the shell expects a number, behind a backslash, or in a variable or $( ) without double quotes around it; or the command has an expansion, a calculation or a list of the shell that Thold does not follow, such as ${!NAME}.', 'thold'),
		'option'   => __('a replacement tag stands where the program could read its text as an option or as the name of a file.  Put -- in front of it if the program supports that, or some text of your own.', 'thold'),
		'stored'   => __('it has a replacement tag or a THOLD_ variable, and also a function, an array, or a shell command such as function, let or alias that Thold does not follow.  Without a tag, beside a THOLD_ variable, write NAME() { ...; } in place of function NAME() { ...; }.', 'thold'),
		'syntax'   => __('a quote or a bracket is not closed.', 'thold'),
		'unknown'  => __('it is not clear which program runs, because a variable stands in its place or a command such as sudo has an option that Thold does not know.', 'thold'),
		'queued'   => __('it was queued by an earlier version of Thold, with a replacement tag inside quotes.  The next one will run.', 'thold'),
		'brackets' => __('the address for curl has a variable with the text of a tag, and curl reads brackets in it as a list.  Use the option -g, or put the tag itself in the address.', 'thold'),
		'quotes'   => __('cmd.exe and the program do not agree on where a quote ends.  Put the whole argument with the tag in one pair of double quotes, without \\", ^" or "" in the command.', 'thold'),
		'variable' => __('a THOLD_ variable stands between percent signs.  Use the replacement tag instead.', 'thold'),
	];

	if ($problem == 'queued') {
		return $reasons[$problem];
	}

	return ($reasons[$problem] ?? $problem) . '  ' . __('Give the tag to the script as an argument of its own, or read the THOLD_ variable in the script.', 'thold');
}

/**
 * Logs that a threshold's command was not run.
 *
 * @param array  $thold   The threshold row.
 * @param string $column  The column that holds the command, or '' when it is not known.
 * @param string $problem The problem, from TholdCommand::problem().
 *
 * @return void
 */
function thold_log_command_problem(array $thold, string $column, string $problem): void {
	$names = [
		'trigger_cmd_high' => 'High Trigger Command',
		'trigger_cmd_low'  => 'Low Trigger Command',
		'trigger_cmd_norm' => 'Norm Trigger Command'
	];

	cacti_log('WARNING: The ' . ($names[$column] ?? 'Trigger Command') . ' of TH[' . ($thold['id'] ?? 0) . '] was not run: ' . thold_command_problem_text($problem), false, 'THOLD');
}

/**
 * Logs once which Thresholds and Threshold Templates have a trigger command that will not be run,
 * so that an administrator can change it before the next alert. It names the reason, not the command.
 *
 * @return void
 */
function thold_report_refused_commands(): void {
	if (read_config_option('thold_commands_checked') == 'on') {
		return;
	}

	$rows = [];

	foreach (['thold_data' => 'Thresholds TH', 'thold_template' => 'Threshold Templates TT'] as $table => $name) {
		$rows[$name] = db_fetch_assoc('SELECT id, trigger_cmd_high, trigger_cmd_low, trigger_cmd_norm
			FROM ' . $table . '
			WHERE trigger_cmd_high != ""
			OR trigger_cmd_low != ""
			OR trigger_cmd_norm != ""
			ORDER BY id');

		if (!is_array($rows[$name])) {
			return;
		}
	}

	$problems = [];

	foreach ($rows as $name => $commands) {
		$refused = [];

		foreach ($commands as $row) {
			foreach (['trigger_cmd_high', 'trigger_cmd_low', 'trigger_cmd_norm'] as $column) {
				// The Thresholds of a template share its commands
				$problem = $problems[$row[$column]] ??= thold_check_command($row[$column])->problem();

				if ($problem !== '') {
					$refused[$problem][$row['id']] = $row['id'];
				}
			}
		}

		foreach ($refused as $problem => $ids) {
			foreach (array_chunk($ids, 100) as $part) {
				cacti_log('WARNING: A trigger command of the ' . $name . '[' . implode(', ', $part) . '] will not be run: ' . thold_command_problem_text($problem), false, 'THOLD');
			}
		}
	}

	set_config_option('thold_commands_checked', 'on');
}

/**
 * thold_command_execution - runs (or, when the notification queue is enabled, enqueues) the
 * threshold's configured high/low/normal trigger command for the breach direction that occurred,
 * expanding its token placeholders and environment variables first.
 *
 * @param array &$thold_data The threshold row, including its trigger_cmd_high/low/norm commands.
 * @param array &$h          The device row the threshold belongs to.
 * @param bool  $breach_up   Whether the threshold breached above its high bound.
 * @param bool  $breach_down Whether the threshold breached below its low bound.
 * @param bool  $breach_norm Whether the threshold returned to normal.
 *
 * @return void
 */
function thold_command_execution(array &$thold_data, array &$h, bool $breach_up, bool $breach_down, bool $breach_norm = false): void {
	if (read_config_option('thold_enable_scripts') == 'on') {
		$output           = [];
		$return           = 0;
		$command_executed = false;
		$data_source_name = $thold_data['data_source_name'];
		$queue            = read_config_option('thold_notification_queue');

		if ($breach_up && $thold_data['trigger_cmd_high'] != '') {
			$column = 'trigger_cmd_high';
		} elseif ($breach_down && $thold_data['trigger_cmd_low'] != '') {
			$column = 'trigger_cmd_low';
		} elseif ($breach_norm && $thold_data['trigger_cmd_norm'] != '') {
			$column = 'trigger_cmd_norm';
		} else {
			$column = '';
		}

		if ($column != '') {
			$deferred = [];

			$cmd = thold_expand_string($thold_data, $thold_data[$column], true, $deferred);
			$cmd = thold_replace_threshold_tags($cmd, $thold_data, $h, $thold_data['lastread'], $thold_data['local_graph_id'], $data_source_name, true, $deferred);

			// Both calls above left a placeholder for each value, so that neither
			// one could take a value for one of its tags. TholdCommand hands the
			// values to the command as data, whatever stands around the tag.
			$command = new TholdCommand($cmd, $deferred, thold_is_windows());
			$cmd     = $command->text();

			if ($command->problem() != '') {
				thold_log_command_problem($thold_data, $column, $command->problem());

				return;
			}

			$environment = thold_set_environ($thold_data[$column], $thold_data, $h, $thold_data['lastread'], $thold_data['local_graph_id'], $data_source_name);

			foreach ($command->environment() as $variable) {
				$environment = thold_putenv($variable);
			}

			if ($queue == 'on') {
				$data = [
					'command'     => $cmd,
					'data'        => $thold_data,
					'environment' => $environment,
					'values'      => 'environment'
				];

				thold_notification_add('thold_cmd', $data, 'id', 0, $h);
			} else {
				exec($cmd, $output, $return); // nosemgrep: php.lang.security.exec-use.exec-use -- admin-configured alert command; TholdCommand passes the replaced values in the environment
			}

			$command_executed = true;
		}

		if ($queue == '' && $command_executed) {
			thold_process_command_output($output, $return, 'thold_cmd', $thold_data, $cmd);
		}
	}
}

/**
 * thold_process_command_output - logs the result of running a threshold trigger command, a
 * device-down command, or a device-up command, at a verbosity matching whether it exited
 * successfully.
 *
 * @param array  &$output The command's captured output lines.
 * @param int    $return  The command's exit status.
 * @param string $topic   Which command type this is: 'thold_cmd', 'thold_dhost_cmd', or
 *                        'thold_uhost_cmd'.
 * @param TData  &$data   The threshold or device row the command was run for (used for its id in
 *                        the log line); '' when a queued command carried no row.
 * @param string $command The command string, used only in the device up/down log lines.
 *
 * @template TData of array|string
 *
 * @param-out TData $data
 *
 * @return void
 */
function thold_process_command_output(array &$output, int $return, string $topic = 'thold_cmd', array|string &$data = [], string $command = ''): void {
	if (!is_array($data) || !isset($data['id']) || !is_scalar($data['id'])) {
		cacti_log('WARNING: Missing object ID in command result for ' . $topic, false, 'THOLD');

		return;
	}

	if ($topic == 'thold_cmd') {
		if (cacti_sizeof($output)) {
			if ($return > 0) {
				cacti_log('WARNING: Threshold command execution for TH[' . $data['id'] . '] returned ' . $return . ', with output ' . implode(', ', $output), false, 'THOLD');
			} else {
				cacti_log('NOTE: Threshold command execution for TH[' . $data['id'] . '] returned ' . $return . ', with output ' . implode(', ', $output), false, 'THOLD');
			}
		} else {
			if ($return > 0) {
				cacti_log('WARNING: Threshold command execution for TH[' . $data['id'] . '] returned ' . $return . ', with no output.', false, 'THOLD');
			} else {
				cacti_log('NOTE: Threshold command execution for TH[' . $data['id'] . '] returned ' . $return . ', with no output.', false, 'THOLD');
			}
		}
	} elseif ($topic == 'thold_dhost_cmd') {
		cacti_log('Device Down Command for Device[' . $data['id'] . '] Command[' . $command . '] ExitStatus[' . $return . '] Output[' . implode(' ', $output) . ']', false, 'THOLD');
	} elseif ($topic == 'thold_uhost_cmd') {
		cacti_log('Device Up Command for Device[' . $data['id'] . '] Command[' . $command . '] ExitStatus[' . $return . '] Output[' . implode(' ', $output) . ']', false, 'THOLD');
	}
}

/**
 * thold_putenv - sets a process environment variable for a trigger command, or queues it for
 * later application when the notification queue is enabled.
 *
 * @param string $name_value_pair The `NAME=value` pair to set/queue.
 * @param bool   $reset           When true, clears the queued environment variables before adding this one.
 *
 * @return array The current queued environment variable list.
 */
function thold_putenv(string $name_value_pair, bool $reset = false): array {
	static $env_queue = [];

	// The environment cannot hold a NUL
	$name_value_pair = str_replace("\0", '', $name_value_pair);
	$queue           = read_config_option('thold_notification_queue');

	if ($reset == true) {
		$env_queue = [];

		if ($queue != 'on') {
			thold_clear_environ();
		}
	}

	if ($queue == 'on') {
		$env_queue[] = $name_value_pair;
	} else {
		putenv($name_value_pair);
	}

	return $env_queue;
}

/**
 * Removes every THOLD_* variable from this process's environment.
 *
 * The poller and the notification worker run one command after another in
 * the same process, and putenv() keeps each value until it is replaced. A
 * variable one command sets and the next does not, such as the device
 * variables before a threshold command, would otherwise reach the next
 * command with the earlier value.
 *
 * @return void
 */
function thold_clear_environ(): void {
	foreach (array_keys(getenv()) as $name) {
		if (str_starts_with((string) $name, 'THOLD_')) {
			putenv((string) $name);
		}
	}
}

/**
 * thold_set_environ - populates the THOLD_* environment variables (id, data/graph ids, device
 * info, current value, threshold name/type, notes, hi/lo/time bounds, etc.) a trigger command can
 * reference, via thold_putenv().
 *
 * @param string|null $text             The threshold's notes text, expanded via thold_replace_threshold_tags().
 * @param array       &$thold           The threshold row providing most of the environment values.
 * @param array       &$h               The device row the threshold belongs to.
 * @param mixed       $currentval       The threshold's current sample value.
 * @param int|string  $local_graph_id   The local graph id the threshold is attached to.
 * @param string      $data_source_name The data source name the threshold monitors.
 *
 * @global array $thold_types Threshold-type code => display label map.
 *
 * @return array The queued NAME=value pairs when the notification queue is enabled,
 *               otherwise an empty array (the variables were exported directly).
 */
function thold_set_environ(?string $text, array &$thold, array &$h, mixed $currentval, int|string $local_graph_id, string $data_source_name): array {
	global $thold_types;

	$httpurl = read_config_option('base_url');

	$queue = read_config_option('thold_notification_queue');

	// Do some replacement of variables
	thold_putenv('THOLD_ID=' . $thold['id'], true);
	thold_putenv('THOLD_DATA_ID=' . $thold['local_data_id']);
	thold_putenv('THOLD_GRAPH_ID=' . $thold['local_graph_id']);
	thold_putenv('THOLD_DESCRIPTION=' . $h['description']);
	thold_putenv('THOLD_HOSTNAME=' . $h['hostname']);
	thold_putenv('THOLD_GRAPHID=' . $local_graph_id);

	thold_putenv('THOLD_CURRENTVALUE=' . $currentval);
	thold_putenv('THOLD_THRESHOLDNAME=' . $thold['name_cache']);
	thold_putenv('THOLD_DSNAME=' . $data_source_name);
	thold_putenv('THOLD_TIMEINSTATE=' . get_timeinstate($h));
	thold_putenv('THOLD_HOST_STATUS=' . $h['status']);
	thold_putenv('THOLD_HOST_FAIL_DATE=' . $h['status_fail_date']);
	thold_putenv('THOLD_HOST_REC_DATE=' . $h['status_rec_date']);
	thold_putenv('THOLD_HOST_LAST_ERROR=' . $h['status_last_error']);

	if (isset($thold_types[$thold['thold_type']])) {
		thold_putenv('THOLD_THOLDTYPE=' . $thold_types[$thold['thold_type']]);
	} else {
		thold_putenv('THOLD_THOLDTYPE=');
	}

	if ($thold['notes'] != '') {
		$notes = thold_replace_threshold_tags($thold['notes'], $thold, $h, $currentval, $local_graph_id, $data_source_name);
		thold_putenv('THOLD_NOTES=' . $notes);
	} else {
		thold_putenv('THOLD_NOTES=' . '');
	}

	thold_putenv('THOLD_EXTERNAL_ID=' . $thold['external_id']);

	thold_putenv('THOLD_DEVICENOTE=' . $thold['dnotes']);

	if ($thold['thold_type'] == 0) {
		thold_putenv('THOLD_HI=' . $thold['thold_hi']);
		thold_putenv('THOLD_LOW=' . $thold['thold_low']);
		thold_putenv('THOLD_TRIGGER=' . $thold['thold_fail_trigger']);
		thold_putenv('THOLD_DURATION=' . '');
	} elseif ($thold['thold_type'] == 2) {
		thold_putenv('THOLD_HI=' . $thold['time_hi']);
		thold_putenv('THOLD_LOW=' . $thold['time_low']);
		thold_putenv('THOLD_TRIGGER=' . $thold['time_fail_trigger']);
		thold_putenv('THOLD_DURATION=' . plugin_thold_duration_convert($thold['local_data_id'], $thold['time_fail_length'], 'time'));
	} else {
		thold_putenv('THOLD_HI=' . '');
		thold_putenv('THOLD_LOW=' . '');
		thold_putenv('THOLD_TRIGGER=' . '');
		thold_putenv('THOLD_DURATION=' . '');
	}

	thold_putenv('THOLD_TIME=' . time());
	thold_putenv('THOLD_DATE=' . date(CACTI_DATE_TIME_FORMAT));
	thold_putenv('THOLD_DATE_RFC822=' . date(DATE_RFC822));

	// A plain URL for the command, not HTML
	$environment = thold_putenv('THOLD_URL=' . "$httpurl/graph.php?local_graph_id=$local_graph_id");

	return $environment;
}

/**
 * thold_replace_threshold_tags - resolves the general `<TAG>` placeholders (description,
 * hostname, location, site, current value, threshold name/notes/bounds, URL, date, etc.) used in
 * threshold notification text, notes, and trigger commands.
 *
 * @param string                    $text             The raw text containing `<TAG>` placeholders to resolve.
 * @param array                     &$thold           The threshold row providing most of the replacement values.
 * @param array                     &$h               The device row the threshold belongs to.
 * @param mixed                     $currentval       The threshold's current sample value.
 * @param int|string                $local_graph_id   The local graph id the threshold is attached to.
 * @param string                    $data_source_name The data source name the threshold monitors.
 * @param bool                      $shell            When true, the text is a command: substituted values are deferred via
 *                                                    thold_defer_placeholder() until every substitution phase has run.
 * @param array<string, mixed>|null &$deferred        Shared placeholder => value map; pass null to have
 *                                                    this call resolve its own placeholders before returning.
 * @param bool                      $html             When true (and $shell is false), substituted values are HTML-escaped
 *                                                    because $text is the body of an HTML email. The <URL> link is markup and is left as is.
 *
 * @global array $thold_types Threshold-type code => display label map.
 *
 * @param-out array<string, mixed> $deferred
 *
 * @return string The text with all resolvable tags substituted.
 */
function thold_replace_threshold_tags(string $text, array &$thold, array &$h, mixed $currentval, int|string $local_graph_id, string $data_source_name, bool $shell = false, ?array &$deferred = null, bool $html = false): string {
	global $thold_types;

	$defer_internally = $deferred === null;

	if ($defer_internally) {
		$deferred = [];
	}

	if (substr(read_config_option('base_url'), 0, 4) != 'http') {
		if (read_config_option('force_https') == 'on') {
			$prefix = 'https://';
		} else {
			$prefix = 'http://';
		}

		set_config_option('base_url', $prefix . read_config_option('base_url'));
	}

	$httpurl = read_config_option('base_url', true);

	$site = db_fetch_cell_prepared('SELECT name
		FROM sites
		WHERE id = ?',
		[$h['site_id']]);

	if (!$site) {
		$site = __('Default', 'thold');
	}

	// Device and threshold free-text values are admin/user editable. When $text
	// is a trigger command template ($shell), they must stay data. The value is
	// deferred behind an opaque placeholder rather than inserted immediately:
	// TholdCommand decides how it reaches the command, and a caller chaining
	// another substitution pass afterward (thold_expand_string()) can never
	// mistake it for real token syntax.
	$q = function (mixed $value) use ($shell, &$deferred): mixed {
		if (!$shell) {
			return $value;
		}

		$placeholder             = thold_defer_placeholder();
		$deferred[$placeholder]  = (string) $value;

		return $placeholder;
	};

	// Numbers, and labels that Thold itself writes, go into the command as they
	// are, so that they also work in arithmetic. Anything else is a value.
	$number = static function (mixed $value) use ($shell, $q): mixed {
		if ($shell && preg_match('/^[-+]?[0-9.]*(?:[eE][-+]?[0-9]+)?$/D', (string) $value)) {
			return $value . TholdCommand::NUMBER_END;
		}

		return $q($value);
	};

	$label = function (mixed $value) use ($shell, $q): mixed {
		return !$shell || preg_match('/^[A-Za-z0-9 .:,\/_-]*$/D', (string) $value) ? $value : $q($value);
	};

	// Do some replacement of variables. Every tag/value pair is collected up
	// front and substituted in a single strtr() pass: strtr() replaces against
	// the original text only and never re-scans inserted values, so a value
	// that happens to contain another tag's literal placeholder (for example
	// a <DESCRIPTION> of "<HOSTNAME>") can't be substituted a second time
	// outside of $q().
	$replacements = [
		'<DESCRIPTION>'   => $q($h['description']),
		'<HOSTNAME>'      => $q($h['hostname']),
		'<LOCATION>'      => $q($h['location']),
		'<SITE>'          => $q($site),
		'<GRAPHID>'       => $number($local_graph_id),
		'<THOLD_ID>'      => $number($thold['id']),
		'<CURRENTVALUE>'  => $number($currentval),
		'<THRESHOLDNAME>' => $q($thold['name_cache']),
		'<DSNAME>'        => $q($data_source_name),
		'<NOTES>'         => $q($thold['notes']),
		'<DNOTES>'        => $q($thold['dnotes']),
		'<DEVICENOTE>'    => $q($thold['dnotes']),
		'<EXTERNALID>'    => $q($thold['external_id']),
		'<TIME>'          => time(),
		'<DATE>'          => date(CACTI_DATE_TIME_FORMAT),
		'<DATE_RFC822>'   => date(DATE_RFC822),
		'<URL>'           => $q("<a href='" . html_escape("$httpurl/graph.php?local_graph_id=$local_graph_id") . "'>" . __('Link to Graph in Cacti', 'thold') . '</a>'),
	];

	if (isset($thold_types[$thold['thold_type']])) {
		$replacements['<THOLDTYPE>'] = $label($thold_types[$thold['thold_type']]);
	}

	if ($thold['thold_type'] == 0) {
		$replacements['<HI>']       = $number($thold['thold_hi']);
		$replacements['<LOW>']      = $number($thold['thold_low']);
		$replacements['<TRIGGER>']  = $number($thold['thold_fail_trigger']);
		$replacements['<DURATION>'] = '';
	} elseif ($thold['thold_type'] == 2) {
		$replacements['<HI>']       = $number($thold['time_hi']);
		$replacements['<LOW>']      = $number($thold['time_low']);
		$replacements['<TRIGGER>']  = $number($thold['time_fail_trigger']);
		$replacements['<DURATION>'] = $label(plugin_thold_duration_convert($thold['local_data_id'], $thold['time_fail_length'], 'time'));
	} else {
		$replacements['<HI>']       = '';
		$replacements['<LOW>']      = '';
		$replacements['<TRIGGER>']  = '';
		$replacements['<DURATION>'] = '';
	}

	// Device and threshold values are plain text; in an HTML email body they
	// must not be able to inject markup.
	if ($html && !$shell) {
		foreach ($replacements as $tag => $value) {
			if ($tag != '<URL>') {
				$replacements[$tag] = html_escape((string) ($value ?? ''));
			}
		}
	}

	$text = strtr($text, array_map(static function (mixed $value): string {
		return (string) ($value ?? '');
	}, $replacements));

	$hook = function (string $text) use ($thold): string {
		$data = [
			'thold_data' => $thold,
			'text'       => $text
		];

		$data = api_plugin_hook_function('thold_replacement_text', $data);

		return isset($data['text']) ? (string) $data['text'] : $text;
	};

	$text = $shell ? thold_hook_command_tags($text, $hook, $deferred) : $hook($text);

	if ($defer_internally) {
		$text = str_replace(TholdCommand::NUMBER_END, '', strtr($text, thold_shell_quote_values($deferred)));
	}

	return $text;
}

/**
 * thold_html_notification_body - resolves the `<TAG>` placeholders in an HTML email body,
 * HTML-escaping every substituted device and threshold value. The threshold notes have their
 * literal text escaped, their own tags expanded, and are then inserted for `<NOTES>`.
 *
 * @param string     $text             The HTML email body template.
 * @param array      $thold            The threshold row.
 * @param array      $h                The device row the threshold belongs to.
 * @param mixed      $currentval       The threshold's current sample value.
 * @param int|string $local_graph_id   The local graph id the threshold is attached to.
 * @param string     $data_source_name The data source name the threshold monitors.
 *
 * @return string The resolved HTML email body.
 */
function thold_html_notification_body(string $text, array $thold, array $h, mixed $currentval, int|string $local_graph_id, string $data_source_name): string {
	if ($thold['notes'] != '') {
		// Escape the literal note text but keep the notification tags, so <URL> still
		// becomes a link and <GRAPH> is still found by thold_mail(). Any other markup,
		// including uppercase HTML such as <SCRIPT>, is escaped.
		$tokens  = ['CURRENTVALUE', 'DATE', 'DATE_RFC822', 'DESCRIPTION', 'DEVICENOTE', 'DNOTES', 'DSNAME', 'DURATION', 'EXTERNALID', 'GRAPH', 'GRAPHID', 'HI', 'HOSTNAME', 'LOCATION', 'LOW', 'SITE', 'SUBJECT', 'THOLD_ID', 'THOLDTYPE', 'THRESHOLDNAME', 'TIME', 'TRIGGER', 'URL'];
		$parts   = preg_split('/(<(?:' . implode('|', $tokens) . ')>)/', (string) $thold['notes'], -1, PREG_SPLIT_DELIM_CAPTURE);
		$escaped = '';

		foreach ($parts as $index => $part) {
			$escaped .= ($index % 2) ? $part : html_escape($part);
		}

		$notes = thold_replace_threshold_tags($escaped, $thold, $h, $currentval, $local_graph_id, $data_source_name, html: true);
		$text  = thold_str_replace('<NOTES>', $notes, $text);
	}

	return thold_replace_threshold_tags($text, $thold, $h, $currentval, $local_graph_id, $data_source_name, html: true);
}

/**
 * get_thold_alert_text - builds the alert notification body, using the threshold's own custom
 * body (when per-threshold bodies are enabled) or the global default, with `<TAG>` placeholders
 * resolved via thold_replace_threshold_tags().
 *
 * @param string     $data_source_name The data source name the threshold monitors.
 * @param array      $thold            The threshold row.
 * @param array      $h                The device row the threshold belongs to.
 * @param mixed      $currentval       The threshold's current sample value.
 * @param int|string $local_graph_id   The local graph id the threshold is attached to.
 *
 * @return string The resolved alert notification body.
 */
function get_thold_alert_text(string $data_source_name, array $thold, array $h, mixed $currentval, int|string $local_graph_id): string {
	$alert_text = read_config_option('thold_alert_text');
	$httpurl    = read_config_option('base_url');
	$peralert   = read_config_option('thold_enable_per_thold_body');

	if ($peralert == 'on') {
		$alert_text = $thold['email_body'];
	}

	// make sure the alert text has been set
	if ($alert_text == '') {
		$alert_text = __('<html><body>An alert has been issued that requires your attention.<br><br><b>Device</b>: <DESCRIPTION> (<HOSTNAME>)<br><b>URL</b>: <URL><br><b>Message</b>: <SUBJECT><br><br><GRAPH></body></html>', 'thold');
	}

	return thold_html_notification_body($alert_text, $thold, $h, $currentval, $local_graph_id, $data_source_name);
}

/**
 * get_thold_warning_text - builds the warning notification body, using the threshold's own custom
 * body (when per-threshold bodies are enabled) or the global default, with `<TAG>` placeholders
 * resolved via thold_replace_threshold_tags().
 *
 * @param string     $data_source_name The data source name the threshold monitors.
 * @param array      $thold            The threshold row.
 * @param array      $h                The device row the threshold belongs to.
 * @param mixed      $currentval       The threshold's current sample value.
 * @param int|string $local_graph_id   The local graph id the threshold is attached to.
 *
 * @return string The resolved warning notification body.
 */
function get_thold_warning_text(string $data_source_name, array $thold, array $h, mixed $currentval, int|string $local_graph_id): string {
	$warning_text = read_config_option('thold_warning_text');
	$httpurl      = read_config_option('base_url');
	$peralert     = read_config_option('thold_enable_per_thold_body');

	if ($peralert == 'on') {
		$warning_text = $thold['email_body_warn'];
	}

	// make sure the warning text has been set
	if ($warning_text == '') {
		$warning_text = __('<html><body>A warning has been issued that requires your attention.<br><br><b>Device</b>: <DESCRIPTION> (<HOSTNAME>)<br><b>URL</b>: <URL><br><b>Message</b>: <SUBJECT><br><br><GRAPH></body></html>', 'thold');
	}

	return thold_html_notification_body($warning_text, $thold, $h, $currentval, $local_graph_id, $data_source_name);
}

/**
 * get_thold_restoral_text - builds the restoral notification body, using the threshold's own
 * custom body (when per-threshold bodies are enabled) or the global default, with `<TAG>`
 * placeholders resolved via thold_replace_threshold_tags().
 *
 * @param string     $data_source_name The data source name the threshold monitors.
 * @param array      $thold            The threshold row.
 * @param array      $h                The device row the threshold belongs to.
 * @param mixed      $currentval       The threshold's current sample value.
 * @param int|string $local_graph_id   The local graph id the threshold is attached to.
 *
 * @return string The resolved restoral notification body.
 */
function get_thold_restoral_text(string $data_source_name, array $thold, array $h, mixed $currentval, int|string $local_graph_id): string {
	$restoral_text = read_config_option('thold_restoral_text');
	$httpurl       = read_config_option('base_url');
	$peralert      = read_config_option('thold_enable_per_thold_body');

	if ($peralert == 'on') {
		$restoral_text = $thold['email_body_restoral'];
	}

	// make sure the alert text has been set
	if ($restoral_text == '') {
		$restoral_text = __('<html><body>A Threshold has returned to normal status. <br><br><strong>Device</strong>: <DESCRIPTION> (<HOSTNAME>)<br><strong>URL</strong>: <URL><br><strong>Message</strong>: <SUBJECT><br><br><GRAPH></body></html>', 'thold');
	}

	return thold_html_notification_body($restoral_text, $thold, $h, $currentval, $local_graph_id, $data_source_name);
}

/**
 * thold_html_to_text - derives the plain-text alternative of an HTML email body: the tags are
 * stripped and the entities the escaped values carry are decoded.
 *
 * @param string $html The HTML email body, with line breaks already turned into newlines.
 *
 * @return string The plain-text body.
 */
function thold_html_to_text(string $html): string {
	return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * thold_first_recipient - the first address of a recipient list. The list is split on the commas
 * that are outside double quotes and angle brackets, so "Last, First" <a@example.org> is one
 * recipient. (Core's parse_email_details() splits on every comma.)
 *
 * @param string $to Comma-separated recipients, each a bare address or "Name" <address>.
 *
 * @return array{name: string, email: string}|null The first recipient with an address, or null.
 */
function thold_first_recipient(string $to): ?array {
	$parts   = [];
	$current = '';
	$quoted  = false;
	$angle   = false;
	$length  = strlen($to);

	for ($i = 0; $i < $length; $i++) {
		$char = $to[$i];

		if ($quoted && $char === '\\' && $i + 1 < $length) {
			$current .= $char . $to[++$i];

			continue;
		}

		if ($char === '"' && !$angle) {
			$quoted = !$quoted;
		} elseif (!$quoted && $char === '<') {
			$angle = true;
		} elseif (!$quoted && $char === '>') {
			$angle = false;
		} elseif ($char === ',' && !$quoted && !$angle) {
			$parts[] = $current;
			$current = '';

			continue;
		}

		$current .= $char;
	}

	$parts[] = $current;

	foreach ($parts as $part) {
		$part = trim($part);

		if (preg_match('/^(.*?)\s*<([^<>]+)>$/s', $part, $m) === 1) {
			$name  = trim($m[1]);
			$email = trim($m[2]);

			if (strlen($name) >= 2 && $name[0] === '"' && str_ends_with($name, '"')) {
				$name = stripslashes(substr($name, 1, -1));
			}
		} else {
			$name  = '';
			$email = $part;
		}

		if ($email !== '') {
			return ['name' => $name, 'email' => $email];
		}
	}

	return null;
}

/**
 * Dispatch threshold alert mail through Cacti's notification API when it can
 * carry the message, and through mailer() otherwise.
 *
 * mailer() is used when the core has no notification API, when the API's
 * dependencies are missing, when the headers or attachments are given in a form
 * the API cannot carry (it accepts arrays only), and whenever the API reports a
 * failed delivery, so that an alert is not lost because the API cannot run here.
 *
 * @param array{0: string, 1: string}|string $from
 * @param array<int|string, mixed>|string    $headers
 */
function thold_dispatch_mail(array|string $from, string $to, string $cc, string $bcc, string $replyto,
	string $subject, string $html, string $text, mixed $attachments, array|string $headers, bool $is_html): string {
	$api_usable = function_exists('api_notification_send')
		&& function_exists('api_notification_email_supports_multiple_to')
		&& api_notification_email_supports_multiple_to()
		&& (!function_exists('api_notification_dependencies_available') || api_notification_dependencies_available())
		&& is_array($headers)
		&& ($attachments === null || $attachments === '' || is_array($attachments));

	if ($api_usable) {
		// The first recipient is the primary one; the 'to' option carries the full list.
		$first   = thold_first_recipient($to);
		$primary = ($first !== null ? [$first] : $to);

		$options = [
			'email' => [
				'from'        => $from,
				'to'          => $to,
				'cc'          => $cc !== '' ? $cc : null,
				'bcc'         => $bcc !== '' ? $bcc : null,
				'reply_to'    => $replyto !== '' ? $replyto : null,
				'text'        => $text,
				'attachments' => is_array($attachments) ? $attachments : [],
				'headers'     => $headers,
				'html'        => $is_html,
			],
		];

		if (api_notification_send($subject, $html, $primary, ['email'], $options)) {
			return '';
		}

		// The API may have delivered to some recipients before it failed, and mailer() then sends
		// to all of them again. A duplicate alert is accepted over a lost one.
		cacti_log('WARNING: api_notification_send() failed for threshold mail, retrying with mailer()', false, 'THOLD');
	}

	return (string) mailer($from, $to, $cc, $bcc, $replyto, $subject, $html, $text, $attachments, $headers, $is_html);
}

// Sends a group of graphs to a user
/**
 * thold_mail - sends (or, when the notification queue is enabled, enqueues) a threshold/device
 * notification email, attaching graph images referenced by `<GRAPH>` in the message body and
 * applying any configured report format file.
 *
 * @param string          $to_email       Comma-separated recipient addresses.
 * @param string          $bcc_email      Comma-separated blind-copy addresses.
 * @param string          $from_email     Sender address; falls back to the 'thold_from_email' setting (or a
 *                                        generated cacti@hostname address) when empty.
 * @param string          $subject        The message subject line.
 * @param string          $message        The message body (may contain a `<GRAPH>`/`<SUBJECT>` token).
 * @param array|string    $filename       Graph attachment descriptor(s) (local_graph_id/local_data_id), or a
 *                                        single descriptor array; an empty string means no attachment.
 * @param array|string    $headers        Additional mail headers to merge in; a non-array value is ignored.
 * @param int|string|null $notify_list_id The notification list id this send belongs to, when queuing.
 * @param array           &$host          The device row associated with this notification.
 * @param string          $format_file    Optional report format file to wrap the message body in.
 * @param int|string      $graph_timespan The graph attachment's timespan, in days.
 * @param string          $topic          The notification_queue topic to use when queuing.
 *
 * @global array $config Cacti's global configuration array.
 *
 * @return string An empty string on success (or successful queuing), or the mailer/validation
 *                error message on failure.
 */
function thold_mail(string $to_email, string $bcc_email, string $from_email, string $subject, string $message, array|string $filename, array|string $headers = [], int|string|null $notify_list_id = 0, array &$host = [], string $format_file = '', int|string $graph_timespan = 7, string $topic = 'thold_mail'): string {
	thold_debug('Preparing to send email');
	global $config;

	$subject = trim($subject);
	// The body is HTML; the subject is plain text.
	$message = thold_str_replace('<SUBJECT>', html_escape($subject), $message);

	// A caller-supplied sender has no display name.
	$from_name = '';

	if ($from_email == '') {
		$from_email = read_config_option('thold_from_email');
		$from_name  = read_config_option('thold_from_name');

		if ($from_email == '') {
			if (isset($_SERVER['HOSTNAME'])) {
				$from_email = 'cacti@' . $_SERVER['HOSTNAME'];
			} else {
				$from_email = 'cacti@' . gethostname();
			}
		}

		if ($from_name == '') {
			$from_name = 'Cacti';
		}
	}

	if ($to_email == '') {
		return __('Mailer Error: No <b>TO</b> address set!!<br>If using the <i>Test Mail</i> link, please set the <b>Alert Email</b> setting.', 'thold');
	}

	$attachments = [];

	$notification_queue = read_config_option('thold_notification_queue');

	if (cacti_sizeof($filename) && strstr($message, '<GRAPH>') !== false) {
		if (isset($filename['local_data_id'])) {
			$tmp      = [];
			$tmp[]    = $filename;
			$filename = $tmp;
		}

		$time = time();

		// get config option for first-day-of-the-week
		$first_weekdayid = read_user_setting('first_weekdayid');

		$timespan = [];

		// get start/end time-since-epoch for actual time (now()) and given current-session-timespan
		get_timespan($timespan, $time, $graph_timespan, $first_weekdayid);

		foreach ($filename as $val) {
			$graph_data_array = [
				'graph_start'   => $timespan['begin_now'],
				'graph_end'     => $timespan['end_now'],
				'image_format'  => 'png',
				'graph_theme'   => 'modern',
				'output_flag'   => RRDTOOL_OUTPUT_STDOUT,
				'disable_cache' => true
			];

			if ($notification_queue == 'on') {
				$attach = base64_encode(rrdtool_function_graph($val['local_graph_id'], '', $graph_data_array, ''));
			} else {
				$attach = rrdtool_function_graph($val['local_graph_id'], '', $graph_data_array, '');
			}

			$attachments[] = [
				'attachment'     => $attach,
				'filename'       => 'graph_' . $val['local_graph_id'] . '.png',
				'mime_type'      => 'image/png',
				'local_graph_id' => $val['local_graph_id'],
				'local_data_id'  => $val['local_data_id'],
				'inline'         => 'inline'
			];
		}
	}

	$text = ['text' => '', 'html' => ''];

	if (empty($filename)) {
		$text['html'] = $message . '<br>';

		$message      = str_replace('<br>',  "\n", $message);
		$message      = str_replace('<BR>',  "\n", $message);
		$message      = str_replace('</BR>', "\n", $message);
		$text['text'] = thold_html_to_text(str_replace('<br>', "\n", $message));
	} else {
		$text['html'] = $message . '<br>';
		$text['text'] = thold_html_to_text(str_replace('<br>', "\n", $message));
	}

	$format_data = '';
	$report_tag  = false;
	$format_ok   = false;
	$theme       = read_config_option('selected_theme');

	if ($theme == '') {
		$theme = 'classic';
	}

	// Format files live in Cacti's formats/ directory; Cacti before 1.2.31 does not check the name
	$format_file = basename((string) $format_file);

	// process the format file as applicable
	if ($format_file != '' && $format_file != '.' && $format_file != '..') {
		include_once($config['library_path'] . '/reports.php');

		$format_ok = reports_load_format_file($format_file, $format_data, $report_tag, $theme);
	}

	if (($format_ok && $report_tag) || strpos($text['html'], '<body>') !== false) {
		$include_body = false;
	} else {
		$include_body = true;
	}

	if ($include_body) {
		$text['html'] = '<body>' . $text['html'] . '</body>';
	}

	if ($format_ok) {
		if ($report_tag) {
			$text['html'] = str_replace('<REPORT>', $text['html'], $format_data);
		} else {
			$text['html'] = $format_data . PHP_EOL . $text['html'];
		}
	}

	$version = db_fetch_cell("SELECT version
		FROM plugin_config
		WHERE directory='thold'");

	if (!is_array($headers)) {
		$headers = [];
	}

	$headers['X-Mailer']   = 'Cacti-Thold-v' . $version;
	$headers['User-Agent'] = 'Cacti-Thold-v' . $version;

	if (read_config_option('thold_email_prio') == 'on') {
		$headers['X-Priority'] = '1';
	}

	thold_debug("Queuing email to '" . trim($to_email,', ') . "'");

	$thold_send_text_only         = read_config_option('thold_send_text_only');
	$thold_send_email_separately  = read_config_option('thold_send_email_separately');

	$any_error = '';

	if ($thold_send_email_separately != 'on') {
		if ($notification_queue == 'on') {
			$data = [
				'from'        => [$from_email, $from_name],
				'to'          => $to_email,
				'bcc'         => $bcc_email,
				'subject'     => $subject,
				'body'        => $text['html'],
				'body_text'   => $text['text'],
				'attachments' => empty($attachments) ? null : $attachments,
				'headers'     => $headers,
				'html'        => $thold_send_text_only != 'on',
				'id'          => (isset($host['thold_id']) ? $host['thold_id'] : $host['id'])
			];

			thold_notification_add($topic, $data, 'id', $notify_list_id, $host);
		} else {
			$any_error = thold_dispatch_mail(
				[$from_email, $from_name],
				$to_email,
				'',
				$bcc_email,
				'',
				$subject,
				$text['html'],
				$text['text'],
				empty($attachments) ? null : $attachments,
				$headers,
				$thold_send_text_only != 'on'
			);

			/**
			 * Every caller ignores the return value, so log the failure here
			 * the way the send-separately branch below already does (#754).
			 */
			if ($any_error != '') {
				cacti_log("ERROR: Sending Email Failed To:$to_email Subject:$subject.  Error was:'$any_error'", true, 'THOLD');
			}
		}
	} else {
		/**
		 * Lists are joined with ", " and often end in a stray comma, so trim
		 * each address and drop the empty ones. Untrimmed, " b@example.com"
		 * fails validation and was skipped without a word (#754).
		 */
		$ar_to_email = array_filter(array_map('trim', explode(',', $to_email)), static fn (string $address): bool => $address !== '');

		foreach ($ar_to_email as $to) {
			if (filter_var($to, FILTER_VALIDATE_EMAIL) == $to) {
				if ($notification_queue == 'on') {
					$data = [
						'from'        => [$from_email, $from_name],
						'to'          => $to,
						'bcc'         => $bcc_email,
						'subject'     => $subject,
						'body'        => $text['html'],
						'body_text'   => $text['text'],
						'attachments' => empty($attachments) ? '' : $attachments,
						'headers'     => $headers,
						'html'        => $thold_send_text_only != 'on',
						'id'          => (isset($host['thold_id']) ? $host['thold_id'] : $host['id'])
					];

					thold_notification_add($topic, $data, 'id', $notify_list_id, $host);
				} else {
					$error = thold_dispatch_mail(
						[$from_email, $from_name],
						$to,
						'',
						$bcc_email,
						'',
						$subject,
						$text['html'],
						$text['text'],
						empty($attachments) ? '' : $attachments,
						$headers,
						$thold_send_text_only != 'on'
					);

					if ($error != '') {
						cacti_log("ERROR: Sending Email Failed To:$to Subject:$subject.  Error was:'$error'", true, 'THOLD');

						$any_error = $error;
					}
				}
			} else {
				cacti_log("WARNING: Not sending Email to invalid address '$to' Subject:$subject", true, 'THOLD');
			}
		}
	}

	if ($any_error != '') {
		return $any_error;
	}

	return '';
}

/**
 * thold_notification_add - enqueues one notification (email/command/etc.) into the notification_queue
 * table for deferred delivery, resolving a display name and originating device from the payload.
 *
 * @param string          $topic   The notification_queue topic identifying the delivery type.
 * @param array           &$data   The notification payload to persist (JSON-encoded).
 * @param string          $id      The key within $data['data'] holding the source object's id.
 * @param int|string|null $list_id The notification list id this entry belongs to; null is stored as 0 (no list).
 * @param array           &$host   The originating device row, if any.
 *
 * @return void
 */
function thold_notification_add(string $topic, array &$data, string $id = 'id', int|string|null $list_id = 0, array &$host = []): void {
	$now = date('Y-m-d H:i:s');

	// thold_mail() puts the object id at the top of the payload, command payloads under 'data'
	if (isset($data['data'][$id])) {
		$id = $data['data'][$id];
	} elseif (isset($data[$id])) {
		$id = $data[$id];
	} else {
		$id = 0;
	}

	if (isset($data['data']['name'])) {
		$name = $data['data']['name'];
	} elseif (isset($data['data']['description'])) {
		$name = $data['data']['description'];
	} elseif (isset($data['subject'])) {
		$name = $data['subject'];
	} else {
		$name = 'Not Specified';
	}

	if (isset($host['id'])) {
		$host_id = $host['id'];
	} else {
		$host_id = 0;
	}

	if (isset($host['hostname'])) {
		if ($host['hostname'] == 'localhost') {
			$hostname = $host['description'];
		} else {
			$hostname = $host['hostname'];
		}
	} else {
		$hostname = 'unknown';
	}

	// thold_data.notify_alert/notify_warning are nullable, but the queue column is NOT NULL; no list is 0.
	db_execute_prepared('INSERT INTO notification_queue
		(topic, notification_list_id, object_id, object_name, host_id, hostname, event_time, event_data) VALUES
		(?, ?, ?, ?, ?, ?, ?, ?)',
		[$topic, (int) $list_id, $id, $name, $host_id, $hostname, $now, json_encode($data, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE)]);
}

/**
 * get_thold_emails - resolves the recipient (to/bcc) address list for a threshold's alert or
 * warning notification, combining its legacy per-threshold contacts/extra addresses with its
 * assigned notification list's addresses.
 *
 * @param array  $thold     The threshold row, including notify_alert/notify_warning list ids and
 *                          notify_extra/notify_warning_extra legacy addresses.
 * @param string $class     Which notification phase to resolve addresses for: 'alert' or 'warning'.
 * @param string $recipient Which address type to resolve: 'to' or 'bcc'.
 *
 * @return string The comma-separated resolved address list.
 */
function get_thold_emails(array $thold, string $class = 'alert', string $recipient = 'to'): string {
	$emails = '';

	if ($class == 'alert') {
		if (read_config_option('thold_disable_legacy') != 'on' && $recipient == 'to') {
			$email_addresses = [];

			$rows = db_fetch_assoc_prepared('SELECT ptc.data
				FROM plugin_thold_contacts AS ptc
				INNER JOIN plugin_thold_threshold_contact AS pttc
				ON ptc.id = pttc.contact_id
				WHERE pttc.thold_id = ?',
				[$thold['id']]);

			if (cacti_sizeof($rows)) {
				foreach ($rows as $row) {
					$email_addresses[] = $row['data'];
				}
			}

			$emails = implode(',', $email_addresses);

			if ($emails != '') {
				$emails .= ',' . $thold['notify_extra'];
			} else {
				$emails = $thold['notify_extra'];
			}
		}

		$emails .= ($emails != '' ? ',' : '') . get_thold_notification_emails($thold['notify_alert'], $recipient);
	} else {
		if (read_config_option('thold_disable_legacy') != 'on' && $recipient == 'to') {
			$emails = $thold['notify_warning_extra'];
		}

		$emails .= ($emails != '' ? ',' : '') . get_thold_notification_emails($thold['notify_warning'], $recipient);
	}

	return $emails;
}

/**
 * get_thold_notification_emails - resolves a notification list's to/bcc address list, when the
 * list is enabled.
 *
 * @param int|string|null $id        The notification list id to look up.
 * @param string          $recipient Which address column to resolve: 'to' or 'bcc'.
 *
 * @return string The resolved address list, or an empty string when unset or the list is disabled.
 */
function get_thold_notification_emails(int|string|null $id = '', string $recipient = 'to'): string {
	if ($id == '' || $id === null) {
		return '';
	}

	if (!thold_notification_list_enabled($id)) {
		return '';
	}

	if (!empty($id)) {
		if ($recipient == 'to') {
			return trim(db_fetch_cell_prepared('SELECT emails
				FROM plugin_notification_lists
				WHERE id = ?',
				[$id]));
		} else {
			return trim(db_fetch_cell_prepared('SELECT bcc_emails
				FROM plugin_notification_lists
				WHERE id = ?',
				[$id]));
		}
	} else {
		return '';
	}
}

/**
 * thold_notification_list_enabled - checks whether a notification list is enabled, caching every
 * list's enabled state for the current request or daemon batch.
 *
 * @param int|string $list_id The notification list id to check, or zero to skip the lookup.
 * @param bool       $refresh Discard the previous batch's list flags before the next lookup.
 *
 * @return bool True when the list is enabled, or when the list id isn't found (fails open).
 */
function thold_notification_list_enabled(int|string $list_id, bool $refresh = false): bool {
	static $lists = null;

	if ($refresh) {
		$lists = null;
	}

	if (!$list_id) {
		return true;
	}

	if ($lists === null) {
		$lists = array_rekey(
			db_fetch_assoc('SELECT id, enabled
				FROM plugin_notification_lists'),
			'id', 'enabled'
		);
	}

	if (isset($lists[$list_id])) {
		return $lists[$list_id] == 'on';
	} else {
		return true;
	}
}

/**
 * thold_snmptrap - sends a CACTI-THOLD-MIB SNMP notification for a threshold event, when the
 * Cacti SNMPAgent plugin is active.
 *
 * @param array      $varbinds  The event varbind data (see get_thold_snmp_data()), with `<HOSTIP>`
 *                              resolved into the event description when present.
 * @param int        $severity  The SNMPAgent event severity to send at.
 * @param array|bool $overwrite Manager settings to override, such as snmp_engine_id, passed through to snmpagent_notification(); false for none.
 *
 * @return void
 */
function thold_snmptrap(array $varbinds, int $severity = SNMPAGENT_EVENT_SEVERITY_MEDIUM, array|bool $overwrite = false): void {
	if (function_exists('snmpagent_notification')) {
		if (isset($varbinds['eventDescription']) && isset($varbinds['eventDeviceIp'])) {
			$varbinds['eventDescription'] = thold_str_replace('<HOSTIP>', $varbinds['eventDeviceIp'], $varbinds['eventDescription']);
		}

		snmpagent_notification('tholdNotify', 'CACTI-THOLD-MIB', $varbinds, $severity, $overwrite);
	} else {
		cacti_log('ERROR: THOLD was unable to generate SNMP notifications. Cacti SNMPAgent plugin is current missing or inactive.');
	}
}
