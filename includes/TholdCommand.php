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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Puts the values of replacement tags into a trigger command as data.
 *
 * On Unix a value never becomes part of the command text. It goes to the
 * command as an environment variable, and the tag becomes a reference to that
 * variable, written for the place where the tag stands: inside double quotes,
 * inside single quotes, in a command substitution, in a here-document or in a
 * plain argument. The shell does not read the result of such a reference as
 * shell syntax again.
 *
 * cmd.exe replaces %NAME% before it reads the quotes, so a reference does not
 * help on Windows. There the value stands in the command text, inside double
 * quotes and without the characters that quotes do not protect.
 *
 * The shell can read a variable as an expression or as code later. So a variable
 * that the command gives a value counts as a tag wherever it is used, and so do
 * the arguments of a shell that gets a value. What cannot be followed this way,
 * such as a function or read, is refused in a command with a tag.
 *
 * A command in which a tag stands where neither is possible has a problem()
 * and must not be run. That includes text that a second program reads as code,
 * which TholdCommandPolicy decides. It knows the usual programs by name; it
 * cannot know what a script does with its arguments, or what a variable that the
 * administrator uses as the name of a program holds.
 *
 * @phpstan-type Word array{text: string, tag: bool, variable: bool, expands: bool, vanishes: bool}
 */
class TholdCommand {
	/** Pattern of what a plugin can use as a replacement tag: <NAME> or |name|. */
	public const PLUGIN_TAG = '/<[^<>|&;\s\x01][^<>|&;\n\x01]*>|\|[A-Za-z0-9_.:-]+\|/';

	/** Stands behind a number that Thold wrote into the command, so that "5>file" stays the argument 5. */
	public const NUMBER_END = "\x02";

	/** The THOLD_ variables that hold text from a device or a user. */
	private const TEXT_VARIABLES = 'THOLD_(?:DESCRIPTION|HOSTNAME|THRESHOLDNAME|DSNAME|NOTES|DEVICENOTE|EXTERNAL_ID|HOST_LAST_ERROR|VALUE_\d+)';

	private string $command;

	private bool $windows;

	/** @var array<string, string|null> Mark in the command => value of the tag, null while only checking. */
	private array $values;

	/** @var array<int, string> NAME=value pairs the command needs. */
	private array $environment = [];

	private string $problem = '';

	private string $text;

	/** Number of tags placed so far. */
	private int $placed = 0;

	/** True when a tag stands anywhere but in a plain argument. */
	private bool $quoted = false;

	private int $ticks = 0;

	/** True when a value stands anywhere in the command, or can reach it. */
	private bool $tagged;

	/** True when the arguments of the shell ($1, $@) hold values, as in the code behind sh -c. */
	private bool $arguments = false;

	/** @var array<string, bool> The names of the shell variables that hold a value. bash keeps the last argument in $_. */
	private array $names = ['_' => true];

	/** True when a program reads its input as code. */
	private bool $reads_input = false;

	/**
	 * @param string               $command The command, with a mark in place of each tag.
	 * @param array<string, mixed> $values  Mark => value of the tag, null to only check the command.
	 * @param bool                 $windows Whether cmd.exe runs the command.
	 */
	public function __construct(string $command, array $values, bool $windows = false) {
		$this->command = $command;
		$this->windows = $windows;
		$this->values  = [];

		foreach ($values as $mark => $value) {
			// Neither the environment nor an argument can hold a NUL, and a line break ends a command or a record
			$this->values[$mark] = $value === null ? null : str_replace(["\0", "\r", "\n"], '', (string) $value);
		}

		$this->tagged = $this->hasTag($command);

		if (!$this->tagged && !str_contains($command, 'THOLD_') && !str_contains($command, self::NUMBER_END)) {
			$this->text = $command;

			return;
		}

		// A form sends CRLF, and the shell would take the CR for a part of the last word
		$command = str_replace("\r\n", "\n", $command);

		if ($windows) {
			$this->text = $this->scanWindows($command);
		} else {
			$this->text = $this->scanAll($command);
		}

		$this->text = str_replace(self::NUMBER_END, '', $this->placed === 0 && !str_contains($command, self::NUMBER_END) ? $this->command : $this->text);
	}

	/** @return string Why the command cannot be run, one of thold_command_problem_text()'s keys, or ''. */
	public function problem(): string {
		return $this->problem;
	}

	/** @return string The command to run. */
	public function text(): string {
		return $this->text;
	}

	/** @return array<int, string> The NAME=value pairs to put in the command's environment. */
	public function environment(): array {
		return $this->environment;
	}

	/** @return bool True when every tag is a plain argument, outside quotes, backticks and here-documents. */
	public function isPlain(): bool {
		return !$this->quoted && !($this->windows && $this->placed > 0);
	}

	/**
	 * Keeps the first problem that is found.
	 *
	 * @param string $problem A key of thold_command_problem_text().
	 *
	 * @return void
	 */
	private function fail(string $problem): void {
		if ($this->problem === '') {
			$this->problem = $problem;
		}
	}

	/**
	 * Records syntax this class does not follow. It matters only when there is a tag to place.
	 *
	 * @param string $problem A key of thold_command_problem_text().
	 *
	 * @return void
	 */
	private function failWithTags(string $problem): void {
		if ($this->tagged) {
			$this->fail($problem);
		}
	}

	/**
	 * Reports whether a text holds a tag.
	 *
	 * @param string $text The text.
	 *
	 * @return bool True when it does.
	 */
	private function hasTag(string $text): bool {
		return $this->nextTag($text, 0) !== null;
	}

	/** @return array{0: int, 1: string}|null The offset and the mark of the first tag at or after $offset. */
	private function nextTag(string $text, int $offset): ?array {
		while (($offset = strpos($text, "\x01", $offset)) !== false) {
			$mark = $this->tagAt($text, $offset);

			if ($mark !== '') {
				return [$offset, $mark];
			}

			$offset++;
		}

		return null;
	}

	/**
	 * Reads the mark of a tag.
	 *
	 * @param string $text   The text.
	 * @param int    $offset The offset of the first character of the mark.
	 *
	 * @return string The mark, or '' when there is none.
	 */
	private function tagAt(string $text, int $offset): string {
		if (preg_match('/\G\x01[A-Z0-9_]+\x01/', $text, $match, 0, $offset) && array_key_exists($match[0], $this->values)) {
			return $match[0];
		}

		return '';
	}

	/** @return string The shell text that stands for a tag's value. */
	private function reference(string $mark, string $before, string $after): string {
		$this->placed++;

		if ($before !== '"' || $this->ticks > 0) {
			$this->quoted = true;
		}

		$value = $this->values[$mark];

		if ($value === null || $value === '') {
			return '';
		}

		$name = 'THOLD_VALUE_' . (cacti_sizeof($this->environment) + 1);

		$this->environment[] = $name . '=' . $value;

		return $before . '${' . $name . '}' . $after;
	}

	/**
	 * Reads a whole command. A variable can be used in front of the place where it gets its value, as in
	 * a loop, so this starts again until it knows the names of all of them.
	 *
	 * @param string $s The command.
	 *
	 * @return string The command with its tags replaced.
	 */
	private function scanAll(string $s): string {
		do {
			$known = [$this->names, $this->arguments];

			$this->environment = [];
			$this->problem     = '';
			$this->placed      = 0;
			$this->quoted      = false;
			$this->reads_input = false;

			$position = 0;
			$text     = $this->scanCommand($s, $position, '');
		} while ($known !== [$this->names, $this->arguments]);

		return $text;
	}

	/**
	 * Reads command text up to $end, or to the end of the text.
	 *
	 * @param string $s   The text.
	 * @param int    $i   The offset to start at; on return, the offset behind $end.
	 * @param string $end ')' in a subshell or a command substitution, otherwise ''.
	 *
	 * @return string The text with its tags replaced, without $end.
	 */
	private function scanCommand(string $s, int &$i, string $end): string {
		$out         = '';
		$length      = strlen($s);
		$words       = [];
		$word        = null;
		$target      = '';    // the redirection whose target is the next word
		$conditional = false; // between [[ and ]]
		$split       = false; // behind &>, where some shells start a new command
		$splits      = false; // a value stands in the current word where the shell splits it into words
		$brace       = false; // behind a { in the current word, where a list becomes more words
		$documents   = [];

		// Adds text to the current word
		$add = function (string $text, bool $tag = false, bool $expands = false) use (&$word): void {
			$word ??= ['text' => '', 'tag' => false, 'variable' => false, 'expands' => false, 'vanishes' => true];

			$word['text'] .= $text;
			$word['tag']      = $word['tag'] || $tag;
			$word['variable'] = $word['variable'] || ($expands && $this->hasVariable($text));
			$word['expands']  = $word['expands'] || ($expands && $this->expands($text));
			$word['vanishes'] = $word['vanishes'] && $expands && !preg_match('/^\$\{\w+:-[^}]+\}$/', $text);
		};

		$end_word = function () use (&$words, &$word, &$target, &$conditional, &$splits, &$brace): void {
			if ($word === null) {
				return;
			}

			$before = array_filter(array_column($words, 'text'), fn (string $text): bool => !TholdCommandPolicy::isAssignment($text));

			if ($splits && !$conditional && $before !== ['case'] && ($before !== [] || !TholdCommandPolicy::isAssignment($word['text']))) {
				$this->fail('position');
			}

			$splits = false;
			$brace  = false;

			if ($target !== '') {
				// bash calculates nothing here, and a file name is only a name
				$this->reads_input = $this->reads_input || ($target === '<' && str_contains($word['text'], '<(') && $word['tag']);

				$target = '';
			} else {
				$conditional = $conditional || ($word['text'] === '[[' && $this->startsCommand($words));

				if ($conditional) {
					$this->checkConditional($word);
				}

				$conditional = $conditional && $word['text'] !== ']]';
				$words[]     = $word;
			}

			$word = null;
		};

		$end_command = function () use (&$words, &$target, &$split, $end_word): void {
			$end_word();

			if ($words !== []) {
				$this->checkWords($words);

				if ($split) {
					$this->failWithTags('position');
				}
			}

			$words  = [];
			$target = '';
			$split  = false;
		};

		while ($i < $length) {
			$c    = $s[$i];
			$mark = $c === "\x01" ? $this->tagAt($s, $i) : '';

			if ($mark !== '') {
				$out .= $this->reference($mark, '"', '"');
				$add("\x01", true, true);
				$i += strlen($mark);
			} elseif ($c === self::NUMBER_END) {
				if (preg_match('/[<>]/', substr($s, $i + 1, 1))) {
					$end_word();
					$out .= ' ';
				}

				$i++;
			} elseif ($end !== '' && $c === $end) {
				$end_command();

				if ($documents !== []) {
					$this->failWithTags('syntax');
				}

				$i++;

				return $out;
			} elseif ($c === '\\') {
				$this->checkEscape($s, $i);

				$out .= substr($s, $i, 2);

				if (substr($s, $i + 1, 1) !== "\n") {
					$add(substr($s, $i + 1, 1));
				}

				$i += 2;
			} elseif ($c === "'") {
				$close = strpos($s, "'", $i + 1);

				if ($close === false) {
					$this->failWithTags('syntax');
					$close = $length;
				}

				$literal = substr($s, $i + 1, $close - $i - 1);
				$i       = $close + 1;

				$out .= "'" . $this->replaceTags($literal, '\'"', '"\'') . "'";
				$add($this->plainMarks($literal), $this->hasTag($literal));
			} elseif ($c === '"') {
				$i++;
				$start = $i;
				$out .= '"' . $this->scanText($s, $i, '"') . '"';
				$text  = substr($s, $start, $i - $start - 1);

				$add($this->plainMarks((string) preg_replace('/\\\\([\\\\"`$])/', '$1', $text)), $this->hasTag($text) || $this->hasArgument($text));

				$word['variable'] = $word['variable'] || $this->hasVariable($text);
				$word['expands']  = $word['expands'] || $this->expands($text);

				if ($text !== '' && preg_match('/^(?:\$(?:@|\{@\}))+$/', $text)) {
					// Without arguments this is no word, although it has quotes
					$word['vanishes'] = strlen($word['text']) === strlen($text);
				}
			} elseif ($c === '`' || $c === '$') {
				$start = $i;
				$out .= $c === '`' ? $this->scanBackticks($s, $i, '') : $this->scanDollar($s, $i, true);

				if ($i === $start + 1 && preg_match('/\G\w+/', $s, $match, 0, $i)) {
					$out .= $match[0];
					$i   += strlen($match[0]);
				}

				$text = substr($s, $start, $i - $start);

				$holds  = $this->hasTag($text) || $this->hasArgument($text);
				$splits = $splits || $holds;

				$add($this->plainMarks($text), $holds, true);
			} elseif ($c === '#' && $word === null) {
				$stop = strpos($s, "\n", $i);
				$stop = $stop === false ? $length : $stop;
				$out .= strtr(substr($s, $i, $stop - $i), array_fill_keys(array_keys($this->values), ''));
				$i    = $stop;
			} elseif (preg_match('/\G[<>]\(/', $s, $match, 0, $i)) {
				$start = $i;
				$i    += 2;
				$out .= $match[0] . $this->scanCommand($s, $i, ')') . ')';
				$text  = substr($s, $start, $i - $start);

				$add($this->plainMarks($text), $this->hasTag($text));
			} elseif (preg_match('/\G<<(-?)[ \t]*((?:[^ \t\n;&|<>()\'"\\\\]|\'[^\']*\'|"[^"]*"|\\\\.)+)/', $s, $match, 0, $i)) {
				$delimiter = preg_replace('/[\'"\\\\]/', '', $match[2]);

				if ($this->hasTag($match[2])) {
					$this->fail('position');
				}

				$out .= $match[0];
				$i          += strlen($match[0]);
				$documents[] = [
					'delimiter' => $delimiter,
					'quoted'    => $delimiter !== $match[2],
					'tabs'      => $match[1] !== ''
				];
			} elseif (preg_match('/\G(?:<<<|<>|>>|>\||&>>?|[<>]&|[<>])/', $s, $match, 0, $i)) {
				// A number in front of it is the file descriptor, not an argument
				if ($word !== null && ctype_digit($word['text'])) {
					$word = null;
				}

				if (preg_match('/^\{\w+\}$/', $word['text'] ?? '')) {
					// bash puts the file descriptor into a variable, and other shells pass an argument
					$this->failWithTags('position');
				}

				if ($c === '&') {
					$end_word();

					$started = $words !== [];

					$end_command();

					$split = $started;
				} else {
					$end_word();
				}

				$target = $match[0];
				$out .= $match[0];
				$i     += strlen($match[0]);
			} elseif (preg_match('/\G\(\(/', $s, $match, 0, $i) && $word === null && ($this->startsCommand($words) || $words[0]['text'] === 'for')) {
				// Some shells calculate here, and others start two subshells
				$this->failWithTags('position');

				$out .= $this->copyGroup($s, $i, '(', ')');
			} elseif ($c === '(' && !$conditional) {
				if ($word !== null || (!$this->startsCommand($words) && $words[array_key_last($words)]['text'] !== 'in')) {
					$this->failWithTags('stored');
				}

				if (($word !== null && TholdCommandPolicy::isAssignment($word['text'])) || preg_match('/\G\(\s*\)/', $s, $match, 0, $i)) {
					// An array, or a function
					$this->failWithTags('stored');
				}

				$i++;
				$end_word();
				$words = [];
				$out .= '(' . $this->scanCommand($s, $i, ')') . ')';
			} elseif ($conditional && preg_match('/\G(?:\|\||&&|[()])/', $s, $match, 0, $i)) {
				$end_word();
				$out .= $match[0];
				$i   += strlen($match[0]);
			} elseif ($c === ')') {
				// The end of a pattern of case, which is no command
				$end_word();

				if (($words[0]['text'] ?? '') !== 'case' && array_filter(array_column($words, 'tag')) !== []) {
					$this->fail('position');
				}

				$words = [];
				$out .= $c;
				$i++;
			} elseif (preg_match('/\G(?:\|\||\|&|[|\n;&])/', $s, $match, 0, $i)) {
				$end_command();

				$out .= $match[0];
				$i   += strlen($match[0]);

				if ($c === "\n") {
					foreach ($documents as $document) {
						$out .= $this->scanDocument($s, $i, $document);
					}

					$documents = [];
				}
			} elseif ($c === ' ' || $c === "\t") {
				$end_word();
				$out .= $c;
				$i++;

				if ($end !== '' && $words !== [] && $words[array_key_last($words)]['text'] === 'case' && $this->startsCommand(array_slice($words, 0, -1))) {
					// The ) of a pattern looks like the end of the substitution
					$this->failWithTags('position');
				}
			} else {
				if ($brace && preg_match('/\G(?:,|\.\.)/', $s, $match, 0, $i)) {
					$this->failWithTags('unknown');
				}

				$brace = $brace || $c === '{';

				$add($c);
				$out .= $c;
				$i++;
			}
		}

		$end_command();

		if ($end !== '' || $documents !== []) {
			$this->failWithTags('syntax');
		}

		return $out;
	}

	/**
	 * Reads text in which only $, ` and \ are special: a double quoted string, or a here-document.
	 *
	 * @param string $s   The text.
	 * @param int    $i   The offset to start at; on return, the offset behind $end.
	 * @param string $end '"', or '' for a here-document.
	 *
	 * @return string The text with its tags replaced, without $end.
	 */
	private function scanText(string $s, int &$i, string $end): string {
		$out    = '';
		$length = strlen($s);

		while ($i < $length) {
			$c    = $s[$i];
			$mark = $c === "\x01" ? $this->tagAt($s, $i) : '';

			if ($mark !== '') {
				$out .= $this->reference($mark, '', '');
				$i   += strlen($mark);
			} elseif ($end !== '' && $c === $end) {
				$i++;

				return $out;
			} elseif ($c === '\\') {
				$this->checkEscape($s, $i);

				$out .= substr($s, $i, 2);
				$i   += 2;
			} elseif ($c === '`') {
				$out .= $this->scanBackticks($s, $i, $end === '' ? 'document' : 'string');
			} elseif ($c === '$') {
				$out .= $this->scanDollar($s, $i, false);
			} else {
				$out .= $c;
				$i++;
			}
		}

		if ($end !== '') {
			$this->failWithTags('syntax');
		}

		return $out;
	}

	/**
	 * Reads what starts with a $: $(...), $((...)), ${...}, $'...' or a variable.
	 *
	 * @param string $s        The text.
	 * @param int    $i        The offset of the $; on return, the offset behind the expansion.
	 * @param bool   $unquoted Whether it stands outside double quotes, where $'...' is special.
	 *
	 * @return string The text with its tags replaced.
	 */
	private function scanDollar(string $s, int &$i, bool $unquoted): string {
		$next = substr($s, $i + 1, 1);

		if ($next === '(' && substr($s, $i + 2, 1) === '(') {
			$i++;

			return '$' . $this->copyGroup($s, $i, '(', ')');
		}

		if ($next === '(') {
			$i += 2;

			return '$(' . $this->scanCommand($s, $i, ')') . ')';
		}

		if ($next === '[') {
			// Another way to write $(( ))
			$this->failWithTags('position');

			if (preg_match('/\G\$\[[^\]]*' . self::TEXT_VARIABLES . '\b/', $s, $match, 0, $i)) {
				$this->fail('position');
			}
		}

		if ($next === '{') {
			$i++;

			return '$' . $this->copyGroup($s, $i, '{', '}');
		}

		if ($next === "'" && $unquoted) {
			// Shells do not agree on where this ends
			$this->failWithTags('position');
		}

		$i++;

		return '$';
	}

	/**
	 * Copies a bracketed expression that is evaluated as a whole, in which a tag cannot be text.
	 *
	 * @param string $s     The text.
	 * @param int    $i     The offset of the opening bracket; on return, the offset behind the closing one.
	 * @param string $open  The opening bracket.
	 * @param string $close The closing bracket.
	 *
	 * @return string The expression.
	 */
	private function copyGroup(string $s, int &$i, string $open, string $close): string {
		$start  = $i;
		$depth  = 0;
		$length = strlen($s);

		for (; $i < $length; $i++) {
			if ($s[$i] === '\\') {
				$i++;
			} elseif ($s[$i] === $open) {
				$depth++;
			} elseif ($s[$i] === $close && --$depth === 0) {
				break;
			}
		}

		if ($depth > 0) {
			$this->failWithTags('syntax');
		}

		$i    = min($i + 1, $length);
		$text = substr($s, $start, $i - $start);

		if ($this->hasTag($text)) {
			$this->fail('position');
		} elseif ($open === '{') {
			// Only a name, with a plain default. Shells do not agree on the rest, and some of it calculates or expands the value again.
			if (!preg_match('/^\{(?:#?\w+|[@*?#!-]|\w+(?::?[-+?=]|%%?|##?)[^$`\'"\\\\{}\[]*)\}$/', $text)) {
				$this->failWithTags('position');
			}
		} elseif (preg_match('/(?<![A-Za-z0-9_])' . self::TEXT_VARIABLES . '\b/', $text)) {
			$this->fail('position');
		} elseif ($this->calculates($text) || !str_ends_with($text, '))')) {
			$this->failWithTags('position');
		}

		return $text;
	}

	/**
	 * Reads a command substitution in backticks.
	 *
	 * @param string $s     The text.
	 * @param int    $i     The offset of the first backtick; on return, the offset behind the second.
	 * @param string $where '' in command text, 'string' in double quotes, 'document' in a here-document.
	 *
	 * @return string The substitution with its tags replaced.
	 */
	private function scanBackticks(string $s, int &$i, string $where): string {
		if (!preg_match('/\G`((?:[^`\\\\]|\\\\.)*)`/s', $s, $match, 0, $i)) {
			$this->failWithTags('syntax');

			$text = substr($s, $i);
			$i    = strlen($s);

			return $text;
		}

		$i   += strlen($match[0]);
		$body = $match[1];

		if (!$this->tagged && !$this->hasVariable($body)) {
			return $match[0];
		}

		// The shell removes these backslashes before it reads the command
		$escaped = preg_match('/\\\\[\\\\`$]/', $body) === 1;

		if (($escaped && ($this->hasTag($body) || $this->hasVariable($body))) || ($where === 'document' && str_contains($body, '\\"'))) {
			$this->failWithTags('position');

			return $match[0];
		}

		if ($escaped) {
			$body = (string) preg_replace('/\\\\([\\\\`$])/', '$1', $body);
		}

		if ($where === 'string') {
			$body = str_replace('\\"', '"', $body);
		}

		$position = 0;

		$this->ticks++;

		$text = $this->scanCommand($body, $position, '');

		$this->ticks--;

		// Without a tag in it there is nothing to replace, and the text above has lost its backslashes
		return $escaped ? (string) preg_replace('/' . self::NUMBER_END . '(?=[<>])/', ' ', $match[0]) : '`' . $text . '`';
	}

	/**
	 * Reads the body of a here-document.
	 *
	 * @param string                                             $s        The text.
	 * @param int                                                $i        The offset of the first line; on return, the offset behind the last.
	 * @param array{delimiter: string, quoted: bool, tabs: bool} $document The here-document.
	 *
	 * @return string The body and its delimiter, with its tags replaced.
	 */
	private function scanDocument(string $s, int &$i, array $document): string {
		$pattern = '/^' . ($document['tabs'] ? '\t*' : '') . preg_quote($document['delimiter'], '/') . '$/m';
		$end     = strlen($s);

		if (preg_match($pattern, $s, $match, PREG_OFFSET_CAPTURE, $i)) {
			$end = $match[0][1];
		} else {
			$this->failWithTags('syntax');
		}

		$body = substr($s, $i, $end - $i);
		$i    = $end;

		$has_tag = $this->hasTag($body);

		if ($document['quoted']) {
			if ($has_tag) {
				$this->fail('document');
			}
		} else {
			if ($this->reads_input && $this->hasVariable($body)) {
				$this->fail('code');
			}

			$position = 0;
			$body     = $this->scanText($body, $position, '');
		}

		// The delimiter line is read as command text, where it would be the name of a program
		if (preg_match('/\G.+/', $s, $match, 0, $i)) {
			$body .= $match[0];
			$i    += strlen($match[0]);
		}

		return $body;
	}

	/**
	 * Replaces the tags of a single quoted string.
	 *
	 * @param string $text   The string, without its quotes.
	 * @param string $before The text in front of each reference.
	 * @param string $after  The text behind each reference.
	 *
	 * @return string The string with its tags replaced.
	 */
	private function replaceTags(string $text, string $before, string $after): string {
		$out    = '';
		$offset = 0;

		while (($tag = $this->nextTag($text, $offset)) !== null) {
			$out .= substr($text, $offset, $tag[0] - $offset) . $this->reference($tag[1], $before, $after);
			$offset = $tag[0] + strlen($tag[1]);
		}

		return $out . substr($text, $offset);
	}

	/**
	 * Reports whether a text uses a THOLD_ variable that holds text from a device or a user.
	 *
	 * @param string $text The text.
	 *
	 * @return bool True when it does.
	 */
	private function hasVariable(string $text): bool {
		return (bool) preg_match('/\$\{?' . self::TEXT_VARIABLES . '\b/', $text);
	}

	/** @return string A pattern that matches the names of the shell variables that hold a value. */
	private function namePattern(): string {
		return '(?:' . implode('|', array_keys($this->names)) . ')';
	}

	/**
	 * Reports whether a text uses a variable or an argument of the shell that holds a value.
	 *
	 * @param string $text The text.
	 *
	 * @return bool True when it does.
	 */
	private function hasArgument(string $text): bool {
		return $this->tagged && (preg_match('/\$\{?' . $this->namePattern() . '\b/', $text) ||
			($this->arguments && preg_match('/\$\{?[0-9@*]/', $text)));
	}

	/**
	 * Reports whether a calculation can read a value. A variable in it can name another one, so once a
	 * variable holds a value, only numbers are sure.
	 *
	 * @param string $text The calculation.
	 *
	 * @return bool True when it can.
	 */
	private function calculates(string $text): bool {
		return ($this->arguments || cacti_sizeof($this->names) > 1 || preg_match('/\b_\b/', $text)) && preg_match('/[A-Za-z_@*]|\$\d/', $this->withoutNumbers($text));
	}

	/**
	 * Refuses a tag right behind an escape character, which would apply to the reference.
	 *
	 * @param string $s The text.
	 * @param int    $i The offset of the escape character.
	 *
	 * @return void
	 */
	private function checkEscape(string $s, int $i): void {
		if (substr($s, $i + 1, 1) === "\x01" && $this->tagAt($s, $i + 1) !== '') {
			$this->fail('position');
		}
	}

	/**
	 * Leaves out the THOLD_ variables that hold a number or a word of Thold itself.
	 *
	 * @param string $text The text.
	 *
	 * @return string The text without them.
	 */
	private function withoutNumbers(string $text): string {
		return (string) preg_replace('/\$(?:(?!' . self::TEXT_VARIABLES . '\b)THOLD_\w+|\{(?!' . self::TEXT_VARIABLES . '\b)THOLD_\w+\})/', '', $text);
	}

	/**
	 * Reports whether the shell expands something in a text.
	 *
	 * @param string $text The text, as it stands outside single quotes.
	 *
	 * @return bool True when the result can hold text that is not in the command.
	 */
	private function expands(string $text): bool {
		return (bool) preg_match('/[$`]/', $this->withoutNumbers((string) preg_replace('/\\\\./s', '', $text)));
	}

	/**
	 * Shortens each mark to the one character that TholdCommandPolicy looks for.
	 *
	 * @param string $text The text.
	 *
	 * @return string The text with "\x01" in place of each mark.
	 */
	private function plainMarks(string $text): string {
		return strtr($text, array_fill_keys(array_keys($this->values), "\x01"));
	}

	/**
	 * @param array<int, Word> $words The words of a command so far.
	 *
	 * @return bool True when only words such as if and ! stand in front of the next word.
	 */
	private function startsCommand(array $words): bool {
		return array_diff(array_column($words, 'text'), ['if', 'then', 'elif', 'else', 'do', 'while', 'until', '!', '{', 'time', '-p', '--']) === [];
	}

	/**
	 * Checks a word of a [[ ]] expression, where some operators calculate and others match patterns.
	 *
	 * @param Word $word The word.
	 *
	 * @return void
	 */
	private function checkConditional(array $word): void {
		if ($word['tag'] || ($this->tagged && ($word['variable'] || isset($this->names[$word['text']])))) {
			$this->fail('position');
		} elseif (preg_match('/^-(?:eq|ne|lt|le|gt|ge|v|R)$/', $word['text']) && $this->calculates('x')) {
			$this->failWithTags('position');
		}
	}

	/**
	 * Checks a simple command.
	 *
	 * @param array<int, Word> $words Its words.
	 *
	 * @return void
	 */
	private function checkWords(array $words): void {
		if ($words[0]['text'] === '[[') {
			return;
		}

		foreach ($words as $key => $word) {
			if (!$word['tag'] && !$word['variable']) {
				continue;
			}

			if (preg_match('/^(\w+)\+?=/', $word['text'], $match)) {
				$this->names[$match[1]] = true;
			}

			for ($start = 0; $start < $key; $start++) {
				if ($words[$start]['text'] === 'for' && preg_match('/^\w+$/', $words[$start + 1]['text'])) {
					$this->names[$words[$start + 1]['text']] = true;
				} elseif ($words[$start]['text'] === 'set') {
					$this->arguments = true;
				}
			}
		}

		$policy = new TholdCommandPolicy($this->tagged, function (string $code): string {
			$inner            = clone $this;
			$inner->tagged    = true;
			$inner->arguments = true;

			$inner->scanAll($code);

			return $inner->problem;
		});

		$policy->check($words);

		if ($policy->problem() !== '') {
			$this->fail($policy->problem());
		}

		$this->reads_input = $this->reads_input || $policy->readsInput();
	}

	/**
	 * Replaces the tags of a command that cmd.exe runs.
	 *
	 * @param string $s The command.
	 *
	 * @return string The command with its tags replaced.
	 */
	private function scanWindows(string $s): string {
		// cmd.exe inserts the text of a variable before it reads the command
		if (preg_match('/%' . self::TEXT_VARIABLES . '[%:]/i', $s)) {
			$this->fail('variable');
		}

		if ($this->tagged) {
			$this->checkWindowsPrograms($s);
		}

		$s = (string) preg_replace('/' . self::NUMBER_END . '(?=[<>])/', ' ', $s);

		$out    = '';
		$quoted = false;
		$name   = '';
		$named  = false;
		$length = strlen($s);

		for ($i = 0; $i < $length;) {
			$c    = $s[$i];
			$mark = $c === "\x01" ? $this->tagAt($s, $i) : '';

			if ($mark !== '') {
				$i += strlen($mark);

				if (!$named) {
					$this->fail('program');
				}

				$out .= $this->windowsValue((string) $this->values[$mark], $quoted, substr($s, $i, 1) === '"');

				continue;
			}

			if ($c === '"') {
				$quoted = !$quoted;
			} elseif ($c === '^' && !$quoted) {
				$this->checkEscape($s, $i);

				$out .= $c;
				$c    = substr($s, ++$i, 1);
			} elseif (!$quoted && strpos("&|(\r\n", $c) !== false) {
				$name  = '';
				$named = false;
			} elseif (!$quoted && ($c === ' ' || $c === "\t")) {
				$named = $named || $name !== '';
			} elseif (!$named && $c !== '@') {
				$name .= $c;
			}

			$out .= $c;
			$i++;
		}

		return $out;
	}

	/**
	 * Refuses a command that names a program which reads its command line, or its input, as code.
	 *
	 * @param string $s The command, with at least one tag.
	 *
	 * @return void
	 */
	private function checkWindowsPrograms(string $s): void {
		preg_match_all('/((?:"[^"]*(?:"|$)|\^.|[^\s"^|&()<>])+)|([|&()\r\n])|[<>]/s', $s, $match, PREG_SET_ORDER);

		$commands = [[]];
		$target   = false; // the next word is the file of a redirection

		foreach ($match as $token) {
			$text = $token[1] ?? '';

			if ($text === '' || $target) {
				$target = $text === '' && !isset($token[2]);

				if (isset($token[2])) {
					$commands[] = [];
				}

				continue;
			}

			$word = str_replace('"', '', $this->plainMarks((string) preg_replace('/\^(.)/', '$1', $text)));

			$commands[array_key_last($commands)][] = [
				'text'     => $word,
				'tag'      => str_contains($word, "\x01"),
				'variable' => false,
				'expands'  => (bool) preg_match('/%[^%]+%/', $word),
				'vanishes' => (bool) preg_match('/^(?:%[^%]+%|\x01)$/', $text)
			];
		}

		foreach ($commands as $words) {
			$policy = new TholdCommandPolicy(true, fn (string $code): string => 'code', true);

			$policy->check($words);

			if ($policy->problem() !== '') {
				$this->fail($policy->problem());
			}
		}
	}

	/**
	 * @param string $value  The value of a tag.
	 * @param bool   $quoted Whether the tag stands inside double quotes.
	 * @param bool   $last   Whether a double quote follows the tag.
	 *
	 * @return string The value as cmd.exe text.
	 */
	private function windowsValue(string $value, bool $quoted, bool $last): string {
		$this->placed++;

		$value = str_replace(['"', '%'], '', $value);

		if ($value === '') {
			return '';
		}

		if (!$quoted || $last) {
			// A backslash in front of the closing quote would escape it for the program
			$value .= str_repeat('\\', strlen($value) - strlen(rtrim($value, '\\')));
		}

		return $quoted ? $value : '"' . $value . '"';
	}
}
