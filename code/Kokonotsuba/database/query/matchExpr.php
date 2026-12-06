<?php

namespace Kokonotsuba\database\query;

/** MATCH (cols) AGAINST (value IN BOOLEAN MODE). */
final class matchExpr implements sqlExpr {
	/**
	 * @param columnExpr[] $columns FULLTEXT-indexed columns.
	 * @param sqlExpr $against Search string, usually a bound value.
	 */
	public function __construct(private readonly array $columns, private readonly sqlExpr $against) {
		// at least one column
		if ($columns === []) {
			throw new \InvalidArgumentException('MATCH needs a column');
		}
	}

	/**
	 * @param compileContext $ctx Statement being compiled.
	 * @return string MATCH expression.
	 */
	public function compile(compileContext $ctx): string {
		return 'MATCH (' . sql::compileList($this->columns, $ctx) . ') AGAINST (' . $this->against->compile($ctx) . ' IN BOOLEAN MODE)';
	}
}
