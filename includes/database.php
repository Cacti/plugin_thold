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

if (!defined('THOLD_UPGRADE_BASELINE')) {
	/*
	 * The oldest installed version thold_upgrade_database() migrates from. Older installs (1.0 or
	 * later) are brought up to this version by cli/upgrade_legacy.php first (#839).
	 */
	define('THOLD_UPGRADE_BASELINE', '1.5');
}

/**
 * thold_upgrade_needs_legacy - whether an installed Thold version predates the upgrade baseline and
 * so must go through cli/upgrade_legacy.php. An empty version is a fresh install, which does not.
 *
 * @param string|false|null $oldv The version recorded in plugin_config.
 *
 * @return bool
 */
function thold_upgrade_needs_legacy(string|false|null $oldv): bool {
	return $oldv != '' && cacti_version_compare($oldv, THOLD_UPGRADE_BASELINE, '<');
}

/**
 * thold_upgrade_legacy_message - the notice shown in the web interface when an install predates the
 * upgrade baseline.
 *
 * @return string
 */
function thold_upgrade_legacy_message(): string {
	return __('This Thold install is older than %s and cannot be upgraded automatically.  Run \'php plugins/thold/cli/upgrade_legacy.php\' from the Cacti directory, then reload this page.', THOLD_UPGRADE_BASELINE, 'thold');
}

/**
 * thold_upgrade_blocked_by_legacy - logs and reports an install that predates the upgrade baseline,
 * so callers can stop before registering hooks, changing the schema or pruning files.
 *
 * @param string|false|null $oldv The version recorded in plugin_config.
 *
 * @return bool True when the upgrade must not run.
 */
function thold_upgrade_blocked_by_legacy(string|false|null $oldv): bool {
	if (!thold_upgrade_needs_legacy($oldv)) {
		return false;
	}

	cacti_log('ERROR: Thold ' . $oldv . ' is older than ' . THOLD_UPGRADE_BASELINE . ' and cannot be upgraded automatically. Run \'php plugins/thold/cli/upgrade_legacy.php\' from the Cacti directory first.', false, 'THOLD');

	return true;
}

/**
 * Runs the plugin's incremental version-to-version schema and settings
 * migrations, comparing the currently installed plugin_config version
 * against the running code's version and applying each intervening
 * upgrade step. Also (re-)creates the full expected schema via
 * thold_setup_database(), so this is safe to call for both fresh
 * installs and upgrades.
 *
 * Installs older than THOLD_UPGRADE_BASELINE are refused (logged, nothing
 * changed) until cli/upgrade_legacy.php has brought them to the baseline.
 *
 * @param bool $force Whether to force re-running every migration step
 *                    from THOLD_UPGRADE_BASELINE regardless of the
 *                    recorded installed version (default false).
 *
 * @return bool|null False when the install is older than the baseline;
 *                   otherwise null.
 *
 * @global array  $config           Cacti global configuration array;
 *                                 used to locate library/plugin files
 *                                 to include.
 * @global string $database_default Reserved/declared for parity with
 *                                 other functions in this file; not
 *                                 used directly here.
 */
function thold_upgrade_database(bool $force = false): ?bool {
	global $config, $database_default;
	include_once($config['library_path'] . '/database.php');
	include_once($config['base_path'] . '/plugins/thold/setup.php');
	include_once($config['base_path'] . '/plugins/thold/includes/functions.php');

	$v = plugin_thold_version();

	$oldv = db_fetch_cell('SELECT version
		FROM plugin_config
		WHERE directory="thold"');

	// Checked before $force, so a forced repair cannot mark a legacy install current
	if (thold_upgrade_blocked_by_legacy($oldv)) {
		return false;
	}

	// One-time data changes are gated on the version actually recorded, so a forced re-run of the
	// schema migrations does not repeat them
	$recorded = $oldv;

	if ($force) {
		// Re-run every migration this file still carries
		$oldv = THOLD_UPGRADE_BASELINE;
	}

	// The schema is reconciled twice below. Core's db_column_exists() and db_table_exists() keep a
	// negative answer for the rest of the request, so unless this constant is defined the second pass
	// adds a column the first pass already added and the whole ALTER fails (#933). Core defines it the
	// same way when an install runs from the plugin manager; a page or CLI upgrade does not.
	if (!defined('IN_PLUGIN_INSTALL')) {
		define('IN_PLUGIN_INSTALL', 1);
	}

	thold_setup_database();

	db_execute('DELETE FROM settings WHERE name="plugin_thold_version"');

	if (cacti_version_compare($oldv, '1.5.1', '<')) {
		api_plugin_db_add_column('thold', 'host', [
			'name'     => 'thold_failure_count',
			'type'     => 'int(10)',
			'unsigned' => true,
			'NULL'     => false,
			'default'  => '0',
			'after'    => 'thold_host_email']);

		// Add restoral message option
		db_add_column('thold_data', [
			'name'     => 'email_body_restoral',
			'type'     => 'varchar(1024)',
			'NULL'     => false,
			'default'  => '',
			'after'    => 'email_body_warn']);

		// Add restoral message option
		db_add_column('thold_template', [
			'name'     => 'email_body_restoral',
			'type'     => 'varchar(1024)',
			'NULL'     => false,
			'default'  => '',
			'after'    => 'email_body_warn']);

		db_add_column('thold_data', [
			'name'    => 'upper_ds',
			'type'    => 'varchar(64)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'expression']);

		db_add_column('thold_template', [
			'name'    => 'upper_ds',
			'type'    => 'varchar(64)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'expression']);

		db_add_column('thold_data', [
			'name'    => 'show_units',
			'type'    => 'char(3)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'data_type']);

		db_add_column('thold_template', [
			'name'    => 'show_units',
			'type'    => 'char(3)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'data_type']);
	}

	if (cacti_version_compare($oldv, '1.5.3', '<')) {
		// Add snmp event description
		db_add_column('thold_data', [
			'name'     => 'snmp_event_description',
			'type'     => 'varchar(1000)',
			'NULL'     => true,
			'after'    => 'snmp_event_category']);

		// Add snmp event description
		db_add_column('thold_template', [
			'name'     => 'snmp_event_description',
			'type'     => 'varchar(1000)',
			'NULL'     => true,
			'after'    => 'snmp_event_category']);
	}

	if (cacti_version_compare($oldv, '1.6', '<')) {
		if (db_column_exists('thold_data', 'thold_daemon_pid')) {
			db_execute('ALTER TABLE thold_data DROP COLUMN thold_daemon_pid');
		}

		if (!db_column_exists('thold_data', 'thread_id')) {
			db_execute('ALTER TABLE thold_data
				ADD COLUMN thread_id int UNSIGNED NOT NULL default "0" AFTER id');
		}

		if (!db_column_exists('plugin_thold_daemon_data', 'time')) {
			db_execute('ALTER TABLE plugin_thold_daemon_data
				ADD COLUMN time TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
		}

		if (db_column_exists('plugin_thold_daemon_data', 'pid')) {
			db_execute('ALTER TABLE plugin_thold_daemon_data
				CHANGE COLUMN pid thread_id int(11) UNSIGNED NOT NULL default "0"');
		}

		if (db_table_exists('plugin_thold_daemon_processes')) {
			db_execute('DROP TABLE IF EXISTS plugin_thold_daemon_processes');
		}
	}

	$tables = db_fetch_assoc("SELECT DISTINCT TABLE_NAME
		FROM information_schema.COLUMNS
		WHERE TABLE_SCHEMA = SCHEMA()
		AND TABLE_NAME LIKE '%thold%'");

	if (cacti_sizeof($tables)) {
		foreach ($tables as $table) {
			$columns = db_fetch_assoc("SELECT *
				FROM information_schema.COLUMNS
				WHERE TABLE_SCHEMA=SCHEMA()
				AND TABLE_NAME='" . $table['TABLE_NAME'] . "'
				AND DATA_TYPE LIKE '%char%'
				AND COLUMN_DEFAULT IS NULL");

			if (cacti_sizeof($columns)) {
				$alter = 'ALTER TABLE `' . $table['TABLE_NAME'] . '` ';

				$i = 0;

				foreach ($columns as $column) {
					$alter .= ($i == 0 ? '' : ', ') . ' MODIFY COLUMN `' . $column['COLUMN_NAME'] . '` ' . $column['COLUMN_TYPE'] . ($column['IS_NULLABLE'] == 'NO' ? ' NOT NULL' : '') . ' DEFAULT ""';
					$i++;
				}

				db_execute($alter);
			}
		}
	}

	if (!db_column_exists('plugin_notification_lists', 'bcc_emails')) {
		db_add_column('plugin_notification_lists', [
			'name'    => 'bcc_emails',
			'type'    => 'varchar(512)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'emails']);
	}

	if (!db_column_exists('thold_data', 'skipscale')) {
		db_add_column('thold_data', [
			'name'    => 'skipscale',
			'type'    => 'char(3)',
			'NULL'    => true,
			'after'   => 'thold_hrule_warning',
			'default' => '']);
	}

	if (!db_column_exists('thold_data', 'bl_type')) {
		db_add_column('thold_data', [
			'name'    => 'bl_type',
			'type'    => 'int(3)',
			'NULL'    => false,
			'after'   => 'bl_ref_time_range',
			'default' => '0']);
	}

	if (!db_column_exists('thold_data', 'bl_reference_min')) {
		db_add_column('thold_data', [
			'name'    => 'bl_reference_min',
			'type'    => 'double',
			'NULL'    => true,
			'after'   => 'bl_alert',
			'default' => '0']);
	}

	if (!db_column_exists('thold_data', 'bl_reference_max')) {
		db_add_column('thold_data', [
			'name'    => 'bl_reference_max',
			'type'    => 'double',
			'NULL'    => true,
			'after'   => 'bl_reference_min',
			'default' => '0']);
	}

	if (!db_column_exists('thold_template', 'skipscale')) {
		db_add_column('thold_template', [
			'name'    => 'skipscale',
			'type'    => 'char(3)',
			'NULL'    => true,
			'after'   => 'thold_hrule_warning',
			'default' => '']);
	}

	if (!db_column_exists('thold_template', 'bl_type')) {
		db_add_column('thold_template', [
			'name'    => 'bl_type',
			'type'    => 'int(3)',
			'NULL'    => false,
			'after'   => 'bl_ref_time_range',
			'default' => '0']);
	}

	// The Recovered status and the severity sort look up a threshold's recent
	// restoral rows; without this key each lookup reads every log row of the threshold
	if (!db_index_exists('plugin_thold_log', 'threshold_status_time')) {
		db_add_index('plugin_thold_log', 'INDEX', 'threshold_status_time', ['threshold_id', 'status', 'time']);
	}

	if (cacti_version_compare($oldv, '1.8', '<')) {
		/*
		 * Copy the device template links once, on the real upgrade from before
		 * 1.8, so a forced upgrade does not restore links an admin removed.
		 * plugin_thold_host has no unique key, so skip pairs already present.
		 */
		if (cacti_version_compare($recorded, '1.8', '<')) {
			db_execute('INSERT INTO plugin_thold_host (host_id, thold_template_id)
				SELECT h.id, ptht.thold_template_id
				FROM host AS h
				INNER JOIN plugin_thold_host_template AS ptht
				ON h.host_template_id = ptht.host_template_id
				WHERE NOT EXISTS (
					SELECT 1
					FROM plugin_thold_host AS pth
					WHERE pth.host_id = h.id
					AND pth.thold_template_id = ptht.thold_template_id
				)');
		}

		db_add_column('plugin_notification_lists', [
			'name'    => 'enabled',
			'type'    => 'char(3)',
			'NULL'    => false,
			'default' => '',
			'after'   => 'name']
		);

		db_add_column('thold_data', [
			'name'    => 'thold_per_enabled',
			'type'    => 'char(3)',
			'NULL'    => false,
			'default' => 'on',
			'after'   => 'thold_enabled']
		);

		db_add_column('plugin_notification_lists', [
			'name'    => 'format_file',
			'type'    => 'varchar(255)',
			'NULL'    => false,
			'default' => '']
		);

		db_add_column('thold_template', [
			'name'    => 'format_file',
			'type'    => 'varchar(255)',
			'NULL'    => false,
			'default' => '']
		);

		db_add_column('thold_data', [
			'name'    => 'format_file',
			'type'    => 'varchar(255)',
			'NULL'    => false,
			'default' => '']
		);

		db_add_column('thold_template', [
			'name'     => 'graph_timespan',
			'type'     => 'int(11)',
			'unsigned' => true,
			'NULL'     => false,
			'default'  => '7',
			'after'    => 'format_file']
		);

		db_add_column('thold_data', [
			'name'     => 'graph_timespan',
			'type'     => 'int(11)',
			'unsigned' => true,
			'NULL'     => false,
			'default'  => '7',
			'after'    => 'format_file']
		);

		db_add_column('thold_template', [
			'name'     => 'units_suffix',
			'type'     => 'varchar(10)',
			'NULL'     => false,
			'default'  => '',
			'after'    => 'show_units']
		);

		db_add_column('thold_data', [
			'name'     => 'units_suffix',
			'type'     => 'varchar(10)',
			'NULL'     => false,
			'default'  => '',
			'after'    => 'show_units']
		);

		db_add_column('thold_template', [
			'name'     => 'decimals',
			'type'     => 'int(11)',
			'NULL'     => false,
			'default'  => '-1',
			'after'    => 'units_suffix']
		);

		db_add_column('thold_data', [
			'name'     => 'decimals',
			'type'     => 'int(11)',
			'NULL'     => false,
			'default'  => '-1',
			'after'    => 'units_suffix']
		);

		db_add_column('thold_template', [
			'name'     => 'bl_cf',
			'type'     => 'varchar(4)',
			'NULL'     => false,
			'default'  => 'AVG',
			'after'    => 'bl_alert']
		);

		db_add_column('thold_data', [
			'name'     => 'bl_cf',
			'type'     => 'varchar(4)',
			'NULL'     => false,
			'default'  => 'AVG',
			'after'    => 'bl_alert']
		);

		db_add_column('thold_data', [
			'name'     => 'bl_reference_avg',
			'type'     => 'double',
			'NULL'     => false,
			'default'  => '0',
			'after'    => 'bl_reference_max']
		);

		db_add_column('thold_data', [
			'name'     => 'bl_reference_last',
			'type'     => 'double',
			'NULL'     => false,
			'default'  => '0',
			'after'    => 'bl_reference_avg']
		);

		db_add_column('thold_data', [
			'name'     => 'email_subject',
			'type'     => 'varchar(128)',
			'NULL'     => false,
			'default'  => '',
			'after'    => 'persist_ack']
		);

		db_add_column('thold_template', [
			'name'     => 'email_subject',
			'type'     => 'varchar(128)',
			'NULL'     => false,
			'default'  => '',
			'after'    => 'persist_ack']
		);

		db_add_column('thold_data', [
			'name'     => 'email_subject_warn',
			'type'     => 'varchar(128)',
			'NULL'     => false,
			'default'  => '',
			'after'    => 'email_subject']
		);

		db_add_column('thold_template', [
			'name'     => 'email_subject_warn',
			'type'     => 'varchar(128)',
			'NULL'     => false,
			'default'  => '',
			'after'    => 'email_subject']
		);

		db_add_column('thold_data', [
			'name'     => 'email_subject_restoral',
			'type'     => 'varchar(128)',
			'NULL'     => false,
			'default'  => '',
			'after'    => 'email_subject_warn']
		);

		db_add_column('thold_template', [
			'name'     => 'email_subject_restoral',
			'type'     => 'varchar(128)',
			'NULL'     => false,
			'default'  => '',
			'after'    => 'email_subject_warn']
		);

		db_add_column('notification_queue', [
			'name'     => 'topic',
			'type'     => 'varchar(20)',
			'NULL'     => false,
			'default'  => '',
			'after'    => 'notification_list_id']
		);

		db_add_column('notification_queue', [
			'name'     => 'host_id',
			'type'     => 'int(11)',
			'unsigned' => true,
			'NULL'     => false,
			'default'  => '0',
			'after'    => 'object_name']
		);

		db_add_column('notification_queue', [
			'name'     => 'site_id',
			'type'     => 'int',
			'unsigned' => true,
			'NULL'     => false,
			'default'  => '0',
			'after'    => 'host_id']
		);

		db_add_column('notification_queue', [
			'name'     => 'hostname',
			'type'     => 'varchar(64)',
			'NULL'     => false,
			'default'  => '',
			'after'    => 'site_id']
		);

		db_add_column('notification_queue', [
			'name'     => 'delay_notify',
			'type'     => 'tinyint',
			'unsigned' => true,
			'NULL'     => false,
			'default'  => '0',
			'after'    => 'hostname']
		);

		db_add_column('notification_queue', [
			'name'     => 'delay_type',
			'type'     => 'varchar(10)',
			'NULL'     => false,
			'default'  => '',
			'after'    => 'delay_notify']
		);

		db_add_column('notification_queue', [
			'name'     => 'delay_start',
			'type'     => 'timestamp',
			'NULL'     => false,
			'default'  => '0000-00-00',
			'after'    => 'delay_type']
		);

		db_add_column('notification_queue', [
			'name'     => 'delay_end',
			'type'     => 'timestamp',
			'NULL'     => false,
			'default'  => '0000-00-00',
			'after'    => 'delay_start']
		);

		db_add_column('notification_queue', [
			'name'     => 'delay_clear',
			'type'     => 'tinyint(3)',
			'unsigned' => true,
			'NULL'     => false,
			'default'  => '0',
			'after'    => 'delay_end']
		);

		db_add_index('notification_queue', 'INDEX', 'topic_processed', ['topic', 'event_processed']);
		db_add_index('notification_queue', 'INDEX', 'process_id', ['process_id']);
		db_add_index('notification_queue', 'INDEX', 'object_id', ['object_id']);
		db_add_index('notification_queue', 'INDEX', 'host_id', ['host_id']);
		db_add_index('notification_queue', 'INDEX', 'hostname', ['hostname']);

		// Lists predating 1.8 had no enabled flag; once it exists, a list may be disabled on purpose
		if (cacti_version_compare($recorded, '1.8', '<')) {
			db_execute('UPDATE plugin_notification_lists SET enabled = "on"');
		}
	}

	if (cacti_version_compare($oldv, '1.8.3', '<')) {
		db_add_column('notification_queue', [
			'name'     => 'attempt_count',
			'type'     => 'int',
			'unsigned' => true,
			'NULL'     => false,
			'default'  => '0',
			'after'    => 'error_message']
		);

		db_add_column('notification_queue', [
			'name'    => 'next_attempt',
			'type'    => 'timestamp',
			'NULL'    => true,
			'default' => null,
			'after'   => 'attempt_count']
		);

		db_add_index('notification_queue', 'INDEX', 'retry_ready', ['event_processed', 'process_id', 'next_attempt']);
	}

	db_add_column('thold_data', [
		'name'     => 'external_id',
		'type'     => 'varchar(20)',
		'NULL'     => true,
		'default'  => '',
		'after'    => 'notes']
	);

	db_add_column('thold_template', [
		'name'     => 'external_id',
		'type'     => 'varchar(20)',
		'NULL'     => true,
		'default'  => '',
		'after'    => 'notes']
	);

	// Widen as thold_setup_database() defines it, NULL included, so the two do not undo each other
	db_execute('ALTER TABLE thold_data MODIFY COLUMN name varchar(255) NULL');

	api_plugin_register_hook('thold', 'device_template_change', 'thold_device_template_change', 'setup.php', true);
	api_plugin_register_hook('thold', 'settings_bottom', 'thold_settings_bottom', 'setup.php', true);

	api_plugin_register_realm('thold', 'notify_lists.php,notify_queue.php', 'Manage Notification Lists', 1);

	thold_setup_database();

	if (function_exists('api_plugin_upgrade_register')) {
		api_plugin_upgrade_register('thold');
	} else {
		db_execute_prepared('UPDATE plugin_config
			SET version = ?
			WHERE directory = "thold"',
			[$v['version']]);
	}

	return null;
}

/**
 * thold_template_association_tables - the tables that associate a threshold template with a device
 * or a device template, each with its unique key and the columns it covers.
 *
 * @return array<string, array{0: string, 1: array<int, string>}>
 */
function thold_template_association_tables(): array {
	return [
		'plugin_thold_host'          => ['host_thold_template', ['host_id', 'thold_template_id']],
		'plugin_thold_host_template' => ['host_template_thold_template', ['host_template_id', 'thold_template_id']],
	];
}

/**
 * thold_dedupe_template_associations - remove repeated device and device template associations,
 * keeping the oldest row of each, so the unique keys on those tables can be added. REPLACE INTO
 * added a new row each time while the tables had no unique key.
 *
 * @return void
 */
function thold_dedupe_template_associations(): void {
	foreach (thold_template_association_tables() as $table => [, $columns]) {
		if (!db_table_exists($table)) {
			continue;
		}

		db_execute("DELETE newer FROM $table AS newer
			INNER JOIN $table AS older
			ON newer.{$columns[0]} = older.{$columns[0]}
			AND newer.{$columns[1]} = older.{$columns[1]}
			AND newer.id > older.id");
	}
}

/**
 * thold_unique_template_associations - add the unique keys of the association tables on a Cacti
 * whose schema installer leaves an existing table as it is. Where the installer reconciles keys it
 * has added them already from the table definition.
 *
 * @return void
 */
function thold_unique_template_associations(): void {
	foreach (thold_template_association_tables() as $table => [$name, $columns]) {
		if (!db_index_exists($table, $name)) {
			db_add_index($table, 'UNIQUE INDEX', $name, $columns);
		}
	}
}

/**
 * Run a schema repair or legacy migration under the same lock as the standard upgrade.
 *
 * @param callable():?string $upgrade Return a refusal message or null on success.
 * @param string|null $expected_version Version used to plan the legacy migration, if any.
 *
 * @return string|null The reason the caller must stop, or null to continue.
 */
function thold_run_locked_upgrade(callable $upgrade, ?string $expected_version = null): ?string {
	if (!thold_upgrade_lock()) {
		return __('Another Thold upgrade is running. Try again when it has finished.', 'thold');
	}

	try {
		// Another process may have finished after the CLI listed the legacy steps.
		if ($expected_version !== null && db_fetch_cell('SELECT version FROM plugin_config WHERE directory = "thold"') !== $expected_version) {
			return 'The installed Thold version changed. Run the upgrade again.';
		}

		return $upgrade();
	} finally {
		thold_upgrade_unlock();
	}
}

/**
 * Repair a missing threshold column unless another request has already done so.
 *
 * @param string $column The column missing from thold_data.
 *
 * @return string|null The reason the caller must stop, or null to continue.
 */
function thold_repair_schema(string $column): ?string {
	return thold_run_locked_upgrade(static function () use ($column): ?string {
		// Bypass the poller's cached negative column check when rechecking under the lock.
		if (!defined('IN_PLUGIN_INSTALL')) {
			define('IN_PLUGIN_INSTALL', 1);
		}

		if (!db_column_exists('thold_data', $column) && thold_upgrade_database(true) === false) {
			return thold_upgrade_legacy_message();
		}

		return null;
	});
}

/**
 * thold_upgrade_lock - take the upgrade lock without waiting, so two page loads that both find the
 * plugin out of date do not run the upgrade at once. The lock is a task in Cacti's process registry
 * where that admits one holder across a database cluster, and a named lock otherwise.
 *
 * @return bool Whether this request holds the lock.
 */
function thold_upgrade_lock(): bool {
	include_once(__DIR__ . '/functions.php');

	$registered = thold_task_lock('upgrade', 0, 0, 3600);

	if ($registered !== null) {
		$GLOBALS['thold_upgrade_lease'] = $registered;

		return $registered;
	}

	$GLOBALS['thold_upgrade_lease'] = false;

	return (int) db_fetch_cell("SELECT GET_LOCK(CONCAT(DATABASE(), ':thold_upgrade'), 0)") === 1;
}

/**
 * thold_upgrade_unlock - release the lock taken by thold_upgrade_lock().
 *
 * @return void
 */
function thold_upgrade_unlock(): void {
	if (!empty($GLOBALS['thold_upgrade_lease'])) {
		thold_task_unlock('upgrade', 0);
	} else {
		db_fetch_cell("SELECT RELEASE_LOCK(CONCAT(DATABASE(), ':thold_upgrade'))");
	}

	unset($GLOBALS['thold_upgrade_lease']);
}

/**
 * Creates (or updates, via Cacti's schema installer) all of this
 * plugin's database tables and their columns/keys. Invoked during
 * plugin installation and as the first step of
 * thold_upgrade_database().
 *
 * @return void
 */
function thold_setup_database(): void {
	// The association tables gain unique keys below; an existing duplicate would fail that ALTER
	thold_dedupe_template_associations();

	$data              = [];
	$data['columns'][] = ['name' => 'id', 'type' => 'int(11)', 'NULL' => false, 'auto_increment' => true];
	$data['columns'][] = ['name' => 'thread_id', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'name', 'type' => 'varchar(255)', 'NULL' => true];
	$data['columns'][] = ['name' => 'name_cache', 'type' => 'varchar(150)', 'NULL' => true];
	$data['columns'][] = ['name' => 'local_data_id', 'type' => 'int(11)', 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'data_template_rrd_id', 'type' => 'int(11)', 'NULL' => false, 'unsigned' => true, 'default' => '0'];
	$data['columns'][] = ['name' => 'local_graph_id', 'type' => 'int(11)', 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'graph_template_id', 'type' => 'int(11)', 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'data_template_id', 'type' => 'int(11)', 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'data_template_hash', 'type' => 'varchar(32)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'data_source_name', 'type' => 'varchar(100)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'thold_hi', 'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'thold_low', 'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'thold_fail_trigger', 'type' => 'int(11)', 'NULL' => true, 'unsigned' => true];
	$data['columns'][] = ['name' => 'thold_fail_count', 'type' => 'int(11)', 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'time_hi', 'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'time_low',	'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'time_fail_trigger', 'type' => 'int (12)', 'NULL' => false, 'default' => 1];
	$data['columns'][] = ['name' => 'time_fail_length', 'type' => 'int (12)', 'NULL' => false, 'default' => 1];
	$data['columns'][] = ['name' => 'thold_warning_hi', 'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'thold_warning_low', 'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'thold_warning_fail_trigger', 'type' => 'int(11)', 'NULL' => true, 'unsigned' => true];
	$data['columns'][] = ['name' => 'thold_warning_fail_count', 'type' => 'int(11)', 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'time_warning_hi', 'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'time_warning_low',	'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'time_warning_fail_trigger', 'type' => 'int (12)', 'NULL' => false, 'default' => 1];
	$data['columns'][] = ['name' => 'time_warning_fail_length', 'type' => 'int (12)', 'NULL' => false, 'default' => 1];
	$data['columns'][] = ['name' => 'thold_alert', 'type' => 'int(1)', 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'prev_thold_alert', 'type' => 'int(1)', 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'thold_enabled', 'type' => "enum('on','off')", 'NULL' => false, 'default' => 'on'];
	$data['columns'][] = ['name' => 'thold_per_enabled', 'type' => 'char(3)', 'NULL' => false, 'default' => 'on'];
	$data['columns'][] = ['name' => 'thold_type', 'type' => 'int (3)', 'NULL' => false, 'default' => 0];
	$data['columns'][] = ['name' => 'bl_ref_time_range', 'type' => 'int(11)', 'NULL' => true, 'unsigned' => true];
	$data['columns'][] = ['name' => 'bl_type', 'type' => 'int (3)', 'NULL' => false, 'default' => 0];
	$data['columns'][] = ['name' => 'bl_pct_down', 'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'bl_pct_up', 'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'bl_fail_trigger', 'type' => 'int(11)', 'NULL' => true, 'unsigned' => true];
	$data['columns'][] = ['name' => 'bl_fail_count', 'type' => 'int(11)', 'NULL' => true, 'unsigned' => true];
	$data['columns'][] = ['name' => 'bl_alert', 'type' => 'int(2)', 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'bl_cf', 'type' => 'varchar(4)', 'NULL' => false, 'default' => 'AVG'];
	$data['columns'][] = ['name' => 'bl_reference_min', 'type' => 'double', 'NULL' => true, 'default' => '0'];
	$data['columns'][] = ['name' => 'bl_reference_max', 'type' => 'double', 'NULL' => true, 'default' => '0'];
	$data['columns'][] = ['name' => 'bl_reference_avg', 'type' => 'double', 'NULL' => true, 'default' => '0'];
	$data['columns'][] = ['name' => 'bl_reference_last', 'type' => 'double', 'NULL' => true, 'default' => '0'];
	$data['columns'][] = ['name' => 'bl_thold_valid', 'type' => 'int(11)', 'NULL' => false, 'default' => '0', 'unsigned' => true];
	$data['columns'][] = ['name' => 'lastread', 'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'lasttime', 'type' => 'timestamp', 'NULL' => false, 'default' => '0000-00-00 00:00:00'];
	$data['columns'][] = ['name' => 'lastchanged', 'type' => 'timestamp', 'NULL' => false, 'default' => '0000-00-00 00:00:00'];
	$data['columns'][] = ['name' => 'oldvalue', 'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'repeat_alert', 'type' => 'int(11)', 'NULL' => true, 'unsigned' => true];
	$data['columns'][] = ['name' => 'notify_extra', 'type' => 'varchar(512)', 'NULL' => true];
	$data['columns'][] = ['name' => 'notify_warning_extra', 'type' => 'varchar(512)', 'NULL' => true];
	$data['columns'][] = ['name' => 'notify_warning', 'type' => 'int(11)', 'NULL' => true, 'unsigned' => true];
	$data['columns'][] = ['name' => 'notify_alert', 'type' => 'int(11)', 'NULL' => true, 'unsigned' => true];
	$data['columns'][] = ['name' => 'snmp_event_category', 'type' => 'varchar(255)', 'NULL' => true];
	$data['columns'][] = ['name' => 'snmp_event_description', 'type' => 'varchar(1000)', 'NULL' => true];
	$data['columns'][] = ['name' => 'snmp_event_severity', 'type' => 'tinyint(1)', 'NULL' => false, 'default' => '3'];
	$data['columns'][] = ['name' => 'snmp_event_warning_severity', 'type' => 'tinyint(1)', 'NULL' => false, 'default' => '2'];
	$data['columns'][] = ['name' => 'host_id', 'type' => 'int(11)', 'NULL' => true, 'unsigned' => true];
	$data['columns'][] = ['name' => 'syslog_priority', 'type' => 'int(2)', 'NULL' => false, 'default' => '3'];
	$data['columns'][] = ['name' => 'syslog_facility', 'type' => 'int(2)', 'NULL' => true];
	$data['columns'][] = ['name' => 'syslog_enabled', 'type' => 'char(3)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'data_type', 'type' => 'int(12)', 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'show_units', 'type' => 'char(3)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'units_suffix', 'type' => 'varchar(10)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'decimals', 'type' => 'int(11)', 'NULL' => false, 'default' => '-1'];
	$data['columns'][] = ['name' => 'cdef', 'type' => 'int(11)', 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'percent_ds', 'type' => 'varchar(64)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'expression', 'type' => 'varchar(512)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'upper_ds', 'type' => 'varchar(64)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'thold_template_id', 'type' => 'int(11)', 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'template_enabled', 'type' => 'char(3)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'tcheck', 'type' => 'int(1)', 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'exempt', 'type' => 'char(3)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'acknowledgment', 'type' => 'char(3)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'thold_hrule_alert', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => true];
	$data['columns'][] = ['name' => 'thold_hrule_warning', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => true];
	$data['columns'][] = ['name' => 'skipscale', 'type' => 'char(3)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'restored_alert', 'type' => 'char(3)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'reset_ack', 'type' => 'char(3)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'persist_ack', 'type' => 'char(3)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'email_subject', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'email_subject_warn', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'email_subject_restoral', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'email_body', 'type' => 'varchar(1024)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'email_body_warn', 'type' => 'varchar(1024)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'email_body_restoral', 'type' => 'varchar(1024)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'trigger_cmd_high', 'type'=> 'varchar(512)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'trigger_cmd_low', 'type'=> 'varchar(512)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'trigger_cmd_norm', 'type'=> 'varchar(512)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'notes', 'type' => 'varchar(1024)', 'NULL' => true, 'default' => ''];
	$data['columns'][] = ['name' => 'external_id', 'type' => 'varchar(20)', 'NULL' => true, 'default' => ''];
	$data['columns'][] = ['name' => 'format_file', 'type' => 'varchar(255)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'graph_timespan', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '7'];

	$data['primary'] = 'id';
	$data['keys'][]  = ['name' => 'host_id', 'columns' => 'host_id'];
	$data['keys'][]  = ['name' => 'local_data_id', 'columns' => 'local_data_id'];
	$data['keys'][]  = ['name' => 'data_template_rrd_id', 'columns' => 'data_template_rrd_id'];
	$data['keys'][]  = ['name' => 'local_graph_id', 'columns' => 'local_graph_id'];
	$data['keys'][]  = ['name' => 'thold_template_id', 'columns' => 'thold_template_id'];
	$data['keys'][]  = ['name' => 'thold_enabled', 'columns' => 'thold_enabled'];
	$data['keys'][]  = ['name' => 'template_enabled', 'columns' => 'template_enabled'];
	$data['keys'][]  = ['name' => 'tcheck', 'columns' => 'tcheck'];
	$data['keys'][]  = ['name' => 'data_template_id', 'columns' => 'data_template_id'];
	$data['keys'][]  = ['name' => 'graph_template_id', 'columns' => 'graph_template_id'];
	$data['type']    = 'InnoDB';
	$data['comment'] = 'Threshold data';
	api_plugin_db_table_create('thold', 'thold_data', $data);

	$data              = [];
	$data['columns'][] = ['name' => 'id', 'type' => 'int(11)', 'NULL' => false, 'auto_increment' => true];
	$data['columns'][] = ['name' => 'hash', 'type' => 'varchar(32)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'name', 'type' => 'varchar(100)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'suggested_name', 'type' => 'varchar(255)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'data_template_id', 'type' => 'int(11)', 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'data_template_hash', 'type' => 'varchar(32)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'data_template_name', 'type' => 'varchar(100)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'data_source_id', 'type' => 'int(11)', 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'data_source_name', 'type' => 'varchar(100)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'data_source_friendly', 'type' => 'varchar(100)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'thold_hi', 'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'thold_low', 'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'thold_fail_trigger', 'type' => 'int(11)', 'NULL' => true, 'unsigned' => true];
	$data['columns'][] = ['name' => 'time_hi', 'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'time_low', 'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'time_fail_trigger', 'type' => 'int (12)', 'NULL' => false, 'default' => 1];
	$data['columns'][] = ['name' => 'time_fail_length', 'type' => 'int (12)', 'NULL' => false, 'default' => 1];
	$data['columns'][] = ['name' => 'thold_warning_hi', 'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'thold_warning_low', 'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'thold_warning_fail_trigger', 'type' => 'int(11)', 'NULL' => true, 'unsigned' => true];
	$data['columns'][] = ['name' => 'thold_warning_fail_count', 'type' => 'int(11)', 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'time_warning_hi', 'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'time_warning_low', 'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'time_warning_fail_trigger', 'type' => 'int (12)', 'NULL' => false, 'default' => 1];
	$data['columns'][] = ['name' => 'time_warning_fail_length', 'type' => 'int (12)', 'NULL' => false, 'default' => 1];
	$data['columns'][] = ['name' => 'thold_enabled', 'type' => "enum('on','off')", 'NULL' => false, 'default' => 'on'];
	$data['columns'][] = ['name' => 'thold_type', 'type' => 'int (3)', 'NULL' => false, 'default' => 0];
	$data['columns'][] = ['name' => 'bl_ref_time_range', 'type' => 'int(11)', 'NULL' => true, 'unsigned' => true];
	$data['columns'][] = ['name' => 'bl_type', 'type' => 'int (3)', 'NULL' => false, 'default' => 0];
	$data['columns'][] = ['name' => 'bl_pct_down', 'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'bl_pct_up', 'type' => 'varchar(100)', 'NULL' => true];
	$data['columns'][] = ['name' => 'bl_fail_trigger', 'type' => 'int(11)', 'NULL' => true, 'unsigned' => true];
	$data['columns'][] = ['name' => 'bl_fail_count', 'type' => 'int(11)', 'NULL' => true, 'unsigned' => true];
	$data['columns'][] = ['name' => 'bl_alert', 'type' => 'int(2)', 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'bl_cf', 'type' => 'varchar(4)', 'NULL' => false, 'default' => 'AVG'];
	$data['columns'][] = ['name' => 'repeat_alert', 'type' => 'int(11)', 'NULL' => true, 'unsigned' => true];
	$data['columns'][] = ['name' => 'notify_extra', 'type' => 'varchar(512)', 'NULL' => true];
	$data['columns'][] = ['name' => 'notify_warning_extra', 'type' => 'varchar(512)', 'NULL' => true];
	$data['columns'][] = ['name' => 'notify_templated', 'type' => 'char(3)', 'NULL' => false, 'default' => 'on'];
	$data['columns'][] = ['name' => 'notify_warning', 'type' => 'int(11)', 'NULL' => true, 'unsigned' => true];
	$data['columns'][] = ['name' => 'notify_alert', 'type' => 'int(11)', 'NULL' => true, 'unsigned' => true];
	$data['columns'][] = ['name' => 'snmp_event_category', 'type' => 'varchar(255)', 'NULL' => true];
	$data['columns'][] = ['name' => 'snmp_event_description', 'type' => 'varchar(1000)', 'NULL' => true];
	$data['columns'][] = ['name' => 'snmp_event_severity', 'type' => 'tinyint(1)', 'NULL' => false, 'default' => '3'];
	$data['columns'][] = ['name' => 'snmp_event_warning_severity', 'type' => 'tinyint(1)', 'NULL' => false, 'default' => '2'];
	$data['columns'][] = ['name' => 'data_type', 'type' => 'int(12)', 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'show_units', 'type' => 'char(3)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'units_suffix', 'type' => 'varchar(10)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'decimals', 'type' => 'int(11)', 'NULL' => false, 'default' => '-1'];
	$data['columns'][] = ['name' => 'cdef', 'type' => 'int(11)', 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'percent_ds', 'type' => 'varchar(64)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'expression', 'type' => 'varchar(512)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'upper_ds', 'type' => 'varchar(64)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'exempt', 'type' => 'char(3)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'thold_hrule_alert', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => true];
	$data['columns'][] = ['name' => 'thold_hrule_warning', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => true];
	$data['columns'][] = ['name' => 'skipscale', 'type' => 'char(3)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'restored_alert', 'type' => 'char(3)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'reset_ack', 'type' => 'char(3)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'persist_ack', 'type' => 'char(3)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'email_subject', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'email_subject_warn', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'email_subject_restoral', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'email_body', 'type' => 'varchar(1024)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'email_body_warn', 'type' => 'varchar(1024)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'email_body_restoral', 'type' => 'varchar(1024)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'trigger_cmd_high', 'type'=> 'varchar(512)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'trigger_cmd_low', 'type'=> 'varchar(512)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'trigger_cmd_norm', 'type'=> 'varchar(512)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'syslog_priority', 'type' => 'int(2)', 'NULL' => true];
	$data['columns'][] = ['name' => 'syslog_facility', 'type' => 'int(2)', 'NULL' => true];
	$data['columns'][] = ['name' => 'syslog_enabled', 'type' => 'char(3)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'notes', 'type' => 'varchar(1024)', 'NULL' => true, 'default' => ''];
	$data['columns'][] = ['name' => 'external_id', 'type' => 'varchar(20)', 'NULL' => true, 'default' => ''];
	$data['columns'][] = ['name' => 'format_file', 'type' => 'varchar(255)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'graph_timespan', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '7'];

	$data['primary']   = 'id';
	$data['keys'][]    = ['name' => 'id', 'columns' => 'id'];
	$data['keys'][]    = ['name' => 'data_source_id', 'columns' => 'data_source_id'];
	$data['keys'][]    = ['name' => 'data_template_id', 'columns' => 'data_template_id'];
	$data['type']      = 'InnoDB';
	$data['comment']   = 'Table of Thresholds defaults for graphs';
	api_plugin_db_table_create('thold', 'thold_template', $data);

	$data                  = [];
	$data['columns'][]     = ['name' => 'id', 'type' => 'int(12)', 'NULL' => false, 'auto_increment' => true];
	$data['columns'][]     = ['name' => 'user_id', 'type' => 'int(12)', 'NULL' => false];
	$data['columns'][]     = ['name' => 'type', 'type' => 'varchar(32)', 'NULL' => false, 'default' => ''];
	$data['columns'][]     = ['name' => 'data', 'type' => 'text', 'NULL' => false];
	$data['primary']       = 'id';
	$data['keys'][]        = ['name' => 'type', 'columns' => 'type'];
	$data['keys'][]        = ['name' => 'user_id', 'columns' => 'user_id'];
	$data['unique_keys'][] = ['name' => 'user_id_type', 'columns' => 'user_id`, `type'];
	$data['type']          = 'InnoDB';
	$data['comment']       = 'Table of Threshold contacts';
	api_plugin_db_table_create('thold', 'plugin_thold_contacts', $data);

	$data              = [];
	$data['columns'][] = ['name' => 'template_id', 'type' => 'int(12)', 'NULL' => false];
	$data['columns'][] = ['name' => 'contact_id', 'type' => 'int(12)', 'NULL' => false];
	$data['keys'][]    = ['name' => 'template_id', 'columns' => 'template_id'];
	$data['keys'][]    = ['name' => 'contact_id', 'columns' => 'contact_id'];
	$data['type']      = 'InnoDB';
	$data['comment']   = 'Table of Tholds Template Contacts';
	api_plugin_db_table_create('thold', 'plugin_thold_template_contact', $data);

	$data              = [];
	$data['columns'][] = ['name' => 'thold_id', 'type' => 'int(12)', 'NULL' => false];
	$data['columns'][] = ['name' => 'contact_id', 'type' => 'int(12)', 'NULL' => false];

	$data['keys'][]    = ['name' => 'thold_id', 'columns' => 'thold_id'];
	$data['keys'][]    = ['name' => 'contact_id', 'columns' => 'contact_id'];
	$data['type']      = 'InnoDB';
	$data['comment']   = 'Table of Tholds Threshold Contacts';
	api_plugin_db_table_create('thold', 'plugin_thold_threshold_contact', $data);

	$data              = [];
	$data['columns'][] = ['name' => 'id', 'type' => 'int(12)', 'NULL' => false, 'auto_increment' => true];
	$data['columns'][] = ['name' => 'time', 'type' => 'int(24)', 'NULL' => false];
	$data['columns'][] = ['name' => 'host_id', 'type' => 'int(10)', 'NULL' => false];
	$data['columns'][] = ['name' => 'local_graph_id', 'type' => 'int(10)', 'NULL' => false];
	$data['columns'][] = ['name' => 'threshold_id', 'type' => 'int(10)', 'NULL' => false];
	$data['columns'][] = ['name' => 'threshold_value', 'type' => 'varchar(64)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'current', 'type' => 'varchar(64)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'status', 'type' => 'int(5)', 'NULL' => false];
	$data['columns'][] = ['name' => 'type', 'type' => 'int(5)', 'NULL' => false];
	$data['columns'][] = ['name' => 'description', 'type' => 'varchar(255)', 'NULL' => false, 'default' => ''];

	$data['primary']   = 'id';
	$data['keys'][]    = ['name' => 'time', 'columns' => 'time'];
	$data['keys'][]    = ['name' => 'host_id', 'columns' => 'host_id'];
	$data['keys'][]    = ['name' => 'local_graph_id', 'columns' => 'local_graph_id'];
	$data['keys'][]    = ['name' => 'threshold_id', 'columns' => 'threshold_id'];
	$data['keys'][]    = ['name' => 'threshold_status_time', 'columns' => 'threshold_id`, `status`, `time'];
	$data['keys'][]    = ['name' => 'status', 'columns' => 'status'];
	$data['keys'][]    = ['name' => 'type', 'columns' => 'type'];
	$data['type']      = 'InnoDB';
	$data['comment']   = 'Table of All Threshold Breaches';
	api_plugin_db_table_create('thold', 'plugin_thold_log', $data);

	$data              = [];
	$data['columns'][] = ['name' => 'id', 'type' => 'int(12)', 'NULL' => false, 'auto_increment' => true];
	$data['columns'][] = ['name' => 'name', 'type' => 'varchar(128)', 'NULL' => false];
	$data['columns'][] = ['name' => 'enabled', 'type' => 'char(3)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'description', 'type' => 'varchar(512)', 'NULL' => false];
	$data['columns'][] = ['name' => 'emails', 'type' => 'varchar(512)', 'NULL' => false];
	$data['columns'][] = ['name' => 'bcc_emails', 'type' => 'varchar(512)', 'NULL' => false];
	$data['columns'][] = ['name' => 'format_file', 'type' => 'varchar(255)', 'NULL' => false, 'default' => ''];

	$data['primary']   = 'id';
	$data['type']      = 'InnoDB';
	$data['comment']   = 'Table of Notification Lists';
	api_plugin_db_table_create('thold', 'plugin_notification_lists', $data);

	api_plugin_register_hook('thold', 'host_edit_bottom', 'thold_host_edit_bottom', 'setup.php', true);
	api_plugin_register_hook('thold', 'device_top', 'thold_device_top', 'setup.php', true);

	api_plugin_db_add_column('thold', 'host', ['name' => 'thold_send_email', 'type' => 'int(10)', 'NULL' => false, 'default' => '1', 'after' => 'disabled']);
	api_plugin_db_add_column('thold', 'host', ['name' => 'thold_host_email', 'type' => 'int(10)', 'NULL' => true, 'after' => 'thold_send_email']);
	api_plugin_db_add_column('thold', 'host', ['name' => 'thold_failure_count', 'type' => 'int(10)', 'NULL' => false, 'default' => '0', 'after' => 'thold_host_email']);

	$data              = [];
	$data['columns'][] = ['name' => 'id', 'type' => 'int(12)', 'NULL' => false, 'unsigned' => true, 'auto_increment' => true];
	$data['columns'][] = ['name' => 'poller_id', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '1'];
	$data['columns'][] = ['name' => 'host_id', 'type' => 'int(12)', 'unsigned' => true, 'NULL' => false];

	$data['primary']   = 'id';
	$data['type']      = 'InnoDB';
	$data['comment']   = 'Table of Devices in a Down State';
	api_plugin_db_table_create('thold', 'plugin_thold_host_failed', $data);

	$data              = [];
	$data['columns'][] = ['name' => 'id', 'type' => 'int(11)', 'NULL' => false];
	$data['columns'][] = ['name' => 'poller_id', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '1'];
	$data['columns'][] = ['name' => 'thread_id', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'rrd_reindexed', 'type' => 'varchar(600)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'rrd_time_reindexed', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false];
	$data['columns'][] = ['name' => 'time', 'type' => 'timestamp', 'default' => 'CURRENT_TIMESTAMP', 'NULL' => false];

	$data['keys'][]    = ['name' => 'id', 'columns' => 'id`, `thread_id'];
	$data['type']      = 'InnoDB';
	$data['comment']   = 'Table of Poller Outdata needed for queued daemon processes';
	api_plugin_db_table_create('thold', 'plugin_thold_daemon_data', $data);

	$data              = [];
	$data['columns'][] = ['name' => 'id', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'auto_increment' => true];
	$data['columns'][] = ['name' => 'host_template_id', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'thold_template_id', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0'];
	$data['primary']       = 'id';
	$data['unique_keys'][] = ['name' => 'host_template_thold_template', 'columns' => 'host_template_id`, `thold_template_id'];
	$data['type']          = 'InnoDB';
	$data['comment']       = 'Table of Device Template Threshold Templates';
	api_plugin_db_table_create('thold', 'plugin_thold_host_template', $data);

	$data              = [];
	$data['columns'][] = ['name' => 'id', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'auto_increment' => true];
	$data['columns'][] = ['name' => 'host_id', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'thold_template_id', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0'];
	$data['primary']       = 'id';
	$data['unique_keys'][] = ['name' => 'host_thold_template', 'columns' => 'host_id`, `thold_template_id'];
	$data['type']          = 'InnoDB';
	$data['comment']       = 'Table of Device to Supported Threshold Templates';
	api_plugin_db_table_create('thold', 'plugin_thold_host', $data);

	thold_unique_template_associations();

	$data              = [];
	$data['columns'][] = ['name' => 'id', 'type' => 'bigint', 'unsigned' => true, 'NULL' => false, 'auto_increment' => true];
	$data['columns'][] = ['name' => 'notification_list_id', 'type' => 'int', 'unsigned' => true, 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'topic', 'type' => 'varchar(20)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'object_id', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'object_name', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'host_id', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'site_id', 'type' => 'int(11)', 'unsigned' => true, 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'hostname', 'type' => 'varchar(64)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'delay_notify', 'type' => 'tinyint', 'unsigned' => true, 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'delay_type', 'type' => 'varchar(10)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'delay_start', 'type' => 'timestamp', 'NULL' => false, 'default' => '0000-00-00'];
	$data['columns'][] = ['name' => 'delay_end', 'type' => 'timestamp', 'NULL' => false, 'default' => '0000-00-00'];
	$data['columns'][] = ['name' => 'delay_clear', 'type' => 'tinyint', 'unsigned' => true, 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'event_time', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP'];
	$data['columns'][] = ['name' => 'event_data', 'type' => 'longblob', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'error_code', 'type' => 'int', 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'error_message', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''];
	$data['columns'][] = ['name' => 'attempt_count', 'type' => 'int', 'unsigned' => true, 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'next_attempt', 'type' => 'timestamp', 'NULL' => true, 'default' => null];
	$data['columns'][] = ['name' => 'process_id', 'type' => 'int', 'unsigned' => true, 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'event_processed', 'type' => 'tinyint', 'unsigned' => true, 'NULL' => false, 'default' => '0'];
	$data['columns'][] = ['name' => 'event_processed_time', 'type' => 'timestamp', 'NULL' => false, 'default' => '0000-00-00'];
	$data['columns'][] = ['name' => 'event_processed_runtime', 'type' => 'double', 'unsigned' => true, 'NULL' => false, 'default' => '0'];
	$data['primary']   = 'id';
	$data['keys'][]    = ['name' => 'topic_processed', 'columns' => 'topic`, `event_processed'];
	$data['keys'][]    = ['name' => 'retry_ready', 'columns' => 'event_processed`, `process_id`, `next_attempt'];
	$data['keys'][]    = ['name' => 'process_id', 'columns' => 'process_id'];
	$data['keys'][]    = ['name' => 'object_id', 'columns' => 'object_id'];
	$data['keys'][]    = ['name' => 'host_id', 'columns' => 'host_id'];
	$data['keys'][]    = ['name' => 'hostname', 'columns' => 'hostname'];
	$data['type']      = 'InnoDB';
	$data['comment']   = 'Holds Transactions to be processed by Thold';
	api_plugin_db_table_create('thold', 'notification_queue', $data);

	// The Threshold Dashboard's snapshot, kept by the thold run
	include_once(__DIR__ . '/dashboard_data.php');
	thold_dash_cache_create();

	// Core's db_add_index() drops and rebuilds an index that already exists, and Cacti ships these
	foreach ([['data_local', 'data_template_id'], ['data_local', 'snmp_query_id'], ['host_snmp_cache', 'snmp_query_id']] as [$table, $column]) {
		if (!db_index_exists($table, $column)) {
			db_add_index($table, 'INDEX', $column, [$column]);
		}
	}

	// increase the size of the settings table
	db_execute("ALTER TABLE settings
		MODIFY COLUMN `value`
		varchar(4096) NOT NULL default ''");

	db_execute('ALTER TABLE plugin_thold_log
		MODIFY COLUMN current varchar(64) NOT NULL default ""');

	db_execute('UPDATE thold_data
		SET thold_enabled = "on"
		WHERE thold_template_id = 0 OR template_enabled != "on"');
}
