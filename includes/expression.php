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
 * The RPN expression engine, expression/percent/lower-upper value calculation and CDEF evaluation.
 * Loaded by includes/functions.php; include that file rather than this one.
 */

/**
 * thold_expression_rpn_pop - pops and returns the top value off an RPN evaluation stack,
 * flagging the shared RPN error state when the stack is empty.
 *
 * @param array<int, mixed> &$stack The RPN operand stack, modified in place.
 *
 * @global bool $rpn_error Set to true when the stack is unexpectedly empty.
 *
 * @return mixed The popped value, or false if the stack was empty.
 */
function thold_expression_rpn_pop(array &$stack): mixed {
	global $rpn_error;

	if (cacti_sizeof($stack)) {
		return array_pop($stack);
	} else {
		$rpn_error = true;

		return false;
	}
}

/**
 * thold_rpn_math_binary - safely evaluates a binary arithmetic operation
 * without using eval(). The operator must be one of the whitelisted RPN
 * math tokens (+, -, *, /, %, ^).
 *
 * @param string $operator The arithmetic operator
 * @param int|float|string $v2       The left operand (validated numeric)
 * @param int|float|string $v1       The right operand (validated numeric)
 *
 * @return int|float The result of the operation
 */
function thold_rpn_math_binary(string $operator, int|float|string $v2, int|float|string $v1): int|float {
	global $rpn_error;

	switch ($operator) {
		case '+':
			return $v2 + $v1;
		case '-':
			return $v2 - $v1;
		case '*':
			return $v2 * $v1;
		case '/':
			return $v2 / $v1;
		case '%':
			return (int) $v2 % (int) $v1;
		case '^':
			// Bitwise XOR, not exponentiation: eval('$v3 = ' . $v2 . ' ^ ' . $v1 . ';')
			// always computed XOR (PHP's ^ operator), and existing user thresholds
			// rely on that. See TholdExpressionMathRpnTest::testCaretOperatorIsIntegerXorNotExponentiation.
			return (int) $v2 ^ (int) $v1;
		default:
			cacti_log("ERROR: RPN unknown binary operator '$operator'", false, 'THOLD');
			$rpn_error = true;

			return 0;
	}
}

/**
 * thold_rpn_math_unary - safely evaluates a unary math function
 * without using eval(). The operator must be one of the whitelisted
 * RPN unary math function names (SIN, COS, TAN, ATAN, SQRT, FLOOR,
 * CEIL, DEG2RAD, RAD2DEG, ABS, EXP, LOG).
 *
 * @param string $operator The function name
 * @param int|float|string $v1       The operand (validated numeric)
 *
 * @return int|float The result of the function call
 */
function thold_rpn_math_unary(string $operator, int|float|string $v1): int|float {
	global $rpn_error;

	switch ($operator) {
		case 'SIN':
			return sin($v1);
		case 'COS':
			return cos($v1);
		case 'TAN':
			return tan($v1);
		case 'ATAN':
			return atan($v1);
		case 'SQRT':
			return sqrt($v1);
		case 'FLOOR':
			return floor($v1);
		case 'CEIL':
			return ceil($v1);
		case 'DEG2RAD':
			return deg2rad($v1);
		case 'RAD2DEG':
			return rad2deg($v1);
		case 'ABS':
			return abs($v1);
		case 'EXP':
			return exp($v1);
		case 'LOG':
			return log($v1);
		default:
			cacti_log("ERROR: RPN unknown unary operator '$operator'", false, 'THOLD');
			$rpn_error = true;

			return 0;
	}
}

/**
 * thold_rpn_float - the number an RPN stack value stands for, as rrdtool's
 * rrd_rpncalc.c sees it: INF and NEGINF are the infinities, and U, NAN or any
 * other non-number is NaN (unknown).
 *
 * @param mixed $value A value from the RPN evaluation stack.
 *
 * @return float
 */
function thold_rpn_float(mixed $value): float {
	if ($value === 'INF') {
		return INF;
	} elseif ($value === 'NEGINF') {
		return -INF;
	} elseif (is_numeric($value)) {
		return (float) $value;
	}

	return NAN;
}

/**
 * thold_rpn_token - the RPN stack value for a computed float: the U, INF and
 * NEGINF tokens for NaN and the infinities, the number itself otherwise.
 *
 * @param float $value
 *
 * @return float|string
 */
function thold_rpn_token(float $value): float|string {
	if (is_nan($value)) {
		return 'U';
	} elseif (is_infinite($value)) {
		return $value > 0 ? 'INF' : 'NEGINF';
	}

	return $value;
}

/**
 * thold_expression_math_rpn - applies one binary/unary RPN math operator (+, -, *, /, %, ^, the
 * trig/rounding unary functions, ATAN2, ADDNAN) to the top of the evaluation stack, validating
 * operands and flagging the shared RPN error state on invalid input.
 *
 * @param string $operator The RPN math token being applied.
 * @param array &$stack The RPN evaluation stack, modified in place.
 *
 * @global bool $rpn_error Set to true when an operand is invalid or undefined.
 *
 * @return void
 */
function thold_expression_math_rpn(string $operator, array &$stack): void {
	global $rpn_error;

	$orig_stack = $stack;

	switch($operator) {
		case '+':
		case '-':
		case '/':
		case '*':
		case '%':
		case '^':
			$v1 = thold_expression_rpn_pop($stack);
			$v2 = thold_expression_rpn_pop($stack);
			$v3 = 'U';

			$rpn_evaled = false;

			if (!is_numeric($v1)) {
				cacti_log('ERROR: RPN value: v1 "' . $v1 . '" is Not valid for operator "' . $operator . '". Stack:"' . implode(',', $orig_stack) . '"', false, 'THOLD');
				$rpn_error = true;
			} elseif (!is_numeric($v2)) {
				cacti_log('ERROR: RPN value: v2 "' . $v2 . '" is Not valid for operator "' . $operator . '". Stack:"' . implode(',', $orig_stack) . '"', false, 'THOLD');
				$rpn_error = true;
			} elseif ($v1 == 0 && $v2 == 0 && $operator == '/') {
				// Not a loop/switch context: this only exits the if/elseif
				// chain below, it must not use "break" (which would exit the
				// enclosing switch($operator) and skip the array_push below).
				$v3         = 0;
				$rpn_evaled = true;
			} elseif ($v1 == 0 && $operator == '/') {
				cacti_log('ERROR: RPN value: v1 can not be "0" when the operator is "' . $operator . '".  Stack:"' . implode(',', $orig_stack) . '"', false, 'THOLD');
				$rpn_error = true;
			} elseif ($operator == '%' && (int) $v1 == 0) {
				// The % operator truncates both operands to int, so a fractional
				// divisor such as 0.5 becomes 0 even though $v1 == 0 is false.
				cacti_log('ERROR: RPN value: v1 can not be "0" when the operator is "' . $operator . '".  Stack:"' . implode(',', $orig_stack) . '"', false, 'THOLD');
				$rpn_error = true;
			}

			if ($rpn_evaled) {
				array_push($stack, $v3);
			} elseif (!$rpn_error) {
				$v3 = thold_rpn_math_binary($operator, $v2, $v1);

				array_push($stack, $v3);
			}

			break;
		case 'SIN':
		case 'COS':
		case 'TAN':
		case 'ATAN':
		case 'SQRT':
		case 'FLOOR':
		case 'CEIL':
		case 'DEG2RAD':
		case 'RAD2DEG':
		case 'ABS':
		case 'EXP':
		case 'LOG':
			$v1 = thold_expression_rpn_pop($stack);

			if (!$rpn_error && !is_numeric($v1)) {
				cacti_log('ERROR: RPN value: v1 "' . $v1 . '" is Not valid for operator "' . $operator . '". Stack:"' . implode(',', $orig_stack) . '"', false, 'THOLD');
				$rpn_error = true;
			}

			if (!$rpn_error) {
				$v2 = thold_rpn_math_unary($operator, $v1);

				if (is_nan($v2) || is_infinite($v2)) {
					cacti_log('ERROR: RPN value: result of "' . $operator . '(' . $v1 . ')" is undefined. Stack:"' . implode(',', $orig_stack) . '"', false, 'THOLD');
					$rpn_error = true;
				} else {
					array_push($stack, $v2);
				}
			}

			break;
		case 'ATAN2':
			// y,x,ATAN2 is atan2(y, x): x is on top of the stack.
			$v1 = thold_expression_rpn_pop($stack);
			$v2 = thold_expression_rpn_pop($stack);

			if (!$rpn_error) {
				array_push($stack, thold_rpn_token(atan2(thold_rpn_float($v2), thold_rpn_float($v1))));
			}

			break;
		case 'ADDNAN':
			// An unknown operand is skipped; two unknowns stay unknown.
			$v1 = thold_expression_rpn_pop($stack);
			$v2 = thold_expression_rpn_pop($stack);

			if (!$rpn_error) {
				$f1 = thold_rpn_float($v1);
				$f2 = thold_rpn_float($v2);

				if (is_nan($f2)) {
					array_push($stack, is_nan($f1) ? 'U' : $v1);
				} elseif (is_nan($f1)) {
					array_push($stack, $v2);
				} elseif (is_numeric($v1) && is_numeric($v2)) {
					array_push($stack, $v2 + $v1);
				} else {
					array_push($stack, thold_rpn_token($f2 + $f1));
				}
			}

			break;
	}
}

/**
 * thold_expression_boolean_rpn - applies one boolean/comparison RPN operator (UN, ISINF, AND, OR,
 * IF, LT, GT, LE, GE, EQ, NE) to the top of the evaluation stack, pushing '1'/'0' (or the
 * selected branch for IF).
 *
 * @param string $operator The RPN boolean/comparison token being applied.
 * @param array &$stack The RPN evaluation stack, modified in place.
 *
 * @global bool $rpn_error The shared RPN error state (not modified here).
 *
 * @return void
 */
function thold_expression_boolean_rpn(string $operator, array &$stack): void {
	global $rpn_error;

	if ($operator == 'UN') {
		$v1 = thold_expression_rpn_pop($stack);

		if ($v1 == 'U' || $v1 == 'NAN') {
			array_push($stack, '1');
		} else {
			array_push($stack, '0');
		}
	} elseif ($operator == 'ISINF') {
		$v1 = thold_expression_rpn_pop($stack);

		if ($v1 == 'INF' || $v1 == 'NEGINF') {
			array_push($stack, '1');
		} else {
			array_push($stack, '0');
		}
	} elseif ($operator == 'AND') {
		// An unknown is not true, as in the comparisons below (NaN > 0 is false).
		$v1 = thold_rpn_float(thold_expression_rpn_pop($stack));
		$v2 = thold_rpn_float(thold_expression_rpn_pop($stack));

		if ($v1 > 0 && $v2 > 0) {
			array_push($stack, '1');
		} else {
			array_push($stack, '0');
		}
	} elseif ($operator == 'OR') {
		$v1 = thold_rpn_float(thold_expression_rpn_pop($stack));
		$v2 = thold_rpn_float(thold_expression_rpn_pop($stack));

		if ($v1 > 0 || $v2 > 0) {
			array_push($stack, '1');
		} else {
			array_push($stack, '0');
		}
	} elseif ($operator == 'IF') {
		$v1 = thold_expression_rpn_pop($stack);
		$v2 = thold_expression_rpn_pop($stack);
		$v3 = thold_rpn_float(thold_expression_rpn_pop($stack));

		// rrdtool takes the else branch for a zero or unknown condition.
		if (is_nan($v3) || $v3 == 0) {
			array_push($stack, $v1);
		} else {
			array_push($stack, $v2);
		}
	} else {
		$v2 = thold_expression_rpn_pop($stack);
		$v1 = thold_expression_rpn_pop($stack);

		// deal with unknown or infinite data
		if (($v1 == 'INF' || $v2 == 'INF') ||
			($v1 == 'NAN' || $v2 == 'NAN') ||
			($v1 == 'U' || $v2 == 'U') ||
			($v1 == 'NEGINF' || $v2 == 'NEGINF')) {
			array_push($stack, '0');
		} else {
			switch($operator) {
				case 'LT':
					if ($v1 < $v2) {
						array_push($stack, '1');
					} else {
						array_push($stack, '0');
					}

					break;
				case 'GT':
					if ($v1 > $v2) {
						array_push($stack, '1');
					} else {
						array_push($stack, '0');
					}

					break;
				case 'LE':
					if ($v1 <= $v2) {
						array_push($stack, '1');
					} else {
						array_push($stack, '0');
					}

					break;
				case 'GE':
					if ($v1 >= $v2) {
						array_push($stack, '1');
					} else {
						array_push($stack, '0');
					}

					break;
				case 'EQ':
					if ($v1 == $v2) {
						array_push($stack, '1');
					} else {
						array_push($stack, '0');
					}

					break;
				case 'NE':
					if ($v1 != $v2) {
						array_push($stack, '1');
					} else {
						array_push($stack, '0');
					}

					break;
			}
		}
	}
}

/**
 * thold_expression_compare_rpn - applies one RPN comparison/selection operator (MAX, MIN, or the
 * 3-value LIMIT-style range check) to the top of the evaluation stack.
 *
 * @param string $operator The RPN token being applied (MAX, MIN, or the range-check form).
 * @param array &$stack The RPN evaluation stack, modified in place.
 *
 * @global bool $rpn_error The shared RPN error state (not modified here).
 *
 * @return void
 */
function thold_expression_compare_rpn(string $operator, array &$stack): void {
	global $rpn_error;

	if ($operator == 'MAX' || $operator == 'MIN') {
		// As in rrdtool: an unknown operand makes the result unknown, and an
		// infinity is compared numerically like any other number.
		$v1 = thold_expression_rpn_pop($stack);
		$v2 = thold_expression_rpn_pop($stack);
		$f1 = thold_rpn_float($v1);
		$f2 = thold_rpn_float($v2);

		if (is_nan($f1) || is_nan($f2)) {
			array_push($stack, 'U');
		} elseif ($operator == 'MAX') {
			array_push($stack, $f1 > $f2 ? $v1 : $v2);
		} else {
			array_push($stack, $f1 < $f2 ? $v1 : $v2);
		}
	} else {
		$v1 = thold_expression_rpn_pop($stack);
		$v2 = thold_expression_rpn_pop($stack);
		$v3 = thold_expression_rpn_pop($stack);

		if (($v1 == 'U' || $v1 == 'NAN') ||
			($v2 == 'U' || $v2 == 'NAN') ||
			($v3 == 'U' || $v3 == 'NAN')) {
			array_push($stack, 'U');
		} elseif (($v1 == 'INF' || $v1 == 'NEGINF') ||
			($v2 == 'INF' || $v2 == 'NEGINF') ||
			($v3 == 'INF' || $v3 == 'NEGINF')) {
			array_push($stack, 'U');
		} elseif ($v1 < $v2) {
			if ($v3 >= $v1 && $v3 <= $v2) {
				array_push($stack, $v3);
			} else {
				array_push($stack, 'U');
			}
		} else {
			if ($v3 >= $v2 && $v3 <= $v1) {
				array_push($stack, $v3);
			} else {
				array_push($stack, 'U');
			}
		}
	}
}

/**
 * thold_expression_specvals_rpn - pushes an RPN special-value token (UNKN, INF, NEGINF, COUNT) or
 * a placeholder for PREV (not yet implemented) onto the evaluation stack.
 *
 * @param string $operator The special-value token being applied.
 * @param array &$stack The RPN evaluation stack, modified in place.
 * @param int $count The current CDEF sample count, pushed for the COUNT token.
 *
 * @global bool $rpn_error The shared RPN error state (not modified here).
 *
 * @return void
 */
function thold_expression_specvals_rpn(string $operator, array &$stack, int $count): void {
	global $rpn_error;

	if ($operator == 'UNKN') {
		array_push($stack, 'U');
	} elseif ($operator == 'INF') {
		array_push($stack, 'INF');
	} elseif ($operator == 'NEGINF') {
		array_push($stack, 'NEGINF');
	} elseif ($operator == 'COUNT') {
		array_push($stack, $count);
	} elseif ($operator == 'PREV') {
		// still have to figure this out
	}
}

/**
 * Apply one stack-manipulation RPN operator.
 *
 * @param string           $operator DUP, POP or EXC.
 * @param array<int,mixed> $stack    Evaluation stack, modified in place.
 */
function thold_expression_stackops_rpn(string $operator, array &$stack): void {
	global $rpn_error;

	switch ($operator) {
		case 'DUP':
			$v1 = thold_expression_rpn_pop($stack);

			if ($rpn_error) {
				return;
			}

			array_push($stack, $v1, $v1);

			break;
		case 'POP':
			thold_expression_rpn_pop($stack);

			break;
		default:
			// EXC. Popping already reverses the pair, so push them back in pop order.
			$v1 = thold_expression_rpn_pop($stack);
			$v2 = thold_expression_rpn_pop($stack);

			if ($rpn_error) {
				return;
			}

			array_push($stack, $v1, $v2);

			break;
	}
}

/**
 * thold_expression_time_rpn - applies an RPN time operator: NOW pushes the current Unix
 * timestamp, TIME the time of the sample being judged and LTIME that time shifted by the local
 * offset from UTC, as in rrdtool.
 *
 * @param string $operator The RPN time token being applied.
 * @param array &$stack The RPN evaluation stack, modified in place.
 * @param mixed $sample_time The Unix time of the sample being judged, or null when unknown.
 *
 * @global bool $rpn_error Set to true when TIME or LTIME has no sample time to push.
 *
 * @return void
 */
function thold_expression_time_rpn(string $operator, array &$stack, mixed $sample_time = null): void {
	global $rpn_error;

	if ($operator == 'NOW') {
		array_push($stack, time());
	} elseif ($operator == 'TIME' || $operator == 'LTIME') {
		if (!is_numeric($sample_time)) {
			cacti_log('ERROR: RPN operator "' . $operator . '" needs the sample time, which is not known.', false, 'THOLD');
			$rpn_error = true;

			return;
		}

		$sample_time = (int) $sample_time;

		array_push($stack, $operator == 'TIME' ? $sample_time : $sample_time + (int) date('Z', $sample_time));
	}
}

/**
 * Apply one set RPN operator to the top $count elements of the stack.
 *
 * SORT, REV and AVG each pop a count first. AVG follows rrdtool: unknown
 * samples are skipped rather than poisoning the sum, and an empty or
 * all-unknown span yields UNKN.
 *
 * @param string           $operator SORT, REV or AVG.
 * @param array<int,mixed> $stack    Evaluation stack, modified in place.
 */
function thold_expression_setops_rpn(string $operator, array &$stack): void {
	global $rpn_error;

	if (!in_array($operator, ['SORT', 'REV', 'AVG'], true)) {
		return;
	}

	$count = thold_expression_rpn_pop($stack);

	if ($rpn_error || !is_numeric($count)) {
		return;
	}

	if ($count <= 0) {
		if ($operator === 'AVG') {
			$stack[] = 'U';
		}

		return;
	}

	if ((float) $count !== floor((float) $count)) {
		$rpn_error = true;

		return;
	}

	$count = (int) $count;

	// Popping yields the span top-down; keep it that way and index deliberately.
	$values = [];

	for ($i = 0; $i < $count; $i++) {
		$values[] = thold_expression_rpn_pop($stack);
	}

	if ($rpn_error) {
		return;
	}

	if ($operator === 'SORT') {
		sort($values, SORT_NUMERIC);
	}

	// REV needs no work: $values is already reversed relative to the stack.
	if ($operator !== 'AVG') {
		foreach ($values as $value) {
			$stack[] = $value;
		}

		return;
	}

	$total = 0;
	$known = 0;

	foreach ($values as $value) {
		if ($value == 'INF' || $value == 'NEGINF') {
			$stack[] = $value == 'INF' ? 'INF' : 'NEGINF';

			return;
		}

		if (!is_numeric($value)) {
			continue;
		}

		$total += $value;
		$known++;
	}

	$stack[] = $known === 0 ? 'U' : $total / $known;
}

/**
 * thold_expression_ds_value - pushes the current value of the named data source (case-insensitive
 * match on RRD field name) onto the evaluation stack, or 0 if it isn't present in this poll's
 * data.
 *
 * @param string $operator The RRD data-source (field) name being looked up.
 * @param array &$stack The RPN evaluation stack, modified in place.
 * @param array $data_sources RRD field name => current value map for this poll cycle.
 *
 * @global bool $rpn_error The shared RPN error state (not modified here).
 *
 * @return void
 */
function thold_expression_ds_value(string $operator, array &$stack, array $data_sources): void {
	global $rpn_error;

	if (cacti_sizeof($data_sources)) {
		foreach ($data_sources as $rrd_name => $value) {
			if (strtoupper($rrd_name) == $operator) {
				array_push($stack, $value);

				return;
			}
		}
	}

	array_push($stack, 0);
}

/**
 * thold_expression_specialtype_rpn - pushes a Cacti CDEF special-property value (current data
 * source, graph/data-source min/max, total HDD, or the sum of all data sources for the local
 * data set) onto the evaluation stack.
 *
 * @param string $operator The special-property token being applied.
 * @param array &$stack The RPN evaluation stack, modified in place.
 * @param int|string $local_data_id The local data source id the special value is computed against.
 * @param mixed $currentval The current data source's already-resolved value.
 *
 * @return void
 */
function thold_expression_specialtype_rpn(string $operator, array &$stack, int|string $local_data_id, mixed $currentval): void {
	switch ($operator) {
		case 'CURRENT_DATA_SOURCE':
			array_push($stack, $currentval);

			break;
		case 'CURRENT_GRAPH_MAXIMUM_VALUE':
			array_push($stack, get_current_value($local_data_id, 'upper_limit'));

			break;
		case 'CURRENT_GRAPH_MINIMUM_VALUE':
			array_push($stack, get_current_value($local_data_id, 'lower_limit'));

			break;
		case 'CURRENT_DS_MINIMUM_VALUE':
			array_push($stack, get_current_value($local_data_id, 'rrd_minimum'));

			break;
		case 'CURRENT_DS_MAXIMUM_VALUE':
			array_push($stack, get_current_value($local_data_id, 'rrd_maximum'));

			break;
		case 'VALUE_OF_HDD_TOTAL':
			array_push($stack, get_current_value($local_data_id, 'hdd_total'));

			break;
		case 'ALL_DATA_SOURCES_NODUPS':
		case 'ALL_DATA_SOURCES_DUPS':
			$v1 = 0;

			$all_dsns = db_fetch_assoc_prepared('SELECT data_source_name
				FROM data_template_rrd
				WHERE local_data_id = ?',
				[$local_data_id]);

			if (cacti_sizeof($all_dsns)) {
				foreach ($all_dsns as $dsn) {
					$v1 += get_current_value($local_data_id, $dsn['data_source_name']);
				}
			}

			array_push($stack, $v1);

			break;
		default:
			cacti_log('WARNING: CDEF property not implemented yet: ' . $operator, false, 'THOLD', POLLER_VERBOSITY_MEDIUM);
			array_push($stack, $currentval);

			break;
	}
}

/**
 * thold_calculate_expression - evaluates a threshold's RPN CDEF-style expression, resolving
 * |ds:name| and |...| query-replacement tokens against the current poll's data, then reducing the
 * resulting RPN token stream on an evaluation stack via the thold_expression_*_rpn() helpers.
 *
 * @param array $thold The threshold row, including its 'expression' string and local_data_id.
 * @param mixed $currentval The threshold's own already-resolved current data source value.
 * @param array &$rrd_reindexed local_data_id => (rrd field name => value) map for this poll cycle.
 * @param array &$rrd_time_reindexed local_data_id => sample Unix timestamp map for this poll cycle.
 *
 * @global bool $rpn_error Set to true if any token/operand in the expression is invalid.
 *
 * @return mixed The reduced expression result, or an empty string when the expression could not
 *   be evaluated (unavailable source, unsupported token, or an unbalanced RPN stack).
 */
function thold_calculate_expression(array $thold, mixed $currentval, array &$rrd_reindexed, array &$rrd_time_reindexed): mixed {
	global $rpn_error;

	// set an rpn error flag
	$rpn_error = false;

	// operators to support
	$math       = ['+', '-', '*', '/', '%', '^', 'ADDNAN', 'SIN', 'COS', 'LOG', 'EXP',
		'SQRT', 'ATAN', 'ATAN2', 'FLOOR', 'CEIL', 'DEG2RAD', 'RAD2DEG', 'ABS'];
	$boolean    = ['LT', 'LE', 'GT', 'GE', 'EQ', 'NE', 'UN', 'ISINF', 'IF', 'AND', 'OR'];
	$comparison = ['MIN', 'MAX', 'LIMIT'];
	$setops     = ['SORT', 'REV', 'AVG'];
	$specvals   = ['UNKN', 'INF', 'NEGINF', 'PREV', 'COUNT'];
	$stackops   = ['DUP', 'POP', 'EXC'];
	$time       = ['NOW', 'TIME', 'LTIME'];
	$spectypes  = ['CURRENT_DATA_SOURCE', 'CURRENT_GRAPH_MINIMUM_VALUE',
		'CURRENT_GRAPH_MAXIMUM_VALUE', 'CURRENT_DS_MINIMUM_VALUE',
		'CURRENT_DS_MAXIMUM_VALUE', 'VALUE_OF_HDD_TOTAL',
		'ALL_DATA_SOURCES_NODUPS', 'ALL_DATA_SOURCES_DUPS'];

	// our expression array
	$expression = explode(',', $thold['expression']);

	// out current data sources. A threshold whose data source produced no
	// readings this cycle has no entry here, so default rather than index blind.
	$data_sources = $rrd_reindexed[$thold['local_data_id']] ?? [];

	// replace all data tabs in the rpn with values
	if (cacti_sizeof($expression)) {
		foreach ($expression as $key => $item) {
			if (strpos($item, '|ds:') !== false) {
				// Remove invalid characters
				$item = str_replace('\\', '', $item);

				$dsname = trim(str_replace('|ds:', '', $item), " |\n\r");

				$thold_item = db_fetch_row_prepared('SELECT td.id, td.local_graph_id,
					td.percent_ds, td.expression, td.upper_ds, td.data_type,
					td.host_id, td.cdef, td.local_data_id,
					td.data_template_rrd_id, td.lastread, UNIX_TIMESTAMP(td.lasttime) AS lasttime,
					td.oldvalue, dtr.data_source_name as name,
					dtr.data_source_type_id, dtd.rrd_step, dtr.rrd_maximum, dtr.rrd_heartbeat
					FROM thold_data AS td
					LEFT JOIN data_template_rrd AS dtr
					ON dtr.id = td.data_template_rrd_id
					LEFT JOIN data_template_data AS dtd
					ON dtd.local_data_id=td.local_data_id
					WHERE dtr.data_source_name = ?
					AND td.local_data_id = ?',
					[$dsname, $thold['local_data_id']]);

				if (!cacti_sizeof($thold_item)) {
					$current_sample = $rrd_reindexed[$thold['local_data_id']][$dsname] ?? '';

					if (is_numeric($current_sample)) {
						$source = db_fetch_row_prepared('SELECT data_source_type_id
							FROM data_template_rrd
							WHERE local_data_id = ?
							AND data_source_name = ?',
							[$thold['local_data_id'], $dsname]);

						if (cacti_sizeof($source) && $source['data_source_type_id'] == 1) {
							$value = $current_sample;
						} elseif (cacti_sizeof($source)) {
							$value = '';

							if (read_config_option('dsstats_enable') == 'on') {
								$value = db_fetch_cell_prepared('SELECT calculated
									FROM data_source_stats_hourly_last
									WHERE local_data_id = ?
									AND rrd_name = ?',
									[$thold['local_data_id'], $dsname]);
							}

							if (!is_numeric($value) || $value == -90909090909) {
								$value = get_current_value($thold['local_data_id'], $dsname, 0, '');
							}
						} else {
							$value = '';
						}

						if (is_numeric($value)) {
							$expression[$key] = $value;

							continue;
						}
					}

					if (is_numeric($thold['lastread'] ?? null)) {
						cacti_log(sprintf(
							'WARNING: Threshold %s expression source %s is unavailable for local data ID %s.',
							$thold['id'] ?? 'unknown',
							$dsname,
							$thold['local_data_id'] ?? 'unknown'
						), false, 'THOLD', POLLER_VERBOSITY_MEDIUM);
					}

					return '';
				}

				$item        = [];
				$currenttime = 0;
				$value       = thold_get_currentval($thold_item, $rrd_reindexed, $rrd_time_reindexed, $item, $currenttime);

				if (!is_numeric($value)) {
					return '';
				}

				$expression[$key] = $value;
			} elseif (strpos($item, '|') !== false) {
				// Remove invalid characters
				$item = str_replace('\\', '', $item);

				$gl = db_fetch_row_prepared('SELECT *
					FROM graph_local
					WHERE id = ?',
					[$thold['local_graph_id']]);

				if (cacti_sizeof($gl)) {
					$expression[$key] = thold_expand_string($thold, $item);
				} else {
					$expression[$key] = '0';
					cacti_log("WARNING: Query Replacement for '$item' Does Not Exist");
				}
			} else {
				// normal operator
			}
		}
	}

	$processed_expression = $expression;

	// cacti_log(implode(',', array_keys($data_sources)));
	// cacti_log(implode(',', $data_sources));
	// cacti_log(implode(',', $expression));

	// now let's process the RPN stack
	$x = cacti_count($expression);

	// operation stack for RPN
	$stack = [];

	// current pointer in the RPN operations list
	$cursor = 0;

	while ($cursor < $x) {
		$operator = strtoupper(trim($expression[$cursor]));

		if (stripos($operator, '|query_ifHighSpeed') !== false || stripos($operator, '|query_ifSpeed') !== false) {
			$data_local = db_fetch_row_prepared('SELECT *
				FROM data_local
				WHERE id = ?',
				[$thold['local_data_id']]);

			$operator = rrdtool_function_interface_speed($data_local);
		}

		// is the operator a data source
		if (is_numeric($operator)) {
			// cacti_log("NOTE: Numeric '$operator'", false, "THOLD");
			array_push($stack, $operator);
		} elseif (array_key_exists($operator, $data_sources)) {
			// cacti_log("NOTE: DS Value '$operator'", false, "THOLD");
			thold_expression_ds_value($operator, $stack, $data_sources);
		} elseif (in_array($operator, $comparison, true)) {
			// cacti_log("NOTE: Compare '$operator'", false, "THOLD");
			thold_expression_compare_rpn($operator, $stack);
		} elseif (in_array($operator, $boolean, true)) {
			// cacti_log("NOTE: Boolean '$operator'", false, "THOLD");
			thold_expression_boolean_rpn($operator, $stack);
		} elseif (in_array($operator, $math, true)) {
			// cacti_log("NOTE: Math '$operator'", false, "THOLD");
			thold_expression_math_rpn($operator, $stack);
		} elseif (in_array($operator, $setops, true)) {
			// cacti_log("NOTE: SetOps '$operator'", false, "THOLD");
			thold_expression_setops_rpn($operator, $stack);
		} elseif (in_array($operator, $specvals, true)) {
			// cacti_log("NOTE: SpecVals '$operator'", false, "THOLD");
			thold_expression_specvals_rpn($operator, $stack, $cursor + 2);
		} elseif (in_array($operator, $stackops, true)) {
			// cacti_log("NOTE: StackOps '$operator'", false, "THOLD");
			thold_expression_stackops_rpn($operator, $stack);
		} elseif (in_array($operator, $time, true)) {
			// cacti_log("NOTE: Time '$operator'", false, "THOLD");
			thold_expression_time_rpn($operator, $stack, $rrd_time_reindexed[$thold['local_data_id']] ?? null);
		} elseif (in_array($operator, $spectypes, true)) {
			// cacti_log("NOTE: SpecialTypes '$operator'", false, "THOLD");
			thold_expression_specialtype_rpn($operator, $stack, $thold['local_data_id'], $currentval);
		} else {
			cacti_log("WARNING: Unsupported Field '$operator'", false, 'THOLD');
			$rpn_error = true;
		}

		$cursor++;

		if ($rpn_error) {
			cacti_log("ERROR: RPN Expression is invalid! THold:'" . $thold['name'] . "', Value:'" . $currentval . "', Expression:'" . $thold['expression'] . "', Processed:'" . implode(',', $processed_expression) . "'", false, 'THOLD');

			// Fail closed: '' is this function's established unavailable-sample
			// sentinel (see the early returns above). Returning a numeric 0 here
			// would pass is_numeric() in the polling fail-closed guard and be
			// persisted/alerted on as a real, valid zero reading.
			return '';
		}
	}

	// rrdtool yields the top of the stack. Anything left below it means the
	// expression was unbalanced, which is an authoring error worth reporting.
	if (cacti_sizeof($stack) != 1) {
		cacti_log("ERROR: RPN Expression did not reduce to a single value! THold:'" . $thold['name'] . "', Expression:'" . $thold['expression'] . "', Stack:'" . implode(',', $stack) . "'", false, 'THOLD');
		$rpn_error = true;

		return '';
	}

	return end($stack);
}

/**
 * thold_substitute_snmp_query_data - resolves a `|query_<field>|`-style token to the matching
 * cached SNMP data-query field value for a device/index, if present.
 *
 * @param string $string The raw `|query_<field>|` token to resolve.
 * @param int|string $device_id The device (host) id to look up the cached value for.
 * @param int|string $snmp_query_id The SNMP data query id the field belongs to.
 * @param int|string $snmp_index The data query's index value for the target row.
 * @param mixed $max_chars Unused (callers pass read_config_option()); retained for call-site compatibility with sibling substitute
 *   helpers.
 *
 * @return string The resolved field value, or the original token when no cached value exists.
 */
function thold_substitute_snmp_query_data(string $string, int|string $device_id, int|string $snmp_query_id, int|string $snmp_index, mixed $max_chars = 0): string {
	$field_name = trim(str_replace('|query_', '', $string),"| \n\r");

	$snmp_cache_data = db_fetch_cell_prepared('SELECT field_value
		FROM host_snmp_cache
		WHERE host_id = ?
		AND snmp_query_id = ?
		AND snmp_index = ?
		AND field_name= ?',
		[$device_id, $snmp_query_id, $snmp_index, $field_name]);

	if ($snmp_cache_data != '') {
		return $snmp_cache_data;
	} else {
		return $string;
	}
}

/**
 * thold_substitute_data_source_description - resolves a `|data_source_description|` token to the
 * data source's cached display name, if present.
 *
 * @param string|null $string The raw `|data_source_description|` token to resolve (a nullable name column).
 * @param int|string $local_data_id The local data source id to look up the cached name for.
 * @param int $max_chars Unused; retained for call-site compatibility with sibling substitute
 *   helpers.
 *
 * @return string|null The resolved description, or the original token when no cached value exists.
 */
function thold_substitute_data_source_description(?string $string, int|string $local_data_id, int $max_chars = 0): ?string {
	$field_name = trim(str_replace('|data_source_description', '', $string),"| \n\r");

	$cache_data = db_fetch_cell_prepared('SELECT name_cache
		FROM data_template_data
		WHERE local_data_id = ?
		LIMIT 1',
		[$local_data_id]);

	if ($cache_data != '') {
		return $cache_data;
	} else {
		return $string;
	}
}

/**
 * A token that cannot appear in any admin-authored template and cannot match
 * any of this file's own token patterns (<TAG>, |pipe|), so a later
 * substitution phase can never mistake it for real token syntax.
 *
 * Used to defer inserting an already-quoted, device/operator-controlled
 * value until every phase that scans for token syntax has run; only then is
 * it safe to reveal the value without a later phase re-scanning it.
 *
 * @return string
 */
function thold_defer_placeholder(): string {
	static $n = 0;
	$n++;

	return "\x01THOLD_DEFERRED_{$n}\x01";
}

/**
 * Quotes deferred values as shell arguments, for a caller that did not ask for the values
 * themselves. Correct only where each value stands outside quotes; thold_command_execution()
 * uses TholdCommand instead.
 *
 * @param array<string, mixed> $deferred Placeholder => value.
 *
 * @return array<string, string> Placeholder => quoted value.
 */
function thold_shell_quote_values(array $deferred): array {
	return array_map(static function (mixed $value): string {
		return cacti_escapeshellarg(str_replace("\0", '', (string) $value));
	}, $deferred);
}

/**
 * Lets a plugin hook replace its own tags in a command. The hook gets one tag at a time, so what
 * it returns is known to be a value, and is deferred like every other value.
 *
 * @param string               $text     The command.
 * @param callable             $hook     Takes a text and returns it with the plugins' tags replaced.
 * @param array<string, mixed> $deferred Placeholder => value map that receives the values.
 *
 * @return string The command with a placeholder for each tag that a plugin replaced.
 */
function thold_hook_command_tags(string $text, callable $hook, array &$deferred): string {
	$replacements = [];

	preg_match_all(TholdCommand::PLUGIN_TAG, $text, $tags);

	foreach (array_unique($tags[0]) as $tag) {
		$value = $hook($tag);

		if ($value !== $tag) {
			$placeholder            = thold_defer_placeholder();
			$deferred[$placeholder] = $value;
			$replacements[$tag]     = $placeholder;
		}
	}

	return strtr($text, $replacements);
}

/**
 * thold_substitute_host_data - resolves `|host_<field>|` tokens (and the special
 * `|host_management_ip|` alias) in a string against the target device's cached host row.
 *
 * @param string $string The raw string containing `|host_*|` tokens to resolve.
 * @param string $l_escape_string The left delimiter used around each token.
 * @param string $r_escape_string The right delimiter used around each token.
 * @param int|string $device_id The device (host) id to resolve field values against.
 * @param bool $shell When true, $string is a command: substituted values are deferred via
 *   thold_defer_placeholder() until every substitution phase has run.
 * @param array<string, mixed>|null &$deferred Shared placeholder => value map; pass null to have
 *   this call resolve its own placeholders before returning.
 *
 * @param-out array<string, mixed> $deferred
 *
 * @return string The string with all resolvable `|host_*|` tokens substituted.
 */
function thold_substitute_host_data(string $string, string $l_escape_string, string $r_escape_string, int|string $device_id, bool $shell = false, ?array &$deferred = null): string {
	$defer_internally = $deferred === null;

	if ($defer_internally) {
		$deferred = [];
	}

	$field_name = trim(str_replace('|host_', '', $string),"| \n\r");

	if (!isset($_SESSION['sess_host_cache_array'][$device_id])) {
		$host = db_fetch_row_prepared('SELECT *
			FROM host WHERE id = ?',
			[$device_id]);

		// CLI threshold workers keep this cache across poll cycles.
		// Evict in insertion order without renumbering numeric host IDs.
		$cache = &$_SESSION['sess_host_cache_array'];
		$cache ??= [];

		if (cacti_count($cache) >= 1024) {
			unset($cache[array_key_first($cache)]);
		}

		if (cacti_sizeof($host)) {
			$cache[$device_id] = $host;
		}
	}

	if (isset($_SESSION['sess_host_cache_array'][$device_id][$field_name])) {
		$field_value = $_SESSION['sess_host_cache_array'][$device_id][$field_name];

		if (!$shell) {
			return $field_value;
		}

		$placeholder             = thold_defer_placeholder();
		$deferred[$placeholder] = (string) $field_value;

		return $defer_internally ? strtr($placeholder, thold_shell_quote_values($deferred)) : $placeholder;
	}

	$hostname = $_SESSION['sess_host_cache_array'][$device_id]['hostname'] ?? '';

	if ($shell) {
		$placeholder             = thold_defer_placeholder();
		$deferred[$placeholder] = (string) $hostname;
		$string                  = str_replace($l_escape_string . 'host_management_ip' . $r_escape_string, $placeholder, $string);
	} else {
		$string = str_replace($l_escape_string . 'host_management_ip' . $r_escape_string, $hostname, $string);
	}

	$hook = function (string $text) use ($l_escape_string, $r_escape_string, $device_id): string {
		$temp = api_plugin_hook_function('substitute_host_data', ['string' => $text, 'l_escape_string' => $l_escape_string, 'r_escape_string' => $r_escape_string, 'host_id' => $device_id]);

		return (string) $temp['string'];
	};

	$string = $shell ? thold_hook_command_tags($string, $hook, $deferred) : $hook($string);

	if ($defer_internally) {
		$string = strtr($string, thold_shell_quote_values($deferred));
	}

	return $string;
}

/**
 * thold_substitute_custom_data - takes a string and substitutes all custom data variables contained in it
 *
 * @param string           $string        The string to make custom data variable substitutions on.
 * @param string           $l_escape      The character used to escape each variable on the left side.
 * @param string           $r_escape      The character used to escape each variable on the right side.
 * @param int|string|array<int|string>|null $local_data_id The local_data_id, or list of them, to match.
 * @param bool             $shell         Whether $string is a command, whose values are deferred.
 * @param array<string, mixed>|null $deferred When given, collects placeholder => value pairs for the
 *                                        caller to resolve instead of substituting them here.
 *
 * @param-out array<string, mixed> $deferred
 *
 * @return string The string with all of the variable substitutions made.
 */
function thold_substitute_custom_data(string $string, string $l_escape, string $r_escape, int|string|array|null $local_data_id, bool $shell = false, ?array &$deferred = null): string {
	$defer_internally = $deferred === null;

	if ($defer_internally) {
		$deferred = [];
	}

	if (is_array($local_data_id)) {
		$local_data_ids = array_map('intval', $local_data_id);
	} elseif ($local_data_id == '') {
		return $string;
	} else {
		$local_data_ids = [(int) $local_data_id];
	}

	$match       = $l_escape . 'custom_';
	$matches     = [];
	$inclause    = [];
	$query_array = [];
	$cur_pos     = 0;

	while (true) {
		$start_pos = strpos($string, $match, $cur_pos);

		if ($start_pos !== false) {
			$cur_pos    = strpos($string, $r_escape, $start_pos + 1);

			// An unterminated token: a false offset would restart the scan at 0 forever.
			if ($cur_pos === false) {
				break;
			}

			$cfield     = substr($string, $start_pos, $cur_pos - $start_pos + 1);
			$cfield     = trim(str_replace($match, '', $cfield), " \n\r\t$r_escape");
			$matches[]  = $cfield;
			$inclause[] = '?';
		} else {
			break;
		}
	}

	if (cacti_sizeof($matches)) {
		$ids = array_rekey(
			db_fetch_assoc('SELECT id
				FROM data_template_data
				WHERE local_data_id IN (' . implode(', ', $local_data_ids) . ')'),
			'id', 'id'
		);

		if (cacti_sizeof($ids)) {
			$data_template_data_ids = implode(', ', array_map('intval', $ids));

			foreach ($matches as $match) {
				$query_array[] = $match;
			}

			$custom_data_array = db_fetch_assoc_prepared('SELECT
				dif.data_name AS name, did.value
				FROM data_input_fields AS dif
				INNER JOIN data_input_data AS did
				ON did.data_input_field_id = dif.id
				WHERE did.data_template_data_id IN (' . $data_template_data_ids . ')
				AND data_name IN (' . implode(', ', $inclause) . ')',
				$query_array);

			if (cacti_sizeof($custom_data_array)) {
				$replacements = [];

				foreach ($custom_data_array as $custom_data) {
					$custom_name = $custom_data['name'];
					$token       = $l_escape . 'custom_' . $custom_name . $r_escape;

					if ($shell) {
						$placeholder             = thold_defer_placeholder();
						$deferred[$placeholder] = (string) $custom_data['value'];
						$replacements[$token]    = $placeholder;
					} else {
						$replacements[$token] = $custom_data['value'];
					}
				}

				// A single strtr() pass replaces against the original string only and
				// never re-scans inserted values, so one custom field's value cannot
				// contain another field's literal token and have it substituted again
				// outside of its own quoting.
				$string = strtr($string, $replacements);
			}
		}
	}

	if ($defer_internally) {
		$string = strtr($string, thold_shell_quote_values($deferred));
	}

	return $string;
}

/**
 * thold_calculate_percent - converts a threshold's current value into a percentage of a second,
 * configured 'percent_ds' data source's current value in the same poll cycle.
 *
 * @param array $thold The threshold row, including the 'percent_ds' field name.
 * @param mixed $currentval The threshold's already-resolved current value.
 * @param array $rrd_reindexed local_data_id => (rrd field name => value) map for this poll cycle.
 *
 * @return int|float|string The percentage value, or an empty string when either value is unavailable.
 */
function thold_calculate_percent(array $thold, mixed $currentval, array $rrd_reindexed): int|float|string {
	$ds = $thold['percent_ds'];

	if (!is_numeric($currentval)) {
		return '';
	}

	if (isset($rrd_reindexed[$thold['local_data_id']][$ds])) {
		// Not cast to int: a denominator below one truncated to zero, which
		// forced the percentage to zero and kept a low threshold alerting.
		$t = $rrd_reindexed[$thold['local_data_id']][$thold['percent_ds']];

		if (!is_numeric($t)) {
			$currentval = '';
		} elseif ($t != 0) {
			$currentval = ($currentval / $t) * 100;
		} else {
			$currentval = 0;
		}
	} else {
		$currentval = '';
	}

	return $currentval;
}

/**
 * thold_calculate_lower_upper - combines a threshold's current value with a second, configured
 * 'upper_ds' data source's current value into one 64-bit-scale composite reading (used for
 * upper/lower 32-bit counter pairs that together represent a single wider counter).
 *
 * @param array $thold The threshold row, including the 'upper_ds' field name.
 * @param mixed $currentval The threshold's already-resolved current (lower) value.
 * @param array $rrd_reindexed local_data_id => (rrd field name => value) map for this poll cycle.
 *
 * @return float|string The combined value, or an empty string when either value is unavailable/invalid.
 */
function thold_calculate_lower_upper(array $thold, mixed $currentval, array $rrd_reindexed): float|string {
	$ds = $thold['upper_ds'];

	if (!is_numeric($currentval)) {
		return '';
	}

	if (!isset($rrd_reindexed[$thold['local_data_id']][$ds])) {
		return '';
	}

	$t = $rrd_reindexed[$thold['local_data_id']][$thold['upper_ds']];

	if (!is_numeric($t) || $t < 0 || $t > 4294967295) {
		return '';
	}

	return ((float) $t * 4294967296) + $currentval;
}

/**
 * thold_modify_values_by_cdef - applies the CDEF chosen on a CDEF threshold to its hi/lo (or
 * time-based hi/lo) bounds in place, so they compare consistently against the current value the
 * poller transformed with that same CDEF.
 *
 * @param array &$thold_data The threshold row, modified in place with CDEF-transformed bounds.
 *
 * @return void
 */
function thold_modify_values_by_cdef(array &$thold_data): void {
	/*
	 * Only the CDEF chosen on the threshold: the poller applies no other to the
	 * reading, so a CDEF found on the graph item would scale the limits alone.
	 */
	$cdef = $thold_data['data_type'] == 1 && !empty($thold_data['cdef']) ? $thold_data['cdef'] : false;

	if ($cdef !== false && $cdef > 0) {
		// Note: lastread is already CDEF-transformed by thold_poller_output before
		// being stored, so we must not apply the CDEF to it again here. We only
		// transform the threshold values so the comparison is consistent.
		if ($thold_data['thold_type'] == 0) {
			$thold_data['thold_hi']  = thold_build_cdef($cdef, $thold_data['thold_hi'], $thold_data['local_data_id'], $thold_data['data_template_rrd_id']);
			$thold_data['thold_low'] = thold_build_cdef($cdef, $thold_data['thold_low'], $thold_data['local_data_id'], $thold_data['data_template_rrd_id']);

			$thold_data['thold_warning_hi']  = thold_build_cdef($cdef, $thold_data['thold_warning_hi'], $thold_data['local_data_id'], $thold_data['data_template_rrd_id']);
			$thold_data['thold_warning_low'] = thold_build_cdef($cdef, $thold_data['thold_warning_low'], $thold_data['local_data_id'], $thold_data['data_template_rrd_id']);
		} elseif ($thold_data['thold_type'] == 2) {
			$thold_data['time_hi']  = thold_build_cdef($cdef, $thold_data['time_hi'], $thold_data['local_data_id'], $thold_data['data_template_rrd_id']);
			$thold_data['time_low'] = thold_build_cdef($cdef, $thold_data['time_low'], $thold_data['local_data_id'], $thold_data['data_template_rrd_id']);

			$thold_data['time_warning_hi']  = thold_build_cdef($cdef, $thold_data['time_warning_hi'], $thold_data['local_data_id'], $thold_data['data_template_rrd_id']);
			$thold_data['time_warning_low'] = thold_build_cdef($cdef, $thold_data['time_warning_low'], $thold_data['local_data_id'], $thold_data['data_template_rrd_id']);
		}
	}
}

/**
 * thold_get_column_by_cdef - resolves a threshold's stored column value (lastread by default)
 * through its graph item's CDEF, if one applies, for display purposes.
 *
 * @param array &$thold_data The threshold row providing the column value and CDEF lookup context.
 * @param string $column Unused directly; retained for call-site documentation of which column is
 *   being displayed (the function always transforms 'lastread').
 *
 * @return mixed The CDEF-transformed value, the raw lastread value when no CDEF applies, or '-'
 *   when neither is available.
 */
function thold_get_column_by_cdef(array &$thold_data, string $column = 'lastread'): mixed {
	// Check is the graph item has a cdef
	if (isset($thold_data['local_data_id'])) {
		$cdef = db_fetch_cell_prepared('SELECT MAX(cdef_id)
			FROM graph_templates_item AS gti
			INNER JOIN data_template_rrd AS dtr
			ON gti.task_item_id = dtr.id
			WHERE local_graph_id = ?
			AND dtr.id = ?
			AND dtr.data_source_name = ?',
			[
				$thold_data['local_graph_id'],
				$thold_data['data_template_rrd_id'],
				$thold_data['data_source_name']
			]
		);

		if ($cdef > 0) {
			return thold_build_cdef($cdef, $thold_data['lastread'], $thold_data['local_data_id'], $thold_data['data_template_rrd_id']);
		}

		if (isset($thold_data['lastread'])) {
			return $thold_data['lastread'];
		}
	}

	return '-';
}

/**
 * thold_graph_item_cdef_rpn - returns the CDEF of the graph item that draws the threshold's data
 * source as an rrdtool RPN template, with CURRENT_DATA_SOURCE left in place for the caller to
 * substitute. Only CDEFs built from CURRENT_DATA_SOURCE, numeric constants and the arithmetic
 * operators can be expressed this way; anything else (functions, other special data sources,
 * |query_*| values, nested CDEFs) yields '' so the caller draws the untransformed value.
 * When the data source is drawn by several items, the first one in graph order with a CDEF is used.
 *
 * @param array $thold_data The threshold row (local_graph_id, data_template_rrd_id).
 *
 * @return string The RPN template, or '' when no translatable CDEF applies.
 */
function thold_graph_item_cdef_rpn(array $thold_data): string {
	// A data source can be drawn more than once with different CDEFs. Follow the first drawn item
	// that has one, so the choice does not depend on which CDEF happens to have the higher id.
	$cdef_id = db_fetch_cell_prepared('SELECT gti.cdef_id
		FROM graph_templates_item AS gti
		INNER JOIN data_template_rrd AS dtr
		ON gti.task_item_id = dtr.id
		WHERE gti.local_graph_id = ?
		AND dtr.id = ?
		AND gti.cdef_id > 0
		AND gti.graph_type_id IN (4, 5, 6, 7, 8, 20)
		ORDER BY gti.sequence, gti.id
		LIMIT 1',
		[$thold_data['local_graph_id'], $thold_data['data_template_rrd_id']]);

	if (empty($cdef_id)) {
		return '';
	}

	$items = db_fetch_assoc_prepared('SELECT type, value
		FROM cdef_items
		WHERE cdef_id = ?
		ORDER BY sequence',
		[$cdef_id]);

	// Cacti's cdef_operators codes
	$operators = [1 => '+', 2 => '-', 3 => '*', 4 => '/', 5 => '%'];
	$rpn       = [];
	$current   = false;

	foreach ($items as $item) {
		if ($item['type'] == 4 && $item['value'] == 'CURRENT_DATA_SOURCE') {
			$rpn[]   = 'CURRENT_DATA_SOURCE';
			$current = true;
		} elseif ($item['type'] == 6 && is_numeric($item['value'])) {
			// is_numeric() accepts surrounding whitespace, and a newline here would split the
			// rrdtool argument. Form feed is named because trim() skips it before PHP 8.6.
			$rpn[] = trim($item['value'], " \t\n\r\0\x0B\f");
		} elseif ($item['type'] == 2 && isset($operators[$item['value']])) {
			$rpn[] = $operators[$item['value']];
		} else {
			cacti_log('NOTE: CDEF ID ' . $cdef_id . ' cannot be applied to the percentage HRULE of TH[' . $thold_data['id'] . ']; drawing it unscaled', false, 'THOLD', POLLER_VERBOSITY_MEDIUM);

			return '';
		}
	}

	return $current ? implode(',', $rpn) : '';
}

/**
 * thold_cdef_get_usable - finds the cdef ids that include a `CURRENT_DATA_SOURCE` item, i.e. the
 * CDEFs usable for threshold value transformation.
 *
 * @return array The list of usable cdef ids.
 */
function thold_cdef_get_usable(): array {
	$cdef_items = db_fetch_assoc('SELECT *
		FROM cdef_items
		WHERE value = "CURRENT_DATA_SOURCE"
		ORDER BY cdef_id');

	$cdef_usable = [];

	if (cacti_sizeof($cdef_items)) {
		foreach ($cdef_items as $cdef_item) {
			$cdef_usable[] =  $cdef_item['cdef_id'];
		}
	}

	return $cdef_usable;
}

/**
 * thold_cdef_select_usable_names - builds a cdef id => name drop-down options array restricted to
 * the CDEFs thold_cdef_get_usable() considers usable, plus a blank 'none' entry.
 *
 * @return array cdef id => name map, with id 0 mapped to an empty (no CDEF) option.
 */
function thold_cdef_select_usable_names(): array {
	$ids   = thold_cdef_get_usable();
	$cdefs = db_fetch_assoc('SELECT id, name FROM cdef');

	$cdef_names[0] = '';

	if (cacti_sizeof($cdefs)) {
		foreach ($cdefs as $cdef) {
			if (in_array($cdef['id'], $ids, true)) {
				$cdef_names[$cdef['id']] =  $cdef['name'];
			}
		}
	}

	return $cdef_names;
}

/**
 * thold_build_cdef - evaluates a graph item's CDEF RPN program against a threshold value,
 * resolving Cacti's special CDEF properties (CURRENT_DATA_SOURCE, graph/data-source min/max, HDD
 * total, all-data-sources sum) and `|query_*|` cache lookups as needed.
 *
 * @param int|string $cdef The cdef id to evaluate.
 * @param mixed $value The raw value to transform (used as CURRENT_DATA_SOURCE).
 * @param int|string $local_data_id The local data source id providing special-property/query context.
 * @param int|string|null $data_template_rrd_id Unused directly; retained for call-site symmetry with sibling
 *   CDEF-aware helpers.
 *
 * @return mixed The CDEF-transformed value; the original value on an unrecognized CDEF property
 *   or RPN type; or an empty string when a required `|query_*|` operand could not be resolved.
 */
function thold_build_cdef(int|string $cdef, mixed $value, int|string $local_data_id, int|string|null $data_template_rrd_id): mixed {
	if (!is_numeric($value)) {
		return '';
	}

	$oldvalue = $value;

	$cdefs = db_fetch_assoc_prepared('SELECT *
		FROM cdef_items
		WHERE cdef_id = ?
		ORDER BY sequence',
		[$cdef]);

	$cdef_array       = [];
	// Set when a query operand cannot be resolved; 0 stands in so the RPN
	// stack machine below can still run, but the final result fails closed.
	$cdef_unavailable = false;

	if (cacti_sizeof($cdefs)) {
		foreach ($cdefs as $cdef) {
			$prev_value = $cdef['value'];

			if ($cdef['type'] == 4) {
				$found        = false;
				$cdef['type'] = 6;

				if ($cdef['value'] != '') {
					if (strpos($cdef['value'], 'CURRENT_DATA_SOURCE') !== false) {
						$cdef['value'] = str_replace('CURRENT_DATA_SOURCE', $oldvalue, $cdef['value']);
						$found         = true;
					}

					if (strpos($cdef['value'], 'CURRENT_GRAPH_MAXIMUM_VALUE') !== false) {
						$cdef['value'] = str_replace('CURRENT_GRAPH_MAXIMUM_VALUE', get_current_value($local_data_id, 'upper_limit'), $cdef['value']);
						$found         = true;
					}

					if (strpos($cdef['value'], 'CURRENT_GRAPH_MINIMUM_VALUE') !== false) {
						$cdef['value'] = str_replace('CURRENT_GRAPH_MINIMUM_VALUE', get_current_value($local_data_id, 'lower_limit'), $cdef['value']);
						$found         = true;
					}

					if (strpos($cdef['value'], 'CURRENT_DS_MINIMUM_VALUE') !== false) {
						$cdef['value'] = str_replace('CURRENT_DS_MINIMUM_VALUE', get_current_value($local_data_id, 'rrd_minimum'), $cdef['value']);
						$found         = true;
					}

					if (strpos($cdef['value'], 'CURRENT_DS_MAXIMUM_VALUE') !== false) {
						$cdef['value'] = str_replace('CURRENT_DS_MAXIMUM_VALUE', get_current_value($local_data_id, 'rrd_maximum'), $cdef['value']);
						$found         = true;
					}

					if (strpos($cdef['value'], 'VALUE_OF_HDD_TOTAL') !== false) {
						$cdef['value'] = str_replace('VALUE_OF_HDD_TOTAL', get_current_value($local_data_id, 'hdd_total'), $cdef['value']);
						$found         = true;
					}

					if (strpos($cdef['value'], 'ALL_DATA_SOURCES_NODUPS') !== false || strpos($cdef['value'], 'ALL_DATA_SOURCES_DUPS') !== false) {
						$found = true;
						$total = 0;

						$all_dsns = db_fetch_assoc_prepared('SELECT data_source_name
							FROM data_template_rrd
							WHERE local_data_id = ?',
							[$local_data_id]);

						if (cacti_sizeof($all_dsns)) {
							foreach ($all_dsns as $dsn) {
								$total += get_current_value($local_data_id, $dsn['data_source_name']);
							}
						}

						$cdef['value'] = str_replace('ALL_DATA_SOURCES_NODUPS', (string) $total, $cdef['value']);
						$cdef['value'] = str_replace('ALL_DATA_SOURCES_DUPS', (string) $total, $cdef['value']);
					}
				}

				if (!$found) {
					cacti_log('WARNING: Issues with CDEF property: ' . $cdef['value'] . ', CDEF ID: ' . $cdef['id'] . ', Returning Original Data: ' . $oldvalue, false, 'THOLD', POLLER_VERBOSITY_MEDIUM);

					return $oldvalue;
				}
			} elseif ($cdef['type'] == 6) {
				if ($cdef['value'] != '') {
					$regresult = preg_match('/^\|query_([A-Za-z0-9_]+)\|$/', $cdef['value'], $matches);

					if ($regresult > 0) {
						$cdef['value'] = db_fetch_cell_prepared('SELECT hsc.field_value
							FROM data_local AS dl
							INNER JOIN host_snmp_cache AS hsc
							ON hsc.host_id = dl.host_id
							AND hsc.snmp_query_id = dl.snmp_query_id
							AND hsc.snmp_index = dl.snmp_index
							WHERE dl.id = ?
							AND hsc.field_name = ?',
							[$local_data_id, $matches[1]]);

						if ($cdef['value'] == '' || !is_numeric($cdef['value'])) {
							$cdef['value']    = 0;
							$cdef_unavailable = true;
						}
					}
				}
			}

			$cdef_array[] = $cdef;

			if ($cdef['type'] == 6 && !is_numeric($cdef['value'])) {
				cacti_log("WARNING: Value for Data ID $local_data_id is not numeric:'" . $cdef['value'] . "', Previous Value was:'" . $prev_value . "'", false, 'THOLD', POLLER_VERBOSITY_MEDIUM);
			}
		}
	}

	$x = cacti_count($cdef_array);

	if ($x == 0) {
		return $oldvalue;
	}

	$stack = []; // operation stack for RPN
	array_push($stack, $cdef_array[0]); // first one always goes on
	$cursor = 1; // current pointer through RPN operations list

	while ($cursor < $x) {
		$type = $cdef_array[$cursor]['type'];

		switch($type) {
			case 6:
				array_push($stack, $cdef_array[$cursor]);

				break;
			case 2:
				// this is a binary operation. pop two values, and then use them.
				$v1 = thold_expression_rpn_pop($stack);
				$v2 = thold_expression_rpn_pop($stack);

				if (!is_array($v1) || !is_array($v2)) {
					cacti_log('WARNING: CDEF for Data ID ' . $local_data_id . ' has too few operands, Returning Original Data: ' . $oldvalue, false, 'THOLD', POLLER_VERBOSITY_MEDIUM);

					return $oldvalue;
				}

				$result = thold_rpn($v2['value'], $v1['value'], $cdef_array[$cursor]['value'], $local_data_id);

				// put the result back on the stack.
				array_push($stack, ['type' => 6, 'value' => $result]);

				break;
			default:
				cacti_log('Unknown RPN type: ' . $cdef_array[$cursor]['type'], false, 'THOLD', POLLER_VERBOSITY_MEDIUM);

				return ($oldvalue);
		}

		$cursor++;
	}

	if ($cdef_unavailable) {
		return '';
	}

	return $stack[0]['value'] ?? $oldvalue;
}

/**
 * thold_rpn - applies one binary RPN arithmetic operator (add/subtract/multiply/divide/modulo,
 * selected by numeric code) used by thold_build_cdef()'s CDEF evaluation stack machine.
 *
 * @param mixed $x The left operand ('U'/empty is treated as 0).
 * @param mixed $y The right operand ('U'/empty is treated as 0).
 * @param int|string $z The operator code: 1=add, 2=subtract, 3=multiply, 4=divide, 5=modulo.
 * @param int|string $local_data_id Used only for the local data source id in error log lines.
 *
 * @return int|float|string The operation result, or an empty string on a non-numeric operand or a
 *   division/modulo by zero.
 */
function thold_rpn(mixed $x, mixed $y, int|string $z, int|string $local_data_id = 0): int|float|string {
	if (empty($x) || $x == 'U') {
		$x = 0;
	}

	if (empty($y) || $y == 'U') {
		$y = 0;
	}

	if (!is_numeric($x)) {
		cacti_log("WARNING: Erroneous CDEF logic, the first value should be numeric, but is '$x'. Data ID $local_data_id", false, 'THOLD');

		return '';
	}

	if (!is_numeric($y)) {
		cacti_log("WARNING: Erroneous CDEF logic, the second value should be numeric, but is '$y'. Data ID $local_data_id", false, 'THOLD');

		return '';
	}

	switch ($z) {
		case 1:
			return $x + $y;
		case 2:
			return $x - $y;
		case 3:
			return $x * $y;
		case 4:
			if ($y == 0) {
				cacti_log("WARNING: Erroneous CDEF logic, division by zero. Data ID $local_data_id", false, 'THOLD');

				return '';
			}

			return $x / $y;
		case 5:
			if ((int) $y == 0) {
				cacti_log("WARNING: Erroneous CDEF logic, modulo by zero. Data ID $local_data_id", false, 'THOLD');

				return '';
			}

			return $x % $y;
	}

	return '';
}
