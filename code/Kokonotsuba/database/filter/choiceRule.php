<?php

namespace Kokonotsuba\database\filter;

use Kokonotsuba\database\query\conditionGroup;

/** One of a fixed set of choices, each mapped to a value or a NULL test; unknown input is ignored. */
final class choiceRule implements filterRule {
	/** Choice means "column IS NULL". */
	public const IS_NULL = "\0null";

	/** Choice means "column IS NOT NULL". */
	public const IS_NOT_NULL = "\0notnull";

	/**
	 * @param string $key Request key.
	 * @param string $column Column.
	 * @param array<string, scalar> $choices Input => value, IS_NULL or IS_NOT_NULL.
	 */
	public function __construct(private readonly string $key, private readonly string $column, private readonly array $choices) {}

	/** @return array<string, bool> */
	public function keys(): array {
		return [$this->key => false];
	}

	/**
	 * @param conditionGroup $where Where to add the condition.
	 * @param array<string, mixed> $filters Cleaned filter values.
	 * @param string $alias Column alias.
	 * @return void
	 */
	public function apply(conditionGroup $where, array $filters, string $alias): void {
		$choice = filterInput::text($filters, $this->key);

		// nothing chosen, or not a known choice
		if ($choice === null || !array_key_exists($choice, $this->choices)) {
			return;
		}

		$column = filterSet::qualify($alias, $this->column);
		$value = $this->choices[$choice];

		// NULL tests
		if ($value === self::IS_NULL || $value === self::IS_NOT_NULL) {
			$value === self::IS_NULL ? $where->whereNull($column) : $where->whereNotNull($column);
			return;
		}

		$where->where($column, $value);
	}
}
