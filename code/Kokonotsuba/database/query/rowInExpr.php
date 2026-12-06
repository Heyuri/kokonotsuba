<?php

namespace Kokonotsuba\database\query;

/** (a, b) [NOT] IN ((?, ?), (?, ?)). An empty row list matches nothing (NOT IN: everything); a tuple holding NULL is matched with IS NULL. */
final class rowInExpr implements sqlExpr {
	/**
	 * @param sqlExpr[] $subjects Left-side terms, one per tuple position.
	 * @param array<int, array<int, mixed>> $rows Value tuples (keys ignored), each as wide as $subjects.
	 * @param bool $not NOT IN.
	 */
	public function __construct(
		private readonly array $subjects,
		private readonly array $rows,
		private readonly bool $not = false,
	) {
		// a row value needs at least one column
		if ($subjects === []) {
			throw new \InvalidArgumentException('Row IN needs at least one column');
		}
	}

	/**
	 * @param compileContext $ctx Statement being compiled.
	 * @return string Row-value IN predicate.
	 */
	public function compile(compileContext $ctx): string {
		// empty list: constant result, nothing to bind
		if ($this->rows === []) {
			return $this->not ? '1=1' : '1=0';
		}

		// a tuple holding NULL never compares equal, so those rows are matched one by one
		$plainRows = array_values(array_filter($this->rows, [self::class, 'hasNoNull']));
		$nullRows = array_values(array_filter($this->rows, [self::class, 'hasNull']));

		// plain rows only keep the native [NOT] IN form
		if ($nullRows === []) {
			return $this->compileRowIn($ctx, $plainRows, $this->not);
		}

		// every term that can match a row, ORed together
		$match = '(' . implode(' OR ', $this->compileTerms($ctx, $plainRows, $nullRows)) . ')';

		return $this->not ? 'NOT ' . $match : $match;
	}

	/**
	 * Compile the row IN for plain rows plus one null-aware test per row that holds NULL.
	 *
	 * @param compileContext $ctx Statement being compiled.
	 * @param array<int, array<int, mixed>> $plainRows Rows without NULL.
	 * @param array<int, array<int, mixed>> $nullRows Rows holding at least one NULL.
	 * @return string[] Predicates, any of which matching means the row is in the list.
	 */
	private function compileTerms(compileContext $ctx, array $plainRows, array $nullRows): array {
		$terms = [];

		// the native row IN for rows that compare normally
		if ($plainRows !== []) {
			$terms[] = $this->compileRowIn($ctx, $plainRows, false);
		}

		// one explicit test per row with NULL
		foreach ($nullRows as $row) {
			$terms[] = $this->compileNullRow($ctx, $row);
		}

		return $terms;
	}

	/**
	 * (a, b) [NOT] IN ((?, ?), ...) for rows without NULL.
	 *
	 * @param compileContext $ctx Statement being compiled.
	 * @param array<int, array<int, mixed>> $rows Rows without NULL.
	 * @param bool $not NOT IN.
	 * @return string Row-value IN predicate.
	 */
	private function compileRowIn(compileContext $ctx, array $rows, bool $not): string {
		// left side tuple
		$subject = '(' . sql::compileList($this->subjects, $ctx) . ')';

		// one placeholder tuple per row
		$tuples = [];
		foreach ($rows as $row) {
			$tuples[] = $this->compileTuple($ctx, $row);
		}

		return $subject . ($not ? ' NOT IN (' : ' IN (') . implode(', ', $tuples) . ')';
	}

	/**
	 * (a IS NULL AND b = ?) for one row holding NULL.
	 *
	 * @param compileContext $ctx Statement being compiled.
	 * @param array<int, mixed> $row Values of one tuple.
	 * @return string Parenthesised conjunction.
	 */
	private function compileNullRow(compileContext $ctx, array $row): string {
		$values = $this->checkedValues($row);

		$parts = [];

		// IS NULL where the tuple holds NULL, equality elsewhere
		foreach ($values as $position => $value) {
			$parts[] = $this->compilePositionTest($ctx, $this->subjects[$position], $value);
		}

		return '(' . implode(' AND ', $parts) . ')';
	}

	/**
	 * One column's test inside a null-aware row match.
	 *
	 * @param compileContext $ctx Statement being compiled.
	 * @param sqlExpr $subject Column term.
	 * @param mixed $value Tuple value for that column.
	 * @return string IS NULL or equality predicate.
	 */
	private function compilePositionTest(compileContext $ctx, sqlExpr $subject, mixed $value): string {
		// NULL is tested, never compared
		if ($value === null) {
			return $subject->compile($ctx) . ' IS NULL';
		}

		return $subject->compile($ctx) . ' = ' . $ctx->binder->bind($value);
	}

	/**
	 * Whether a tuple holds NULL.
	 *
	 * @param array<int, mixed> $row Values of one tuple.
	 * @return bool True if any value is NULL.
	 */
	private static function hasNull(array $row): bool {
		return in_array(null, $row, true);
	}

	/**
	 * Whether a tuple holds no NULL.
	 *
	 * @param array<int, mixed> $row Values of one tuple.
	 * @return bool True if every value is set.
	 */
	private static function hasNoNull(array $row): bool {
		return !self::hasNull($row);
	}

	/**
	 * A tuple's values, after checking its width.
	 *
	 * @param array<int, mixed> $row Values of one tuple.
	 * @return array<int, mixed> Values reindexed from 0.
	 */
	private function checkedValues(array $row): array {
		$values = array_values($row);

		// every tuple must match the column count
		if (count($values) !== count($this->subjects)) {
			throw new \InvalidArgumentException('Row IN tuple width does not match its columns');
		}

		return $values;
	}

	/**
	 * Bind one value tuple.
	 *
	 * @param compileContext $ctx Statement being compiled.
	 * @param array<int, mixed> $row Values of one tuple.
	 * @return string Parenthesised placeholders.
	 */
	private function compileTuple(compileContext $ctx, array $row): string {
		$values = $this->checkedValues($row);

		$placeholders = [];

		// one placeholder per value
		foreach ($values as $value) {
			$placeholders[] = $ctx->binder->bind($value);
		}

		return '(' . implode(', ', $placeholders) . ')';
	}
}
