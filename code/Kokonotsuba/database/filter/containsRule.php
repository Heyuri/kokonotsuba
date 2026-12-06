<?php

namespace Kokonotsuba\database\filter;

use Kokonotsuba\database\query\conditionGroup;

/** Text found anywhere in any of the columns (LIKE, escaped, * as wildcard). */
final class containsRule implements filterRule {
	/**
	 * @param string $key Request key.
	 * @param string[] $columns Columns, matched with OR.
	 */
	public function __construct(private readonly string $key, private readonly array $columns) {}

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
		if ($text === null) {
			return;
		}

		$pattern = likePattern::contains($text);
		$where->whereGroup(fn(conditionGroup $any) => $this->matchAny($any, $pattern, $alias));
	}

	/**
	 * OR the pattern over every column.
	 *
	 * @param conditionGroup $any Group to fill.
	 * @param string $pattern LIKE pattern.
	 * @param string $alias Column alias.
	 * @return void
	 */
	private function matchAny(conditionGroup $any, string $pattern, string $alias): void {
		foreach ($this->columns as $column) {
			$any->orWhere(filterSet::qualify($alias, $column), 'LIKE', $pattern);
		}
	}
}
