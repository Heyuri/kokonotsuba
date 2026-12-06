<?php

namespace Kokonotsuba\database\query;

/**
 * State shared while one statement compiles: the binder, the schema and the visible table aliases.
 *
 * A subquery gets a child context that shares the binder and can see its parents' aliases.
 */
final class compileContext {
	/** @var array<string, string|null> alias => table, null for a derived table */
	private array $aliases = [];

	/** @var array<string, true> output column aliases of the select list */
	private array $selectAliases = [];

	/** Accept any alias and column, checking identifier shape only (SQL fragments for legacy queries). */
	private bool $shapeOnly = false;

	/**
	 * @param sqlBinder $binder Values of the whole statement.
	 * @param schemaProvider $schema Column lists.
	 * @param compileContext|null $parent Enclosing query, for correlated subqueries.
	 */
	public function __construct(
		public readonly sqlBinder $binder,
		private readonly schemaProvider $schema,
		private readonly ?compileContext $parent = null,
	) {}

	/**
	 * Context that checks identifier shape only, for fragments spliced into legacy SQL.
	 *
	 * @param sqlBinder $binder Values of the fragment.
	 * @return compileContext
	 */
	public static function shapeOnly(sqlBinder $binder): compileContext {
		$ctx = new compileContext($binder, new arraySchemaProvider([]));
		$ctx->shapeOnly = true;

		return $ctx;
	}

	/**
	 * Context for a subquery.
	 *
	 * @return compileContext
	 */
	public function child(): compileContext {
		$child = new compileContext($this->binder, $this->schema, $this);

		// a shape-only statement stays shape-only in its subqueries
		$child->shapeOnly = $this->shapeOnly;

		return $child;
	}

	/**
	 * Make a table visible under an alias.
	 *
	 * @param string $table Table name.
	 * @param string $alias Alias (the table name when none was given).
	 * @return void
	 */
	public function addTable(string $table, string $alias): void {
		self::assertIdentifier($table);
		self::assertIdentifier($alias);

		// an alias names one table per query level
		if (array_key_exists($alias, $this->aliases)) {
			throw new \InvalidArgumentException("Duplicate table alias: {$alias}");
		}

		$this->aliases[$alias] = $table;
	}

	/**
	 * Make a derived table (subquery in FROM/JOIN) visible; its columns are checked for shape only.
	 *
	 * @param string $alias Alias of the derived table.
	 * @return void
	 */
	public function addDerived(string $alias): void {
		self::assertIdentifier($alias);

		// an alias names one table per query level
		if (array_key_exists($alias, $this->aliases)) {
			throw new \InvalidArgumentException("Duplicate table alias: {$alias}");
		}

		$this->aliases[$alias] = null;
	}

	/**
	 * Allow an output alias of the select list to be referenced (ORDER BY total).
	 *
	 * @param string $alias Output alias.
	 * @return void
	 */
	public function addSelectAlias(string $alias): void {
		self::assertIdentifier($alias);
		$this->selectAliases[$alias] = true;
	}

	/**
	 * Compile a column reference ("col", "alias.col", "alias.*" or "*") after checking it exists.
	 *
	 * @param string $reference Column reference written in code.
	 * @return string Quoted SQL.
	 */
	public function column(string $reference): string {
		// whole-row wildcards
		if ($reference === '*') {
			return '*';
		}

		// split an optional alias
		[$alias, $column] = str_contains($reference, '.') ? explode('.', $reference, 2) : [null, $reference];

		// qualified reference
		if ($alias !== null) {
			return $this->qualifiedColumn($alias, $column);
		}

		// unqualified: a select alias or a column of some visible table
		self::assertIdentifier($column);
		if (!$this->shapeOnly && !isset($this->selectAliases[$column]) && !$this->anyTableHas($column)) {
			throw new \InvalidArgumentException("Unknown column: {$column}");
		}

		return self::quote($column);
	}

	/**
	 * Quote an identifier written in code after checking its shape.
	 *
	 * @param string $name Identifier.
	 * @return string Backticked identifier.
	 */
	public static function quote(string $name): string {
		self::assertIdentifier($name);

		return "`{$name}`";
	}

	/**
	 * Refuse anything but a plain ASCII identifier of at most 64 characters (the MariaDB limit).
	 *
	 * @param string $name Identifier.
	 * @return void
	 */
	public static function assertIdentifier(string $name): void {
		// letters, digits and underscores, not starting with a digit
		if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $name)) {
			throw new \InvalidArgumentException('Invalid SQL identifier');
		}
	}

	/**
	 * Compile "alias.column" or "alias.*".
	 *
	 * @param string $alias Table alias.
	 * @param string $column Column name or "*".
	 * @return string Quoted SQL.
	 */
	private function qualifiedColumn(string $alias, string $column): string {
		$table = $this->tableFor($alias);

		// alias.* needs no column check
		if ($column === '*') {
			return self::quote($alias) . '.*';
		}

		// the column must be on that table (derived tables are shape-checked only)
		self::assertIdentifier($column);
		if ($table !== null && !$this->schema->hasColumn($table, $column)) {
			throw new \InvalidArgumentException("Unknown column: {$alias}.{$column}");
		}

		return self::quote($alias) . '.' . self::quote($column);
	}

	/**
	 * Table behind an alias, looking outwards through parent queries.
	 *
	 * @param string $alias Table alias.
	 * @return string|null Table name, null for a derived table.
	 */
	private function tableFor(string $alias): ?string {
		// this level
		if (array_key_exists($alias, $this->aliases)) {
			return $this->aliases[$alias];
		}

		// an enclosing level
		if ($this->parent !== null) {
			return $this->parent->tableFor($alias);
		}

		// shape-only: any well-formed alias, columns unchecked
		if ($this->shapeOnly) {
			self::assertIdentifier($alias);
			return null;
		}

		throw new \InvalidArgumentException("Unknown table alias: {$alias}");
	}

	/**
	 * Whether any table visible at this level or above has the column.
	 *
	 * @param string $column Column name.
	 * @return bool
	 */
	private function anyTableHas(string $column): bool {
		// this level; a derived table could hold any column
		foreach ($this->aliases as $table) {
			if ($table === null || $this->schema->hasColumn($table, $column)) {
				return true;
			}
		}

		// enclosing levels
		return $this->parent !== null && $this->parent->anyTableHas($column);
	}
}
