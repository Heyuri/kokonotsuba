<?php

namespace Kokonotsuba\database\filter;

use Kokonotsuba\database\query\conditionGroup;

/** column <op> value for one bound ( <, >, <=, >= ). */
final class compareRule implements filterRule {
	/**
	 * @param string $key Request key.
	 * @param string $column Column.
	 * @param string $operator One of <, >, <=, >=.
	 */
	public function __construct(private readonly string $key, private readonly string $column, private readonly string $operator) {
		// only range operators
		if (!in_array($operator, ['<', '>', '<=', '>='], true)) {
			throw new \InvalidArgumentException('compareRule takes a range operator');
		}
	}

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
		$text = filterInput::text($filters, $this->key);

		// nothing typed
		if ($text !== null) {
			$where->where(filterSet::qualify($alias, $this->column), $this->operator, $text);
		}
	}
}
