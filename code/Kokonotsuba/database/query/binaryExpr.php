<?php

namespace Kokonotsuba\database\query;

/** Two expressions joined by an allowlisted operator. */
final class binaryExpr implements sqlExpr {
	/** Operators that may be used. */
	private const ALLOWED = [
		'+', '-', '*', '/', '%', 'DIV', '^', '&', '|',
		'=', '<>', '!=', '<', '>', '<=', '>=', '<=>',
		'AND', 'OR', 'LIKE', 'NOT LIKE', 'REGEXP', 'NOT REGEXP', 'IS', 'IS NOT',
	];

	private readonly string $operator;

	/**
	 * @param sqlExpr $left Left side.
	 * @param string $operator Operator.
	 * @param sqlExpr $right Right side.
	 */
	public function __construct(private readonly sqlExpr $left, string $operator, private readonly sqlExpr $right) {
		$operator = strtoupper($operator);

		// only allowlisted operators
		if (!in_array($operator, self::ALLOWED, true)) {
			throw new \InvalidArgumentException('SQL operator not allowed');
		}

		$this->operator = $operator;
	}

	/**
	 * @param compileContext $ctx Statement being compiled.
	 * @return string Parenthesised expression.
	 */
	public function compile(compileContext $ctx): string {
		return '(' . $this->left->compile($ctx) . " {$this->operator} " . $this->right->compile($ctx) . ')';
	}
}
