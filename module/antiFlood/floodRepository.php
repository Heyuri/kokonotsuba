<?php

namespace Kokonotsuba\Modules\antiFlood;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;

/**
 * Per-address and per-board post rates, read off the posts table.
 *
 * Deleted posts still count, so cleaning up a flood does not hand the flooder a fresh allowance.
 * Times are UTC 'Y-m-d H:i:s' strings, as posts.root is.
 */
class floodRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $postTable,
		private readonly string $fileTable
	) {
		parent::__construct($databaseConnection, $postTable);
		self::validateTableName($fileTable);
	}

	/**
	 * Whether these stored IP forms posted on the board at or after $since.
	 *
	 * @param string[] $hostForms From ipAnonymizer::storedForms().
	 * @param bool     $withFile  Only posts carrying an attachment.
	 * @param bool     $opOnly    Only thread openers.
	 */
	public function postedSince(int $boardUid, array $hostForms, string $since, bool $withFile = false, bool $opOnly = false): bool {
		[$hostSql, $params] = $this->hostCondition($hostForms);

		$sql = "SELECT 1 FROM {$this->table} p
			WHERE p.boardUID = :board AND $hostSql AND p.root >= :since";

		if ($opOnly) {
			$sql .= ' AND p.is_op = 1';
		}

		if ($withFile) {
			$sql .= " AND EXISTS (SELECT 1 FROM {$this->fileTable} f WHERE f.post_uid = p.post_uid)";
		}

		return (bool) $this->queryColumn($sql . ' LIMIT 1', $params + [':board' => $boardUid, ':since' => $since]);
	}

	/** Posts from these stored IP forms on the board since $since. */
	public function countPostsFrom(int $boardUid, array $hostForms, string $since): int {
		[$hostSql, $params] = $this->hostCondition($hostForms);

		return (int) $this->queryColumn(
			"SELECT COUNT(*) FROM {$this->table} p
			 WHERE p.boardUID = :board AND $hostSql AND p.root >= :since",
			$params + [':board' => $boardUid, ':since' => $since]
		);
	}

	/** Every post on the board since $since, for surge detection. */
	public function countBoardPosts(int $boardUid, string $since): int {
		return (int) $this->queryColumn(
			"SELECT COUNT(*) FROM {$this->table} WHERE boardUID = :board AND root >= :since",
			[':board' => $boardUid, ':since' => $since]
		);
	}

	/**
	 * Take a named lock without waiting. Session-scoped, so it outlives the posting transaction
	 * and is dropped with the connection at the latest.
	 */
	public function tryLock(string $name): bool {
		return (int) $this->queryColumn('SELECT GET_LOCK(:name, 0)', [':name' => $name]) === 1;
	}

	public function releaseLock(string $name): void {
		$this->queryColumn('SELECT RELEASE_LOCK(:name)', [':name' => $name]);
	}

	/** @return array{0: string, 1: array<string, string>} */
	private function hostCondition(array $hostForms): array {
		$params = [];
		foreach (array_values($hostForms) as $i => $form) {
			$params[":host$i"] = $form;
		}

		return ['p.host IN (' . implode(', ', array_keys($params)) . ')', $params];
	}
}
