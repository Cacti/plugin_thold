#!/usr/bin/php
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
 | This program is snmpagent in the hope that it will be useful,           |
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

if (function_exists('pcntl_async_signals')) {
	pcntl_async_signals(true);
} else {
	declare(ticks = 100);
}

// allow the script to hang around waiting for connections.
set_time_limit(0);

ini_set('memory_limit', '800M');
ini_set('max_execution_time', '0');
ini_set('output_buffering', 'Off');

chdir(__DIR__);
chdir('../../');

global $config;

include_once('./include/cli_check.php');
include_once($config['base_path'] . '/lib/poller.php');
include_once($config['base_path'] . '/plugins/thold/includes/functions.php');
include_once($config['base_path'] . '/plugins/thold/includes/polling.php');

global $config;
global $database_default, $database_hostname, $database_password, $database_port, $database_retries, $database_ssl, $database_ssl_ca, $database_ssl_cert, $database_ssl_key, $database_type, $database_username;

$debug      = false;
$foreground = false;

// process calling arguments
$parms = $_SERVER['argv'];
array_shift($parms);

if (cacti_sizeof($parms)) {
	foreach ($parms as $parameter) {
		if (strpos($parameter, '=')) {
			[$arg, $value] = explode('=', $parameter);
		} else {
			$arg   = $parameter;
			$value = '';
		}

		switch ($arg) {
			case '-d':
			case '--debug':
				$debug = true;

				break;
			case '-f':
			case '--foreground':
				$foreground = true;

				break;
			case '-v':
			case '--version':
			case '-V':
				display_version();
				exit;
			case '--help':
			case '-h':
			case '-H':
				display_help();
				exit;
			default:
				print 'ERROR: Invalid Parameter ' . $parameter . "\n\n";
				display_help();
		}
	}
}

// redirect standard error to dev/null
if ($config['cacti_server_os'] == 'unix') {
	fclose(STDERR);
	$STDERR = fopen('/dev/null', 'wb');
} else {
	fclose(STDERR);
	$STDERR = fopen('null', 'wb');
}

// do not run the thold daemon on the remote server in central storage mode
if (read_config_option('remote_storage_method') != 1 && $config['poller_id'] > 1) {
	print 'In Central Storage Mode, the thold_daemon only runs on the main data collector.' . PHP_EOL;
	exit(1);
}

print 'Starting Thold Daemon ... ';

if (!$foreground) {
	if (function_exists('pcntl_fork')) {
		// Report startup only after the child owns its process slot.
		$startup = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);

		if ($startup === false) {
			print '[FAILED]' . PHP_EOL;
			exit(1);
		}

		// Close the database connection
		db_close();

		// Fork the current process to daemonize
		$pid = pcntl_fork();

		if ($pid == -1) {
			// oha ... something went wrong :(
			print '[FAILED]' . PHP_EOL;

			exit(1);
		}

		if ($pid == 0) {
			fclose($startup[0]);

			/**
			 * We are the child: reconnect on a connection of our own (#711).
			 *
			 * include/global.php defaults $database_persist to true, and a
			 * config.php that does not set it keeps that default. A persistent
			 * PDO connection is then handed back from the pool this process
			 * inherited from the parent, i.e. the parent's socket, which the
			 * parent closes when it exits below. Every query the daemon then
			 * makes fails with "MySQL server has gone away".
			 */
			$database_persist = false;

			db_connect_real($database_hostname, $database_username, $database_password, $database_default, $database_type, $database_port, $database_retries, $database_ssl, $database_ssl_key, $database_ssl_cert, $database_ssl_ca);
		} else {
			fclose($startup[1]);
			$started = fread($startup[0], 1) === '1';
			fclose($startup[0]);

			print ($started ? '[OK]' : '[FAILED]') . PHP_EOL;
			exit($started ? 0 : 1);
		}
	} else {
		// Windows.... awesome! But no worries
		print '[WARNING] This system does not support forking.' . PHP_EOL;
	}
} else {
	print '[NOTE] The Thold Daemon is running in foreground mode.' . PHP_EOL;
}

// Register after the fork so the recorded PID belongs to the daemon.
$registered = thold_daemon_register('parent', 0);

if (isset($startup)) {
	fwrite($startup[1], $registered ? '1' : '0');
	fclose($startup[1]);
}

if (!$registered) {
	print 'Failed to register the Thold Daemon.' . PHP_EOL;
	exit(1);
}

// install signal handlers for Linux/UNIX only
if (function_exists('pcntl_signal')) {
	pcntl_signal(SIGTERM, 'sig_handler');
	pcntl_signal(SIGINT, 'sig_handler');
}

set_config_option('thold_daemon_enable', 'on');
cacti_log('NOTE: Thold Daemon Started on ' . gethostname(), false, 'THOLD');

sleep(2);

$processes = read_config_option('thold_max_concurrent_processes');

thold_daemon_reset_queue();

[$poller_sql, $poller_params] = thold_daemon_queue_poller_filter();
$queue_sql = 'SELECT COUNT(*) FROM plugin_thold_daemon_data AS tdd WHERE 1 = 1' . $poller_sql;

thold_daemon_parent_debug(sprintf('Assigned %u Thresholds to Threads', thold_prime_distribution($processes)));

thold_daemon_parent_debug('Forking Thold Daemon Child Processes');

for ($i = 1; $i <= $processes; $i++) {
	thold_launch_worker($i);
}

$prev_running       = false;
$start              = 0.0;
$start_items        = 0;
$start_daemon_items = 0;
$counter            = 0;

while (true) {
	if (db_check_reconnect()) {
		$counter++;

		// force the check for the daemon debug
		$daemon_debug = read_config_option('thold_daemon_debug', true);

		if ($counter == 1) {
			thold_daemon_parent_debug('Thold Thread Watchdog Start.');

			set_config_option('thold_daemon_heartbeat', microtime(true));
		}

		$running = thold_poller_running();

		if ($running && !$prev_running) {
			$start = microtime(true);

			thold_daemon_parent_debug('Detected Cacti Poller Start at ' . date('Y-m-d H:i:s'));

			$start_items  = db_fetch_cell_prepared($queue_sql, $poller_params);
			$prev_running = true;
		} elseif (!$running && $prev_running) {
			$end_items    = db_fetch_cell_prepared($queue_sql, $poller_params);
			$prev_running = false;

			$tholds = db_fetch_cell('SELECT COUNT(*) FROM thold_data WHERE thold_enabled = "on"');

			thold_daemon_parent_debug(sprintf('Detected Cacti Poller End at %s.', date('Y-m-d H:i:s')));
			thold_daemon_parent_debug(sprintf('TotalTholds:%u StartingTholds:%u, EndingTholds:%u', $tholds, $start_items, $end_items));

			$end = microtime(true);

			cacti_log(sprintf('THOLD DAEMON STATS: TotalTime:%3.2f TotalTholds:%u StartingItems:%u EndingItems:%u',
				$end - $start, $tholds, $start_items, $end_items), false, 'SYSTEM');
		} else {
			$prev_running = $running;
		}

		sleep(1);

		if ($counter == 10) {
			$counter = 0;

			$new_processes = read_config_option('thold_max_concurrent_processes', true);

			$assigned = thold_prime_distribution($new_processes, $new_processes != $processes);

			if ($assigned > 0) {
				thold_daemon_parent_debug(sprintf('Assigned %u Thresholds to Threads', $assigned));
			}

			$orphans = thold_daemon_queue_purge_orphans();

			if ($orphans > 0) {
				thold_daemon_parent_debug(sprintf('Removed %u queued rows for deleted Thresholds', $orphans));
			}

			thold_heartbeat_processes($processes, $new_processes);

			$processes = $new_processes;

			thold_daemon_parent_debug('Thold Thread Watchdog End.  Processed heartbeat.');

			heartbeat_process('thold', thold_daemon_task_name('parent'), 0);
		}
	} else {
		thold_daemon_parent_debug('WARNING: No database connection.  Sleeping for 60 seconds.');

		sleep(60);
	}
}

/**
 * Checks whether a Cacti poller run is currently in progress (has an
 * unfinished poller_time entry).
 *
 * @return int|string|false|null The number of poller_time rows with no
 *                               end_time set (0 if none, meaning no
 *                               poller run is currently active), or
 *                               false/null on a database error.
 */
function thold_poller_running(): int|string|false|null {
	return db_fetch_cell('SELECT COUNT(*) FROM poller_time WHERE end_time = "0000-00-00"');
}

/**
 * sig_handler - provides a generic means to catch exceptions to the Cacti log.
 *
 * @param int $signo The signal that was thrown by the interface.
 *
 * @return void
 */
function sig_handler(int $signo): void {
	global $config;

	switch ($signo) {
		case SIGTERM:
		case SIGINT:
			// kill any child processes
			$processes = db_fetch_assoc_prepared('SELECT * FROM processes WHERE tasktype = "thold" AND taskname = ?',
				[thold_daemon_task_name('child')]);

			if (cacti_sizeof($processes)) {
				foreach ($processes as $p) {
					thold_daemon_parent_debug(sprintf('Killing Child Process with the pid of %u', $p['pid']));
					thold_daemon_kill_worker((int) $p['pid']);
				}
			}

			thold_cacti_log('WARNING: Thold Daemon Parent Process with PID[' . getmypid() . '] terminated by user', '0');

			unregister_process('thold', thold_daemon_task_name('parent'), 0, getmypid());

			exit;
		default:
			// ignore all other signals
	}
}

/**
 * Launches a single Thold worker process (thold_process.php) for the
 * given thread number as a detached background process.
 *
 * @param int|string $thread The worker thread number to launch.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to
 *                       build the worker script's command line.
 * @global bool  $debug  Whether debug output is enabled; passed
 *                       through to the worker via --debug.
 */
function thold_launch_worker(int|string $thread): void {
	global $config, $debug;

	$script = $config['base_path'] . '/plugins/thold/thold_process.php';
	$args   = ['--thread=' . (int) $thread];

	if ($debug) {
		$args[] = '--debug';
	}

	thold_daemon_parent_debug('Starting Process: ' . $script . ' ' . implode(' ', $args));

	thold_launch_php_script($script, $args);
}

/**
 * Monitors the registered Thold worker child processes, detecting and
 * cleaning up crashed processes, and launching new worker processes
 * (up to the configured concurrency) to replace missing ones or reach
 * the desired total, so that exactly $new_processes workers stay
 * running.
 *
 * @param int|string|false|null $processes     The previously configured
 *                                             number of worker processes
 *                                             (unused directly; current
 *                                             state is re-fetched from
 *                                             the database).
 * @param int|string|false|null $new_processes The desired total number of
 *                                             concurrent worker
 *                                             processes/threads.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used when
 *                       launching new worker processes.
 */
function thold_heartbeat_processes(int|string|false|null $processes, int|string|false|null $new_processes): void {
	global $config;

	$procs = db_fetch_assoc_prepared('SELECT *
		FROM processes
		WHERE tasktype = "thold"
		AND taskname = ?
		ORDER BY taskid ASC',
		[thold_daemon_task_name('child')]);

	$plan = thold_daemon_worker_plan(is_array($procs) ? $procs : [], $new_processes, time(), 'thold_daemon_worker_running');

	foreach ($plan['dead'] as $p) {
		thold_daemon_parent_debug(sprintf('WARNING: Thold Daemon Child[%s] Died!', $p['pid']));

		cacti_log(sprintf('WARNING: Thold Daemon Child[%s] Died!', $p['pid']), false, 'THOLD');

		unregister_process('thold', thold_daemon_task_name('child'), (int) $p['taskid'], (int) $p['pid']);
	}

	foreach ($plan['hung'] as $p) {
		thold_daemon_parent_debug(sprintf('WARNING: Detected Hung Thold Thread.  Killing/Relaunching Hung Thread %s', $p['taskid']));

		thold_daemon_kill_worker((int) $p['pid']);
	}

	if (cacti_sizeof($plan['surplus'])) {
		thold_daemon_parent_debug(sprintf('Thold Thread Detected Process Count Change.  Reducing Process Count by %s', cacti_sizeof($plan['surplus'])));

		foreach ($plan['surplus'] as $p) {
			thold_daemon_kill_worker((int) $p['pid']);
		}
	}

	if (cacti_sizeof($plan['launch'])) {
		thold_daemon_parent_debug(sprintf('Thold Thread Detected Missing Threads.  Launching Threads %s', implode(', ', $plan['launch'])));

		foreach ($plan['launch'] as $thread) {
			thold_launch_worker($thread);
		}
	}
}

/**
 * Sends SIGTERM to a Thold worker child process, when this PHP build can
 * signal processes.
 *
 * @param int $pid The worker's pid.
 *
 * @return void
 */
function thold_daemon_kill_worker(int $pid): void {
	if ($pid > 0 && function_exists('posix_kill')) {
		posix_kill($pid, defined('SIGTERM') ? SIGTERM : 15);
	}
}

/**
 * Prints a timestamped debug message directly to stdout when global
 * debug mode or the thold_daemon_debug setting is enabled.
 *
 * @param string $string The message to print.
 *
 * @return void
 *
 * @global bool $debug Whether debug output is enabled.
 */
function thold_daemon_parent_debug(string $string): void {
	global $debug;

	// Get the cached value
	$daemon_debug = read_config_option('thold_daemon_debug');

	if ($debug || $daemon_debug) {
		$output = date('Y-m-d H:i:s') . ' DEBUG: ' . trim($string);

		print $output . PHP_EOL;
	}
}

/**
 * Prints this script's name, version, and copyright banner to stdout.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to
 *                       locate setup.php when plugin_thold_version()
 *                       isn't already loaded.
 */
function display_version(): void {
	global $config;

	if (!function_exists('plugin_thold_version')) {
		include_once($config['base_path'] . '/plugins/thold/setup.php');
	}

	$info = plugin_thold_version();
	print 'Threshold Daemon, Version ' . $info['version'] . ', ' . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * Prints this script's version banner followed by its command-line
 * usage instructions to stdout.
 *
 * @return void
 */
function display_help(): void {
	display_version();

	print PHP_EOL . 'usage: thold_daemon.php [ --foreground | -f ] [ --debug ]' . PHP_EOL . PHP_EOL;
	print 'The Threshold Daemon processor for the Thold Plugin.' . PHP_EOL;
}
