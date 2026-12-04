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
 * A stub of a Cacti core function takes the same parameters as the core
 * function, so a call the plugin makes with the core signature also fits the
 * stub. notify_queue.php calls get_daysfromtime() with four arguments.
 */
final class CoreStubSignatureTest extends TestCase {
	/**
	 * @return void
	 */
	public function testGetDaysFromTimeTakesTheCoreParameters(): void {
		$function = new ReflectionFunction('get_daysfromtime');

		$this->assertSame(
			['time', 'secs', 'pad', 'format', 'all'],
			array_map(static function (ReflectionParameter $parameter) {
				return $parameter->getName();
			}, $function->getParameters())
		);
		$this->assertSame(1, $function->getNumberOfRequiredParameters());
	}
}
