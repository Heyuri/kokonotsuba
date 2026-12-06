<?php

namespace Kokonotsuba\database\filter;

use Kokonotsuba\database\query\conditionGroup;

/**
 * Column IN a list of strings.
 *
 * With $emptyMatchesNothing, a key that is present with an empty list matches no rows (the caller
 * deselected everything); an absent key adds no condition either way.
 */
final class stringListRule implements filterRule {
	/**
	 * @param string $key Request key.
	 * @param string $column Column.
	 * @param bool $emptyMatchesNothing Present-but-empty means "match nothing".
	 */
	public function __construct(private readonly string $key, private readonly string $column, private readonly bool $emptyMatchesNothing = false) {}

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
		// absent: no condition
		if (!array_key_exists($this->key, $filters)) {
			return;
		}

		$values = filterInput::list($filters[$this->key]);

		// whereIn([]) already matches nothing
		if ($values !== [] || $this->emptyMatchesNothing) {
			$where->whereIn(filterSet::qualify($alias, $this->column), $values);
		}
	}
}
