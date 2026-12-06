<?php

namespace Kokonotsuba\Modules\perceptualBan;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\sql;

class perceptualBanRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $perceptualBanTable,
		private string $accountTable
	) {
		parent::__construct($databaseConnection, $perceptualBanTable);
		self::validateTableNames($accountTable);
	}

	/**
	 * Find any banned hashes within a given hamming distance threshold of the provided hash.
	 * Uses MySQL BIT_COUNT(XOR) for efficient comparison.
	 *
	 * @param int $hashInt Integer representation of the perceptual hash
	 * @param int $threshold Maximum hamming distance to consider a match
	 * @return array Matching rows sorted by distance
	 */
	public function findMatchingBans(int $hashInt, int $threshold): array {
		// hamming distance between the stored and given hash
		$distance = sql::fn('BIT_COUNT', sql::op('phash', '^', sql::value($hashInt)));

		// closest ban within the threshold
		return $this->from()
			->select('id', 'phash', 'phash_hex')
			->selectAs($distance, 'distance')
			->where($distance, '<=', $threshold)
			->orderBy('distance', 'ASC')
			->limit(1)
			->get();
	}

	/**
	 * Insert a new perceptual ban row.
	 *
	 * @param int $hashInt Integer representation of the perceptual hash
	 * @param string $hashHex 16-character hex representation stored for display
	 * @param int $addedBy Account ID of the staff member adding the ban
	 */
	public function insertBan(int $hashInt, string $hashHex, int $addedBy): void {
		$this->insert([
			'phash' => $hashInt,
			'phash_hex' => $hashHex,
			'added_by' => $addedBy,
		]);
	}

	/**
	 * Get paginated ban entries with the adding user's username.
	 *
	 * @param int $limit Maximum rows to return
	 * @param int $offset Row offset for pagination
	 * @return array Ban rows ordered newest-first
	 */
	public function getEntries(int $limit, int $offset, ?int $entryId = null): array {
		// ban rows with the adder's name, newest first
		$query = $this->from($this->table, 'pb')
			->select('pb.*')
			->selectAs('a.username', 'added_by_username')
			->leftJoin($this->accountTable, 'a', 'a.id', '=', 'pb.added_by')
			->orderBy('pb.id', 'DESC')
			->limit($limit, $offset);

		// narrow to one entry when asked
		if ($entryId !== null) {
			$query->where('pb.id', $entryId);
		}

		return $query->get();
	}

	/**
	 * Get the total number of perceptual ban rows.
	 *
	 * @return int Total count
	 */
	public function getTotalEntries(?int $entryId = null): int {
		$query = $this->from();

		// one entry when an id is given
		if ($entryId !== null) {
			$query->where('id', $entryId);
		}

		return $query->count();
	}

	/**
	 * Delete perceptual ban rows by their IDs.
	 *
	 * @param array<int> $entryIDs List of row IDs to delete
	 */
	public function deleteEntries(array $entryIDs): void {
		$this->deleteWhereIn('id', $entryIDs);
	}

	/**
	 * Check whether a ban entry exists for the exact perceptual hash.
	 *
	 * @param int $hashInt Integer representation of the perceptual hash
	 * @return bool True if the hash is already banned
	 */
	public function hashExists(int $hashInt): bool {
		return $this->exists('phash', $hashInt);
	}
}
