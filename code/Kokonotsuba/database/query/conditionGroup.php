<?php

namespace Kokonotsuba\database\query;

/**
 * A list of conditions joined by AND / OR, used for WHERE, JOIN ON and nested groups.
 *
 * Methods starting with "or" join with OR, the rest with AND.
 */
class conditionGroup implements sqlExpr {
	/** Operators that turn a null value into IS [NOT] NULL. */
	private const NULL_OPERATORS = ['=', '<>', '!=', 'IS', 'IS NOT'];

	/** @var array<int, array{0: string, 1: sqlExpr}> glue => condition */
	private array $conditions = [];

	/**
	 * column = value, or column <op> value.
	 *
	 * @param sqlExpr|string $column Column reference or expression.
	 * @param mixed $operatorOrValue Operator when $value is given, else the value.
	 * @param mixed $value Value (bound); an sqlExpr is compiled instead.
	 * @return static
	 */
	public function where(sqlExpr|string $column, mixed $operatorOrValue, mixed $value = null): static {
		return $this->add('AND', $this->comparison($column, $operatorOrValue, $value, func_num_args()));
	}

	/**
	 * OR form of where().
	 *
	 * @param sqlExpr|string $column Column reference or expression.
	 * @param mixed $operatorOrValue Operator when $value is given, else the value.
	 * @param mixed $value Value.
	 * @return static
	 */
	public function orWhere(sqlExpr|string $column, mixed $operatorOrValue, mixed $value = null): static {
		return $this->add('OR', $this->comparison($column, $operatorOrValue, $value, func_num_args()));
	}

	/**
	 * Compare two columns.
	 *
	 * @param string $left Column reference.
	 * @param string $operator Operator.
	 * @param string $right Column reference.
	 * @return static
	 */
	public function whereColumn(string $left, string $operator, string $right): static {
		return $this->add('AND', new binaryExpr(new columnExpr($left), $operator, new columnExpr($right)));
	}

	/**
	 * Any boolean expression built with sql::.
	 *
	 * @param sqlExpr $condition Condition.
	 * @return static
	 */
	public function whereExpr(sqlExpr $condition): static {
		return $this->add('AND', $condition);
	}

	/**
	 * OR form of whereExpr().
	 *
	 * @param sqlExpr $condition Condition.
	 * @return static
	 */
	public function orWhereExpr(sqlExpr $condition): static {
		return $this->add('OR', $condition);
	}

	/**
	 * column IN (values | subquery). Keys of $values are ignored.
	 *
	 * @param sqlExpr|string $column Column reference or expression.
	 * @param array|queryBuilder $values Values or subquery.
	 * @return static
	 */
	public function whereIn(sqlExpr|string $column, array|queryBuilder $values): static {
		return $this->add('AND', new inExpr(sql::expr($column), $values));
	}

	/**
	 * column NOT IN (values | subquery).
	 *
	 * @param sqlExpr|string $column Column reference or expression.
	 * @param array|queryBuilder $values Values or subquery.
	 * @return static
	 */
	public function whereNotIn(sqlExpr|string $column, array|queryBuilder $values): static {
		return $this->add('AND', new inExpr(sql::expr($column), $values, true));
	}

	/**
	 * OR form of whereIn().
	 *
	 * @param sqlExpr|string $column Column reference or expression.
	 * @param array|queryBuilder $values Values or subquery.
	 * @return static
	 */
	public function orWhereIn(sqlExpr|string $column, array|queryBuilder $values): static {
		return $this->add('OR', new inExpr(sql::expr($column), $values));
	}

	/**
	 * column IS NULL.
	 *
	 * @param sqlExpr|string $column Column reference or expression.
	 * @return static
	 */
	public function whereNull(sqlExpr|string $column): static {
		return $this->add('AND', new nullCheckExpr(sql::expr($column)));
	}

	/**
	 * column IS NOT NULL.
	 *
	 * @param sqlExpr|string $column Column reference or expression.
	 * @return static
	 */
	public function whereNotNull(sqlExpr|string $column): static {
		return $this->add('AND', new nullCheckExpr(sql::expr($column), true));
	}

	/**
	 * OR form of whereNull().
	 *
	 * @param sqlExpr|string $column Column reference or expression.
	 * @return static
	 */
	public function orWhereNull(sqlExpr|string $column): static {
		return $this->add('OR', new nullCheckExpr(sql::expr($column)));
	}

	/**
	 * EXISTS (subquery).
	 *
	 * @param queryBuilder $subquery Subquery.
	 * @return static
	 */
	public function whereExists(queryBuilder $subquery): static {
		return $this->add('AND', new existsExpr($subquery));
	}

	/**
	 * NOT EXISTS (subquery).
	 *
	 * @param queryBuilder $subquery Subquery.
	 * @return static
	 */
	public function whereNotExists(queryBuilder $subquery): static {
		return $this->add('AND', new existsExpr($subquery, true));
	}

	/**
	 * (col1, col2) IN ((v1, v2), ...). An empty row list matches nothing.
	 *
	 * @param array<int, sqlExpr|string> $columns Column references or expressions.
	 * @param array<int, array<int, mixed>> $rows Value tuples, each as wide as $columns.
	 * @return static
	 */
	public function whereRowIn(array $columns, array $rows): static {
		return $this->add('AND', new rowInExpr($this->expressions($columns), $rows));
	}

	/**
	 * (col1, col2) NOT IN ((v1, v2), ...). An empty row list matches everything.
	 *
	 * @param array<int, sqlExpr|string> $columns Column references or expressions.
	 * @param array<int, array<int, mixed>> $rows Value tuples, each as wide as $columns.
	 * @return static
	 */
	public function whereRowNotIn(array $columns, array $rows): static {
		return $this->add('AND', new rowInExpr($this->expressions($columns), $rows, true));
	}

	/**
	 * A condition no row satisfies (compiles to 1=0, nothing bound).
	 *
	 * @return static
	 */
	public function whereNever(): static {
		return $this->add('AND', new inExpr(sql::value(0), []));
	}

	/**
	 * Parenthesised group joined with AND.
	 *
	 * @param callable(conditionGroup): mixed $build Fills the group.
	 * @return static
	 */
	public function whereGroup(callable $build): static {
		return $this->add('AND', $this->group($build));
	}

	/**
	 * Parenthesised group joined with OR.
	 *
	 * @param callable(conditionGroup): mixed $build Fills the group.
	 * @return static
	 */
	public function orWhereGroup(callable $build): static {
		return $this->add('OR', $this->group($build));
	}

	/**
	 * Whether no condition was added; empty nested groups do not count.
	 *
	 * @return bool
	 */
	public function isEmpty(): bool {
		return $this->activeConditions() === [];
	}

	/**
	 * @param compileContext $ctx Statement being compiled.
	 * @return string Conditions in parentheses, or "1=1" when empty.
	 */
	public function compile(compileContext $ctx): string {
		$conditions = $this->activeConditions();

		// nothing to filter on
		if ($conditions === []) {
			return '1=1';
		}

		$sql = '';

		// glue every condition after the first
		foreach ($conditions as $position => [$glue, $condition]) {
			$sql .= ($position === 0 ? '' : " {$glue} ") . $condition->compile($ctx);
		}

		return "({$sql})";
	}

	/**
	 * Conditions minus empty nested groups, which would compile to 1=1 and widen an OR
	 * or let an unscoped UPDATE/DELETE past the WHERE guard.
	 *
	 * @return array<int, array{0: string, 1: sqlExpr}>
	 */
	private function activeConditions(): array {
		return array_values(array_filter($this->conditions, self::isLiveCondition(...)));
	}

	/**
	 * Whether a stored condition adds anything; a subquery builder always does.
	 *
	 * @param array{0: string, 1: sqlExpr} $entry Glue and condition.
	 * @return bool
	 */
	private static function isLiveCondition(array $entry): bool {
		$condition = $entry[1];

		// a plain group with nothing in it filters nothing
		$isPlainGroup = $condition instanceof conditionGroup && !$condition instanceof queryBuilder;

		return !$isPlainGroup || !$condition->isEmpty();
	}

	/**
	 * Append a condition.
	 *
	 * @param string $glue AND or OR.
	 * @param sqlExpr $condition Condition.
	 * @return static
	 */
	private function add(string $glue, sqlExpr $condition): static {
		$this->conditions[] = [$glue, $condition];

		return $this;
	}

	/**
	 * Build the comparison for where()/orWhere().
	 *
	 * @param sqlExpr|string $column Column reference or expression.
	 * @param mixed $operatorOrValue Operator or value.
	 * @param mixed $value Value.
	 * @param int $argumentCount Arguments the caller passed.
	 * @return sqlExpr
	 */
	private function comparison(sqlExpr|string $column, mixed $operatorOrValue, mixed $value, int $argumentCount): sqlExpr {
		// two arguments: equality
		[$operator, $value] = $argumentCount === 2 ? ['=', $operatorOrValue] : [$operatorOrValue, $value];

		// a null value means IS NULL, never "= NULL" or a bound "IS ?"
		if ($value === null && is_string($operator) && in_array(strtoupper($operator), self::NULL_OPERATORS, true)) {
			return new nullCheckExpr(sql::expr($column), !in_array(strtoupper($operator), ['=', 'IS'], true));
		}

		return new binaryExpr(sql::expr($column), (string)$operator, sql::value($value));
	}

	/**
	 * Column references or expressions as expressions.
	 *
	 * @param array<int, sqlExpr|string> $columns Terms.
	 * @return sqlExpr[]
	 */
	private function expressions(array $columns): array {
		return array_map([sql::class, 'expr'], array_values($columns));
	}

	/**
	 * Build a nested group.
	 *
	 * @param callable(conditionGroup): mixed $build Fills the group.
	 * @return conditionGroup
	 */
	private function group(callable $build): conditionGroup {
		$group = new conditionGroup();
		$build($group);

		return $group;
	}
}
