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

// let PHP run just as long as it has to and to chew up memory too
ini_set('max_execution_time', '0');
ini_set('memory_limit', '-1');

$dir = __DIR__;
chdir($dir);

if (strpos($dir, 'plugins') !== false) {
	chdir('../../');
}

global $config;

include('./include/cli_check.php');
include_once($config['base_path'] . '/plugins/thold/setup.php');
include_once($config['base_path'] . '/plugins/thold/includes/functions.php');
include_once($config['base_path'] . '/plugins/thold/includes/polling.php');
include_once($config['base_path'] . '/lib/rrd.php');
include_once($config['base_path'] . '/lib/poller.php');

// process calling arguments
$parms = $_SERVER['argv'];
array_shift($parms);

$debug = false;
$force = false;
$start = microtime(true);

global $debug;

$poller_id = $config['poller_id'];

if (cacti_sizeof($parms)) {
	foreach ($parms as $parameter) {
		if (strpos($parameter, '=')) {
			[$arg, $value] = explode('=', $parameter);
		} else {
			$arg   = $parameter;
			$value = '';
		}

		switch ($arg) {
			case '-f':
			case '--force':
				$force = true;

				break;
			case '-d':
			case '--debug':
				$debug = true;

				break;
			case '--version':
			case '-V':
			case '-v':
				display_version();
				exit;
			case '--help':
			case '-H':
			case '-h':
				display_help();
				exit;
			default:
				print 'ERROR: Invalid Parameter ' . $parameter . "\n\n";
				display_help();
				exit;
		}
	}
}

print "Starting the Thold Poller Process\n";

$thold_poller_interval = (int) read_config_option('poller_interval');
$thold_poller_id       = (int) $config['poller_id'];
$thold_poller_started  = hrtime(true);

if (!register_process_start('thold', 'master', $thold_poller_id, $thold_poller_interval)) {
	$thold_poller_owner = db_fetch_row_prepared('SELECT pid, UNIX_TIMESTAMP() - UNIX_TIMESTAMP(started) AS age
		FROM processes
		WHERE tasktype = ? AND taskname = ? AND taskid = ?',
		['thold', 'master', $thold_poller_id]);

	if (cacti_sizeof($thold_poller_owner)) {
		cacti_log(sprintf('WARNING: Thold poller %d skipped a launch. PID %d still owns the slot (age: %d s, interval: %d s).',
			$thold_poller_id, $thold_poller_owner['pid'], $thold_poller_owner['age'], $thold_poller_interval), false, 'THOLD');
	}

	exit(0);
}

try {
	perform_thold_processes();

	// Refresh the recently viewed dashboard on the main collector.
	if ($thold_poller_id === 1) {
		include_once($config['base_path'] . '/plugins/thold/includes/dashboard.php');

		try {
			thold_dash_cache_refresh();
		} catch (Throwable $error) {
			cacti_log('WARNING: Unable to refresh the Threshold Dashboard snapshot: ' . $error->getMessage(), false, 'THOLD');
		}
	}
} finally {
	unregister_process('thold', 'master', $thold_poller_id, getmypid());

	$thold_poller_elapsed = (hrtime(true) - $thold_poller_started) / 1e9;
	$thold_poller_level   = thold_poller_runtime_level($thold_poller_elapsed, $thold_poller_interval);

	if ($thold_poller_level !== 'normal') {
		cacti_log(sprintf('WARNING: Thold poller %d %s (runtime: %.2f s, interval: %d s).',
			$thold_poller_id, $thold_poller_level, $thold_poller_elapsed, $thold_poller_interval), false, 'THOLD');
	}
}

/**
 * Main Thold poller routine: ensures a sane empty-interface-speed
 * default, force-upgrades the database when a known-missing column is
 * detected, prunes stale dead-host notification records, launches the
 * background notification queue daemon if configured and not already
 * running, then processes all configured thresholds.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to
 *                       locate library files and build the
 *                       notification daemon's command line.
 */
function perform_thold_processes(): void {
	global $config;

	// record the start time
	$start = microtime(true);

	if (read_config_option('thold_empty_if_speed_default') == '') {
		set_config_option('thold_empty_if_speed_default', '10000');
		$empty_value = read_config_option('thold_empty_if_speed_default', true);
	}

	include_once($config['base_path'] . '/plugins/thold/includes/database.php');

	// An install older than the upgrade baseline still has its old schema. Checking thresholds
	// against it fails part way through, and Cacti then disables the plugin.
	$installed = db_fetch_cell('SELECT version
		FROM plugin_config
		WHERE directory="thold"');

	if (thold_upgrade_blocked_by_legacy($installed)) {
		print 'ERROR: Thold ' . $installed . ' must be upgraded with cli/upgrade_legacy.php before thresholds can be checked.' . PHP_EOL;

		return;
	}

	// Force upgrade the database if there is a problem
	if (!db_column_exists('thold_data', 'name_cache')) {
		thold_debug('Upgrading Thold database now.');

		$error = thold_repair_schema('name_cache');

		if ($error !== null) {
			print 'ERROR: ' . $error . PHP_EOL;

			return;
		}
	} else {
		thold_debug('Not upgrading Thold database.');
	}

	// Before the first alert, name the commands that an earlier version ran and this one does not
	if ($config['poller_id'] == 1) {
		thold_report_refused_commands();
	}

	// handle changes in deadnotify
	thold_debug('Pruning stale dead host notifications.');

	$deadnotify = (read_config_option('alert_deadnotify') == 'on');

	if (!$deadnotify) {
		db_execute('TRUNCATE plugin_thold_host_failed');
	} else {
		db_execute('DELETE FROM plugin_thold_host_failed WHERE host_id NOT IN (SELECT id FROM host)');
	}

	// launch the notification background process if required
	$notification_queue  = read_config_option('thold_notification_queue');
	$notification_daemon = read_config_option('thold_notification_daemon');

	if ($notification_queue == 'on' && $notification_daemon == '') {
		thold_debug('Launching Thold notification process.');

		$file_path = $config['base_path'] . '/plugins/thold/thold_notify.php';

		if (file_exists($file_path)) {
			thold_launch_php_script($file_path);
		}
	}

	if (read_config_option('thold_daemon_enable') == '') {
		thold_debug('Thold daemon not enabled.  Preparing to perform checks.');

		// perform all thold checks
		thold_debug('Thold checks started.');
		$tholds = thold_check_all_thresholds();
		thold_debug('Thold checks finished.');

		thold_debug('Down device checks started.');
		$nhosts = thold_update_host_status();
		thold_debug('Down device checks finished.');

		thold_debug('Thold Log Cleanup started.');
		thold_cleanup_log();
		thold_debug('Thold Log Cleanup finished.');

		if (read_config_option('remote_storage_method') == 1) {
			$total_hosts = db_fetch_cell_prepared('SELECT COUNT(*)
				FROM host
				WHERE disabled = ""
				AND poller_id = ?',
				[$config['poller_id']]);

			$down_hosts = db_fetch_cell_prepared('SELECT COUNT(*)
				FROM host
				WHERE status = 1
				AND disabled = ""
				AND poller_id = ?',
				[$config['poller_id']]);
		} else {
			$total_hosts = db_fetch_cell('SELECT COUNT(*)
				FROM host
				WHERE disabled = ""');

			$down_hosts = db_fetch_cell('SELECT COUNT(*)
				FROM host
				WHERE status = 1
				AND disabled = ""');
		}

		thold_debug('Prune old data started.');
		thold_prune_old_data();
		thold_debug('Prune old data finished.');

		// record the end time
		$end = microtime(true);

		// log statistics
		$thold_stats = sprintf('Time:%0.2f Tholds:%d TotalDevices:%d DownDevices:%d NewDownDevices:%d', $end - $start, $tholds, $total_hosts, $down_hosts, $nhosts);

		cacti_log('THOLD STATS: ' . $thold_stats, false, 'SYSTEM');

		set_config_option('stats_thold', $thold_stats);
	} else {
		// collect some stats
		$now = microtime(true);

		// get the last update from the daemon
		$heartbeat       = (float) read_config_option('thold_daemon_heartbeat');
		$poller_interval = (int) read_config_option('poller_interval');
		$curtime         = time();
		$frequency       = (int) read_config_option('thold_daemon_dead_notification');

		if ($frequency > 0) {
			if (empty($heartbeat)) {
				$last_notification = (int) read_config_option('thold_daemon_down_notify_time');

				if ($curtime - $last_notification > $frequency) {
					admin_email('Thold Daemon Not Started', 'WARNING: You have elected to use the Thold Daemon, but it appears not to be running.  Please correct this right away');
					set_config_option('thold_daemon_down_notify_time', $curtime);
				}
			} elseif ($now - $heartbeat > 3 * $poller_interval) {
				$last_notification = (int) read_config_option('thold_daemon_down_notify_time');

				if ($curtime - $last_notification > $frequency) {
					admin_email('Thold Daemon Down', 'WARNING: You have elected to use the Thold Daemon, but it appears have stopped running.  Please correct this right away');
					set_config_option('thold_daemon_down_notify_time', $curtime);
				}
			}
		}

		$threads = read_config_option('thold_max_concurrent_processes');

		if (read_config_option('remote_storage_method') == 1) {
			// host_status processed by thold server
			$nhosts = thold_update_host_status();

			thold_cleanup_log();

			$total_hosts = db_fetch_cell_prepared('SELECT COUNT(*)
				FROM host
				WHERE disabled = ""
				AND poller_id = ?',
				[$config['poller_id']]);

			$down_hosts = db_fetch_cell_prepared('SELECT COUNT(*)
				FROM host
				WHERE status = 1
				AND disabled = ""
				AND poller_id = ?',
				[$config['poller_id']]);

			$thresholds = db_fetch_cell_prepared('SELECT COUNT(*)
				FROM thold_data
				INNER JOIN host
				ON host.id = thold_data.host_id
				WHERE poller_id = ?
				AND disabled = ""',
				[$config['poller_id']]);
		} else {
			// host_status processed by thold server
			$nhosts = thold_update_host_status();

			thold_cleanup_log();

			$total_hosts = db_fetch_cell('SELECT COUNT(*)
				FROM host
				WHERE disabled=""');

			$down_hosts = db_fetch_cell('SELECT COUNT(*)
				FROM host
				WHERE status = 1
				AND disabled = ""');

			$thresholds = db_fetch_cell('SELECT COUNT(*)
				FROM thold_data
				INNER JOIN host
				ON host.id = thold_data.host_id
				WHERE disabled = ""');
		}

		thold_prune_old_data();

		// record the end time
		$end = microtime(true);

		// log statistics
		$thold_stats = sprintf('Time:%0.2f TotalDevices:%u DownDevices:%u NewDownDevices:%u Threads:%u Thresholds:%u',
			$end - $start, $total_hosts, $down_hosts, $nhosts, $threads, $thresholds);

		cacti_log('THOLD POLLER STATS: ' . $thold_stats, false, 'SYSTEM');

		set_config_option('stats_thold_' . $config['poller_id'], $thold_stats);
	}
}

/**
 * display_version - displays version information
 *
 * @return void
 */
function display_version(): void {
	global $config;

	if (!function_exists('plugin_thold_version')) {
		include_once($config['base_path'] . '/plugins/thold/setup.php');
	}

	$info = plugin_thold_version();

	print 'Cacti Thold Master Process, Version ' . $info['version'] . ', ' . COPYRIGHT_YEARS . "\n";
}

/**
 * display_help - displays the usage of the function
 *
 * @return void
 */
function display_help(): void {
	display_version();

	print "\nusage: poller_thold.php [--debug] [--force]\n\n";
	print "This binary run various Threshold data collection and\n";
	print "Management function.\n\n";
	print "--force    - Force all the service checks to run now\n";
	print "--debug    - Display verbose output during execution\n\n";
}
