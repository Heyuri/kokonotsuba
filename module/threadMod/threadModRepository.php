<?php

namespace Kokonotsuba\Modules\threadMod;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\conditionGroup;
use Kokonotsuba\database\query\postVisibility;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;

/**
 * The thread_mods table, plus the two post-table reads the module needs (OP deletions are a flag
 * on the post row, not a row here).
 */
final class threadModRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $threadModTable,
		private readonly string $postTable,
		private readonly string $deletedPostsTable = ''
	) {
		parent::__construct($databaseConnection, $threadModTable);
		self::validateTableName($postTable);

		if ($deletedPostsTable !== '') {
			self::validateTableName($deletedPostsTable);
		}
	}

	/** Timestamps are written on PHP's clock, like the ban tables. */
	public static function now(): string {
		return date('Y-m-d H:i:s');
	}

	/** The live grant a browser holds on a thread, or null. */
	public function findActive(string $threadUid, string $tokenHash): ?array {
		if ($tokenHash === '') {
			return null;
		}

		// this browser's live row on the thread
		$row = $this->liveGrants()
			->where('thread_uid', $threadUid)
			->where('visitor_token_hash', $tokenHash)
			->first();

		return $row ?: null;
	}

	/**
	 * Builder over the grants that have not been revoked.
	 *
	 * @return queryBuilder
	 */
	private function liveGrants(): queryBuilder {
		// revoked_at IS NULL
		return $this->from()->whereNull('revoked_at');
	}

	/** The owner row written by a transfer, or null when the OP post still says who owns it. */
	public function findActiveOwner(string $threadUid): ?array {
		// first live owner row
		$row = $this->liveGrants()
			->where('thread_uid', $threadUid)
			->where('role', threadRole::OWNER->value)
			->limit(1)
			->first();

		return $row ?: null;
	}

	/**
	 * Live grants on a thread, with the number of the post each was granted from.
	 *
	 * @return array<int, array>
	 */
	public function listActive(string $threadUid): array {
		// grant rows with the source post's number and board
		$query = $this->from($this->table, 'm')
			->select('m.*')
			->selectAs('p.no', 'granted_from_no')
			->selectAs('p.boardUID', 'granted_from_board')
			->leftJoin($this->postTable, 'p', 'p.post_uid', '=', 'm.granted_from_post_uid');

		// live ones, owners first
		return $query
			->where('m.thread_uid', $threadUid)
			->whereNull('m.revoked_at')
			->orderBy('m.role', 'DESC')
			->orderBy('m.granted_at', 'ASC')
			->get();
	}

	/**
	 * Which of these threads a browser holds a grant on.
	 *
	 * @param string[] $threadUids
	 * @return array<string, threadRole> thread uid => role
	 */
	public function activeRolesForToken(string $tokenHash, array $threadUids): array {
		$threadUids = array_values(array_unique(array_filter(array_map('strval', $threadUids))));

		if ($tokenHash === '' || !$threadUids) {
			return [];
		}

		// this browser's live rows on the listed threads
		$rows = $this->liveGrants()
			->select('thread_uid', 'role')
			->where('visitor_token_hash', $tokenHash)
			->whereIn('thread_uid', $threadUids)
			->get();

		$roles = [];
		foreach ($rows as $row) {
			$roles[(string)$row['thread_uid']] = threadRole::fromStored($row['role']);
		}

		return $roles;
	}

	/** Write or reopen a grant. One row per thread and browser, so a re-grant updates in place. */
	public function grant(string $threadUid, string $tokenHash, threadRole $role, ?int $fromPostUid, string $byHash): void {
		// insert, or reopen the existing row in place
		$this->from()
			->onDuplicate($this->regrantAssignments())
			->insert([
				'thread_uid' => $threadUid,
				'visitor_token_hash' => $tokenHash,
				'role' => $role->value,
				'granted_from_post_uid' => $fromPostUid,
				'granted_by_hash' => $byHash === '' ? null : $byHash,
				'granted_at' => self::now(),
			]);
	}

	/**
	 * ON DUPLICATE KEY assignments for a re-grant: take the new grant and clear the revocation.
	 *
	 * @return array Column => value or expression.
	 */
	private function regrantAssignments(): array {
		// new grant fields, revocation wiped
		return [
			'role' => sql::inserted('role'),
			'granted_from_post_uid' => sql::inserted('granted_from_post_uid'),
			'granted_by_hash' => sql::inserted('granted_by_hash'),
			'granted_at' => sql::inserted('granted_at'),
			'revoked_at' => null,
			'revoked_by_hash' => null,
			'revoked_by_account' => null,
		];
	}

	/** Write a browser's token onto a post that has none; false when it already had one. */
	public function stampTokenIfMissing(int $postUid, string $tokenHash): bool {
		// only a post with no token yet
		$affected = $this->from($this->postTable)
			->where('post_uid', $postUid)
			->whereGroup($this->tokenMissing(...))
			->update(['visitor_token_hash' => $tokenHash]);

		return $affected > 0;
	}

	/**
	 * Condition: the post's visitor token is NULL or empty.
	 *
	 * @param conditionGroup $group Group to fill.
	 * @return void
	 */
	private function tokenMissing(conditionGroup $group): void {
		// NULL or ''
		$group->whereNull('visitor_token_hash')->orWhere('visitor_token_hash', '');
	}

	/** @return int Rows closed, 0 when there was no live grant. */
	public function revoke(string $threadUid, string $tokenHash, ?string $byHash, ?int $byAccount): int {
		// close this browser's live row
		return $this->liveGrants()
			->where('thread_uid', $threadUid)
			->where('visitor_token_hash', $tokenHash)
			->update(['revoked_at' => self::now(), 'revoked_by_hash' => $byHash, 'revoked_by_account' => $byAccount]);
	}

	/** Close every live grant on a thread, owner rows included. */
	public function revokeAll(string $threadUid, ?int $byAccount): int {
		// close every live row on the thread
		return $this->liveGrants()
			->where('thread_uid', $threadUid)
			->update(['revoked_at' => self::now(), 'revoked_by_account' => $byAccount]);
	}

	/**
	 * Which of these threads have had ownership transferred (hold a live owner row).
	 *
	 * @param string[] $threadUids
	 * @return array<string, true>
	 */
	public function threadsWithOwnerRow(array $threadUids): array {
		$threadUids = array_values(array_unique(array_filter(array_map('strval', $threadUids))));

		if (!$threadUids) {
			return [];
		}

		// listed threads holding a live owner row
		$uids = $this->liveGrants()
			->select('thread_uid')
			->where('role', threadRole::OWNER->value)
			->whereIn('thread_uid', $threadUids)
			->pluck();

		return array_fill_keys(array_map('strval', $uids), true);
	}

	/** On a transfer the previous owner row, if any, becomes an ordinary mod row. */
	public function demoteOwner(string $threadUid): void {
		// live owner row becomes a mod row
		$this->liveGrants()
			->where('thread_uid', $threadUid)
			->where('role', threadRole::OWNER->value)
			->update(['role' => threadRole::MOD->value]);
	}

	/** How many posts in a thread currently carry an OP deletion. */
	public function countOpDeletions(string $threadUid): int {
		// flagged posts in the thread
		return $this->opDeletedPosts($threadUid)->count();
	}

	/**
	 * Builder over the thread's posts whose status carries the OP deletion flag.
	 *
	 * @param string $threadUid Thread uid.
	 * @return queryBuilder
	 */
	private function opDeletedPosts(string $threadUid): queryBuilder {
		// status LIKE '%\_flag:%'
		return $this->from($this->postTable)
			->where('thread_uid', $threadUid)
			->where('status', 'LIKE', '%\_' . threadModService::DELETED_FLAG . ':%');
	}

	/**
	 * The thread's live replies, oldest first, for the tools page's post picker.
	 *
	 * @return array<int, array{post_uid: int, no: int, status: string}>
	 */
	public function listReplies(string $threadUid): array {
		// replies of the thread, oldest first
		$query = $this->from($this->postTable, 'p')
			->select('p.post_uid', 'p.no', 'p.status')
			->where('p.thread_uid', $threadUid)
			->where('p.is_op', 0)
			->orderBy('p.post_uid', 'ASC');

		// leave out deleted replies when the deletion table is known
		if ($this->deletedPostsTable !== '') {
			postVisibility::whereVisible($query, $query, $this->deletedPostsTable, 'p.post_uid');
		}

		return $query->get();
	}

	/** @return int[] */
	public function opDeletedPostUids(string $threadUid): array {
		// flagged post uids as ints
		return array_map('intval', $this->opDeletedPosts($threadUid)->select('post_uid')->pluck());
	}
}
