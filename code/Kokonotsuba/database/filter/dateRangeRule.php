<?php

namespace Kokonotsuba\database\filter;

use Kokonotsuba\database\query\conditionGroup;

/** Inclusive date range from two keys; reversed bounds are swapped. */
final class dateRangeRule implements filterRule {
	/**
	 * @param string $afterKey Key of the lower bound.
	 * @param string $beforeKey Key of the upper bound.
	 * @param string $column Column.
	 */
	public function __construct(private readonly string $afterKey, private readonly string $beforeKey, private readonly string $column) {}

	/** @return array<string, bool> */
	public function keys(): array {
		return [$this->afterKey => false, $this->beforeKey => false];
	}

	/**
	 * @param conditionGroup $where Where to add the condition.
	 * @param array<string, mixed> $filters Cleaned filter values.
	 * @param string $alias Column alias.
	 * @return void
	 */
	public function apply(conditionGroup $where, array $filters, string $alias): void {
		$after = filterInput::date($filters, $this->afterKey);
		$before = filterInput::date($filters, $this->beforeKey);
		$column = filterSet::qualify($alias, $this->column);

		// both bounds: order them
		if ($after !== null && $before !== null) {
			[$after, $before] = [min($after, $before), max($after, $before)];
		}

		// each bound on its own
		if ($after !== null) {
			$where->where($column, '>=', $after);
		}
		if ($before !== null) {
			$where->where($column, '<=', $before);
		}
	}
}
