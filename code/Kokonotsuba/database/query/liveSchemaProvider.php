<?php

namespace Kokonotsuba\database\query;

use Kokonotsuba\database\databaseConnection;

/**
 * Column lists read from INFORMATION_SCHEMA, one query per request for every table.
 *
 * A miss reloads at most once per process (until forget()), so a column added by another process is
 * found but a stream of unknown names cannot hammer INFORMATION_SCHEMA. Migrations call forget().
 */
final class liveSchemaProvider implements schemaProvider {
	/** @var array<string, array<string, true>>|null table => column set */
	private static ?array $columns = null;

	/** Whether the one reload a miss may trigger has been spent. */
	private static bool $reloaded = false;

	/**
	 * @param databaseConnection $databaseConnection Connection to read the schema through.
	 */
	public function __construct(private readonly databaseConnection $databaseConnection) {}

	/**
	 * Whether the table has the column.
	 *
	 * @param string $table Table name.
	 * @param string $column Column name.
	 * @return bool
	 */
	public function hasColumn(string $table, string $column): bool {
		// first lookup loads the whole schema
		if (self::$columns === null) {
			$this->load();
		}

		// found in the cache
		if (isset(self::$columns[$table][$column])) {
			return true;
		}

		// a miss after the one reload is final
		if (self::$reloaded) {
			return false;
		}

		// reload once in case the schema changed since
		self::$reloaded = true;
		$this->load();

		return isset(self::$columns[$table][$column]);
	}

	/**
	 * Forget the cached schema (after migrations).
	 *
	 * @return void
	 */
	public static function forget(): void {
		self::$columns = null;
		self::$reloaded = false;
	}

	/**
	 * Read every column of the current database.
	 *
	 * @return void
	 */
	private function load(): void {
		$rows = $this->databaseConnection->fetchAllAsIndexArray(
			'SELECT TABLE_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
		);

		// index as table => column set
		self::$columns = [];
		foreach ($rows as [$table, $column]) {
			self::$columns[$table][$column] = true;
		}
	}
}
