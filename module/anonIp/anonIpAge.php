<?php

namespace Kokonotsuba\Modules\anonIp;

use Kokonotsuba\database\query\queryBuilder;

/**
 * How a target's rows are aged: a timestamp column on the row itself, or one on a parent table
 * the row points at (display_ip has no date of its own and ages with its post).
 */
final class anonIpAge {
	/**
	 * @param string      $column   Timestamp column compared against the cutoff.
	 * @param string|null $viaTable Parent table holding $column, or null when it is on the row.
	 * @param string|null $viaKey   Key shared by the row and the parent table.
	 */
	private function __construct(
		public readonly string $column,
		public readonly ?string $viaTable = null,
		public readonly ?string $viaKey = null,
	) {}

	/**
	 * Rows older than the cutoff by their own column.
	 *
	 * @param string $column Timestamp column.
	 * @return self
	 */
	public static function column(string $column): self {
		return new self($column);
	}

	/**
	 * Rows whose parent, joined on $key, is older than the cutoff.
	 *
	 * @param string $key    Key shared by the row and the parent table.
	 * @param string $table  Parent table.
	 * @param string $column Parent's timestamp column.
	 * @return self
	 */
	public static function through(string $key, string $table, string $column): self {
		return new self($column, $table, $key);
	}

	/**
	 * Limit the query to rows older than the cutoff.
	 *
	 * @param queryBuilder $query  Query on the target's table.
	 * @param string       $cutoff MySQL datetime (Y-m-d H:i:s).
	 * @return void
	 */
	public function apply(queryBuilder $query, string $cutoff): void {
		// the row's own timestamp
		if ($this->viaTable === null) {
			$query->where($this->column, '<', $cutoff);
			return;
		}

		// key IN (SELECT key FROM parent WHERE column < cutoff)
		$parents = $query->sub($this->viaTable)
			->select((string)$this->viaKey)
			->where($this->column, '<', $cutoff);
		$query->whereIn((string)$this->viaKey, $parents);
	}
}
