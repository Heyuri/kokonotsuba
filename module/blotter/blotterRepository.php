<?php

namespace Kokonotsuba\Modules\blotter;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\sql;
use Kokonotsuba\database\query\sqlExpr;

/** Repository for sitewide blotter (news) entries. */
class blotterRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $blotterTable,
		private string $accountTable,
	) {
		parent::__construct($databaseConnection, $blotterTable);
		self::validateTableNames($accountTable);
	}

	/**
	 * Insert a new blotter entry.
	 *
	 * @param string   $content  Blotter text content.
	 * @param int|null $addedBy  Account ID of the staff member adding the entry, or null.
	 * @return void
	 */
	public function insertEntry(string $content, ?int $addedBy): void {
		$this->insert([
			'blotter_content' => $content,
			'added_by' => $addedBy,
		]);
	}

	/**
	 * Delete a set of blotter entries by their primary keys.
	 *
	 * @param array $entryIds Array of integer primary keys to delete.
	 * @return void
	 */
	public function deleteEntries(array $entryIds): void {
		if (empty($entryIds)) {
			return;
		}

		$this->deleteWhereIn('id', array_map('intval', $entryIds));
	}

	/**
	 * Update the text of a single blotter entry.
	 *
	 * @param int    $entryId Entry primary key.
	 * @param string $content New content.
	 * @return void
	 */
	public function updateEntry(int $entryId, string $content): void {
		$this->updateWhere(['blotter_content' => $content], 'id', $entryId);
	}

	/**
	 * @param array<int, string> $entryUpdates
	 * @return int[] IDs that differ from current DB content
	 */
	public function getChangedEntryIds(array $entryUpdates): array {
		if (empty($entryUpdates)) {
			return [];
		}

		// stored entries whose text differs from the incoming text
		$rows = $this->from(null, 'b')
			->select('b.id')
			->join($this->incomingEntries($entryUpdates), 'incoming', 'incoming.id', '=', 'b.id')
			->whereColumn('b.blotter_content', '<>', 'incoming.blotter_content')
			->get();

		return array_values(array_map(
			static fn(array $row): int => (int) ($row['id'] ?? 0),
			$rows
		));
	}

	/**
	 * The incoming entry texts as a derived table of (id, blotter_content) rows.
	 *
	 * @param array<int, string> $entryUpdates entry id => new content
	 * @return sqlExpr UNION ALL of one-row selects.
	 */
	private function incomingEntries(array $entryUpdates): sqlExpr {
		$selects = [];

		// one constant row per incoming entry
		foreach ($entryUpdates as $id => $content) {
			$selects[] = $this->selectWithoutTable()
				->selectAs(sql::value((int)$id), 'id')
				->selectAs(sql::value($content), 'blotter_content');
		}

		// a lone row needs no union
		return count($selects) === 1 ? $selects[0] : sql::unionAll(...$selects);
	}

	/**
	 * Fetch all blotter entries (or a recent subset), ordered newest first.
	 *
	 * @param int|null $limit Maximum number of entries to return, or null for all.
	 * @return blotterEntry[] Array of hydrated blotterEntry objects.
	 */
	public function getEntries(?int $limit = null): array {
		// entries with the adding account's username, newest first
		$query = $this->from(null, 'b')
			->select('b.id', 'b.blotter_content', 'b.added_by', 'b.date_added')
			->selectAs('a.username', 'added_by_username')
			->leftJoin($this->accountTable, 'a', 'a.id', '=', 'b.added_by')
			->orderBy('b.date_added', 'DESC')
			->orderBy('b.id', 'DESC');

		// only the most recent ones when limited
		if ($limit !== null) {
			$query->limit($limit, 0);
		}

		return $query->getAs(blotterEntry::class);
	}
}