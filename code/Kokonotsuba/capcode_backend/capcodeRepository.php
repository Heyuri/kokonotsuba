<?php

namespace Kokonotsuba\capcode_backend;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\queryBuilder;

/** Repository for capcode (trip-based role badge) records. */
class capcodeRepository extends baseRepository {
	// Whitelisted columns
	private array $allowedColumns = ['tripcode', 'is_secure', 'date_added', 'added_by', 'color_hex', 'cap_text', 'is_enabled']; 

	public function __construct(
        databaseConnection $databaseConnection,
		string $capcodeTable,
		private string $accountTable
    ) {
		parent::__construct($databaseConnection, $capcodeTable);
		self::validateTableNames($accountTable);
	}

	/**
	 * Capcode rows joined to the adding account's username, ordered by id.
	 *
	 * @return queryBuilder
	 */
	private function baseSelect(): queryBuilder {
		// every capcode column plus the adder's name
		return $this->from($this->table, 'cap')
			->select('cap.*')
			->selectAs('account.username', 'added_by_username')
			->leftJoin($this->accountTable, 'account', 'cap.added_by', '=', 'account.id')
			->orderBy('cap.id', 'ASC');
	}

	/**
	 * Fetch a single capcode record by its primary key, including the adder's username.
	 *
	 * @param int $id Capcode primary key.
	 * @return array|null Associative row, or null if not found.
	 */
	public function getById(int $id): ?array {
		// one capcode by id
		$result = $this->baseSelect()->where('cap.id', $id)->first();

		return $result ?: null;
	}

	/**
	 * Fetch all capcode records ordered by ID ascending, including the adder's username.
	 *
	 * @return array Array of associative rows.
	 */
	public function getAll(): array {
		// every capcode
		return $this->baseSelect()->get();
	}

	/**
	 * Fetch every enabled capcode record ordered by ID ascending, including the adder's username.
	 *
	 * @return array Array of associative rows.
	 */
	public function getAllEnabled(): array {
		// enabled capcodes only
		return $this->baseSelect()->where('cap.is_enabled', 1)->get();
	}

	/**
	 * Insert a new capcode record and return its new primary key.
	 *
	 * @param string $tripcode   Tripcode string this capcode applies to.
	 * @param int    $isSecure   1 if the tripcode is a secure tripcode, 0 otherwise.
	 * @param int    $addedBy    Account ID of the staff member creating the record.
	 * @param string $colorHex  Display colour in hex format (e.g. '#ff0000').
	 * @param string $capText    Badge text shown next to the post name.
	 * @return int Newly inserted primary key.
	 */
	public function create(
		string $tripcode, 
		int $isSecure, 
		int $addedBy, 
		string $colorHex, 
		string $capText
	): int {
		$this->insert([
			'tripcode' => (string)$tripcode,
			'is_secure' => (int)$isSecure,
			'added_by' => (int)$addedBy,
			'color_hex' => (string)$colorHex,
			'cap_text' => (string)$capText,
		]);

		return (int)$this->lastInsertId();
	}

	/**
	 * Update whitelisted columns on an existing capcode record.
	 *
	 * @param int   $id   Capcode primary key.
	 * @param array $data Map of allowed column names to new values.
	 * @return void
	 */
	public function update(int $id, array $data): void {
		// Filter $data to include only whitelisted columns that are present
		$filteredData = array_intersect_key($data, array_flip($this->allowedColumns));

		if (empty($filteredData)) {
			return;
		}

		$this->updateWhere($filteredData, 'id', $id);
	}

	/**
	 * Delete a capcode record by its primary key.
	 *
	 * @param int $id Capcode primary key.
	 * @return bool Always true.
	 */
	public function delete(int $id): bool {
		$this->deleteWhere('id', $id);
		return true;
	}
}
