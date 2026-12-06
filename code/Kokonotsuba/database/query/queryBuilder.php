<?php

namespace Kokonotsuba\database\query;

use Kokonotsuba\database\databaseConnection;

/**
 * Fluent SELECT / INSERT / UPDATE / DELETE builder.
 *
 * Values are always bound under unique placeholders, identifiers are checked against the schema,
 * and only allowlisted functions, operators and keywords can appear. There is no way to pass SQL
 * text in, so a repository built on it cannot be injected.
 */
class queryBuilder extends conditionGroup {
	/** @var sqlExpr|string|null table name, or a subquery/union for a derived table */
	private sqlExpr|string|null $source;

	private ?string $alias;

	/** @var array<int, array{0: sqlExpr, 1: ?string}> expression, output alias */
	private array $selects = [];

	private bool $distinct = false;

	/** @var array<int, array{type: string, source: sqlExpr|string, alias: string, on: conditionGroup}> */
	private array $joins = [];

	/** @var sqlExpr[] */
	private array $groups = [];

	/** @var array<int, array{0: sqlExpr, 1: string}> */
	private array $orders = [];

	private ?int $limit = null;

	private ?int $offset = null;

	private bool $forUpdate = false;

	private bool $ignore = false;

	/** @var array<string, mixed> column => value or sqlExpr */
	private array $onDuplicate = [];

	private bool $allowAllRows = false;

	/**
	 * @param databaseConnection $connection Connection to run on.
	 * @param schemaProvider $schema Column lists.
	 * @param sqlExpr|string|null $source Table, derived source, or null for a table-less SELECT.
	 * @param string|null $alias Alias; a table defaults to its own name.
	 */
	public function __construct(
		private readonly databaseConnection $connection,
		private readonly schemaProvider $schema,
		sqlExpr|string|null $source = null,
		?string $alias = null,
	) {
		// a derived table needs an alias
		if ($source instanceof sqlExpr && $alias === null) {
			throw new \InvalidArgumentException('A derived table needs an alias');
		}

		$this->source = $source;
		$this->alias = $alias ?? (is_string($source) ? $source : null);
	}

	// ─── Building ───────────────────────────────────────────────

	/**
	 * New builder on the same connection, for subqueries.
	 *
	 * @param sqlExpr|string|null $source Table or derived source.
	 * @param string|null $alias Alias.
	 * @return queryBuilder
	 */
	public function sub(sqlExpr|string|null $source, ?string $alias = null): queryBuilder {
		return new queryBuilder($this->connection, $this->schema, $source, $alias);
	}

	/**
	 * Add select terms; strings are column references.
	 *
	 * @param sqlExpr|string ...$columns Terms.
	 * @return static
	 */
	public function select(sqlExpr|string ...$columns): static {
		foreach ($columns as $column) {
			$this->selects[] = [sql::expr($column), null];
		}

		return $this;
	}

	/**
	 * Add a select term under an output alias.
	 *
	 * @param sqlExpr|string $expression Term.
	 * @param string $alias Output alias.
	 * @return static
	 */
	public function selectAs(sqlExpr|string $expression, string $alias): static {
		compileContext::assertIdentifier($alias);
		$this->selects[] = [sql::expr($expression), $alias];

		return $this;
	}

	/**
	 * SELECT DISTINCT.
	 *
	 * @return static
	 */
	public function distinct(): static {
		$this->distinct = true;

		return $this;
	}

	/**
	 * INNER JOIN.
	 *
	 * @param sqlExpr|string $source Table or derived source.
	 * @param string $alias Alias.
	 * @param callable(conditionGroup): mixed|string $leftOrBuild ON builder, or left column.
	 * @param string|null $operator Operator for the column form.
	 * @param string|null $right Right column for the column form.
	 * @return static
	 */
	public function join(sqlExpr|string $source, string $alias, callable|string $leftOrBuild, ?string $operator = null, ?string $right = null): static {
		return $this->addJoin('JOIN', $source, $alias, $leftOrBuild, $operator, $right);
	}

	/**
	 * LEFT JOIN.
	 *
	 * @param sqlExpr|string $source Table or derived source.
	 * @param string $alias Alias.
	 * @param callable(conditionGroup): mixed|string $leftOrBuild ON builder, or left column.
	 * @param string|null $operator Operator for the column form.
	 * @param string|null $right Right column for the column form.
	 * @return static
	 */
	public function leftJoin(sqlExpr|string $source, string $alias, callable|string $leftOrBuild, ?string $operator = null, ?string $right = null): static {
		return $this->addJoin('LEFT JOIN', $source, $alias, $leftOrBuild, $operator, $right);
	}

	/**
	 * GROUP BY terms.
	 *
	 * @param sqlExpr|string ...$expressions Terms.
	 * @return static
	 */
	public function groupBy(sqlExpr|string ...$expressions): static {
		foreach ($expressions as $expression) {
			$this->groups[] = sql::expr($expression);
		}

		return $this;
	}

	/**
	 * ORDER BY term; the direction folds to ASC or DESC.
	 *
	 * @param sqlExpr|string $expression Term.
	 * @param string $direction Direction.
	 * @return static
	 */
	public function orderBy(sqlExpr|string $expression, string $direction = 'ASC'): static {
		$this->orders[] = [sql::expr($expression), sql::direction($direction)];

		return $this;
	}

	/**
	 * LIMIT and optional OFFSET, bound as integers.
	 *
	 * @param int $limit Rows.
	 * @param int|null $offset Rows to skip.
	 * @return static
	 */
	public function limit(int $limit, ?int $offset = null): static {
		$this->limit = max(0, $limit);
		$this->offset = $offset === null ? null : max(0, $offset);

		return $this;
	}

	/**
	 * Lock the selected rows (SELECT ... FOR UPDATE).
	 *
	 * @return static
	 */
	public function forUpdate(): static {
		$this->forUpdate = true;

		return $this;
	}

	/**
	 * INSERT IGNORE.
	 *
	 * @return static
	 */
	public function ignore(): static {
		$this->ignore = true;

		return $this;
	}

	/**
	 * ON DUPLICATE KEY UPDATE assignments; use sql::inserted('col') for the attempted value.
	 *
	 * @param array<string, mixed> $assignments column => value or sqlExpr
	 * @return static
	 */
	public function onDuplicate(array $assignments): static {
		$this->onDuplicate = $assignments;

		return $this;
	}

	/**
	 * Allow update()/delete() without a WHERE.
	 *
	 * @return static
	 */
	public function allRows(): static {
		$this->allowAllRows = true;

		return $this;
	}

	// ─── Reading ────────────────────────────────────────────────

	/**
	 * All rows as associative arrays.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get(): array {
		[$query, $params] = $this->toSql();

		return $this->connection->fetchAllAsArray($query, $params);
	}

	/**
	 * All rows hydrated into a class.
	 *
	 * @param string $className Class to hydrate.
	 * @return object[]
	 */
	public function getAs(string $className): array {
		[$query, $params] = $this->toSql();

		return $this->connection->fetchAllAsClass($query, $params, $className);
	}

	/**
	 * First row, or false.
	 *
	 * @return array<string, mixed>|false
	 */
	public function first(): array|false {
		[$query, $params] = $this->singleRow()->toSql();

		return $this->connection->fetchOne($query, $params);
	}

	/**
	 * First row hydrated into a class, or false.
	 *
	 * @param string $className Class to hydrate.
	 * @return object|false
	 */
	public function firstAs(string $className): object|false {
		[$query, $params] = $this->singleRow()->toSql();

		return $this->connection->fetchAsClass($query, $params, $className);
	}

	/**
	 * First column of the first row, or false.
	 *
	 * @return mixed
	 */
	public function value(): mixed {
		[$query, $params] = $this->singleRow()->toSql();

		return $this->connection->fetchValue($query, $params);
	}

	/**
	 * First column of every row as a flat list.
	 *
	 * @return array<int, mixed>
	 */
	public function pluck(): array {
		[$query, $params] = $this->toSql();

		return array_column($this->connection->fetchAllAsIndexArray($query, $params), 0);
	}

	/**
	 * Rows as numeric arrays.
	 *
	 * @return array<int, array<int, mixed>>
	 */
	public function getRows(): array {
		[$query, $params] = $this->toSql();

		return $this->connection->fetchAllAsIndexArray($query, $params);
	}

	/**
	 * Number of rows the query would return.
	 *
	 * @return int
	 */
	public function count(): int {
		$counter = $this->sub($this->countSource(), 'counted')->selectAs(sql::count(), 'total');

		return (int)$counter->value();
	}

	/**
	 * Whether any row matches.
	 *
	 * @return bool
	 */
	public function exists(): bool {
		// same rows as count() would see, one is enough
		$probe = $this->countSource();
		$probe->limit(1);

		return $probe->value() !== false;
	}

	// ─── Writing ────────────────────────────────────────────────

	/**
	 * INSERT one row.
	 *
	 * @param array<string, mixed> $row column => value or sqlExpr
	 * @return string Last insert id.
	 */
	public function insert(array $row): string {
		// an all-defaults row is never what a caller meant
		if ($row === []) {
			throw new \InvalidArgumentException('INSERT without columns');
		}

		$this->insertMany([$row]);

		return (string)$this->connection->lastInsertId();
	}

	/**
	 * INSERT several rows with the same columns.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows.
	 * @return int Affected rows.
	 */
	public function insertMany(array $rows): int {
		// nothing to write
		if ($rows === []) {
			return 0;
		}

		[$query, $params] = $this->compileStatement(fn(compileContext $ctx): string => $this->compileInsert($ctx, array_values($rows)));

		return $this->connection->executeWithRowCount($query, $params);
	}

	/**
	 * INSERT [IGNORE] INTO t (cols) SELECT ...: the rows the select returns.
	 *
	 * @param array<int, string> $columns Columns of this table, in the select's order.
	 * @param queryBuilder $select Select supplying the rows.
	 * @return int Affected rows.
	 */
	public function insertFrom(array $columns, queryBuilder $select): int {
		// a column list is required
		if ($columns === []) {
			throw new \InvalidArgumentException('INSERT ... SELECT without columns');
		}

		[$query, $params] = $this->compileStatement(fn(compileContext $ctx): string => $this->compileInsertFrom($ctx, array_values($columns), $select));

		return $this->connection->executeWithRowCount($query, $params);
	}

	/**
	 * UPDATE the matching rows.
	 *
	 * @param array<string, mixed> $assignments column => value or sqlExpr
	 * @return int Affected rows.
	 */
	public function update(array $assignments): int {
		$this->assertScoped();
		[$query, $params] = $this->compileStatement(fn(compileContext $ctx): string => $this->compileUpdate($ctx, $assignments));

		return $this->connection->executeWithRowCount($query, $params);
	}

	/**
	 * DELETE the matching rows (from the base table when joined).
	 *
	 * @return int Affected rows.
	 */
	public function delete(): int {
		$this->assertScoped();
		[$query, $params] = $this->compileStatement(fn(compileContext $ctx): string => $this->compileDelete($ctx));

		return $this->connection->executeWithRowCount($query, $params);
	}

	// ─── Compiling ──────────────────────────────────────────────

	/**
	 * Compile the SELECT with its own binder.
	 *
	 * @return array{0: string, 1: array<string, mixed>}
	 */
	public function toSql(): array {
		return $this->compileStatement(fn(compileContext $ctx): string => $this->compileSelect($ctx));
	}

	/**
	 * As a subquery inside another statement.
	 *
	 * @param compileContext $ctx Enclosing statement.
	 * @return string Parenthesised SELECT.
	 */
	public function compile(compileContext $ctx): string {
		return '(' . $this->compileSelect($ctx->child()) . ')';
	}

	/**
	 * Run a compiler with a fresh binder and context.
	 *
	 * @param callable(compileContext): string $compiler Statement compiler.
	 * @return array{0: string, 1: array<string, mixed>}
	 */
	private function compileStatement(callable $compiler): array {
		$ctx = new compileContext(new sqlBinder(), $this->schema);
		$query = $compiler($ctx);

		return [$query, $ctx->binder->params()];
	}

	/**
	 * SELECT ... FROM ... JOIN ... WHERE ... GROUP BY ... ORDER BY ... LIMIT ... FOR UPDATE.
	 *
	 * @param compileContext $ctx Context of this query level.
	 * @return string
	 */
	private function compileSelect(compileContext $ctx): string {
		// tables first: every term below may reference them
		$from = $this->compileFrom($ctx);
		$this->registerSelectAliases($ctx);

		$sql = 'SELECT ' . ($this->distinct ? 'DISTINCT ' : '') . $this->compileSelectList($ctx);
		$sql .= $from === '' ? '' : " FROM {$from}";
		$sql .= $this->compileTail($ctx);

		// row lock
		return $sql . ($this->forUpdate ? ' FOR UPDATE' : '');
	}

	/**
	 * INSERT [IGNORE] INTO t (cols) VALUES (...), (...) [ON DUPLICATE KEY UPDATE ...].
	 *
	 * @param compileContext $ctx Statement context.
	 * @param array<int, array<string, mixed>> $rows Rows.
	 * @return string
	 */
	private function compileInsert(compileContext $ctx, array $rows): string {
		$table = $this->baseTable();
		$ctx->addTable($table, $table);
		$columns = array_keys($rows[0]);

		// every row needs at least one column
		if ($columns === []) {
			throw new \InvalidArgumentException('INSERT without columns');
		}

		$sql = 'INSERT ' . ($this->ignore ? 'IGNORE ' : '') . 'INTO ' . compileContext::quote($table);
		$sql .= ' (' . $this->compileColumnNames($ctx, $columns) . ') VALUES ';
		$sql .= $this->compileValueRows($ctx, $rows, $columns);

		return $sql . $this->compileOnDuplicate($ctx);
	}

	/**
	 * INSERT [IGNORE] INTO t (cols) SELECT ... [ON DUPLICATE KEY UPDATE ...].
	 *
	 * @param compileContext $ctx Statement context.
	 * @param array<int, string> $columns Target columns.
	 * @param queryBuilder $select Row source.
	 * @return string
	 */
	private function compileInsertFrom(compileContext $ctx, array $columns, queryBuilder $select): string {
		$table = $this->baseTable();
		$ctx->addTable($table, $table);

		$sql = 'INSERT ' . ($this->ignore ? 'IGNORE ' : '') . 'INTO ' . compileContext::quote($table);
		$sql .= ' (' . $this->compileColumnNames($ctx, $columns) . ') ';

		// the select is its own query level, sharing only the binder
		$sql .= $select->compileSelect(new compileContext($ctx->binder, $this->schema));

		return $sql . $this->compileOnDuplicate($ctx);
	}

	/**
	 * ON DUPLICATE KEY UPDATE clause, when set.
	 *
	 * @param compileContext $ctx Statement context.
	 * @return string Empty without upsert assignments.
	 */
	private function compileOnDuplicate(compileContext $ctx): string {
		// no upsert
		if ($this->onDuplicate === []) {
			return '';
		}

		return ' ON DUPLICATE KEY UPDATE ' . $this->compileAssignments($ctx, $this->onDuplicate);
	}

	/**
	 * UPDATE t [AS a] [JOIN ...] SET ... WHERE ... [ORDER BY ...] [LIMIT n].
	 *
	 * @param compileContext $ctx Statement context.
	 * @param array<string, mixed> $assignments column => value or sqlExpr
	 * @return string
	 */
	private function compileUpdate(compileContext $ctx, array $assignments): string {
		// nothing to set
		if ($assignments === []) {
			throw new \InvalidArgumentException('UPDATE without assignments');
		}

		$from = $this->compileFrom($ctx);

		return "UPDATE {$from} SET " . $this->compileAssignments($ctx, $assignments) . $this->compileTail($ctx);
	}

	/**
	 * DELETE [a] FROM t [AS a] [JOIN ...] WHERE ... [ORDER BY ...] [LIMIT n].
	 *
	 * @param compileContext $ctx Statement context.
	 * @return string
	 */
	private function compileDelete(compileContext $ctx): string {
		$table = $this->baseTable();

		// single table without an alias: the portable form
		if ($this->joins === [] && $this->alias === $table) {
			$ctx->addTable($table, $table);

			return 'DELETE FROM ' . compileContext::quote($table) . $this->compileTail($ctx);
		}

		// joined or aliased: name the table rows are deleted from
		$from = $this->compileFrom($ctx);

		return 'DELETE ' . compileContext::quote((string)$this->alias) . " FROM {$from}" . $this->compileTail($ctx);
	}

	/**
	 * Base table plus joins, registering every alias.
	 *
	 * @param compileContext $ctx Context of this level.
	 * @return string Empty for a table-less SELECT.
	 */
	private function compileFrom(compileContext $ctx): string {
		// SELECT without FROM (GET_LOCK, constants)
		if ($this->source === null) {
			return '';
		}

		$sql = $this->compileSource($ctx, $this->source, (string)$this->alias);

		// register every joined alias before compiling any ON
		foreach ($this->joins as $join) {
			$this->registerSource($ctx, $join['source'], $join['alias']);
		}

		// then compile the joins
		foreach ($this->joins as $join) {
			$sql .= " {$join['type']} " . $this->sourceSql($ctx, $join['source'], $join['alias']) . ' ON ' . $join['on']->compile($ctx);
		}

		return $sql;
	}

	/**
	 * Register and compile one FROM source.
	 *
	 * @param compileContext $ctx Context of this level.
	 * @param sqlExpr|string $source Table or derived source.
	 * @param string $alias Alias.
	 * @return string
	 */
	private function compileSource(compileContext $ctx, sqlExpr|string $source, string $alias): string {
		$this->registerSource($ctx, $source, $alias);

		return $this->sourceSql($ctx, $source, $alias);
	}

	/**
	 * Make a source's alias visible.
	 *
	 * @param compileContext $ctx Context of this level.
	 * @param sqlExpr|string $source Table or derived source.
	 * @param string $alias Alias.
	 * @return void
	 */
	private function registerSource(compileContext $ctx, sqlExpr|string $source, string $alias): void {
		if (is_string($source)) {
			$ctx->addTable($source, $alias);
		} else {
			$ctx->addDerived($alias);
		}
	}

	/**
	 * SQL of a source: `table` AS `alias`, or (subquery) AS `alias`.
	 *
	 * @param compileContext $ctx Context of this level.
	 * @param sqlExpr|string $source Table or derived source.
	 * @param string $alias Alias.
	 * @return string
	 */
	private function sourceSql(compileContext $ctx, sqlExpr|string $source, string $alias): string {
		// a derived table compiles in its own scope
		$sql = is_string($source) ? compileContext::quote($source) : $source->compile($ctx->child());

		return $sql . ' AS ' . compileContext::quote($alias);
	}

	/**
	 * Make output aliases referable from ORDER BY / GROUP BY.
	 *
	 * @param compileContext $ctx Context of this level.
	 * @return void
	 */
	private function registerSelectAliases(compileContext $ctx): void {
		foreach ($this->selects as [, $alias]) {
			if ($alias !== null) {
				$ctx->addSelectAlias($alias);
			}
		}
	}

	/**
	 * Select list, "*" when empty.
	 *
	 * @param compileContext $ctx Context of this level.
	 * @return string
	 */
	private function compileSelectList(compileContext $ctx): string {
		// default to every column
		if ($this->selects === []) {
			return '*';
		}

		$terms = [];
		foreach ($this->selects as [$expression, $alias]) {
			$terms[] = $expression->compile($ctx) . ($alias === null ? '' : ' AS ' . compileContext::quote($alias));
		}

		return implode(', ', $terms);
	}

	/**
	 * WHERE, GROUP BY, ORDER BY and LIMIT, each only when set.
	 *
	 * @param compileContext $ctx Context of this level.
	 * @return string
	 */
	private function compileTail(compileContext $ctx): string {
		$sql = $this->isEmpty() ? '' : ' WHERE ' . parent::compile($ctx);
		$sql .= $this->groups === [] ? '' : ' GROUP BY ' . sql::compileList($this->groups, $ctx);
		$sql .= $this->orders === [] ? '' : ' ORDER BY ' . sql::compileOrders($this->orders, $ctx);

		return $sql . $this->compileLimit($ctx);
	}

	/**
	 * LIMIT / OFFSET with bound integers.
	 *
	 * @param compileContext $ctx Statement context.
	 * @return string
	 */
	private function compileLimit(compileContext $ctx): string {
		// no limit
		if ($this->limit === null) {
			return '';
		}

		$sql = ' LIMIT ' . $ctx->binder->bind($this->limit);

		return $this->offset === null ? $sql : $sql . ' OFFSET ' . $ctx->binder->bind($this->offset);
	}

	/**
	 * Checked, quoted column names of the base table.
	 *
	 * @param compileContext $ctx Statement context.
	 * @param array<int, string> $columns Column names.
	 * @return string
	 */
	private function compileColumnNames(compileContext $ctx, array $columns): string {
		$names = [];
		foreach ($columns as $column) {
			$names[] = $this->writeColumn($ctx, $column);
		}

		return implode(', ', $names);
	}

	/**
	 * (v, v), (v, v) for every row, in the first row's column order.
	 *
	 * @param compileContext $ctx Statement context.
	 * @param array<int, array<string, mixed>> $rows Rows.
	 * @param array<int, string> $columns Column order.
	 * @return string
	 */
	private function compileValueRows(compileContext $ctx, array $rows, array $columns): string {
		$tuples = [];
		foreach ($rows as $row) {
			$tuples[] = '(' . $this->compileRowValues($ctx, $row, $columns) . ')';
		}

		return implode(', ', $tuples);
	}

	/**
	 * One row's values; every row must have exactly the first row's columns.
	 *
	 * @param compileContext $ctx Statement context.
	 * @param array<string, mixed> $row Row.
	 * @param array<int, string> $columns Column order.
	 * @return string
	 */
	private function compileRowValues(compileContext $ctx, array $row, array $columns): string {
		// rows must line up
		if (count($row) !== count($columns) || array_diff($columns, array_keys($row)) !== []) {
			throw new \InvalidArgumentException('Rows must have the same columns');
		}

		$values = [];
		foreach ($columns as $column) {
			$values[] = sql::value($row[$column])->compile($ctx);
		}

		return implode(', ', $values);
	}

	/**
	 * col = value, col = expr, ...
	 *
	 * @param compileContext $ctx Statement context.
	 * @param array<string, mixed> $assignments column => value or sqlExpr
	 * @return string
	 */
	private function compileAssignments(compileContext $ctx, array $assignments): string {
		$parts = [];
		foreach ($assignments as $column => $value) {
			$parts[] = $this->writeColumn($ctx, $column) . ' = ' . sql::value($value)->compile($ctx);
		}

		return implode(', ', $parts);
	}

	/**
	 * A column written by INSERT/UPDATE: a checked name, never a wildcard or a list index.
	 *
	 * @param compileContext $ctx Statement context.
	 * @param int|string $column Array key naming the column.
	 * @return string Quoted column.
	 */
	private function writeColumn(compileContext $ctx, int|string $column): string {
		// list keys and * / alias.* name no single column
		if (!is_string($column) || $column === '*' || str_ends_with($column, '.*')) {
			throw new \InvalidArgumentException('Invalid column to write');
		}

		return $ctx->column($column);
	}

	/**
	 * This query limited to one row, unless it already has a limit or locks rows
	 * (LIMIT would narrow the lock).
	 *
	 * @return queryBuilder
	 */
	private function singleRow(): queryBuilder {
		// keep an explicit limit and every FOR UPDATE as written
		if ($this->limit !== null || $this->forUpdate) {
			return $this;
		}

		$single = clone $this;
		$single->limit(1);

		return $single;
	}

	/**
	 * Source for count(): this query as a derived table without ORDER/LIMIT noise when possible.
	 *
	 * @return queryBuilder
	 */
	private function countSource(): queryBuilder {
		$counted = clone $this;

		// ordering never changes a count
		$counted->orders = [];

		// keep the select list only where it changes the row count
		if (!$counted->distinct && $counted->groups === []) {
			$counted->selects = [[new valueExpr(1), null]];
		}

		return $counted;
	}

	/**
	 * Add a join.
	 *
	 * @param string $type JOIN or LEFT JOIN.
	 * @param sqlExpr|string $source Table or derived source.
	 * @param string $alias Alias.
	 * @param callable(conditionGroup): mixed|string $leftOrBuild ON builder, or left column.
	 * @param string|null $operator Operator for the column form.
	 * @param string|null $right Right column for the column form.
	 * @return static
	 */
	private function addJoin(string $type, sqlExpr|string $source, string $alias, callable|string $leftOrBuild, ?string $operator, ?string $right): static {
		$on = new conditionGroup();

		// column form: a.x = b.y
		if (is_string($leftOrBuild)) {
			$on->whereColumn($leftOrBuild, (string)$operator, (string)$right);
		} else {
			$leftOrBuild($on);
		}

		$this->joins[] = ['type' => $type, 'source' => $source, 'alias' => $alias, 'on' => $on];

		return $this;
	}

	/**
	 * The plain table this builder writes to.
	 *
	 * @return string
	 */
	private function baseTable(): string {
		// writes need a real table
		if (!is_string($this->source)) {
			throw new \LogicException('Writes need a table');
		}

		return $this->source;
	}

	/**
	 * Refuse an unscoped UPDATE/DELETE unless allRows() was called.
	 *
	 * @return void
	 */
	private function assertScoped(): void {
		$this->baseTable();

		// a missing WHERE must be deliberate
		if ($this->isEmpty() && !$this->allowAllRows) {
			throw new \LogicException('UPDATE/DELETE without WHERE; call allRows() if intended');
		}
	}
}
