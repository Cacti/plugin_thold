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
 * Report line coverage for the lines a branch changes.
 *
 * Whole-file coverage is not a useful gate here: most of the plugin only runs
 * inside a live Cacti, so the repository figure would sit near zero no matter
 * how well a change is tested.  What a reviewer wants to know is whether the
 * lines this branch adds are exercised, which is what this measures.
 *
 * Usage: php tests/bin/patch-coverage.php <clover.xml> <base-ref> [min-percent]
 *
 * Exits 1 if coverage is below the threshold, 2 on bad input. A patch with no
 * measured line passes, with a NOTICE saying that nothing was measured.
 */

if ($argc < 3) {
	fwrite(STDERR, "usage: patch-coverage.php <clover.xml> <base-ref> [min-percent]\n");

	exit(2);
}

$clover_path = $argv[1];
$base_ref    = $argv[2];
$minimum     = isset($argv[3]) ? (float) $argv[3] : 100.0;

if (!is_readable($clover_path)) {
	fwrite(STDERR, "cannot read coverage report: $clover_path\n");

	exit(2);
}

/**
 * Line numbers each measured file changed, keyed by repository-relative path.
 *
 * Only added and modified lines count. Deletions have nothing left to cover,
 * and context lines were not part of this change. Lines git reports as moved
 * (--color-moved=blocks: a block of at least 20 alphanumeric characters that
 * was removed elsewhere in the same diff, ignoring a change of indentation)
 * are not new code either, so a pure move between files, such as splitting
 * includes/functions.php (#906), does not demand coverage for code that was
 * already there; any line that is really new still counts. A line whose only
 * change is the amount of whitespace, such as a re-indent, is not counted.
 *
 * Paths stay repository-relative so the report can be produced in a container
 * and evaluated on the host, where the absolute paths differ.
 *
 * @param string $base_ref Git ref to diff against.
 *
 * @return array<string, array<int, bool>>
 */
function changed_lines($base_ref) {
	// Fixed colours so added lines can be told apart from moved ones whatever the user's git config;
	// interHunkContext=0 keeps --unified=0 from merging hunks with context lines
	$colors = '-c color.diff.new=green -c color.diff.newMoved=yellow -c color.diff.newMovedAlternative=yellow'
		. ' -c color.diff.old=red -c color.diff.oldMoved=magenta -c color.diff.oldMovedAlternative=magenta -c diff.colorMoved=false'
		. ' -c diff.interHunkContext=0';

	// --ignore-space-change: a line whose only change is its indentation is not new code
	$command = 'git ' . $colors . ' diff --no-ext-diff --unified=0 --ignore-space-change --color=always --color-moved=blocks --color-moved-ws=allow-indentation-change --ws-error-highlight=none '
		. escapeshellarg($base_ref) . '...HEAD -- "*.php"';
	$output  = [];
	$status  = 0;

	$last_line = exec($command, $output, $status);

	if ($last_line === false || $status !== 0) {
		fwrite(STDERR, "git diff failed\n");

		exit(2);
	}

	$changed = [];
	$file    = null;
	$number  = 0;

	foreach ($output as $raw) {
		$line = preg_replace('/\e\[[0-9;]*m/', '', $raw);

		if (strncmp($line, '+++ ', 4) === 0) {
			$file = strncmp($line, '+++ b/', 6) === 0 ? substr($line, 6) : null;

			if ($file !== null && strncmp($file, 'tests/', 6) === 0) {
				$file = null;
			}

			if ($file !== null) {
				$changed[$file] = [];
			}
		} elseif (strncmp($line, '@@', 2) === 0) {
			$number = preg_match('/\+(\d+)/', $line, $match) ? (int) $match[1] : 0;
		} elseif ($file !== null && strncmp($line, '+', 1) === 0) {
			// yellow (33) is the newMoved colour set above
			if (strncmp($raw, "\e[33m", 5) !== 0) {
				$changed[$file][$number] = true;
			}

			$number++;
		} elseif ($file !== null && strncmp($line, ' ', 1) === 0) {
			// a context line still occupies a line of the new file
			$number++;
		}
	}

	return $changed;
}

$changed = changed_lines($base_ref);
$clover  = simplexml_load_file($clover_path);

if ($clover === false) {
	fwrite(STDERR, "cannot parse coverage report: $clover_path\n");

	exit(2);
}

$covered  = 0;
$total    = 0;
$missing  = [];
$measured = [];
$tracked  = [];

exec('git ls-files -- "*.php"', $tracked);

foreach ($clover->xpath('//file') as $file) {
	$path     = (string) $file['name'];
	$relative = null;

	// Match the Clover path to the longest tracked file it ends with, so that
	// includes/notify_queue.php is not mistaken for the top-level notify_queue.php.
	foreach ($tracked as $candidate) {
		if (($path === $candidate || substr($path, -strlen('/' . $candidate)) === '/' . $candidate)
			&& ($relative === null || strlen($candidate) > strlen($relative))) {
			$relative = $candidate;
		}
	}

	if ($relative === null || !isset($changed[$relative])) {
		continue;
	}

	$measured[$relative] = true;

	foreach ($file->line as $line) {
		$number = (int) $line['num'];

		// Only statement lines are measurable; method markers double-count.
		if ((string) $line['type'] !== 'stmt' || !isset($changed[$relative][$number])) {
			continue;
		}

		$total++;

		if ((int) $line['count'] > 0) {
			$covered++;
		} else {
			$missing[] = $relative . ':' . $number;
		}
	}
}

/*
 * These entry points require a complete running Cacti and cannot safely be
 * loaded into the isolated unit process. Keep the exception explicit: any
 * newly changed production PHP file must either appear in Clover or be added
 * here with reviewable justification.
 */
$unmeasured_allowlist = [
	// Database migration/schema declarations require a live Cacti database.
	'includes/database.php',
	// Authenticated web entry point; its status mapping lives in the covered
	// thold_notification_queue_status_cells() helper.
	'notify_queue.php',
	'thold_notify.php',
	// Daemon entry point: does CLI bootstrap, pcntl signal handling, and
	// argv parsing at the top level, so it cannot be require()'d into the
	// isolated unit process. Its persistence/evaluation logic lives in the
	// covered thold_daemon_persist_sample()/thold_check_threshold() helpers.
	'thold_process.php',
	// CLI entry points: include cli_check.php / chdir and execute at the
	// top level, so they cannot be require()'d into the isolated unit process.
	'cli/import.php',
	'cli/thresholds.php',
	'cli/upgrade.php',
	'cli/apply_realms.php',
	'cli/upgrade_legacy.php',
	// Directory-listing guards: a bare Location redirect with no logic.
	'cli/index.php',
	'docs/index.php',
	// Poller entry point: bootstraps the poller environment and executes
	// at the top level, so it cannot be require()'d into the isolated unit
	// process.
	'poller_thold.php',
	// Authenticated web entry points: chdir + include(auth.php) and several
	// lib/* includes at the top level, so they cannot be require()'d into
	// the isolated unit process.
	'thold.php',
	'thold_graph.php',
	'thold_templates.php',
	'notify_lists.php',
	// Daemon entry point, same category as thold_process.php above (pcntl
	// signal handling at the top level).
	'thold_daemon.php',
	// Settings-page and header-tab-bar hook callbacks: only meaningful when
	// invoked by Cacti's plugin hook dispatcher inside a live page render,
	// with the real $settings/$config arrays and database populated.
	'includes/settings.php',
	'includes/tab.php',
	// Web-page action handlers (thold_wizard() et al.) that read $_REQUEST
	// and read/write the Cacti database directly; only meaningful inside a
	// live authenticated request, not the isolated unit process.
	'includes/webapi.php',
];
$unmeasured            = array_values(array_diff(array_keys($changed), array_keys($measured)));
$unexpected_unmeasured = array_values(array_diff($unmeasured, $unmeasured_allowlist));

if ($unmeasured !== []) {
	print "Changed production PHP files absent from Clover:\n  " . implode("\n  ", $unmeasured) . "\n";
}

if ($unexpected_unmeasured !== []) {
	print "FAIL: changed production PHP files are not measured or allowlisted:\n  "
		. implode("\n  ", $unexpected_unmeasured) . "\n";

	exit(1);
}

if ($total === 0) {
	$unmeasured_lines = 0;

	foreach ($unmeasured as $file) {
		$unmeasured_lines += count($changed[$file]);
	}

	// A pass with nothing measured must say so, rather than look like a covered patch.
	$notice = $unmeasured_lines > 0
		? sprintf('patch coverage was not measured: all %d changed line(s) are in allowlisted files absent from Clover (listed above).', $unmeasured_lines)
		: 'patch coverage was not measured: the patch changes no executable PHP statement.';

	print "Patch coverage: no measured lines changed.\nNOTICE: $notice\n";

	if (getenv('GITHUB_ACTIONS') === 'true') {
		print "::notice title=Patch coverage::$notice\n";
	}

	exit(0);
}

$percent = ($covered / $total) * 100;

printf("Patch coverage: %.2f%% (%d/%d lines)\n", $percent, $covered, $total);

if ($missing !== []) {
	print "Uncovered changed lines:\n  " . implode("\n  ", $missing) . "\n";
}

if ($percent + 0.005 < $minimum) {
	printf("FAIL: below the %.2f%% minimum.\n", $minimum);

	exit(1);
}

exit(0);
