<?php

namespace Kokonotsuba\database\query;

/** (SELECT ...) UNION [ALL] (SELECT ...), as a derived table source. */
final class unionExpr implements sqlExpr {
	/**
	 * @param queryBuilder[] $selects At least two selects.
	 * @param bool $all UNION ALL.
	 */
	public function __construct(private readonly array $selects, private readonly bool $all) {
		// a union needs two sides
		if (count($selects) < 2) {
			throw new \InvalidArgumentException('UNION needs at least two selects');
		}
	}

	/**
	 * @param compileContext $ctx Statement being compiled.
	 * @return string Parenthesised union.
	 */
	public function compile(compileContext $ctx): string {
		$parts = [];

		// each select compiles in its own scope
		foreach ($this->selects as $select) {
			$parts[] = $select->compile($ctx);
		}

		return '(' . implode($this->all ? ' UNION ALL ' : ' UNION ', $parts) . ')';
	}
}
