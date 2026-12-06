<?php

namespace Kokonotsuba\database\filter;

use Kokonotsuba\database\query\conditionGroup;

/** One filter field: which request keys it reads, how they are cleaned, and the condition it adds. */
interface filterRule {
	/**
	 * Request keys this rule reads, each mapped to whether it is a list.
	 *
	 * @return array<string, bool> key => is list
	 */
	public function keys(): array;

	/**
	 * Add this rule's condition when its input is present and valid.
	 *
	 * @param conditionGroup $where Where to add the condition.
	 * @param array<string, mixed> $filters Cleaned filter values.
	 * @param string $alias Table alias to qualify columns with ('' for none).
	 * @return void
	 */
	public function apply(conditionGroup $where, array $filters, string $alias): void;
}
