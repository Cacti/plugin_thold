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
 * Install the optional provider inbox, durable event identities and current
 * state. Only administrators provision bindings, independently of RRD IDs.
 *
 * @return void
 */
function thold_metric_schema(): void {
	$id       = ['name' => 'id', 'type' => 'bigint', 'unsigned' => true, 'NULL' => false, 'auto_increment' => true];
	$binding  = ['name' => 'binding_id', 'type' => 'bigint', 'unsigned' => true, 'NULL' => false];
	$provider = ['name' => 'provider', 'type' => 'varbinary(64)', 'NULL' => false];
	$time     = ['name' => 'event_time', 'type' => 'bigint', 'unsigned' => true, 'NULL' => false];
	$revision = ['name' => 'revision', 'type' => 'int', 'unsigned' => true, 'NULL' => false];

	api_plugin_db_table_create('thold', 'plugin_thold_metric_binding', [
		'columns' => [
			$binding, $provider, $revision,
			['name' => 'identity_hash', 'type' => 'varbinary(64)', 'NULL' => false],
			['name' => 'host_id', 'type' => 'int', 'unsigned' => true, 'NULL' => false],
			['name' => 'graph_id', 'type' => 'int', 'unsigned' => true, 'NULL' => false],
			['name' => 'user_id', 'type' => 'int', 'unsigned' => true, 'NULL' => false],
			['name' => 'metadata', 'type' => 'text', 'NULL' => false],
			['name' => 'definition', 'type' => 'text', 'NULL' => false],
			['name' => 'state', 'type' => 'text', 'NULL' => false],
			['name' => 'last_time', 'type' => 'bigint', 'unsigned' => true, 'NULL' => true],
			['name' => 'last_reading', 'type' => 'double', 'NULL' => true]
		],
		'primary'     => 'binding_id',
		'unique_keys' => [['name' => 'provider_metric', 'columns' => 'provider`, `identity_hash']],
		'type'        => 'InnoDB'
	]);

	api_plugin_db_table_create('thold', 'plugin_thold_metric_sample', [
		'columns' => [
			$id, $binding, $provider, $time, $revision,
			['name' => 'sample_id', 'type' => 'varbinary(128)', 'NULL' => false],
			['name' => 'digest', 'type' => 'varbinary(64)', 'NULL' => false],
			['name' => 'received', 'type' => 'bigint', 'unsigned' => true, 'NULL' => false],
			['name' => 'completed', 'type' => 'bigint', 'unsigned' => true, 'NULL' => true],
			['name' => 'status', 'type' => 'varchar(16)', 'NULL' => false, 'default' => ''],
			['name' => 'payload', 'type' => 'text', 'NULL' => true]
		],
		'primary'     => 'id',
		'unique_keys' => [['name' => 'receipt', 'columns' => 'provider`, `binding_id`, `sample_id']],
		'keys'        => [
			['name' => 'pending', 'columns' => 'binding_id`, `status`, `event_time`, `id'],
			['name' => 'retention', 'columns' => 'binding_id`, `completed']
		],
		'type' => 'InnoDB'
	]);

	api_plugin_db_table_create('thold', 'plugin_thold_metric_event', [
		'columns' => [
			$id, $binding, $time, $revision,
			['name' => 'receipt_id', 'type' => 'bigint', 'unsigned' => true, 'NULL' => false],
			['name' => 'transition', 'type' => 'varchar(16)', 'NULL' => false, 'default' => ''],
			['name' => 'reason', 'type' => 'varchar(32)', 'NULL' => false, 'default' => ''],
			['name' => 'state', 'type' => 'text', 'NULL' => false],
			['name' => 'queue_id', 'type' => 'bigint', 'unsigned' => true, 'NULL' => true]
		],
		'primary'     => 'id',
		'unique_keys' => [['name' => 'once_per_sample', 'columns' => 'receipt_id']],
		'keys'        => [['name' => 'history', 'columns' => 'binding_id`, `event_time`, `id']],
		'type'        => 'InnoDB'
	]);

	api_plugin_db_table_create('thold', 'plugin_thold_api_dependencies', [
		'columns' => [
			['name' => 'parent_id', 'type' => 'bigint', 'unsigned' => true, 'NULL' => false],
			['name' => 'child_id', 'type' => 'bigint', 'unsigned' => true, 'NULL' => false]
		],
		'primary' => 'parent_id`, `child_id',
		'keys'    => [['name' => 'children', 'columns' => 'child_id`, `parent_id']],
		'type'    => 'InnoDB'
	]);
}
