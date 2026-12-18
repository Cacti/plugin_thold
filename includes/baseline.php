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
 * Baseline reference statistics, exception periods and baseline evaluation.
 * Loaded by includes/functions.php; include that file rather than this one.
 */

/**
 * get_reference_types - builds a map of RRA step intervals (in seconds) eligible for a
 * 'reference' time-based lookup to their display label, based on the RRA archives configured
 * (optionally scoped to a single data source).
 *
 * @param int|string $local_data_id Optional local data source id to scope the eligible RRAs to.
 *
 * @global array $config Cacti's global configuration array.
 * @global array $timearray Poller-interval-multiple code => display label map (loaded from
 *   arrays.php).
 *
 * @return array Step-interval-in-seconds => display label map.
 */
function get_reference_types(int|string $local_data_id = 0): array {
	global $config, $timearray;

	include($config['base_path'] . '/plugins/thold/includes/arrays.php');

	$poller_interval = intval(read_config_option('poller_interval'));

	if ($poller_interval <= 0) {
		$poller_interval = 300;
	}

	$rra_steps = db_fetch_assoc('SELECT DISTINCT dsp.step * dspr.steps AS frequency
		FROM data_source_profiles AS dsp
		INNER JOIN data_source_profiles_rra AS dspr
		ON dsp.id = dspr.data_source_profile_id
		LEFT JOIN data_template_data AS dtd
		ON dtd.data_source_profile_id=dspr.data_source_profile_id
		WHERE dspr.steps > 1 ' . ($local_data_id > 0 ? 'AND dtd.local_data_id = ' . (int) $local_data_id : '') . '
		ORDER BY frequency');

	$reference_types = [];

	if (cacti_sizeof($rra_steps)) {
		foreach ($rra_steps as $rra_step) {
			$seconds = $rra_step['frequency'];
			$setting = round($rra_step['frequency'] / $poller_interval, 0);

			if (isset($timearray[$setting])) {
				$reference_types[$seconds] = $timearray[$setting];
			}
		}
	}

	return $reference_types;
}

/**
 * thold_get_ref_values - looks up a data source's historical reference value (min/max/average over
 * a past window) for baseline threshold comparisons.
 *
 * @param int|string $local_data_id The local data source id to look up.
 * @param string $data_source_name The RRD field name to look up within the statistics result.
 * @param int $current_time The current Unix timestamp the reference window is measured from.
 * @param int $prev_time How many seconds back the reference window starts.
 * @param string $avg_of_cf The consolidation function to average over.
 *
 * @return mixed The reference statistics for the data source, or false when unavailable.
 */
function thold_get_ref_values(int|string $local_data_id, string $data_source_name, int $current_time, int $prev_time, string $avg_of_cf): mixed {
	$data = thold_get_rrd_statistics($local_data_id, $current_time, $prev_time, $avg_of_cf);

	if (!isset($data[$data_source_name])) {
		return false;
	}

	return $data[$data_source_name];
}

/**
 * thold_check_exception_periods
 *
 * @to-do: This function should check 'globally' declared exceptions, like
 * holidays etc., as well as exceptions bound to the specific $local_data_id. $local_data_id
 * should inherit exceptions that are assigned on the higher level (i.e. device).
 *
 * @param int|string $local_data_id
 * @param int        $ref_time
 * @param int        $ref_range
 *
 * @return bool
 */
function thold_check_exception_periods(int|string $local_data_id, int $ref_time, int $ref_range): bool {
	// TO-DO
	// Check if the reference time falls into global exceptions
	// Check if the current time falls into global exceptions
	// Check if $local_data_id + $data_template_rrd_id have an exception (again both reference time and current time)
	// Check if there are inheritances

	// More on the exception concept:
	// -Exceptions can be one time and recurring
	// -Exceptions can be global and assigned to:
	// 	-templates
	//	-devices
	//	-data sources
	//

	return false;
}

/**
 * thold_check_baseline -
 * Should be called after hard limits have been checked and only when they are OK
 *
 * The function "goes back in time" $ref_time seconds and retrieves the data
 * for $ref_range seconds. Then it finds minimum and maximum values and calculates
 * allowed deviations from those values.
 *
 * @param int|string            $local_data_id    - the data source to check the data
 * @param string                $data_source_name - the data source name to gather data from
 * @param float|int|string|null $current_value    - the current data source value
 * @param array                 $thold_data       - The thold data structure
 *
 * @return integer - integer value that indicates status
 *                 -2 if the exception is active
 *                 -1 if the reference value is not available
 *                 0 if the current value is within the boundaries
 *                 1 if the current value is below the calculated threshold
 *                 2 if the current value is above the calculated threshold
 */
function thold_check_baseline(int|string $local_data_id, string $data_source_name, float|int|string|null $current_value, array &$thold_data): int {
	global $debug;

	$now = time();

	$poller_interval = read_config_option('poller_interval');

	if (empty($poller_interval)) {
		$poller_interval = 300;
	}

	$current_time = time() - $poller_interval;
	$prev_time    = $current_time - $thold_data['bl_ref_time_range'];
	$avg_of_cf    = '';

	if ($thold_data['bl_type'] < 4) {
		if ($thold_data['bl_ref_time_range'] > 86400 * 2) {
			$current_time = $prev_time + 86400;
		} elseif ($thold_data['bl_ref_time_range'] > 3600 * 2) {
			$current_time = $prev_time + 3600;
		} else {
			$current_time = $prev_time;
		}
	} elseif ($thold_data['bl_type'] == 5 || $thold_data['bl_type'] == 7) {
		$avg_of_cf = $thold_data['bl_cf'];
	}

	$ref_values = thold_get_ref_values($thold_data['local_data_id'], $data_source_name, $current_time, $prev_time, $avg_of_cf);

	/*
	 * rrdtool prints nan for a reference window with no data. Statistics the
	 * RRD has no archive for are filled in as 0, so a single nan already
	 * means the window is empty.
	 */
	if ($ref_values === false || cacti_sizeof($ref_values) == 0 || in_array(false, array_map('is_numeric', $ref_values), true)) {
		cacti_log(sprintf('WARNING: RRDtool was unable to return any reference values to TH[%s]', $thold_data['id']), false, 'THOLD');

		return -1;
	}

	$ref_value_min  = 0;
	$ref_value_max  = 0;
	$ref_value_avg  = 0;
	$ref_value_last = 0;
	$ref_value_cfa  = 0;

	if (isset($ref_values['MIN'])) {
		$ref_value_min = $ref_values['MIN'];
	}

	if (isset($ref_values['MAX'])) {
		$ref_value_max = $ref_values['MAX'];
	}

	if (isset($ref_values['AVG'])) {
		$ref_value_avg = $ref_values['AVG'];
	}

	if (isset($ref_values['LAST'])) {
		$ref_value_last = $ref_values['LAST'];
	}

	if (isset($ref_values['CFA'])) {
		$ref_value_cfa = $ref_values['CFA'];
	}

	if ($thold_data['cdef'] > 0 && $thold_data['data_type'] == 1) {
		if ($ref_value_min == '-nan' || $ref_value_max == '-nan' || $ref_value_avg == '-nan') {
			cacti_log("WARNING: CDEF values are -nan: MIN $ref_value_min MAX $ref_value_max AVG $ref_value_avg LAST $ref_value_last " .
				" Threshold {$thold_data['id']}:{$thold_data['name_cache']} :" . __FILE__ . ' ' . __FUNCTION__ . ':' . __LINE__, false, 'THOLD');
		}

		$ref_value_min  = thold_build_cdef($thold_data['cdef'], $ref_value_min, $thold_data['local_data_id'], $thold_data['data_template_rrd_id']);
		$ref_value_max  = thold_build_cdef($thold_data['cdef'], $ref_value_max, $thold_data['local_data_id'], $thold_data['data_template_rrd_id']);
		$ref_value_avg  = thold_build_cdef($thold_data['cdef'], $ref_value_avg, $thold_data['local_data_id'], $thold_data['data_template_rrd_id']);
		$ref_value_last = thold_build_cdef($thold_data['cdef'], $ref_value_last, $thold_data['local_data_id'], $thold_data['data_template_rrd_id']);
		$ref_value_cfa  = thold_build_cdef($thold_data['cdef'], $ref_value_cfa, $thold_data['local_data_id'], $thold_data['data_template_rrd_id']);
	}

	db_execute_prepared('UPDATE thold_data
		SET bl_reference_min = ?, bl_reference_max = ?, bl_reference_avg = ?, bl_reference_last = ?
		WHERE id = ?',
		[$ref_value_min, $ref_value_max, $ref_value_avg, $ref_value_last, $thold_data['id']]);

	$blt_low  = '';
	$blt_high = '';

	// Types 5 and 7 band the CF average, or the plain average when no CF is chosen or the RRD holds none for it
	$ref_value_of_cf = isset($ref_values['CFA']) ? $ref_value_cfa : $ref_value_avg;

	// setup for CF based deviations; an unset CF leaves no reference value
	$ref_value = '';

	switch($thold_data['bl_cf']) {
		case 'AVG':
			$ref_value = $ref_value_avg;

			break;
		case 'MIN':
			$ref_value = $ref_value_min;

			break;
		case 'MAX':
			$ref_value = $ref_value_max;

			break;
		case 'LAST':
			$ref_value = $ref_value_last;

			break;
	}

	/**
	 * Baseline types
	 *
	 * 0 - % Deviation of Min/Max from Time in the past 'LAST'
	 * 1 - % Deviation of CF in the past
	 * 2 - Absolute Value Deviation of Min/Max from Time in the past
	 * 3 - Absolute Value Deviation of CF from Time in the past
	 * 4 - % Deviation from Floating Average of over the time period
	 * 5 - % Deviation from Floating Average of CF over time period
	 * 6 - Absolute Value Deviation of Floating Average over the time period
	 * 7 - Absolute Value Deviation of CF over the time period
	 */
	if ($thold_data['bl_type'] == 0) {
		if ($thold_data['bl_pct_down'] != '' && is_numeric($ref_value_min)) {
			$blt_low  = $ref_value_min - (abs($ref_value_min) * $thold_data['bl_pct_down'] / 100);
		}

		if ($thold_data['bl_pct_up'] != '' && is_numeric($ref_value_max)) {
			$blt_high = $ref_value_max + (abs($ref_value_max) * $thold_data['bl_pct_up'] / 100);
		}
	} elseif ($thold_data['bl_type'] == 1) {
		if ($thold_data['bl_pct_down'] != '' && is_numeric($ref_value)) {
			$blt_low  = $ref_value - (abs($ref_value) * $thold_data['bl_pct_down'] / 100);
		}

		if ($thold_data['bl_pct_up'] != '' && is_numeric($ref_value)) {
			$blt_high = $ref_value + (abs($ref_value) * $thold_data['bl_pct_up'] / 100);
		}
	} elseif ($thold_data['bl_type'] == 2) {
		if ($thold_data['bl_pct_down'] != '' && is_numeric($ref_value_min)) {
			$blt_low  = $ref_value_min - $thold_data['bl_pct_down'];
		}

		if ($thold_data['bl_pct_up'] != '' && is_numeric($ref_value_max)) {
			$blt_high = $ref_value_max + $thold_data['bl_pct_up'];
		}
	} elseif ($thold_data['bl_type'] == 3) {
		if ($thold_data['bl_pct_down'] != '' && is_numeric($ref_value)) {
			$blt_low  = $ref_value - $thold_data['bl_pct_down'];
		}

		if ($thold_data['bl_pct_up'] != '' && is_numeric($ref_value)) {
			$blt_high = $ref_value + $thold_data['bl_pct_up'];
		}
	} elseif ($thold_data['bl_type'] == 4) {
		if ($thold_data['bl_pct_down'] != '' && is_numeric($ref_value_avg)) {
			$blt_low  = $ref_value_avg - (abs($ref_value_avg) * $thold_data['bl_pct_down'] / 100);
		}

		if ($thold_data['bl_pct_up'] != '' && is_numeric($ref_value_avg)) {
			$blt_high = $ref_value_avg + (abs($ref_value_avg) * $thold_data['bl_pct_up'] / 100);
		}
	} elseif ($thold_data['bl_type'] == 5) {
		if ($thold_data['bl_pct_down'] != '' && is_numeric($ref_value_of_cf)) {
			$blt_low  = $ref_value_of_cf - (abs($ref_value_of_cf) * $thold_data['bl_pct_down'] / 100);
		}

		if ($thold_data['bl_pct_up'] != '' && is_numeric($ref_value_of_cf)) {
			$blt_high = $ref_value_of_cf + (abs($ref_value_of_cf) * $thold_data['bl_pct_up'] / 100);
		}
	} elseif ($thold_data['bl_type'] == 6) {
		if ($thold_data['bl_pct_down'] != '' && is_numeric($ref_value_avg)) {
			$blt_low  = $ref_value_avg - $thold_data['bl_pct_down'];
		}

		if ($thold_data['bl_pct_up'] != '' && is_numeric($ref_value_avg)) {
			$blt_high = $ref_value_avg + $thold_data['bl_pct_up'];
		}
	} else {
		if ($thold_data['bl_pct_down'] != '' && is_numeric($ref_value_of_cf)) {
			$blt_low  = $ref_value_of_cf - $thold_data['bl_pct_down'];
		}

		if ($thold_data['bl_pct_up'] != '' && is_numeric($ref_value_of_cf)) {
			$blt_high = $ref_value_of_cf + $thold_data['bl_pct_up'];
		}
	}

	// Cache the calculated or empty values
	$thold_data['thold_low']      = $blt_low;
	$thold_data['thold_hi']       = $blt_high;
	$thold_data['bl_thold_valid'] = 0;

	$failed = 0;

	// Check low boundary
	if ($blt_low != '' && $current_value < $blt_low) {
		$failed = 1;
	}

	// Check up boundary
	if ($failed == 0 && $blt_high != '' && $current_value > $blt_high) {
		$failed = 2;
	}

	if ($debug) {
		print 'Local Data Id: ' . $local_data_id . ':' . $thold_data['data_template_rrd_id'] . "\n";
		print 'Ref. values count: ' . (isset($ref_values) ? cacti_count($ref_values) : 'N/A') . "\n";
		print 'Ref. value (min): ' . (isset($ref_value_min) ? $ref_value_min : 'N/A') . "\n";
		print 'Ref. value (max): ' . (isset($ref_value_max) ? $ref_value_max : 'N/A') . "\n";
		print 'Cur. value: ' . $current_value . "\n";
		print 'Low bl thresh: ' . $blt_low . "\n";
		print 'High bl thresh: ' . $blt_high . "\n";
		print 'Check against baseline: ';

		switch($failed) {
			case 0:
				print 'OK';

				break;
			case 1:
				print 'FAIL: Below baseline threshold!';

				break;
			case 2:
				print 'FAIL: Above baseline threshold!';

				break;
		}
		print "\n";
		print "------------------\n";
	}

	return $failed;
}

/**
 * get_bl_type - renders a baseline threshold type's abbreviated display label, substituting the
 * configured consolidation function into types that reference one.
 *
 * @param int|string $type The baseline type code (0-7).
 * @param string $cf The consolidation function name to substitute into TIP/AOT-style labels.
 *
 * @global array $bl_types Baseline type code => full display label map.
 *
 * @return string The abbreviated display label for the type.
 */
function get_bl_type(int|string $type, string $cf): string {
	global $bl_types;

	switch($type) {
		case '0':
		case '2':
		case '4':
		case '6':
			return str_replace(['Deviation', 'Absolute'], ['Dev', 'Abs'], $bl_types[$type]);
		case '1':
			return __('%% Dev [TIP:%s]', $cf, 'thold');
		case '3':
			return __('Abs Val [TIP:%s]', $cf, 'thold');
		case '5':
			return __('%% Dev [AOT:%s]', $cf, 'thold');
		case '7':
			return __('Abs Val [AOT:%s]', $cf, 'thold');
	}

	return '';
}

/**
 * Determine whether a baseline type expresses its deviation as a percentage.
 *
 * Percentage baseline types are 0, 1 (TIP) and 4, 5 (AOT); types 2, 3, 6, 7
 * are absolute value deviations.
 *
 * @param int|string $type Baseline type code.
 *
 * @return bool True when the baseline deviation is a percentage.
 */
function thold_baseline_is_percent(int|string $type): bool {
	return in_array((int) $type, [0, 1, 4, 5], true);
}

/**
 * Format a baseline threshold bound and its deviation suffix consistently.
 *
 * @param int|string   $bl_type      Baseline type code.
 * @param mixed        $bound        Calculated baseline bound value.
 * @param mixed        $deviation    Configured baseline deviation value.
 * @param int|string|null $decimals     Decimal precision.
 * @param int|string      $baseu        RRD base value (1000 or 1024).
 * @param bool|string     $suffix       Unit suffix flag for the bound.
 * @param bool            $show_units   Whether to include unit suffix on the bound.
 * @param string          $units_suffix Explicit unit suffix string.
 * @param string          $empty_label  Fallback text when the bound/deviation is empty.
 *
 * @return string Formatted bound and deviation string.
 */
function thold_format_baseline_bound(int|string $bl_type, mixed $bound, mixed $deviation, int|string|null $decimals, int|string $baseu, bool|string $suffix, bool $show_units, string $units_suffix, string $empty_label = '-'): string {
	if ($bound === '' || $bound === null) {
		return $empty_label;
	}

	$formatted_bound = thold_format_number($bound, $decimals, $baseu, $suffix, $show_units, $units_suffix);

	if ($formatted_bound === '' || $formatted_bound === '-') {
		return $empty_label;
	}

	$is_pct        = thold_baseline_is_percent($bl_type);
	$formatted_dev = thold_format_number($deviation, $decimals, $baseu, false, $is_pct ? false : $show_units, $is_pct ? '' : $units_suffix);

	return $formatted_bound . ' [ ' . $formatted_dev . ($is_pct ? ' %' : '') . ' ]';
}

/**
 * thold_get_rrd_statistics - given the local_data_id, the data source name, the interval and
 *   consolidation function.  Return some statistics to the caller.
 *
 * @param int|string $local_data_id The local_data_id of the data source.
 * @param int        $current_time  The end time for the RRDtool call.
 * @param int        $prev_time     The start time for the RRDtool call.
 * @param string     $avg_of_cf     Get the Average of the chosen CF.
 *
 * @return array|false The value requested by the caller, or false on failure.
 */
function thold_get_rrd_statistics(int|string $local_data_id, int $current_time, int $prev_time, string $avg_of_cf): array|false {
	global $config;

	$use_proxy = (read_config_option('storage_location') ? true : false);

	$rrdfile = db_fetch_cell_prepared('SELECT rrd_path
		FROM poller_item
		WHERE local_data_id = ?',
		[$local_data_id]);

	if ($rrdfile == '' || !thold_rrd_path_is_safe($rrdfile)) {
		return false;
	}

	if ($use_proxy) {
		$file_exists = rrdtool_execute('file_exists ' . thold_rrd_path_argument($rrdfile), true, RRDTOOL_OUTPUT_BOOLEAN, false, 'THOLD');
	} else {
		clearstatcache();
		$file_exists = file_exists($rrdfile);
	}

	// don't attempt to get information if the file does not exist
	if ($file_exists) {
		$info = rrdtool_execute('info ' . thold_rrd_path_argument($rrdfile), false, RRDTOOL_OUTPUT_STDOUT, false, 'THOLD');

		// don't do anything if RRDfile did not return data
		if ($info != '') {
			$info_array = explode("\n", $info);

			$average = false;
			$max     = false;
			$min     = false;
			$last    = false;
			$dsnames = [];

			/* figure out what is in this RRDfile.  Assume CF Uniformity as Cacti does not allow async rrdfiles.
			 * also verify the consolidation functions in the RRDfile for average and max calculations.
			 */
			if (cacti_sizeof($info_array)) {
				foreach ($info_array as $line) {
					if (substr_count($line, 'ds[')) {
						$parts  = explode(']', $line);
						$parts2 = explode('[', $parts[0]);

						$dsnames[trim($parts2[1])] = 1;
					} elseif (substr_count($line, '.cf')) {
						$parts = explode('=', $line);

						if (substr_count($parts[1], 'AVERAGE')) {
							$average = true;
						} elseif (substr_count($parts[1], 'MAX')) {
							$max = true;
						} elseif (substr_count($parts[1], 'MIN')) {
							$min = true;
						} elseif (substr_count($parts[1], 'LAST')) {
							$last = true;
						}
					} elseif (substr_count($line, 'step')) {
						$parts = explode('=', $line);

						$poller_interval = trim($parts[1]);
					}
				}
			}

			// create the command syntax to get data
			// assume that an RRDfile has not more than 62 data sources
			$defs     = 'abcdefghijklmnopqrstuvwxyz012345789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
			$i        = 0;
			$j        = 0;
			$def      = '';
			$command  = '';
			$dsvalues = [];

			// escape the file name if on Windows
			if ($config['cacti_server_os'] != 'unix') {
				$rrdfile = str_replace(':', '\\:', $rrdfile);
			}

			// the RRA consolidation function to average for the baseline, when the RRDfile has one
			$cfa_present = ['AVG' => $average, 'MAX' => $max, 'MIN' => $min, 'LAST' => $last];
			$cfa_names   = ['AVG' => 'AVERAGE', 'MAX' => 'MAX', 'MIN' => 'MIN', 'LAST' => 'LAST'];
			$cfa         = !empty($cfa_present[$avg_of_cf]) ? $cfa_names[$avg_of_cf] : '';

			// setup the graph command by parsing through the internal data source names
			if (cacti_sizeof($dsnames)) {
				foreach ($dsnames as $dsname => $present) {
					if ($average) {
						$def .= 'DEF:' . $defs[$j] . $defs[$i] . '="' . $rrdfile . '":' . $dsname . ':AVERAGE ';
						$command .= ' VDEF:' . $defs[$j] . $defs[$i] . '_out=' . $defs[$j] . $defs[$i] . ',AVERAGE PRINT:' . $defs[$j] . $defs[$i] . '_out:%lf';
						$i++;
					}

					if ($max) {
						$def .= 'DEF:' . $defs[$j] . $defs[$i] . '="' . $rrdfile . '":' . $dsname . ':MAX ';
						$command .= ' VDEF:' . $defs[$j] . $defs[$i] . '_out=' . $defs[$j] . $defs[$i] . ',MAXIMUM PRINT:' . $defs[$j] . $defs[$i] . '_out:%lf';
						$i++;
					}

					if ($min) {
						$def .= 'DEF:' . $defs[$j] . $defs[$i] . '="' . $rrdfile . '":' . $dsname . ':MIN ';
						$command .= ' VDEF:' . $defs[$j] . $defs[$i] . '_out=' . $defs[$j] . $defs[$i] . ',MINIMUM PRINT:' . $defs[$j] . $defs[$i] . '_out:%lf';
						$i++;
					}

					if ($last) {
						$def .= 'DEF:' . $defs[$j] . $defs[$i] . '="' . $rrdfile . '":' . $dsname . ':LAST ';
						$command .= ' VDEF:' . $defs[$j] . $defs[$i] . '_out=' . $defs[$j] . $defs[$i] . ',LAST PRINT:' . $defs[$j] . $defs[$i] . '_out:%lf';
						$i++;
					}

					// The CF average is printed per data source, in the same slot $position assigns it below.
					if ($cfa != '') {
						$def .= 'DEF:' . $defs[$j] . $defs[$i] . '="' . $rrdfile . '":' . $dsname . ':' . $cfa . ' ';
						$command .= ' VDEF:' . $defs[$j] . $defs[$i] . '_cfa=' . $defs[$j] . $defs[$i] . ',AVERAGE PRINT:' . $defs[$j] . $defs[$i] . '_cfa:%lf';
						$i++;
					}

					if ($i > 50) {
						$j++;
						$i = 0;
					}
				}
			}

			// now execute the graph command
			$stats_cmd = 'graph x --start ' . $prev_time . ' --end ' . $current_time . ' ' . trim($def) . ' ' . trim($command);

			// uncomment for diagnostics
			// cacti_log($stats_cmd, false, 'THOLD');

			$xport_data = rrdtool_execute($stats_cmd, false, RRDTOOL_OUTPUT_STDOUT, false, 'THOLD');

			$position   = [];
			$position[] = ['RETURN' => 'RETURN'];

			// initialize the array of return values
			foreach ($dsnames as $dsname => $present) {
				$dsvalues[$dsname]['AVG']  = 0;
				$dsvalues[$dsname]['MAX']  = 0;
				$dsvalues[$dsname]['MIN']  = 0;
				$dsvalues[$dsname]['LAST'] = 0;

				// Only a CF the RRD holds is printed; without one no CF average is returned
				if ($cfa != '') {
					$dsvalues[$dsname]['CFA'] = 0;
				}

				if ($average) {
					$position[] = [$dsname => 'AVG'];
				}

				if ($max) {
					$position[] = [$dsname => 'MAX'];
				}

				if ($min) {
					$position[] = [$dsname => 'MIN'];
				}

				if ($last) {
					$position[] = [$dsname => 'LAST'];
				}

				if ($cfa != '') {
					$position[] = [$dsname => 'CFA'];
				}
			}

			// process the xport array and return average and peak values
			if ($xport_data != '') {
				$xport_array = explode("\n", $xport_data);
				// print_r($xport_array);

				if (cacti_sizeof($xport_array)) {
					foreach ($xport_array as $index => $line) {
						if ($line == '') {
							continue;
						}

						if ($index > 0) {
							// Catch the last line
							if (substr($line, 0, 2) == 'OK') {
								$line  = trim($line, ' OK');
								$parts = explode(' ', $line);
								// print $line . PHP_EOL;

								foreach ($parts as $line) {
									$sparts = explode(':', $line);

									switch($sparts[0]) {
										case 'u':
											$user_time = $sparts[1];

											break;
										case 's':
											$system_time = $sparts[1];

											break;
										case 'r':
											$real_time = $sparts[1];

											break;
									}
								}

								break;
							} else {
								foreach ($position[$index] as $dsname => $stat) {
									$dsvalues[$dsname][$stat] = trim($line);
								}
							}
						}
					}

					return $dsvalues;
				}
			}
		}
	}

	return false;
}
