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

/**
 * Back the Cacti database doubles with a per-test in-memory database. SQLite
 * has no row locks or InnoDB engine catalog. The two-server integration test
 * exercises the actual DDL and concurrent workers.
 *
 * @param PDO $db Isolated SQLite connection.
 *
 * @return void
 */
function thold_test_sqlite_metrics(PDO $db): void {
	$db->exec("CREATE TABLE plugin_thold_api_dependencies(parent_id INT,child_id INT,PRIMARY KEY(parent_id,child_id));
		CREATE TABLE plugin_thold_metric_binding(binding_id INTEGER PRIMARY KEY,provider TEXT,revision INT,identity_hash TEXT,
			host_id INT,graph_id INT,user_id INT,metadata TEXT,definition TEXT,state TEXT,last_time INT,last_reading REAL,
			UNIQUE(provider,identity_hash));
		CREATE TABLE plugin_thold_metric_sample(id INTEGER PRIMARY KEY,binding_id INT,provider TEXT,event_time INT,revision INT,
			sample_id TEXT,digest TEXT,received INT,completed INT,status TEXT,payload TEXT,UNIQUE(provider,binding_id,sample_id));
		CREATE TABLE plugin_thold_metric_event(id INTEGER PRIMARY KEY,binding_id INT,event_time INT,revision INT,
			receipt_id INT UNIQUE,transition TEXT,reason TEXT,state TEXT,queue_id INT);
		ATTACH DATABASE ':memory:' AS information_schema;
		CREATE TABLE information_schema.TABLES(TABLE_SCHEMA TEXT DEFAULT 'main', TABLE_NAME TEXT, ENGINE TEXT DEFAULT 'InnoDB');
		INSERT INTO information_schema.TABLES(TABLE_NAME) VALUES ('plugin_thold_metric_binding'),('plugin_thold_metric_sample'),
			('plugin_thold_metric_event'),('notification_queue')");

	$method = $db instanceof PDO\Sqlite ? 'createFunction' : 'sqliteCreateFunction';
	$db->$method('DATABASE', static fn () => 'main');
	$db->$method('NOW', static fn () => time());
	$db->$method('FROM_UNIXTIME', static fn ($v) => $v);
	$db->$method('UNIX_TIMESTAMP', static fn ($v) => $v === null ? null : strtotime($v));

	foreach (['db_begin_transaction' => 'beginTransaction', 'db_commit_transaction' => 'commit',
		'db_rollback_transaction'       => 'rollBack', 'db_fetch_insert_id' => 'lastInsertId'] as $name => $method) {
		CactiStubs::willAlwaysReturn($name, static fn () => $db->$method());
	}

	foreach (['db_fetch_assoc_prepared', 'db_execute_prepared'] as $name) {
		CactiStubs::willAlwaysReturn($name, static function (string $sql) use ($name) {
			$db     = $GLOBALS['local_db_cnn_id'];
			$params = CactiStubs::$calls[array_key_last(CactiStubs::$calls)]['params'];
			$sql    = str_replace([' FOR UPDATE', ' ON DUPLICATE KEY UPDATE binding_id = binding_id'],
				['', ' ON CONFLICT DO NOTHING'], $sql);

			if ($name === 'db_execute_prepared') {
				$sql = str_replace(' LIMIT 500', '', $sql);
			}

			$statement = $db->prepare($sql);

			if (!$statement) {
				return false;
			}

			foreach ($params as $index => $value) {
				$type = $value === null ? PDO::PARAM_NULL : (is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
				$statement->bindValue($index + 1, $value, $type);
			}

			if (!$statement->execute()) {
				return false;
			}

			CactiStubs::willAlwaysReturn('db_affected_rows', $statement->rowCount());

			return $name === 'db_execute_prepared' ? true : $statement->fetchAll(PDO::FETCH_ASSOC);
		});
	}
}
