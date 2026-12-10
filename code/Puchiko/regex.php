<?php

namespace Puchiko\regex;

/**
 * Wrap a bare pattern typed by staff in '/' delimiters. A '/' already escaped stays as it is,
 * so 'a\/b' and 'a/b' both mean a literal slash.
 *
 * @param string $body Pattern without delimiters.
 * @param string $flags Modifiers, e.g. 'u' or 'iu'.
 * @return string Complete pattern.
 */
function wrapRegexBody(string $body, string $flags = 'u'): string {
	// escape every '/' not already preceded by an odd run of backslashes
	$escaped = preg_replace('~(?<!\\\\)((?:\\\\\\\\)*)/~', '$1\\/', $body);

	return '/' . $escaped . '/' . $flags;
}

/**
 * Whether a complete pattern compiles.
 *
 * @param string $pattern Pattern with delimiters.
 * @return bool
 */
function isValidRegex(string $pattern): bool {
	// a compile error makes preg_match return false with a warning
	return @preg_match($pattern, '') !== false;
}

/**
 * preg_match that reports an engine error instead of guessing. A backtrack or recursion limit,
 * or invalid UTF-8 in the subject, gives null, so the caller decides what an unanswerable
 * check means; it must never be read as either a match or a miss. The pattern itself must
 * already be known to compile (isValidRegex()).
 *
 * @param string $pattern Pattern with delimiters.
 * @param string $subject Text to test.
 * @return bool|null Whether it matched, or null when the engine gave up.
 */
function regexMatchOrNull(string $pattern, string $subject): ?bool {
	// a failed match returns false
	$result = @preg_match($pattern, $subject);

	// the engine gave up on this input
	if ($result === false) {
		error_log('regex gave no answer (' . preg_last_error_msg() . ') on pattern ' . $pattern);

		return null;
	}

	return $result === 1;
}

/**
 * Where a pattern first matches, telling a miss apart from the engine giving up.
 *
 * @param string $pattern Pattern with delimiters.
 * @param string $subject Text to search.
 * @return array{start: int, length: int}|false|null Byte span of the match, false on no match, null when the engine gave up.
 */
function regexFindOrNull(string $pattern, string $subject): array|false|null {
	// a failed match returns false
	$result = @preg_match($pattern, $subject, $match, PREG_OFFSET_CAPTURE);

	// the engine gave up on this input
	if ($result === false) {
		error_log('regex gave no answer (' . preg_last_error_msg() . ') on pattern ' . $pattern);

		return null;
	}

	// no match
	if ($result === 0) {
		return false;
	}

	return ['start' => $match[0][1], 'length' => strlen($match[0][0])];
}

/**
 * Whether a compiling pattern finishes on every sample without hitting an engine limit.
 *
 * @param string $pattern Pattern with delimiters.
 * @param array<int, string> $samples Texts to try it on.
 * @return bool False when any sample exhausts the engine.
 */
function regexStaysWithinLimits(string $pattern, array $samples): bool {
	// the first sample the engine gives up on condemns the pattern
	foreach ($samples as $sample) {
		if (@preg_match($pattern, $sample) === false) {
			return false;
		}
	}

	return true;
}

/**
 * Ordinary-looking texts that tend to expose catastrophic backtracking in a staff pattern.
 *
 * A pattern like (\w+\s?)+buy now only blows up on text that almost matches, so besides plain
 * prose each sample ends in a near miss of one of the pattern's own literal words.
 *
 * @param string $body Pattern without delimiters.
 * @return array<int, string> Sample texts, each a few hundred characters.
 */
function regexStressSamples(string $body): array {
	// a long run of ordinary words, the usual fuel for nested quantifiers
	$prose = str_repeat('word ', 60);

	// plain prose, and prose ending in a character few patterns expect
	$samples = [$prose, $prose . '!', str_repeat('a', 300) . '!'];

	// the pattern's literal words, each cut short by one character
	$literals = regexLiteralWords($body);

	foreach ($literals as $literal) {
		$samples[] = $prose . mb_substr($literal, 0, -1) . ' x';
	}

	return $samples;
}

/**
 * Runs of plain letters, digits and spaces in a pattern, three characters or longer.
 *
 * @param string $body Pattern without delimiters.
 * @return array<int, string> The runs, trimmed.
 */
function regexLiteralWords(string $body): array {
	// unescaped letters, digits and spaces; a backslash starts a class like \w, not a literal
	preg_match_all('/(?<!\\\\)[\p{L}\p{N} ]{3,}/u', $body, $matches);

	return array_values(array_filter(array_map('trim', $matches[0]), 'strlen'));
}

/**
 * preg_replace that never returns null: when the engine gives up (backtrack or recursion limit,
 * invalid UTF-8) the subject comes back unchanged, so one hostile input cannot empty or crash
 * a chain of replacements.
 *
 * @param string $pattern Pattern with delimiters.
 * @param string $replacement Replacement template.
 * @param string $subject Text to rewrite.
 * @return string The rewritten text, or $subject when the engine failed.
 */
function replaceOrKeep(string $pattern, string $replacement, string $subject): string {
	// a failed match returns null
	$result = preg_replace($pattern, $replacement, $subject);

	// keep the previous text rather than losing it
	return $result ?? keepAfterRegexFailure($pattern, $subject);
}

/**
 * preg_replace_callback that never returns null; see replaceOrKeep().
 *
 * @param string $pattern Pattern with delimiters.
 * @param callable $callback Receives the match array, returns the replacement.
 * @param string $subject Text to rewrite.
 * @return string The rewritten text, or $subject when the engine failed.
 */
function replaceCallbackOrKeep(string $pattern, callable $callback, string $subject): string {
	// a failed match returns null
	$result = preg_replace_callback($pattern, $callback, $subject);

	// keep the previous text rather than losing it
	return $result ?? keepAfterRegexFailure($pattern, $subject);
}

/**
 * preg_split that never returns false: on an engine failure the whole subject is one part.
 *
 * @param string $pattern Pattern with delimiters.
 * @param string $subject Text to split.
 * @param int $flags PREG_SPLIT_* flags.
 * @return array<int, string> The parts.
 */
function splitOrKeep(string $pattern, string $subject, int $flags = 0): array {
	// a failed split returns false
	$parts = preg_split($pattern, $subject, -1, $flags);

	// fall back to the subject as a single part
	if ($parts === false) {
		return [keepAfterRegexFailure($pattern, $subject)];
	}

	return $parts;
}

/**
 * Log a regex engine failure and hand back the subject untouched.
 *
 * @param string $pattern Pattern that failed.
 * @param string $subject Text it failed on.
 * @return string $subject.
 */
function keepAfterRegexFailure(string $pattern, string $subject): string {
	// record why the engine gave up
	error_log('regex kept its input (' . preg_last_error_msg() . ') on pattern ' . $pattern);

	return $subject;
}
