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
 * preg_match that fails closed: an engine error on the subject (backtrack or recursion limit,
 * invalid UTF-8) counts as a match, so input cannot slip past a filter by being expensive. The
 * pattern itself must already be known to compile (isValidRegex()).
 *
 * @param string $pattern Pattern with delimiters.
 * @param string $subject Text to test.
 * @return bool
 */
function regexMatchesOrFails(string $pattern, string $subject): bool {
	$result = @preg_match($pattern, $subject);

	// the engine gave up on this input
	if ($result === false) {
		error_log('regex filter failed closed (' . preg_last_error_msg() . ') on pattern ' . $pattern);

		return true;
	}

	return $result === 1;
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
