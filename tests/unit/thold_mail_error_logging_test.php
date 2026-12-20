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
 * A failed send is logged in the default delivery mode (#754).
 *
 * thold_mail() returns mailer()'s error, but none of its callers look at the
 * return value. The send-separately mode logged each failure itself; the
 * default mode, which sends one message to every recipient, did not, so an
 * SMTP failure left no trace in the Cacti log.
 */

function thold_test_thold_mail_error_logging_send() {
		$host = ['id' => 2];
	
		return thold_mail('ops@example.org,noc@example.org', '', '', 'ALERT: CPU', 'CPU is high', [], [], 0, $host);

}

function thold_test_thold_mail_error_logging_failureLog() {
		return array_values(array_filter(CactiStubs::$log, function ($line) {
			return strpos($line, 'Sending Email Failed') !== false;
		}));

}

beforeAll(function () {
		thold_load_source('includes/functions.php');
	
});

beforeEach(function () {
		CactiStubs::$configOptions['thold_from_email'] = 'cacti@example.org';
		CactiStubs::$configOptions['thold_from_name']  = 'Cacti';
	
});

it('a failed send is logged', function () {
		CactiStubs::willReturn('mailer', 'SMTP Error: Could not connect to SMTP host.');

		expect(thold_test_thold_mail_error_logging_send())->toBe('SMTP Error: Could not connect to SMTP host.');
		expect(thold_test_thold_mail_error_logging_failureLog())->toBe(["ERROR: Sending Email Failed To:ops@example.org,noc@example.org Subject:ALERT: CPU.  Error was:'SMTP Error: Could not connect to SMTP host.'"]);
	
});

it('a successful send logs no failure', function () {
		expect(thold_test_thold_mail_error_logging_send())->toBe('');
		expect(thold_test_thold_mail_error_logging_failureLog())->toBe([]);
	
});
