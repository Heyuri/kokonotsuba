<?php

namespace Kokonotsuba\database\query;

/** INTERVAL n UNIT. */
final class intervalExpr implements sqlExpr {
	/**
	 * @param sqlExpr $amount Amount, usually a bound value.
	 * @param keywordExpr $unit Time unit.
	 */
	public function __construct(private readonly sqlExpr $amount, private readonly keywordExpr $unit) {}

	/**
	 * @param compileContext $ctx Statement being compiled.
	 * @return string INTERVAL expression.
	 */
	public function compile(compileContext $ctx): string {
		return 'INTERVAL ' . $this->amount->compile($ctx) . ' ' . $this->unit->compile($ctx);
	}
}
