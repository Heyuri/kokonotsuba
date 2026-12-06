<?php

namespace Kokonotsuba\database\filter;

use Kokonotsuba\database\query\conditionGroup;

/** Column IN a list of integers (boards, roles); no selection means no condition. */
final class intListRule implements filterRule {
	/**
	 * @param string $key Request key.
	 * @param string $column Column.
	 */
	public function __construct(private readonly string $key, private readonly string $column) {}

	/** @return array<string, bool> */
	public function keys(): array {
		return [$this->key => true];
	}

	/**
	 * @param conditionGroup $where Where to add the condition.
	 * @param array<string, mixed> $filters Cleaned filter values.
	 * @param string $alias Column alias.
	 * @return void
	 */
	public function apply(conditionGroup $where, array $filters, string $alias): void {
		$values = filterInput::intList($filters, $this->key);

		// nothing selected
		if ($values !== []) {
			$where->whereIn(filterSet::qualify($alias, $this->column), $values);
		}
	}
}
