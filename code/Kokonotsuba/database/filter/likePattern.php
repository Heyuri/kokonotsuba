<?php

namespace Kokonotsuba\database\filter;

/** LIKE patterns from user input: % and _ match literally, * is the only wildcard. */
final class likePattern {
	/**
	 * Escape LIKE metacharacters and turn * into %.
	 *
	 * @param string $input User input.
	 * @return string Pattern body (no surrounding %).
	 */
	public static function escape(string $input): string {
		$escaped = strtr($input, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);

		return str_replace('*', '%', $escaped);
	}

	/**
	 * Pattern matching the input anywhere.
	 *
	 * @param string $input User input.
	 * @return string
	 */
	public static function contains(string $input): string {
		return '%' . self::escape($input) . '%';
	}
}
