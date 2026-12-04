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
 * Proves that a change only moved functions between files (#906).
 *
 * Collects every top-level function in includes/*.php, together with the
 * docblock directly above it, at <base-ref> and in the working tree, and
 * reports any function that was added, removed or whose text changed. A
 * pure move reports nothing and exits 0.
 *
 * Usage: php tests/bin/check-function-moves.php <base-ref>
 *
 * Exits 1 when a function differs, 2 on bad input.
 */

if (!isset($argv[1]) || trim($argv[1]) === '') {
	fwrite(STDERR, "usage: check-function-moves.php <base-ref>\n");

	exit(2);
}

$base_ref = trim($argv[1]);

/**
 * Map of function name => source text (docblock and declaration) for one file.
 *
 * @param string $code PHP source.
 *
 * @return array<string, string>
 */
function moves_functions_in($code) {
	$tokens    = token_get_all($code);
	$functions = [];
	$depth     = 0;
	$doc       = '';
	$name      = null;
	$text      = '';

	foreach ($tokens as $index => $token) {
		$id      = is_array($token) ? $token[0] : null;
		$content = is_array($token) ? $token[1] : $token;

		if ($name !== null) {
			$text .= $content;
		} elseif ($depth == 0 && $id === T_DOC_COMMENT) {
			$doc = $content;
		} elseif ($depth == 0 && $id === T_FUNCTION) {
			$next = $index + 1;

			while (is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE) {
				$next++;
			}

			$name = strtolower($tokens[$next][1]);
			$text = $doc . "\n" . $content;
			$doc  = '';
		} elseif ($depth == 0 && $id !== T_WHITESPACE && $id !== T_COMMENT) {
			$doc = '';
		}

		if ($content === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
			$depth++;
		} elseif ($content === '}') {
			$depth--;

			if ($depth == 0 && $name !== null) {
				$functions[$name] = $text;
				$name             = null;
			}
		}
	}

	return $functions;
}

/**
 * Functions across includes/*.php at a git ref, or in the working tree when $ref is null.
 *
 * @param string|null $ref Git ref.
 *
 * @return array<string, array{file: string, text: string}>
 */
function moves_collect($ref) {
	if ($ref === null) {
		$files = glob('includes/*.php') ?: [];
	} else {
		exec('git ls-tree --name-only ' . escapeshellarg($ref) . ' includes/', $listing, $status);

		if ($status !== 0) {
			fwrite(STDERR, "cannot list includes/ at $ref\n");

			exit(2);
		}

		$files = array_values(array_filter($listing, function ($file) {
			return substr($file, -4) === '.php';
		}));
	}

	$all = [];

	foreach ($files as $file) {
		$code = $ref === null ? (string) file_get_contents($file) : (string) shell_exec('git show ' . escapeshellarg($ref . ':' . $file));

		foreach (moves_functions_in($code) as $name => $text) {
			$all[$name] = ['file' => $file, 'text' => $text];
		}
	}

	return $all;
}

$before = moves_collect($base_ref);
$after  = moves_collect(null);
$moved  = 0;
$errors = [];

foreach ($before as $name => $old) {
	if (!isset($after[$name])) {
		$errors[] = "removed: $name (was in {$old['file']})";
	} elseif ($after[$name]['text'] !== $old['text']) {
		$errors[] = "changed: $name ({$old['file']} -> {$after[$name]['file']})";
	} elseif ($after[$name]['file'] !== $old['file']) {
		$moved++;
	}
}

foreach ($after as $name => $new) {
	if (!isset($before[$name])) {
		$errors[] = "added: $name (in {$new['file']})";
	}
}

printf("%d functions at %s, %d now, %d moved unchanged.\n", count($before), $base_ref, count($after), $moved);

if ($errors !== []) {
	print implode("\n", $errors) . "\n";

	exit(1);
}

print "No function was added, removed or changed.\n";

exit(0);
