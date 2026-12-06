<?php

namespace Kokonotsuba\Modules\antiFlood;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\sql;
use Kokonotsuba\database\query\sqlExpr;

/** Repository for anti-flood post submission timestamp records. */
class submissionRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $submissionTable
	) {
		parent::__construct($databaseConnection, $submissionTable);
	}

	/**
	 * Get the most recent submission timestamp for a board.
	 * Uses atomic SELECT with FOR UPDATE to lock the row and prevent race conditions.
	 * Must be called within a transaction context for FOR UPDATE to be effective.
	 * 
	 * @param int $boardUID The board UID to query
	 * @return string|null The ISO 8601 timestamp of the last submission, or null if no submissions exist
	 */
	public function getLastSubmissionTimeForBoard(int $boardUID): ?string {
		// lock the board's row while reading it
		$result = $this->from()
			->select('last_submission_timestamp')
			->where('board_uid', $boardUID)
			->forUpdate()
			->value();

		return $result ?: null;
	}

	/**
	 * Record a new submission for a board.
	 * Uses UPSERT pattern since board_uid is UNIQUE (one row per board).
	 * Updates the timestamp if the row exists, inserts if it doesn't.
	 * 
	 * @param int $boardUID The board UID
	 * @return bool Success status
	 */
	public function recordSubmission(int $boardUID): bool {
		// the database clock, to the millisecond, on insert and on update alike
		$row = [
			'board_uid' => $boardUID,
			'last_submission_timestamp' => $this->currentTimestampMs(),
		];

		// upsert the board's single row
		$this->from()
			->onDuplicate(['last_submission_timestamp' => $this->currentTimestampMs()])
			->insertMany([$row]);

		return true;
	}

	/**
	 * CURRENT_TIMESTAMP(3), the precision the column stores.
	 *
	 * @return sqlExpr
	 */
	private function currentTimestampMs(): sqlExpr {
		return sql::fn('CURRENT_TIMESTAMP', sql::literalInt(3));
	}
}
