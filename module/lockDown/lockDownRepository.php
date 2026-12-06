<?php

namespace Kokonotsuba\Modules\lockDown;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\postVisibility;
use Kokonotsuba\database\query\queryBuilder;

/** The post-table reads that decide who may still post during a lock-down. */
final class lockDownRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $postTable,
		private readonly string $deletedPostsTable
	) {
		parent::__construct($databaseConnection, $postTable);
		self::validateTableName($deletedPostsTable);
	}

	/**
	 * Whether a live post on the board made before $before carries this visitor token hash.
	 *
	 * @param int $boardUid Board uid.
	 * @param string $tokenHash Visitor token hash.
	 * @param string $before Timestamp.
	 * @return bool
	 */
	public function tokenPostedBefore(int $boardUid, string $tokenHash, string $before): bool {
		return $this->postedBefore($boardUid, $before)->where('p.visitor_token_hash', $tokenHash)->exists();
	}

	/**
	 * Whether a live post on the board made before $before came from one of these stored IP forms.
	 *
	 * @param int $boardUid Board uid.
	 * @param string[] $hostForms Stored forms of the address.
	 * @param string $before Timestamp.
	 * @return bool
	 */
	public function hostPostedBefore(int $boardUid, array $hostForms, string $before): bool {
		if ($hostForms === []) {
			return false;
		}

		return $this->postedBefore($boardUid, $before)->whereIn('p.host', $hostForms)->exists();
	}

	/**
	 * Live posts of the board made before $before; the caller adds who made them.
	 *
	 * @param int $boardUid Board uid.
	 * @param string $before Timestamp.
	 * @return queryBuilder
	 */
	private function postedBefore(int $boardUid, string $before): queryBuilder {
		$query = $this->from(null, 'p')
			->where('p.boardUID', $boardUid)
			->where('p.root', '<', $before);

		// deleted posts do not count
		postVisibility::whereVisible($query, $query, $this->deletedPostsTable, 'p.post_uid');

		return $query;
	}
}
