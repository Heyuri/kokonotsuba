<?php

namespace Kokonotsuba\database\query;

/** Knows which columns each table has. */
interface schemaProvider {
	/**
	 * Whether the table has the column.
	 *
	 * @param string $table Table name.
	 * @param string $column Column name.
	 * @return bool
	 */
	public function hasColumn(string $table, string $column): bool;
}
