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
 * The daemon child must reconnect on a connection of its own (#711).
 *
 * thold_daemon.php closes its connection, forks, and the child reconnects
 * while the parent exits. With persistent PDO connections (the include/
 * global.php default when config.php does not set $database_persist), the
 * child's "new" connection came back from the pool it inherited, i.e. the
 * parent's socket, which died with the parent: every query then failed with
 * "MySQL server has gone away". The script runs at top level, so this checks
 * its source.
 */
final class DaemonReconnectTest extends TestCase {
	/**
	 * The body of the forked-child branch in thold_daemon.php.
	 *
	 * @return string
	 */
	private function childBranch() {
		$source = file_get_contents(dirname(__DIR__, 2) . '/thold_daemon.php');

		$start = strpos($source, 'if ($pid == 0) {');
		$this->assertNotFalse($start, 'thold_daemon.php no longer has the forked-child branch');

		$end = strpos($source, '} else {', $start);
		$this->assertNotFalse($end);

		return substr($source, $start, $end - $start);
	}

	/**
	 * @return void
	 */
	public function testTheChildTurnsOffPersistentConnectionsBeforeReconnecting(): void {
		$branch = $this->childBranch();

		$persist   = strpos($branch, '$database_persist = false;');
		$reconnect = strpos($branch, 'db_connect_real(');

		$this->assertNotFalse($reconnect, 'the child no longer reconnects');
		$this->assertNotFalse($persist, 'the child reconnects without turning off persistent connections');
		$this->assertLessThan($reconnect, $persist);
	}

	/**
	 * The worker's reconnect passes the arguments in db_connect_real()'s
	 * order, as the daemon does: $database_ssl went in as the retry count and
	 * the SSL key, certificate and CA were dropped (#979).
	 *
	 * @return void
	 */
	public function testTheWorkerReconnectsWithTheDaemonsArguments(): void {
		$source = file_get_contents(dirname(__DIR__, 2) . '/thold_process.php');

		$this->assertMatchesRegularExpression('/db_connect_real\(\$database_hostname, \$database_username, \$database_password, \$database_default, \$database_type, \$database_port, \$database_retries, \$database_ssl, \$database_ssl_key, \$database_ssl_cert, \$database_ssl_ca\)/', $source);
	}

	/**
	 * The daemon now treats every worker without a recent heartbeat as hung,
	 * so a worker draining a backlog reports in after each batch, not only
	 * when its queue is empty.
	 *
	 * @return void
	 */
	public function testTheWorkerHeartbeatsAfterEveryBatch(): void {
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/thold_process.php');

		$this->assertSame(1, preg_match('/while \(cacti_sizeof\(\$ids = thold_daemon_queue_batch_ids\(.*?\n\t\t\}\n/s', $source, $batch_loop));
		$this->assertStringContainsString("heartbeat_process('thold', thold_daemon_task_name('child'), \$thread);", $batch_loop[0]);
	}
}
