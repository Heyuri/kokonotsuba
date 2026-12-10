<?php

namespace Kokonotsuba\post;

/**
 * One search field's compiled terms.
 *
 * Plain words go to the FULLTEXT index; terms holding symbols (e.g. "[OC]"), which the
 * index cannot store, are matched literally with LIKE. Exclusions are kept apart so
 * they apply to both kinds of match.
 */
class postSearchTerms {
	/** @var string[] Boolean-mode tokens a post must (AND) or may (OR) match. */
	private array $wantedWords = [];

	/** @var string[] Boolean-mode tokens a post must not match. */
	private array $excludedWords = [];

	/** @var string[] Literal text a post must (AND) or may (OR) contain. */
	private array $wantedLiterals = [];

	/** @var string[] Literal text a post must not contain. */
	private array $excludedLiterals = [];

	/**
	 * @param bool $matchAny OR mode: any wanted term may match, rather than all of them.
	 */
	public function __construct(private readonly bool $matchAny = false) {}

	/**
	 * Add a full-text token.
	 *
	 * @param string $token   Boolean-mode token, e.g. "+cat*".
	 * @param bool   $exclude Whether posts holding it are left out.
	 * @return void
	 */
	public function addWord(string $token, bool $exclude): void {
		// exclusions are matched apart from the wanted terms
		if ($exclude) {
			$this->excludedWords[] = $token;

			return;
		}

		$this->wantedWords[] = $token;
	}

	/**
	 * Add a literal term.
	 *
	 * @param string $literal Text matched as typed.
	 * @param bool   $exclude Whether posts holding it are left out.
	 * @return void
	 */
	public function addLiteral(string $literal, bool $exclude): void {
		// exclusions are matched apart from the wanted terms
		if ($exclude) {
			$this->excludedLiterals[] = $literal;

			return;
		}

		$this->wantedLiterals[] = $literal;
	}

	/**
	 * Wanted full-text tokens as one boolean-mode string.
	 *
	 * @return string
	 */
	public function wantedFulltext(): string {
		return implode(' ', $this->wantedWords);
	}

	/**
	 * Excluded full-text tokens as one boolean-mode string, matched with NOT.
	 *
	 * @return string
	 */
	public function excludedFulltext(): string {
		return implode(' ', $this->excludedWords);
	}

	/**
	 * @return string[]
	 */
	public function wantedLiterals(): array {
		return $this->wantedLiterals;
	}

	/**
	 * @return string[]
	 */
	public function excludedLiterals(): array {
		return $this->excludedLiterals;
	}

	/**
	 * Whether any wanted term may match (OR mode) rather than all of them.
	 *
	 * @return bool
	 */
	public function matchesAny(): bool {
		return $this->matchAny;
	}

	/**
	 * Whether a post has anything to match; exclusions alone match nothing.
	 *
	 * @return bool
	 */
	public function hasWanted(): bool {
		return $this->wantedWords !== [] || $this->wantedLiterals !== [];
	}

	/**
	 * Number of terms of every kind.
	 *
	 * @return int
	 */
	public function count(): int {
		return count($this->wantedWords) + count($this->excludedWords) + count($this->wantedLiterals) + count($this->excludedLiterals);
	}

	/**
	 * Whether no term survived parsing.
	 *
	 * @return bool
	 */
	public function isEmpty(): bool {
		return $this->count() === 0;
	}
}
