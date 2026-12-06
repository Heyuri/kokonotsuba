<?php

namespace Kokonotsuba\database\query;

/** Fixed column lists, for tests and tools without a live schema. */
final class arraySchemaProvider implements schemaProvider {
	/** @var array<string, array<string, true>> */
	private array $columns = [];

	/**
	 * @param array<string, string[]> $tables table => column names
	 */
	public function __construct(array $tables) {
		// index as column sets
		foreach ($tables as $table => $columns) {
			$this->columns[$table] = array_fill_keys($columns, true);
		}
	}

	/**
	 * @param string $table Table name.
	 * @param string $column Column name.
	 * @return bool
	 */
	public function hasColumn(string $table, string $column): bool {
		return isset($this->columns[$table][$column]);
	}
}
