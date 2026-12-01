<?php

namespace Kokonotsuba\Modules\proxyCheck;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;

/** The per-post connection verdicts. */
class proxyCheckRepository extends baseRepository {
	public function __construct(databaseConnection $databaseConnection, string $proxyCheckTable) {
		parent::__construct($databaseConnection, $proxyCheckTable);
	}

	public function insertVerdict(int $postUid, proxyConnectionType $type, string $checkedAt): void {
		$query = "INSERT IGNORE INTO {$this->table} (post_uid, connection_type, checked_at) VALUES (:post_uid, :connection_type, :checked_at)";
		$this->query($query, [':post_uid' => $postUid, ':connection_type' => $type->value, ':checked_at' => $checkedAt]);
	}

	/**
	 * Verdicts for a page of posts in one query.
	 *
	 * @param int[] $postUids
	 * @return array<int, proxyConnectionType> Keyed by post uid; posts without a row are absent.
	 */
	public function getVerdicts(array $postUids): array {
		$verdicts = [];
		foreach ($this->findAllWhereIn('post_uid', array_values(array_unique($postUids))) as $row) {
			$type = proxyConnectionType::tryFrom((int) $row['connection_type']);
			if ($type !== null) {
				$verdicts[(int) $row['post_uid']] = $type;
			}
		}
		return $verdicts;
	}
}
