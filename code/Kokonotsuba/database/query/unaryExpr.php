<?php

namespace Kokonotsuba\database\query;

/** NOT or unary minus. */
final class unaryExpr implements sqlExpr {
	/**
	 * @param string $operator 'NOT' or '-'.
	 * @param sqlExpr $operand Operand.
	 */
	public function __construct(private readonly string $operator, private readonly sqlExpr $operand) {
		// only these two
		if (!in_array($operator, ['NOT', '-'], true)) {
			throw new \InvalidArgumentException('SQL operator not allowed');
		}
	}

	/**
	 * @param compileContext $ctx Statement being compiled.
	 * @return string Parenthesised expression.
	 */
	public function compile(compileContext $ctx): string {
		return '(' . $this->operator . ' ' . $this->operand->compile($ctx) . ')';
	}
}
