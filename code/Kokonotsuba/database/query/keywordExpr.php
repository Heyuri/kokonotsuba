<?php

namespace Kokonotsuba\database\query;

/** A fixed SQL keyword from an allowlist (time units, NULL, cast types). */
final class keywordExpr implements sqlExpr {
	/** Keywords that may appear. */
	private const ALLOWED = [
		'NULL', 'MICROSECOND', 'SECOND', 'MINUTE', 'HOUR', 'DAY', 'WEEK', 'MONTH', 'QUARTER', 'YEAR',
		'BINARY', 'SIGNED', 'UNSIGNED', 'CHAR', 'DATE', 'DATETIME', 'TIME', 'DECIMAL',
	];

	private readonly string $keyword;

	/**
	 * @param string $keyword Keyword, any case.
	 */
	public function __construct(string $keyword) {
		$keyword = strtoupper($keyword);

		// only allowlisted keywords
		if (!in_array($keyword, self::ALLOWED, true)) {
			throw new \InvalidArgumentException('SQL keyword not allowed');
		}

		$this->keyword = $keyword;
	}

	/**
	 * @param compileContext $ctx Statement being compiled.
	 * @return string Keyword.
	 */
	public function compile(compileContext $ctx): string {
		return $this->keyword;
	}
}
