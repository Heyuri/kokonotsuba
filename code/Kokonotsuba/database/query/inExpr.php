<?php

namespace Kokonotsuba\database\query;

/** expr [NOT] IN (values | subquery). An empty value list matches nothing (NOT IN: everything); a NULL value is an IS [NOT] NULL test. */
final class inExpr implements sqlExpr {
	/**
	 * @param sqlExpr $subject Left side.
	 * @param array|queryBuilder $values Values (keys ignored) or a subquery.
	 * @param bool $not NOT IN.
	 */
	public function __construct(
		private readonly sqlExpr $subject,
		private readonly array|queryBuilder $values,
		private readonly bool $not = false,
	) {}

	/**
	 * @param compileContext $ctx Statement being compiled.
	 * @return string IN predicate.
	 */
	public function compile(compileContext $ctx): string {
		// subquery
		if ($this->values instanceof queryBuilder) {
			return $this->subject->compile($ctx) . ($this->not ? ' NOT IN ' : ' IN ') . $this->values->compile($ctx);
		}

		// empty list: constant result, nothing to bind
		if ($this->values === []) {
			return $this->not ? '1=1' : '1=0';
		}

		$values = array_values($this->values);
		$nonNull = array_values(array_filter($values, self::isNotNull(...)));

		// a NULL in the list never compares equal: test it with IS [NOT] NULL instead
		if (count($nonNull) !== count($values)) {
			return $this->compileWithNull($ctx, $nonNull);
		}

		return $this->compileList($ctx, $values);
	}

	/**
	 * subject [NOT] IN (:p, :p) for a list without NULL.
	 *
	 * @param compileContext $ctx Statement being compiled.
	 * @param array<int, mixed> $values Non-empty list of values.
	 * @return string
	 */
	private function compileList(compileContext $ctx, array $values): string {
		$placeholders = [];

		// one placeholder per value, by position
		foreach ($values as $value) {
			$placeholders[] = $ctx->binder->bind($value);
		}

		return $this->subject->compile($ctx) . ($this->not ? ' NOT IN ' : ' IN ') . '(' . implode(', ', $placeholders) . ')';
	}

	/**
	 * A list that held NULL: IN adds "OR IS NULL", NOT IN adds "AND IS NOT NULL".
	 *
	 * @param compileContext $ctx Statement being compiled.
	 * @param array<int, mixed> $nonNull The list without its NULLs.
	 * @return string
	 */
	private function compileWithNull(compileContext $ctx, array $nonNull): string {
		$nullTest = $this->subject->compile($ctx) . ($this->not ? ' IS NOT NULL' : ' IS NULL');

		// only NULLs: the null test alone
		if ($nonNull === []) {
			return $nullTest;
		}

		return '(' . $this->compileList($ctx, $nonNull) . ($this->not ? ' AND ' : ' OR ') . $nullTest . ')';
	}

	/**
	 * Whether a list value is not NULL.
	 *
	 * @param mixed $value List value.
	 * @return bool
	 */
	private static function isNotNull(mixed $value): bool {
		return $value !== null;
	}
}
