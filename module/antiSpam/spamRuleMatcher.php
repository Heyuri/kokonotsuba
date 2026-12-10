<?php

namespace Kokonotsuba\Modules\antiSpam;

require_once __DIR__ . '/spamCheckUnanswerable.php';

use function Puchiko\regex\isValidRegex;
use function Puchiko\regex\regexFindOrNull;
use function Puchiko\regex\wrapRegexBody;

/**
 * Matches one spam rule against one piece of text, and says where it matched.
 *
 * A rule never sees the raw text: seenText() gives the form it is matched against (lowercased and
 * normalized for plain rules, as typed for regex rules), and find() reports a byte span into
 * that form, which is what a hit record stores and highlights.
 */
final class spamRuleMatcher {
	/** Longest text or pattern a fuzzy rule compares; Levenshtein gets costly and noisy past it. */
	private const FUZZY_MAX_LENGTH = 64;

	/**
	 * The text as a rule matches it.
	 *
	 * @param string $value Field value.
	 * @param array  $rule  Rule row.
	 * @return string Text the rule is matched against.
	 */
	public function seenText(string $value, array $rule): string {
		// regex rules see the text as typed and fold case with the i flag
		if ($rule['match_type'] === 'regex') {
			return $value;
		}

		// plain rules fold case by lowercasing both sides
		if (!$rule['case_sensitive']) {
			$value = mb_strtolower($value);
		}

		return $this->normalizeField($value);
	}

	/**
	 * Where the rule matches a text from seenText().
	 *
	 * @param string $seen Text as the rule sees it.
	 * @param array  $rule Rule row.
	 * @return array{start: int, length: int}|null Byte span, or null when it does not match.
	 * @throws spamCheckUnanswerable When a regex rule cannot answer on this text.
	 */
	public function find(string $seen, array $rule): ?array {
		// plain rules compare against a pattern folded the same way as the text
		$pattern = $rule['case_sensitive'] ? (string)$rule['pattern'] : mb_strtolower((string)$rule['pattern']);

		return match ($rule['match_type']) {
			'regex' => $this->findRegex($seen, (string)$rule['pattern'], (bool)$rule['case_sensitive']),
			'exact' => $seen === $pattern ? $this->wholeSpan($seen) : null,
			'fuzzy' => $this->isFuzzyMatch($seen, $pattern, $rule['max_distance']) ? $this->wholeSpan($seen) : null,
			default => $this->findContains($seen, $pattern),
		};
	}

	/**
	 * Span of a regex rule's first match.
	 *
	 * A pattern that does not compile (saved before patterns were checked) is skipped and logged.
	 *
	 * @param string $seen          Text as typed.
	 * @param string $body          Pattern without delimiters.
	 * @param bool   $caseSensitive Whether case matters.
	 * @return array{start: int, length: int}|null
	 * @throws spamCheckUnanswerable When the engine gives up on this text.
	 */
	private function findRegex(string $seen, string $body, bool $caseSensitive): ?array {
		// delimiters and flags
		$pattern = wrapRegexBody($body, $caseSensitive ? 'u' : 'iu');

		// a broken stored pattern must not block every post
		if (!isValidRegex($pattern)) {
			error_log('antiSpam: skipping a rule whose pattern does not compile: ' . $pattern);
			return null;
		}

		// null when the engine gave up on this text
		$span = regexFindOrNull($pattern, $seen);

		// unanswerable: the caller refuses the post without punishing anyone
		if ($span === null) {
			throw new spamCheckUnanswerable($pattern);
		}

		return $span === false ? null : $span;
	}

	/**
	 * Span of a substring rule's first occurrence.
	 *
	 * @param string $seen    Normalized text.
	 * @param string $pattern Folded pattern.
	 * @return array{start: int, length: int}|null
	 */
	private function findContains(string $seen, string $pattern): ?array {
		// an empty pattern matches nothing
		if ($pattern === '') {
			return null;
		}

		// byte offset, so the span cuts the stored text where the match is
		$start = strpos($seen, $pattern);

		return $start === false ? null : ['start' => $start, 'length' => strlen($pattern)];
	}

	/**
	 * Whether a fuzzy rule is within its edit distance of the text.
	 *
	 * @param string   $seen        Normalized text.
	 * @param string   $pattern     Folded pattern.
	 * @param int|null $maxDistance Configured edit distance.
	 * @return bool
	 */
	private function isFuzzyMatch(string $seen, string $pattern, mixed $maxDistance): bool {
		// fuzzy matching needs a distance
		if ($maxDistance === null) {
			return false;
		}

		$patternLength = mb_strlen($pattern);

		$seenLength = mb_strlen($seen);

		// empty or overly long strings are not compared
		if ($patternLength === 0 || $patternLength > self::FUZZY_MAX_LENGTH || $seenLength > self::FUZZY_MAX_LENGTH) {
			return false;
		}

		// a distance over half the pattern matches too much, so it is clamped there
		$distance = min((int)$maxDistance, intdiv($patternLength, 2));

		// a distance of zero is just an exact rule
		if ($distance < 1) {
			return false;
		}

		// length difference alone can rule it out
		if (abs($seenLength - $patternLength) > (int)$maxDistance) {
			return false;
		}

		return levenshtein($pattern, $seen) <= (int)$maxDistance;
	}

	/**
	 * A span covering the whole text.
	 *
	 * @param string $seen Text.
	 * @return array{start: int, length: int}
	 */
	private function wholeSpan(string $seen): array {
		return ['start' => 0, 'length' => strlen($seen)];
	}

	/**
	 * Undo the common ways spam is spaced out or hidden.
	 *
	 * @param string $text Lowercased text.
	 * @return string Normalized text.
	 */
	private function normalizeField(string $text): string {
		// normalize whitespace
		$text = $this->normalizeWhitespace($text);

		// collapse spaced letters
		$text = $this->collapseSpacedLetters($text);

		// normalize obfuscated URLs
		$text = $this->normalizeObfuscatedUrls($text);

		// strip zero width spaces
		return $this->stripZeroWidthSpaces($text);
	}

	/**
	 * Collapse every run of whitespace into one space and trim.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function normalizeWhitespace(string $text): string {
		// collapse all whitespace into single spaces
		$text = (string)preg_replace('/\s+/u', ' ', $text);

		// trim leading and trailing space
		return trim($text);
	}

	/**
	 * Join letters spaced out one by one, like "v i a g r a".
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function collapseSpacedLetters(string $text): string {
		// collapse sequences like "n e t" or "v i a g r a"
		return (string)preg_replace_callback('/\b(?:[a-zA-Z]\s+){2,}[a-zA-Z]\b/u', $this->removeSpaces(...), $text);
	}

	/**
	 * Close up spaces inside URLs written to dodge filters.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function normalizeObfuscatedUrls(string $text): string {
		// collapse spaces around URL-relevant characters
		$text = (string)preg_replace('/\s*([:\/\.\-\?_=&%#])\s*/u', '$1', $text);

		// collapse spaced letters inside URL-like strings
		return (string)preg_replace_callback('/\b(?:https?|ftp)\s*(?:[:\/\.a-z0-9]\s*){5,}/iu', $this->removeWhitespace(...), $text);
	}

	/**
	 * Remove the plain spaces from a regex match.
	 *
	 * @param array $match preg match.
	 * @return string
	 */
	private function removeSpaces(array $match): string {
		return str_replace(' ', '', $match[0]);
	}

	/**
	 * Remove all whitespace from a regex match.
	 *
	 * @param array $match preg match.
	 * @return string
	 */
	private function removeWhitespace(array $match): string {
		return (string)preg_replace('/\s+/u', '', $match[0]);
	}

	/**
	 * Remove zero-width spaces.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function stripZeroWidthSpaces(string $text): string {
		// remove zero-width space characters
		return str_replace("\u{200B}", '', $text);
	}
}
