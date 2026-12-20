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

/*
 * Stands in for Cacti's lib/reports.php, which thold_mail() loads when it is
 * given a format file. The format named is echoed into a wrapper around the
 * <REPORT> tag, so a test can see which format file a message was built with.
 */
if (!function_exists('reports_load_format_file')) {
	/**
	 * @param string $format_file
	 * @param mixed  $output
	 * @param bool   $report_tag_included
	 * @param mixed  $theme
	 *
	 * @return bool
	 */
	function reports_load_format_file($format_file, &$output, &$report_tag_included, &$theme) {
		$output              = '<div data-format="' . $format_file . '"><REPORT></div>';
		$report_tag_included = true;

		return true;
	}
}
