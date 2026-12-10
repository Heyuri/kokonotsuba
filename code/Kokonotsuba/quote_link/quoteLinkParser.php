<?php

namespace Kokonotsuba\quote_link;

/**
 * Finds the post numbers a comment quotes, as ">>123", ">>No.123" or ">>>/board/123".
 *
 * Pure, so the post form and the editor read a comment the same way and it can be tested
 * without a database. Comments are stored as typed, so '>' is the usual spelling; '&gt;' still
 * matches for legacy rows.
 */
final class quoteLinkParser {
	/** Same-board quote: ">>123" or ">>No.123". */
	private const SAME_BOARD_PATTERN = '/(?:&gt;|>|＞){2}(?:No\.)?(\d+)/i';

	/** Cross-board quote, including subdomain-qualified boards like ">>>/img.b/123". */
	private const CROSS_BOARD_PATTERN = '/(?:&gt;|>|＞){3}\/((?:[a-zA-Z0-9_-]+\.)*[a-zA-Z0-9_-]+)\/(\d+)/i';

	/**
	 * Post numbers quoted on the comment's own board, each once.
	 *
	 * @param string $comment Comment as stored.
	 * @return array<int, int> Quoted post numbers in first-seen order.
	 */
	public static function sameBoardNumbers(string $comment): array {
		// no same-board quote at all
		if (!preg_match_all(self::SAME_BOARD_PATTERN, $comment, $matches)) {
			return [];
		}

		// each number once, as ints
		return array_values(array_unique(array_map('intval', $matches[1])));
	}

	/**
	 * Post numbers quoted on other boards, grouped by the board reference as written.
	 *
	 * @param string $comment Comment as stored.
	 * @return array<string, array<int, int>> Board reference => quoted post numbers, each once.
	 */
	public static function crossBoardNumbers(string $comment): array {
		// no cross-board quote at all
		if (!preg_match_all(self::CROSS_BOARD_PATTERN, $comment, $matches, PREG_SET_ORDER)) {
			return [];
		}

		$numbersByBoard = [];

		// group each quoted number under its board reference
		foreach ($matches as $match) {
			$numbersByBoard[$match[1]][] = (int)$match[2];
		}

		// each number once per board
		return array_map(self::uniqueNumbers(...), $numbersByBoard);
	}

	/**
	 * Drop repeated numbers and reindex.
	 *
	 * @param array<int, int> $numbers Post numbers.
	 * @return array<int, int> The numbers, each once.
	 */
	private static function uniqueNumbers(array $numbers): array {
		return array_values(array_unique($numbers));
	}
}
