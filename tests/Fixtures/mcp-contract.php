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

// Only the optional host's error contract; normal threshold operation does not load it.
if (!class_exists('AbilitiesError')) {
	class AbilitiesError extends RuntimeException {
		public function __construct(public string $status, public string $reason) {
			parent::__construct($reason);
		}
	}
}

if (!function_exists('is_realm_allowed')) {
	function is_realm_allowed($realm, $check_user = false) {
		CactiStubs::record('is_realm_allowed', '', [$realm, $check_user]);

		return CactiStubs::nextReturn('is_realm_allowed', false);
	}
}
