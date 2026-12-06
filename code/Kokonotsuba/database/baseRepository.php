<?php

namespace Kokonotsuba\database;

use Kokonotsuba\database\query\liveSchemaProvider;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\schemaProvider;
use Kokonotsuba\database\query\sqlExpr;

/** Base repository providing shared CRUD and query helpers for all concrete repositories. */
class baseRepository {
	use ValidatesIdentifiersTrait;

	private ?schemaProvider $schemaProvider = null;

	/**
	 * @param databaseConnection $databaseConnection Active database connection.
	 * @param string $table Primary table name for this repository.
	 */
	public function __construct(
		private readonly databaseConnection $databaseConnection,
		protected readonly string $table
	) {
		self::validateTableName($table);
	}

	// ─── Query builder ─────────────────────────────────────────────

	/**
	 * Builder on a table (this repository's own by default).
	 *
	 * @param string|null $table Table name from code.
	 * @param string|null $alias Alias.
	 * @return queryBuilder
	 */
	protected function from(?string $table = null, ?string $alias = null): queryBuilder {
		return new queryBuilder($this->databaseConnection, $this->schema(), $table ?? $this->table, $alias);
	}

	/**
	 * Builder on a derived table (subquery or union).
	 *
	 * @param sqlExpr $source Subquery or sql::unionAll().
	 * @param string $alias Alias.
	 * @return queryBuilder
	 */
	protected function fromDerived(sqlExpr $source, string $alias): queryBuilder {
		return new queryBuilder($this->databaseConnection, $this->schema(), $source, $alias);
	}

	/**
	 * Builder for a SELECT without a table (GET_LOCK, constants).
	 *
	 * @return queryBuilder
	 */
	protected function selectWithoutTable(): queryBuilder {
		return new queryBuilder($this->databaseConnection, $this->schema());
	}

	/**
	 * Shared live schema.
	 *
	 * @return schemaProvider
	 */
	private function schema(): schemaProvider {
		return $this->schemaProvider ??= new liveSchemaProvider($this->databaseConnection);
	}

	// ─── Simple CRUD helpers ───────────────────────────────────────

	/**
	 * Fetch a single row where the given column equals the given value.
	 *
	 * @param string $column Column name to match on.
	 * @param mixed  $value  Value to match.
	 * @param string $fetchClass Optional fully-qualified class name to hydrate the result into.
	 * @return mixed Associative array, hydrated object, or null if not found.
	 */
	protected function findBy(string $column, mixed $value, string $fetchClass = ''): mixed {
		// first matching row
		$query = $this->whereEquals($column, $value)->limit(1);

		// hydrate when a class is asked for
		$row = $fetchClass !== '' ? $query->firstAs($fetchClass) : $query->first();

		return $row ?: null;
	}

	/**
	 * Fetch all rows where the given column equals the given value.
	 *
	 * @param string $column Column name to match on.
	 * @param mixed  $value  Value to match.
	 * @param string $fetchClass Optional class name to hydrate rows into.
	 * @return array Array of rows (associative arrays or hydrated objects).
	 */
	protected function findAllBy(string $column, mixed $value, string $fetchClass = ''): array {
		return $this->fetchRows($this->whereEquals($column, $value), $fetchClass);
	}

	/**
	 * Fetch all rows from the primary table, optionally ordered.
	 *
	 * @param string $orderBy   Column to order by, or empty for no ordering.
	 * @param string $direction Sort direction: 'ASC' or 'DESC'.
	 * @param string $fetchClass Optional class name to hydrate rows into.
	 * @return array Array of rows.
	 */
	protected function findAll(string $orderBy = '', string $direction = 'ASC', string $fetchClass = ''): array {
		// every row
		$query = $this->from();

		// optional ordering
		if ($orderBy !== '') {
			$query->orderBy($orderBy, $direction);
		}

		return $this->fetchRows($query, $fetchClass);
	}

	/**
	 * Insert a single row into the primary table.
	 * Values may be plain values (bound) or builder expressions such as sql::now().
	 *
	 * @param array $data Associative array of column => value|sqlExpr pairs to insert.
	 * @return void
	 */
	protected function insert(array $data): void {
		$this->from()->insertMany([$data]);
	}

	/**
	 * Update columns in rows where the given column equals the given value.
	 * Values may be plain values (bound) or builder expressions such as sql::increment().
	 *
	 * @param array  $data   Associative array of column => value|sqlExpr pairs.
	 * @param string $column Column name used in the WHERE clause.
	 * @param mixed  $value  Value to match in the WHERE clause.
	 * @return void
	 */
	protected function updateWhere(array $data, string $column, mixed $value): void {
		// nothing to set
		if (empty($data)) {
			return;
		}

		$this->whereEquals($column, $value)->update($data);
	}

	/**
	 * Delete all rows where the given column equals the given value.
	 *
	 * @param string $column Column name used in the WHERE clause.
	 * @param mixed  $value  Value to match.
	 * @return void
	 */
	protected function deleteWhere(string $column, mixed $value): void {
		$this->whereEquals($column, $value)->delete();
	}

	/**
	 * Count every row in the primary table. Narrower counts build on from()->where()->count().
	 *
	 * @return int Number of rows.
	 */
	protected function count(): int {
		return $this->from()->count();
	}

	/**
	 * Check whether at least one row exists where the given column equals the given value.
	 *
	 * @param string $column Column name to check.
	 * @param mixed  $value  Value to match.
	 * @return bool True if a matching row exists, false otherwise.
	 */
	protected function exists(string $column, mixed $value): bool {
		return $this->whereEquals($column, $value)->exists();
	}

	/**
	 * Return the auto-incremented ID generated by the most recent INSERT.
	 *
	 * @return mixed Last insert ID, or null if no insert has been performed.
	 */
	protected function lastInsertId(): mixed {
		return $this->databaseConnection->lastInsertId();
	}

	// ─── Column-level helpers ──────────────────────────────────────

	/**
	 * Fetch a single column value from the first row matching a WHERE condition.
	 *
	 * @param string $selectColumn Column to return.
	 * @param string $whereColumn  Column to filter on.
	 * @param mixed  $value        Value to match.
	 * @return mixed Scalar value, or false if not found.
	 */
	protected function pluck(string $selectColumn, string $whereColumn, mixed $value): mixed {
		return $this->whereEquals($whereColumn, $value)->select($selectColumn)->limit(1)->value();
	}

	/**
	 * Fetch a flat array of a single column's values for all rows matching a WHERE condition.
	 *
	 * @param string $selectColumn Column to return.
	 * @param string $whereColumn  Column to filter on.
	 * @param mixed  $value        Value to match.
	 * @return array Flat array of column values.
	 */
	protected function pluckAll(string $selectColumn, string $whereColumn, mixed $value): array {
		return $this->whereEquals($whereColumn, $value)->select($selectColumn)->pluck();
	}

	/**
	 * Fetch a flat array of a column's values where another column is IN a list of values.
	 *
	 * @param string $selectColumn Column to return.
	 * @param string $whereColumn  Column to filter on.
	 * @param array  $values       Values for the IN clause.
	 * @param bool   $distinct     Whether to return only unique values.
	 * @return array Flat array of column values.
	 */
	protected function pluckWhereIn(string $selectColumn, string $whereColumn, array $values, bool $distinct = false): array {
		// an empty list matches nothing
		if (empty($values)) {
			return [];
		}

		// one column of the matching rows
		$query = $this->from()->select($selectColumn)->whereIn($whereColumn, array_values($values));

		// optional deduplication
		if ($distinct) {
			$query->distinct();
		}

		return $query->pluck();
	}

	/**
	 * Fetch all rows where the given column is IN a list of values.
	 *
	 * @param string $whereColumn Column to filter on.
	 * @param array  $values      Values for the IN clause.
	 * @param string $fetchClass  Optional class name to hydrate rows into.
	 * @return array Array of rows.
	 */
	protected function findAllWhereIn(string $whereColumn, array $values, string $fetchClass = ''): array {
		// an empty list matches nothing
		if (empty($values)) {
			return [];
		}

		return $this->fetchRows($this->from()->whereIn($whereColumn, array_values($values)), $fetchClass);
	}

	// ─── Bulk mutation helpers ─────────────────────────────────────

	/**
	 * Delete all rows where the given column is IN a list of values.
	 *
	 * @param string $column Column to filter on.
	 * @param array  $values Values for the IN clause.
	 * @return void
	 */
	protected function deleteWhereIn(string $column, array $values): void {
		// an empty list deletes nothing
		if (empty($values)) {
			return;
		}

		$this->from()->whereIn($column, array_values($values))->delete();
	}

	/**
	 * Update columns in rows where the given column is IN a list of values.
	 * Values may be plain values (bound) or builder expressions such as sql::now().
	 *
	 * @param array  $data   Associative array of column => value|sqlExpr pairs.
	 * @param string $column Column name used in the WHERE IN clause.
	 * @param array  $values Values for the IN clause.
	 * @return void
	 */
	protected function updateWhereIn(array $data, string $column, array $values): void {
		// nothing to set or nothing to match
		if (empty($data) || empty($values)) {
			return;
		}

		$this->from()->whereIn($column, array_values($values))->update($data);
	}

	/**
	 * Count rows where the given column equals the given value.
	 *
	 * @param string $column Column to filter on.
	 * @param mixed  $value  Value to match.
	 * @return int Number of matching rows.
	 */
	protected function countBy(string $column, mixed $value): int {
		return $this->whereEquals($column, $value)->count();
	}

	/**
	 * Normalize a caller-supplied sort direction to ASC or DESC.
	 *
	 * @param string $direction Raw direction, in any case.
	 * @param string $default   Direction to fall back to when it is neither.
	 * @return string Either 'ASC' or 'DESC'.
	 */
	protected static function sortDirection(string $direction, string $default = 'DESC'): string {
		// a recognised direction passes through
		$direction = strtoupper($direction);
		if ($direction === 'ASC' || $direction === 'DESC') {
			return $direction;
		}

		return strtoupper($default) === 'ASC' ? 'ASC' : 'DESC';
	}

	// ─── Private builder shortcuts ─────────────────────────────────

	/**
	 * Builder on the primary table narrowed to column = value.
	 *
	 * @param string $column Column to match on.
	 * @param mixed  $value  Value to match.
	 * @return queryBuilder
	 */
	private function whereEquals(string $column, mixed $value): queryBuilder {
		return $this->from()->where($column, $value);
	}

	/**
	 * Run a SELECT builder, hydrating rows into a class when one is given.
	 *
	 * @param queryBuilder $query      SELECT to run.
	 * @param string       $fetchClass Class name, or empty for associative arrays.
	 * @return array Rows.
	 */
	private function fetchRows(queryBuilder $query, string $fetchClass): array {
		return $fetchClass !== '' ? $query->getAs($fetchClass) : $query->get();
	}
}
