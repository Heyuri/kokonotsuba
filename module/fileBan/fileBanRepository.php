<?php

namespace Kokonotsuba\Modules\fileBan;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;

class fileBanRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $fileBanTable,
		private string $accountTable
	) {
		parent::__construct($databaseConnection, $fileBanTable);
		self::validateTableNames($accountTable);
	}

	public function findBannedHashes(array $md5Hashes): array {
		return $this->pluckWhereIn('file_md5', 'file_md5', $md5Hashes);
	}

	/** @return array<int, array> Ban rows matching any of the given hashes. */
	public function findBannedEntries(array $md5Hashes): array {
		return $this->findAllWhereIn('file_md5', $md5Hashes);
	}

	public function insertBan(string $md5Hash, int $addedBy): void {
		$this->insert([
			'file_md5' => $md5Hash,
			'added_by' => $addedBy,
		]);
	}

	public function getEntries(int $limit, int $offset, ?int $entryId = null): array {
		// ban rows with the adder's name, newest first
		$query = $this->from($this->table, 'fb')
			->select('fb.*')
			->selectAs('a.username', 'added_by_username')
			->leftJoin($this->accountTable, 'a', 'a.id', '=', 'fb.added_by')
			->orderBy('fb.id', 'DESC')
			->limit($limit, $offset);

		// narrow to one entry when asked
		if ($entryId !== null) {
			$query->where('fb.id', $entryId);
		}

		return $query->get();
	}

	public function getTotalEntries(?int $entryId = null): int {
		$query = $this->from();

		// one entry when an id is given
		if ($entryId !== null) {
			$query->where('id', $entryId);
		}

		return $query->count();
	}

	public function deleteEntries(array $entryIDs): void {
		$this->deleteWhereIn('id', $entryIDs);
	}

	public function hashExists(string $md5Hash): bool {
		return $this->exists('file_md5', $md5Hash);
	}
}
