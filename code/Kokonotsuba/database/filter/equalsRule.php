<?php

namespace Kokonotsuba\database\filter;

use Kokonotsuba\database\query\conditionGroup;

/** Exact match on one column, as int or string. */
final class equalsRule implements filterRule {
	/**
	 * @param string $key Request key.
	 * @param string $column Column.
	 * @param bool $asInt Compare as an integer (non-numeric input is ignored).
	 */
	public function __construct(private readonly string $key, private readonly string $column, private readonly bool $asInt = false) {}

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

		// nothing typed, or not a number where one is needed
		if ($text === null || ($this->asInt && !ctype_digit($text))) {
			return;
		}

		$where->where(filterSet::qualify($alias, $this->column), $this->asInt ? (int)$text : $text);
	}
}
