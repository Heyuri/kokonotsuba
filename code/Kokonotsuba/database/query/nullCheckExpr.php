<?php

namespace Kokonotsuba\database\query;

/** expr IS [NOT] NULL. */
final class nullCheckExpr implements sqlExpr {
	/**
	 * @param sqlExpr $subject Expression to test.
	 * @param bool $not IS NOT NULL.
	 */
	public function __construct(private readonly sqlExpr $subject, private readonly bool $not = false) {}

	/**
	 * @param compileContext $ctx Statement being compiled.
	 * @return string NULL test.
	 */
	public function compile(compileContext $ctx): string {
		return $this->subject->compile($ctx) . ($this->not ? ' IS NOT NULL' : ' IS NULL');
	}
}
