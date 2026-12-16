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
 * Upgrades a Thold install older than the upgrade baseline (THOLD_UPGRADE_BASELINE,
 * 1.5) but no older than 1.0. It runs the 1.0.1 - 1.2.4 migrations that were
 * retired from includes/database.php, records the baseline version, and then
 * runs the normal plugin upgrade to the current release (#839).
 *
 * Installs older than 1.0 are not supported: uninstall Thold and install the
 * current release instead.
 */

// let PHP run just as long as it has to
ini_set('max_execution_time', '0');

error_reporting(E_ALL);
$dir = __DIR__;
chdir($dir);

if (strpos($dir, 'plugins') !== false) {
	chdir('../../../');
}

global $config;

include('./include/cli_check.php');

include_once($config['base_path'] . '/plugins/thold/setup.php');
include_once($config['base_path'] . '/plugins/thold/includes/functions.php');
include_once($config['base_path'] . '/plugins/thold/includes/database.php');
include_once($config['base_path'] . '/plugins/thold/includes/upgrade_legacy.php');

// The oldest install this script still migrates
define('THOLD_LEGACY_MINIMUM', '1.0');

// set the defaults
$debug   = false;
$dry_run = false;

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
			case '--debug':
			case '-d':
				$debug = true;

				break;
			case '--dry-run':
				$dry_run = true;

				break;
			case '--version':
			case '-V':
			case '-v':
				display_version();
				exit(0);
			case '--help':
			case '-H':
			case '-h':
				display_help();
				exit(0);
			default:
				print 'ERROR: Invalid Parameter ' . $parameter . PHP_EOL . PHP_EOL;
				display_help();
				exit(1);
		}
	}
}

$oldv = db_fetch_cell('SELECT version
	FROM plugin_config
	WHERE directory = "thold"');

if ($oldv == '') {
	print 'ERROR: Thold is not installed, so there is nothing to upgrade.' . PHP_EOL;
	exit(1);
}

if (cacti_version_compare($oldv, THOLD_LEGACY_MINIMUM, '<')) {
	print 'ERROR: Upgrading from Thold ' . $oldv . ' is not supported; versions before ' . THOLD_LEGACY_MINIMUM . ' are no longer migrated.' . PHP_EOL;
	print 'Uninstall Thold (this removes its thresholds and templates) and install the current release.' . PHP_EOL;
	exit(1);
}

if (!thold_upgrade_needs_legacy($oldv)) {
	print 'Thold ' . $oldv . ' is at or above ' . THOLD_UPGRADE_BASELINE . '; the normal plugin upgrade handles it. Nothing to do.' . PHP_EOL;
	exit(0);
}

$steps = thold_legacy_steps($oldv);

print 'Upgrading Thold ' . $oldv . ' to ' . THOLD_UPGRADE_BASELINE . ' with the legacy steps: ' . implode(', ', $steps) . PHP_EOL;

if ($dry_run) {
	print 'Dry run: no changes made.' . PHP_EOL;
	exit(0);
}

$error = thold_run_locked_upgrade(static function () use ($oldv): ?string {
	/*
	 * Core keeps a column check's answer for the rest of the request unless this is defined, so the
	 * migrations below would see the columns as they were before the preserve step and the build.
	 */
	if (!defined('IN_PLUGIN_INSTALL')) {
		define('IN_PLUGIN_INSTALL', 1);
	}

	// Before the schema build, which drops the misspelled acknowledgement column and adds the columns some settings follow
	thold_legacy_preserve_columns($oldv);

	thold_setup_database();

	thold_upgrade_legacy_database($oldv);

	db_execute_prepared('UPDATE plugin_config
		SET version = ?
		WHERE directory = "thold"',
		[THOLD_UPGRADE_BASELINE]);

	print 'Legacy steps complete. Running the standard upgrade from ' . THOLD_UPGRADE_BASELINE . '.' . PHP_EOL;

	// Registers the current hooks and realms, then runs thold_upgrade_database() from the baseline
	plugin_thold_install(true);
	thold_prune_files();

	return null;
}, $oldv);

if ($error !== null) {
	print 'ERROR: ' . $error . PHP_EOL;

	exit(1);
}

$newv = db_fetch_cell('SELECT version
	FROM plugin_config
	WHERE directory = "thold"');

print 'Upgrade Complete! Thold is now at ' . $newv . '.' . PHP_EOL;
print 'Check your cacti.log for errors. If you find them, please report them on GitHub.' . PHP_EOL;

exit(0);

/**
 * The legacy migration steps a given install still needs, in the order they run.
 *
 * @param string $oldv The installed version.
 *
 * @return array
 */
function thold_legacy_steps(string $oldv): array {
	$steps = ['1.0.1', '1.0.2', '1.0.3', '1.0.4', '1.0.5', '1.2', '1.2.1', '1.2.3', '1.2.4'];

	return array_values(array_filter($steps, function (string $step) use ($oldv): bool {
		return cacti_version_compare($oldv, $step, '<');
	}));
}

/**
 * Prints a debug line when --debug is given.
 *
 * @param string $message The line to print.
 *
 * @return void
 */
function thold_legacy_debug(string $message): void {
	global $debug;

	if ($debug) {
		print 'DEBUG: ' . $message . PHP_EOL;
	}
}

/**
 * The 1.0.1 - 1.2.4 migrations retired from thold_upgrade_database(), unchanged.
 *
 * @param string $oldv The installed version.
 *
 * @return void
 */
function thold_upgrade_legacy_database(string $oldv): void {
	thold_legacy_debug('Applying the Thold migrations for ' . implode(', ', thold_legacy_steps($oldv)));

	if (cacti_version_compare($oldv, '1.0.1', '<')) {
		db_add_column('thold_data', [
			'name'     => 'thold_hrule_alert',
			'type'     => 'int(11)',
			'unsigned' => true,
			'NULL'     => true,
			'after'    => 'exempt']);

		db_add_column('thold_data', [
			'name'     => 'thold_hrule_warning',
			'type'     => 'int(11)',
			'unsigned' => true,
			'NULL'     => true,
			'after'    => 'thold_hrule_alert']);

		db_add_column('thold_template', [
			'name'     => 'thold_hrule_alert',
			'type'     => 'int(11)',
			'unsigned' => true,
			'NULL'     => true,
			'after'    => 'exempt']);

		db_add_column('thold_template', [
			'name'     => 'thold_hrule_warning',
			'type'     => 'int(11)',
			'unsigned' => true,
			'NULL'     => true,
			'after'    => 'thold_hrule_alert']);
	}

	if (cacti_version_compare($oldv, '1.0.2', '<')) {
		db_execute('ALTER TABLE thold_data MODIFY COLUMN expression VARCHAR(512) NOT NULL DEFAULT ""');
		db_execute('ALTER TABLE thold_template MODIFY COLUMN expression VARCHAR(512) NOT NULL DEFAULT ""');
	}

	if (cacti_version_compare($oldv, '1.0.3', '<')) {
		db_add_column('thold_data', [
			'name'     => 'notes',
			'type'     => 'varchar(1024)',
			'NULL'     => true,
			'default'  => '',
			'after'    => 'thold_daemon_pid']);

		db_add_column('thold_template', [
			'name'     => 'notes',
			'type'     => 'varchar(1024)',
			'NULL'     => true,
			'default'  => '',
			'after'    => 'snmp_event_warning_severity']);
	}

	if (cacti_version_compare($oldv, '1.0.4', '<')) {
		if (!db_column_exists('plugin_thold_daemon_data', 'poller_id')) {
			db_execute("ALTER TABLE plugin_thold_daemon_data
				ADD COLUMN poller_id int(10) unsigned NOT NULL default '1' AFTER `id`,
				ADD KEY `poller_id` (`poller_id`),
				ADD PRIMARY KEY (`id`, `pid`),
				DROP KEY `id`");
		}

		if (!db_column_exists('plugin_thold_host_failed', 'poller_id')) {
			db_execute("ALTER TABLE plugin_thold_host_failed
				ADD COLUMN poller_id int(10) unsigned NOT NULL default '1' AFTER `id`,
				ADD KEY `poller_id` (`poller_id`)");
		}

		if (!db_index_exists('thold_data', 'thold_daemon_pid')) {
			db_execute('ALTER TABLE thold_data
				ADD INDEX thold_daemon_pid (thold_daemon_pid)');
		}

		if (!db_column_exists('thold_template', 'suggested_name')) {
			db_execute("ALTER TABLE thold_template
				ADD COLUMN `suggested_name` varchar(255) NOT NULL default '' AFTER `name`");
		}
	}

	if (cacti_version_compare($oldv, '1.0.5', '<')) {
		db_execute('ALTER TABLE thold_data MODIFY COLUMN expression VARCHAR(512) NOT NULL DEFAULT ""');
		db_execute('ALTER TABLE thold_template MODIFY COLUMN expression VARCHAR(512) NOT NULL DEFAULT ""');
	}

	if (cacti_version_compare($oldv, '1.2', '<')) {
		// Add additional columns for new features
		db_add_column('thold_data', [
			'name'    => 'name_cache',
			'type'    => 'varchar(150)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'name']);

		db_add_column('thold_data', [
			'name'    => 'data_source_name',
			'type'    => 'varchar(100)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'data_template_id']);

		// Acknowledgement
		db_add_column('thold_data', [
			'name'    => 'acknowledgment',
			'type'    => 'char(3)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'exempt']);

		db_add_column('thold_data', [
			'name'    => 'prev_thold_alert',
			'type'    => 'int(1)',
			'NULL'    => false,
			'default' => '0',
			'after'   => 'thold_alert']);

		db_add_column('thold_data', [
			'name'    => 'reset_ack',
			'type'    => 'char(3)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'restored_alert']);

		db_add_column('thold_data', [
			'name'    => 'persist_ack',
			'type'    => 'char(3)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'reset_ack']);

		// Populate the data source name
		db_execute("UPDATE thold_data, data_template_data, data_template_rrd SET
			thold_data.data_source_name = data_template_rrd.data_source_name
			WHERE data_template_data.local_data_id = thold_data.local_data_id
			AND data_template_rrd.id = thold_data.data_template_rrd_id
			AND thold_data.data_source_name = ''");

		// Required for backward compatibility
		if (db_column_exists('thold_data', 'acknowledgement')) {
			if (!db_column_exists('thold_data', 'acknowledgment')) {
				db_execute('ALTER TABLE thold_data
					CHANGE COLUMN acknowledgement acknowledgment
					char(3) NOT NULL default ""');
			} else {
				db_execute('UPDATE thold_data
					SET acknowledgment = acknowledgement
					WHERE acknowledgment = acknowledgement');

				db_execute('ALTER TABLE thold_data DROP COLUMN acknowledgement');
			}
		}

		// Move modifiable Email body into thold
		db_add_column('thold_data', [
			'name'    => 'email_body',
			'type'    => 'varchar(1024)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'persist_ack']);

		db_add_column('thold_data', [
			'name'    => 'email_body_warn',
			'type'    => 'varchar(1024)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'email_body']);

		// If these columns were added before, change attributes
		db_execute('ALTER TABLE thold_data MODIFY COLUMN email_body varchar(1024) default ""');
		db_execute('ALTER TABLE thold_data MODIFY COLUMN restored_alert char(3) NOT NULL default ""');
		db_execute('ALTER TABLE thold_data MODIFY COLUMN exempt char(3) NOT NULL default ""');
		db_execute('ALTER TABLE thold_data MODIFY COLUMN data_type int(12) NOT NULL default "0"');
		db_execute('ALTER TABLE thold_data MODIFY COLUMN notify_extra varchar(512) default ""');
		db_execute('ALTER TABLE thold_data MODIFY COLUMN trigger_cmd_high varchar(512) NOT NULL default ""');
		db_execute('ALTER TABLE thold_data MODIFY COLUMN trigger_cmd_low varchar(512) NOT NULL default ""');
		db_execute('ALTER TABLE thold_data MODIFY COLUMN trigger_cmd_norm varchar(512) NOT NULL default ""');

		if (db_column_exists('thold_template', 'trigger_cmd_high')) {
			db_execute('ALTER TABLE thold_template MODIFY COLUMN trigger_cmd_high varchar(512) NOT NULL default ""');
		}

		if (db_column_exists('thold_template', 'trigger_cmd_low')) {
			db_execute('ALTER TABLE thold_template MODIFY COLUMN trigger_cmd_low varchar(512) NOT NULL default ""');
		}

		if (db_column_exists('thold_template', 'trigger_cmd_norm')) {
			db_execute('ALTER TABLE thold_template MODIFY COLUMN trigger_cmd_norm varchar(512) NOT NULL default ""');
		}

		// Trigger commands
		db_add_column('thold_data', [
			'name'    => 'trigger_cmd_high',
			'type'    => 'varchar(512)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'email_body_warn']);

		db_add_column('thold_data', [
			'name'    => 'trigger_cmd_low',
			'type'    => 'varchar(512)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'trigger_cmd_high']);

		db_add_column('thold_data', [
			'name'    => 'trigger_cmd_norm',
			'type'    => 'varchar(512)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'trigger_cmd_low']);

		// Additional syslog columns
		db_add_column('thold_data', [
			'name'    => 'syslog_facility',
			'type'    => 'int(2)',
			'NULL'    => true,
			'after'   => 'syslog_priority']);

		db_add_column('thold_data', [
			'name'    => 'syslog_enabled',
			'type'    => 'char(3)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'syslog_facility']);

		// Remove these columns if they exist
		db_remove_column('thold_data', 'bl_ref_time');
		db_remove_column('thold_data', 'notify_default');
		db_remove_column('thold_template', 'notify_default');

		// Acknowledgement columns
		db_add_column('thold_template', [
			'name'    => 'reset_ack',
			'type'    => 'char(3)',
			'NULL'    => false,
			'default' => 'off',
			'after'   => 'restored_alert']);

		db_add_column('thold_template', [
			'name'    => 'persist_ack',
			'type'    => 'char(3)',
			'NULL'    => false,
			'default' => 'off',
			'after'   => 'reset_ack']);

		// Move modifiable Email body into thold
		db_add_column('thold_template', [
			'name'    => 'email_body',
			'type'    => 'varchar(1024)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'persist_ack']);

		db_add_column('thold_template', [
			'name'    => 'email_body_warn',
			'type'    => 'varchar(1024)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'email_body']);

		// Trigger commands
		db_add_column('thold_template', [
			'name'    => 'trigger_cmd_high',
			'type'    => 'varchar(512)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'email_body_warn']);

		db_add_column('thold_template', [
			'name'    => 'trigger_cmd_low',
			'type'    => 'varchar(512)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'trigger_cmd_high']);

		db_add_column('thold_template', [
			'name'    => 'trigger_cmd_norm',
			'type'    => 'varchar(512)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'trigger_cmd_low']);

		// Additional syslog columns
		db_add_column('thold_template', [
			'name'  => 'syslog_priority',
			'type'  => 'int(2)',
			'NULL'  => true,
			'after' => 'trigger_cmd_norm']);

		db_add_column('thold_template', [
			'name'  => 'syslog_facility',
			'type'  => 'int(2)',
			'NULL'  => true,
			'after' => 'syslog_priority']);

		db_add_column('thold_template', [
			'name'    => 'syslog_enabled',
			'type'    => 'char(3)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'syslog_facility']);

		// Remove this column if it exists
		db_remove_column('thold_template', 'bl_enabled');
		db_remove_column('thold_template', 'bl_ref_time');

		// If these columns were added before, change attributes
		db_execute('ALTER TABLE thold_template
			MODIFY COLUMN email_body
			varchar(1024) default ""');

		db_execute('ALTER TABLE thold_template
			MODIFY COLUMN data_template_id
			int(10) default "0"');

		db_execute('ALTER TABLE thold_template
			MODIFY COLUMN thold_fail_trigger
			int(10) unsigned default NULL');

		db_execute('ALTER TABLE thold_template
			MODIFY COLUMN repeat_alert
			int(10) default NULL');

		db_execute('ALTER TABLE thold_template
			MODIFY COLUMN notify_extra
			varchar(512) default NULL');

		db_execute('ALTER TABLE thold_template
			MODIFY COLUMN percent_ds
			varchar(64) NOT NULL default ""');

		db_execute('ALTER TABLE thold_template
			MODIFY COLUMN exempt
			char(3) NOT NULL default ""');

		db_execute('ALTER TABLE thold_template
			MODIFY COLUMN restored_alert
			char(3) NOT NULL default ""');

		// Move email notification settings to thresholds and templates
		$warning_text = read_config_option('thold_warning_text');
		$alert_text   = read_config_option('thold_alert_text');

		db_execute_prepared('UPDATE thold_data
			SET email_body = ?
			WHERE email_body = ""',
			[$alert_text]);

		db_execute_prepared('UPDATE thold_template
			SET email_body = ?
			WHERE email_body = ""',
			[$alert_text]);

		db_execute_prepared('UPDATE thold_data
			SET email_body_warn = ?
			WHERE email_body_warn = ""',
			[$warning_text]);

		db_execute_prepared('UPDATE thold_template
			SET email_body_warn = ?
			WHERE email_body_warn = ""',
			[$warning_text]);
	}

	if (cacti_version_compare($oldv, '1.2.1', '<')) {
		// Required for backward compatibility (was previously misspelled on exists check)
		if (db_column_exists('thold_data', 'acknowledgement')) {
			if (!db_column_exists('thold_data', 'acknowledgment')) {
				db_execute('ALTER TABLE thold_data
					CHANGE COLUMN acknowledgement acknowledgment
					char(3) NOT NULL default ""');
			} else {
				db_execute('UPDATE thold_data
					SET acknowledgment = acknowledgement
					WHERE acknowledgment = acknowledgement');

				db_execute('ALTER TABLE thold_data DROP COLUMN acknowledgement');
			}
		}
	}

	if (cacti_version_compare($oldv, '1.2.3', '<')) {
		db_add_column('thold_data', [
			'name'     => 'data_template_hash',
			'type'     => 'varchar(32)',
			'NULL'     => true,
			'default'  => '',
			'after'    => 'graph_template_id']);

		db_add_column('thold_template', [
			'name'     => 'data_template_hash',
			'type'     => 'varchar(32)',
			'NULL'     => true,
			'default'  => '',
			'after'    => 'suggested_name']);

		db_execute('UPDATE thold_data
			SET name = "|data_source_description| [|data_source_name|]"
			WHERE name = ""');

		db_execute('UPDATE thold_template
			SET suggested_name = "|data_source_description| [|data_source_name|]"
			WHERE suggested_name = ""');

		// Update thold name from template
		db_execute('UPDATE thold_data AS td
			LEFT JOIN thold_template AS tt
			ON tt.id = td.thold_template_id
			SET td.name = IF(ISNULL(tt.suggested_name), "|data_source_description| [|data_source_name|]", tt.suggested_name)
			WHERE td.name = ""');

		// Setup the name cache with the correct information
		$tholds = db_fetch_assoc('SELECT *
			FROM thold_data
			WHERE name_cache = ""');

		if (cacti_sizeof($tholds)) {
			foreach ($tholds as $thold) {
				if ($thold['name_cache'] == '' || $thold['name'] == '') {
					if ($thold['name'] == '') {
						$thold['name'] = '|data_source_description| [|data_source_name|]';
					}

					$name = thold_expand_string($thold, $thold['name']);

					plugin_thold_log_changes($thold['id'], 'reapply_name', ['id' => $thold['id']]);

					db_execute_prepared('UPDATE thold_data
						SET name = ?, name_cache = ?
						WHERE id = ?',
						[$thold['name'], $name, $thold['id']]);
				}
			}
		}

		// Update hashes for templates if they are incorrect
		$thold_templates = array_rekey(
			db_fetch_assoc('SELECT id, name, data_template_id, data_template_name, data_source_name
				FROM thold_template
				WHERE data_template_hash = ""'),
			'id', ['name', 'data_template_id', 'data_template_name', 'data_source_name']
		);

		if (cacti_sizeof($thold_templates)) {
			foreach ($thold_templates as $thold_template_id => $t) {
				$template_hints = db_fetch_assoc_prepared('SELECT DISTINCT id, data_template_id
					FROM data_template_rrd
					WHERE data_source_name = ?
					AND local_data_id = 0',
					[$t['data_source_name']]);

				$found = false;

				if (cacti_sizeof($template_hints)) {
					foreach ($template_hints as $h) {
						$template_details = db_fetch_row_prepared('SELECT *
							FROM data_template
							WHERE id = ?
							AND name = ?',
							[$h['data_template_id'], $t['data_template_name']]);

						// Update if exact match else search
						if (cacti_sizeof($template_details)) {
							db_execute_prepared('UPDATE thold_template
								SET data_source_id = ?, data_template_hash = ?, data_template_id = ?
								WHERE id = ?',
								[$h['id'], $template_details['hash'], $template_details['id'], $thold_template_id]);

							$found = true;

							break;
						} else {
							$template_details = db_fetch_row_prepared('SELECT *
								FROM data_template
								WHERE name = ?',
								[$t['data_template_name']]);

							if (cacti_sizeof($template_details)) {
								db_execute_prepared('UPDATE thold_template
									SET data_template_hash = ?, data_template_id = ?
									WHERE id = ?',
									[$template_details['hash'], $template_details['id'], $thold_template_id]);

								$found = true;

								break;
							}
						}
					}
				}

				if (!$found) {
					cacti_log(sprintf('WARNING: Threshold Template with Name %s and ID %d Aligns with no matching Data Template', $t['name'], $thold_template_id), false, 'THOLD');
				}
			}
		}

		// Update thold data hashes
		db_execute('UPDATE thold_data AS td
			INNER JOIN thold_template AS tt
			ON tt.id = td.thold_template_id
			SET td.data_template_hash = tt.data_template_hash');
	}

	if (cacti_version_compare($oldv, '1.2.4', '<')) {
		db_add_column('thold_data', [
			'name'     => 'lastchanged',
			'type'     => 'timestamp',
			'NULL'     => false,
			'default'  => '0000-00-00',
			'after'    => 'lasttime']);

		// Last Change event in the thold_data table
		db_execute('UPDATE thold_data AS td
			LEFT JOIN (
				SELECT threshold_id, MAX(time) AS time
				FROM plugin_thold_log AS ptl
				WHERE ptl.status IN (4,3,5,0,1,6)
				GROUP BY threshold_id
			) AS ptl
			ON td.id = ptl.threshold_id
			SET td.lastchanged = IF(IFNULL(ptl.time, "") = "", "0000-00-00", FROM_UNIXTIME(ptl.time))');

		// Add switch to hardwire notification lists
		db_add_column('thold_template', [
			'name'     => 'notify_templated',
			'type'     => 'char(3)',
			'NULL'     => false,
			'default'  => 'on',
			'after'    => 'notify_warning_extra']);
	}

	thold_legacy_debug('Legacy migrations finished');
}

/**
 * Prints the version banner.
 *
 * @return void
 */
function display_version(): void {
	global $config;

	if (!function_exists('plugin_thold_version')) {
		include_once($config['base_path'] . '/plugins/thold/setup.php');
	}

	$info = plugin_thold_version();

	print 'Cacti Thold Legacy Upgrade Utility, Version ' . $info['version'] . ', ' . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * Prints the usage text.
 *
 * @return void
 */
function display_help(): void {
	display_version();

	print PHP_EOL . 'usage: upgrade_legacy.php [--dry-run] [--debug]' . PHP_EOL . PHP_EOL;
	print 'Upgrades a Thold install from version ' . THOLD_LEGACY_MINIMUM . ' up to (not including) ' . THOLD_UPGRADE_BASELINE . ',' . PHP_EOL;
	print 'which the normal plugin upgrade no longer migrates, and then runs the' . PHP_EOL;
	print 'normal upgrade to the current release. Run it from the Cacti directory.' . PHP_EOL . PHP_EOL;
	print 'Optional:' . PHP_EOL;
	print '    --dry-run  Report the installed version and the steps that would run, and change nothing.' . PHP_EOL;
	print '    --debug    Print each migration step as it runs.' . PHP_EOL . PHP_EOL;
}
