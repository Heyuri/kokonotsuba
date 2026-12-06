<?php

namespace Kokonotsuba\database\query;

/**
 * An integer written into the SQL rather than bound.
 *
 * For the few places MariaDB will not take a placeholder, such as the precision in
 * CURRENT_TIMESTAMP(3). The value is typed int, so nothing but digits can reach the SQL.
 */
final class literalIntExpr implements sqlExpr {
	/**
	 * @param int $value Integer to inline.
	 */
	public function __construct(private readonly int $value) {}

	/**
	 * @param compileContext $ctx Statement being compiled.
	 * @return string Decimal digits, with a sign when negative.
	 */
	public function compile(compileContext $ctx): string {
		return (string)$this->value;
	}
}
