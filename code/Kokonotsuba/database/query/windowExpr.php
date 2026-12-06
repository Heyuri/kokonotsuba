<?php

namespace Kokonotsuba\database\query;

/** fn() OVER (PARTITION BY ... ORDER BY ...). */
final class windowExpr implements sqlExpr {
	/** @var sqlExpr[] */
	private array $partitions = [];

	/** @var array<int, array{0: sqlExpr, 1: string}> */
	private array $orders = [];

	/**
	 * @param funcExpr $function Window or aggregate function.
	 */
	public function __construct(private readonly funcExpr $function) {}

	/**
	 * Add PARTITION BY expressions.
	 *
	 * @param sqlExpr|string ...$expressions Expressions or column references.
	 * @return static
	 */
	public function partitionBy(sqlExpr|string ...$expressions): static {
		foreach ($expressions as $expression) {
			$this->partitions[] = sql::expr($expression);
		}

		return $this;
	}

	/**
	 * Add an ORDER BY term.
	 *
	 * @param sqlExpr|string $expression Expression or column reference.
	 * @param string $direction ASC or DESC.
	 * @return static
	 */
	public function orderBy(sqlExpr|string $expression, string $direction = 'ASC'): static {
		$this->orders[] = [sql::expr($expression), sql::direction($direction)];

		return $this;
	}

	/**
	 * @param compileContext $ctx Statement being compiled.
	 * @return string Window expression.
	 */
	public function compile(compileContext $ctx): string {
		$parts = [];

		// PARTITION BY
		if ($this->partitions !== []) {
			$parts[] = 'PARTITION BY ' . sql::compileList($this->partitions, $ctx);
		}

		// ORDER BY
		if ($this->orders !== []) {
			$parts[] = 'ORDER BY ' . sql::compileOrders($this->orders, $ctx);
		}

		return $this->function->compile($ctx) . ' OVER (' . implode(' ', $parts) . ')';
	}
}
