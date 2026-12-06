<?php

namespace Kokonotsuba\database\query;

/** CAST(expr AS type). */
final class castExpr implements sqlExpr {
	/**
	 * @param sqlExpr $expr Expression to cast.
	 * @param keywordExpr $type Target type.
	 */
	public function __construct(private readonly sqlExpr $expr, private readonly keywordExpr $type) {}

	/**
	 * @param compileContext $ctx Statement being compiled.
	 * @return string CAST call.
	 */
	public function compile(compileContext $ctx): string {
		return 'CAST(' . $this->expr->compile($ctx) . ' AS ' . $this->type->compile($ctx) . ')';
	}
}
