<?php

namespace Kokonotsuba\board;

use Exception;
use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;

/** Repository for board records, with a per-request static result cache. */
class boardRepository extends baseRepository {
	// Store results to avoid over-querying within a request
	private static array $boardResultCache = [];

	/**
	 * @param databaseConnection $databaseConnection Database connection.
	 * @param string             $boardTable          Table name for boards.
	 */
	public function __construct(
		databaseConnection $databaseConnection,
		string $boardTable
	) {
		parent::__construct($databaseConnection, $boardTable);
	}

	/**
	 * Return a cached result or compute and cache it via $fn.
	 *
	 * @param string   $key Cache key string.
	 * @param callable $fn  Callable that returns the value to cache.
	 * @return mixed Cached or freshly computed result.
	 */
	private function cacheMethodResult(string $key, callable $fn) {
		if (isset(self::$boardResultCache[$key])) {
			return self::$boardResultCache[$key];
		}
		return self::$boardResultCache[$key] = $fn();
	}

	/**
	 * Clear the per-request board result cache.
	 *
	 * @return void
	 */
	private function invalidateBoardCache(): void {
		self::$boardResultCache = [];
	}

	/**
	 * Fetch a single board by its UID (result cached per request).
	 *
	 * @param int|string $uid Board UID.
	 * @return boardData|null Hydrated boardData object, or null if not found.
	 */
	public function getBoardByUID($uid) {
		$cacheKey = __METHOD__ . ':' . intval($uid);

		return $this->cacheMethodResult($cacheKey, function () use ($uid) {
			// the bootstrap has usually read every board already; take the row from there
			foreach ([self::class . '::getAllRegularBoards', self::class . '::getAllBoards'] as $listKey) {
				foreach (self::$boardResultCache[$listKey] ?? [] as $boardData) {
					if ($boardData->getBoardUID() === intval($uid)) {
						return $boardData;
					}
				}
			}

			return $this->findBy('board_uid', $uid, '\Kokonotsuba\board\boardData');
		});
	}


	/**
	 * Delete a board row by its UID and invalidate the result cache.
	 *
	 * @param int|string $uid Board UID to delete.
	 * @return void
	 */
	public function deleteBoardByUID($uid) {
		$this->deleteWhere('board_uid', $uid);
		$this->invalidateBoardCache();
	}

	/**
	 * Fetch all boards ordered by UID (result cached per request).
	 *
	 * @return boardData[] Array of hydrated boardData objects.
	 */
	public function getAllBoards() {
		return $this->cacheMethodResult(__METHOD__, function () {
			return $this->findAll('', 'ASC', '\Kokonotsuba\board\boardData');
		});
	}

	/**
	 * Fetch all boards with UID > 0 (result cached per request).
	 *
	 * @return boardData[] Array of hydrated boardData objects.
	 */
	public function getAllRegularBoards() {
		return $this->cacheMethodResult(__METHOD__, function () {
			$query = "SELECT * FROM {$this->table} WHERE board_uid > 0";
			return $this->queryAllAsClass($query, [], '\Kokonotsuba\board\boardData');
		});
	}

	/**
	 * Fetch board_uid of every regular board (UID > 0), result cached per request.
	 *
	 * @return boardData[] Partially-hydrated boardData objects (board_uid only).
	 */
	public function getAllRegularBoardUIDs() {
		return $this->cacheMethodResult(__METHOD__, function () {
			$query = "SELECT board_uid FROM {$this->table} WHERE board_uid > 0";
			return $this->queryAllAsClass($query, [], '\Kokonotsuba\board\boardData');
		});
	}

	/**
	 * Fetch a flat array of all board UIDs (result cached per request).
	 *
	 * @return int[] Array of board_uid integers.
	 */
	public function getAllBoardUIDs() {
		return $this->cacheMethodResult(__METHOD__, function () {
			return $this->queryFlatColumn("SELECT board_uid FROM {$this->table}");
		});
	}

	/**
	 * Fetch all boards where listed = true (result cached per request).
	 *
	 * @return boardData[] Array of hydrated boardData objects.
	 */
	public function getAllListedBoards() {
		return $this->cacheMethodResult(__METHOD__, function () {
			return $this->findAllBy('listed', true, '\Kokonotsuba\board\boardData');
		});
	}

	/**
	 * Fetch the UIDs of all listed boards as a flat array (result cached per request).
	 *
	 * @return int[] Array of board_uid integers.
	 */
	public function getAllListedBoardUIDs() {
		return $this->cacheMethodResult(__METHOD__, function () {
			// answered from the full list when the bootstrap has read it
			$boards = self::$boardResultCache[self::class . '::getAllRegularBoards'] ?? null;
			if ($boards !== null) {
				return array_values(array_map(
					fn(boardData $boardData) => $boardData->getBoardUID(),
					array_filter($boards, fn(boardData $boardData) => $boardData->getBoardListed())
				));
			}

			return $this->pluckAll('board_uid', 'listed', true);
		});
	}

	/**
	 * Fetch board objects for the given array of UIDs (result cached per UID combination).
	 *
	 * @param int[] $uidList Array of board UIDs.
	 * @return boardData[] Array of hydrated boardData objects.
	 */
	public function getBoardsFromUIDs(array $uidList): array {
		// Create a cache key based on the method and UID list
		$cacheKey = __METHOD__ . ':' . implode(',', $uidList);
	
		return $this->cacheMethodResult($cacheKey, function () use ($uidList) {
			return $this->findAllWhereIn('board_uid', array_values($uidList), '\Kokonotsuba\board\boardData');
		});
	}
	
	

	/**
	 * Insert a new board row and invalidate the result cache.
	 *
	 * @param string $board_identifier        Board short identifier (slug).
	 * @param string $board_title             Board display title.
	 * @param string $board_sub_title         Board subtitle.
	 * @param int    $listed                  Whether the board appears in board listings (0 or 1).
	 * @param string $storage_directory_name  Directory name for board storage.
	 * @param string $subdomain               Subdomain the board is served from ('' for none).
	 * @return int The new board's UID.
	 */
	public function addNewBoard($board_identifier, $board_title, $board_sub_title, $listed, $storage_directory_name, $subdomain = ''): int {
		$this->insert([
			'board_identifier' => $board_identifier,
			'board_title' => $board_title,
			'board_sub_title' => $board_sub_title,
			'listed' => $listed,
			'storage_directory_name' => $storage_directory_name,
			'subdomain' => $subdomain,
		]);
		// the insert's own id, never a MAX() read
		$boardUid = (int) $this->lastInsertId();
		$this->invalidateBoardCache();
		return $boardUid;
	}

	/**
	 * Update specified columns on a board row and invalidate the result cache.
	 *
	 * @param int   $boardUID Board UID to update.
	 * @param array $fields   Associative array of column => value pairs.
	 * @return void
	 * @throws Exception If $fields is empty.
	 */
	public function updateBoardByUID(int $boardUID, array $fields): void {
		if (empty($fields)) {
			throw new Exception("No valid fields provided to update.");
		}
		$this->updateWhere($fields, 'board_uid', $boardUID);
		$this->invalidateBoardCache();
	}


	/**
	 * Whether another board already uses this identifier, compared in the column's collation
	 * like the unique index does.
	 *
	 * @param string $identifier Board identifier.
	 * @param int    $exceptUid  Board UID to ignore (the board being renamed), 0 for none.
	 * @return bool True when another board has it.
	 */
	public function isIdentifierTaken(string $identifier, int $exceptUid = 0): bool {
		// any other row with this identifier
		return (bool) $this->queryColumn(
			"SELECT 1 FROM {$this->table} WHERE board_identifier = :identifier AND board_uid <> :except LIMIT 1",
			[':identifier' => $identifier, ':except' => $exceptUid]
		);
	}
}