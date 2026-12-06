<?php

namespace Kokonotsuba\database\query;

/** [NOT] EXISTS (subquery). */
final class existsExpr implements sqlExpr {
	/**
	 * @param queryBuilder $subquery Subquery, may reference outer aliases.
	 * @param bool $not NOT EXISTS.
	 */
	public function __construct(private readonly queryBuilder $subquery, private readonly bool $not = false) {}

	/**
	 * @param compileContext $ctx Statement being compiled.
	 * @return string EXISTS predicate.
	 */
	public function compile(compileContext $ctx): string {
		return ($this->not ? 'NOT EXISTS ' : 'EXISTS ') . $this->subquery->compile($ctx);
	}
}
