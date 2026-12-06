<?php

namespace Kokonotsuba\Modules\threadWatcher;

use function Kokonotsuba\libraries\openDeletionExistsCondition;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;

/** Repository for thread-watcher batch lookups (post counts, OP previews, quote-reply counts). */
class threadWatcherRepository extends baseRepository {
	/** Seconds a replied-to thread stays refreshed on every poll, covering replies landing in the same second. */
	private const RECENT_ACTIVITY_SECONDS = 30;

	public function __construct(
		databaseConnection $databaseConnection,
		string $threadTable,
		private string $postTable,
		private string $deletedPostsTable,
		private string $boardTable,
		private string $fileTable,
		private string $quoteLinkTable
	) {
		parent::__construct($databaseConnection, $threadTable);
		self::validateTableNames($postTable, $deletedPostsTable, $boardTable, $fileTable, $quoteLinkTable);
	}

	/**
	 * Cheap per-poll check of every watched thread: its board, ages and OP flags, with no
	 * per-post work. Threads that are deleted or do not exist are omitted from the result.
	 *
	 * @param string[] $threadUids
	 * @return array Rows with keys: thread_uid, boardUID, thread_created_time, last_reply_time,
	 *               status, recent_max_no (the newest post number, null unless the thread
	 *               was replied to within RECENT_ACTIVITY_SECONDS)
	 */
	public function batchGetThreadState(array $threadUids): array {
		// Nothing watched, nothing to look up.
		if (empty($threadUids)) {
			return [];
		}

		// One placeholder per watched thread.
		$placeholders = $this->buildInClause($threadUids);
		// Window for treating a thread as still changing.
		$recentSeconds = self::RECENT_ACTIVITY_SECONDS;

		// Index lookups only: one thread row and one OP row per watched thread. The newest post
		// number is one seek down idx_posts_thread_no, taken only for recently replied threads
		// (CASE evaluates the subquery for those rows alone).
		$query = "
			SELECT
				t.thread_uid,
				t.boardUID,
				t.thread_created_time,
				t.last_reply_time,
				COALESCE(p_op.status, '') AS status,
				CASE WHEN t.last_reply_time >= (NOW() - INTERVAL {$recentSeconds} SECOND)
					THEN (SELECT MAX(p_max.no) FROM {$this->postTable} p_max WHERE p_max.thread_uid = t.thread_uid)
				END AS recent_max_no
			FROM {$this->table} t
			LEFT JOIN {$this->postTable} p_op ON p_op.post_uid = t.post_op_post_uid
			WHERE t.thread_uid IN {$placeholders}
			  AND NOT " . openDeletionExistsCondition($this->deletedPostsTable, 't.post_op_post_uid') . "
		";

		// Run it with the watch list bound.
		return $this->queryAll($query, array_values($threadUids));
	}

	/**
	 * Fetch metadata for a list of thread UIDs in one query: live post count, the thread's board
	 * and OP number (used to build its link), plus the OP's board title, subject, comment and
	 * first attachment filename (used to build a display label).
	 * Threads that are deleted or do not exist are omitted from the result.
	 *
	 * @param string[] $threadUids
	 * @return array Rows with keys: thread_uid, boardUID, post_op_number, post_count, board_title,
	 *               subject, comment, op_file_name
	 */
	public function batchGetThreadMeta(array $threadUids): array {
		if (empty($threadUids)) {
			return [];
		}

		$placeholders = $this->buildInClause($threadUids);

		// Post counts come from one grouped scan joined in, rather than a correlated
		// COUNT(*) re-run per watched thread.
		$query = "
			SELECT
				t.thread_uid,
				t.boardUID,
				t.post_op_number,
				COALESCE(b.board_title, '') AS board_title,
				COALESCE(p_op.sub, '')      AS subject,
				COALESCE(p_op.com, '')      AS comment,
				COALESCE((
					SELECT f.file_name
					FROM {$this->fileTable} f
					WHERE f.post_uid = t.post_op_post_uid
					  AND f.is_deleted = 0
					ORDER BY f.id ASC
					LIMIT 1
				), '') AS op_file_name,
				COALESCE(counts.post_count, 0) AS post_count
			FROM {$this->table} t
			LEFT JOIN {$this->postTable} p_op ON p_op.post_uid = t.post_op_post_uid
			LEFT JOIN {$this->boardTable} b ON b.board_uid = t.boardUID
			LEFT JOIN (
				SELECT p_cnt.thread_uid AS thread_uid, COUNT(*) AS post_count
				FROM {$this->postTable} p_cnt
				WHERE p_cnt.thread_uid IN {$placeholders}
				  AND NOT " . openDeletionExistsCondition($this->deletedPostsTable, 'p_cnt.post_uid') . "
				GROUP BY p_cnt.thread_uid
			) counts ON counts.thread_uid = t.thread_uid
			WHERE t.thread_uid IN {$placeholders}
			  AND NOT " . openDeletionExistsCondition($this->deletedPostsTable, 't.post_op_post_uid') . "
		";

		$uids = array_values($threadUids);
		return $this->queryAll($query, array_merge($uids, $uids));
	}

	/**
	 * Count, per watched thread, how many live posts quote one of the user's own posts.
	 * Own posts are identified by their (boardUID, no) pairs so no post UID lookup is needed
	 * client-side. Self-quotes (a quoting post that is itself one of the user's own posts)
	 * and deleted quoting posts are excluded.
	 *
	 * @param string[] $threadUids Watched thread UIDs to scope the search to.
	 * @param int[][]  $ownPosts   List of [boardUID, no] pairs identifying the user's own posts.
	 * @return array<string,int> Map of thread_uid => quote-reply count (only threads with >0).
	 */
	public function batchGetQuoteCounts(array $threadUids, array $ownPosts): array {
		if (empty($threadUids) || empty($ownPosts)) {
			return [];
		}

		$threadPlaceholders = $this->buildInClause($threadUids);
		$pairPlaceholders = '(' . implode(', ', array_fill(0, count($ownPosts), '(?, ?)')) . ')';

		$pairParams = [];
		foreach ($ownPosts as $pair) {
			$pairParams[] = (int) $pair[0];
			$pairParams[] = (int) $pair[1];
		}

		$query = "
			SELECT host.thread_uid AS thread_uid, COUNT(*) AS quote_count
			FROM {$this->quoteLinkTable} q
			JOIN {$this->postTable} host   ON q.host_post_uid   = host.post_uid
			JOIN {$this->postTable} target ON q.target_post_uid = target.post_uid
			WHERE host.thread_uid IN {$threadPlaceholders}
			  AND (target.boardUID, target.no) IN {$pairPlaceholders}
			  AND (host.boardUID, host.no) NOT IN {$pairPlaceholders}
			  AND NOT " . openDeletionExistsCondition($this->deletedPostsTable, 'host.post_uid') . "
			GROUP BY host.thread_uid
		";

		$params = array_merge(array_values($threadUids), $pairParams, $pairParams);
		$rows = $this->queryAll($query, $params);

		$counts = [];
		foreach ($rows as $row) {
			$counts[(string) $row['thread_uid']] = (int) $row['quote_count'];
		}
		return $counts;
	}

	/**
	 * For each thread, return the post `no` of the first quoting post the client has not
	 * seen yet: quoting posts are ranked chronologically with the same filters as
	 * batchGetQuoteCounts(), and the one at rank seen+1 is the first unread.
	 *
	 * @param array<string,int> $quoteSeenMap thread_uid => number of quoting posts already seen
	 * @param int[][]           $ownPosts     List of [boardUID, no] pairs identifying the user's own posts.
	 * @return array<string,int> thread_uid => first-unread quoting post number (only threads with one)
	 */
	public function batchGetFirstUnreadQuoteNo(array $quoteSeenMap, array $ownPosts): array {
		if (empty($quoteSeenMap) || empty($ownPosts)) {
			return [];
		}

		$threadUids = array_keys($quoteSeenMap);
		$threadPlaceholders = $this->buildInClause($threadUids);
		$ownPlaceholders = '(' . implode(', ', array_fill(0, count($ownPosts), '(?, ?)')) . ')';
		$rankPlaceholders = '(' . implode(', ', array_fill(0, count($quoteSeenMap), '(?, ?)')) . ')';

		$ownParams = [];
		foreach ($ownPosts as $pair) {
			$ownParams[] = (int) $pair[0];
			$ownParams[] = (int) $pair[1];
		}
		$rankParams = [];
		foreach ($quoteSeenMap as $uid => $seen) {
			$rankParams[] = (string) $uid;
			$rankParams[] = max(0, (int) $seen) + 1;
		}

		$query = "
			SELECT ranked.thread_uid AS thread_uid, ranked.no AS no
			FROM (
				SELECT
					host.thread_uid AS thread_uid,
					host.no AS no,
					ROW_NUMBER() OVER (PARTITION BY host.thread_uid ORDER BY host.no ASC) AS rn
				FROM {$this->quoteLinkTable} q
				JOIN {$this->postTable} host   ON q.host_post_uid   = host.post_uid
				JOIN {$this->postTable} target ON q.target_post_uid = target.post_uid
				WHERE host.thread_uid IN {$threadPlaceholders}
				  AND (target.boardUID, target.no) IN {$ownPlaceholders}
				  AND (host.boardUID, host.no) NOT IN {$ownPlaceholders}
				  AND NOT " . openDeletionExistsCondition($this->deletedPostsTable, 'host.post_uid') . "
			) ranked
			WHERE (ranked.thread_uid, ranked.rn) IN {$rankPlaceholders}
		";

		$params = array_merge(array_map('strval', $threadUids), $ownParams, $ownParams, $rankParams);
		$rows = $this->queryAll($query, $params);

		$out = [];
		foreach ($rows as $row) {
			$out[(string) $row['thread_uid']] = (int) $row['no'];
		}
		return $out;
	}

	/**
	 * For each thread, return the post `no` of its first unread post. The caller gives the
	 * number of live posts newer than that post, so each lookup walks back from the newest
	 * post over the unread range only, whatever the thread's total size.
	 *
	 * @param array<string,int> $offsetsFromNewest thread_uid => live posts newer than the first unread
	 * @return array<string,int> thread_uid => first-unread post number (only threads with one)
	 */
	public function batchGetFirstUnreadNo(array $offsetsFromNewest): array {
		// Nothing unread, nothing to look up.
		if (empty($offsetsFromNewest)) {
			return [];
		}

		// One seek per thread, collected into a single statement.
		$selects = [];
		// The thread uid bound to each seek.
		$params = [];
		foreach ($offsetsFromNewest as $uid => $offset) {
			$selects[] = $this->buildFirstUnreadSelect((int) $offset);
			$params[] = (string) $uid;
		}

		// Each thread's seek sits in its own parenthesised select.
		$rows = $this->queryAll(implode(' UNION ALL ', $selects), $params);
		// Index the answers by thread.
		return array_column($rows, 'no', 'thread_uid');
	}

	/** One thread's newest-first seek, offset past the posts newer than the first unread. */
	private function buildFirstUnreadSelect(int $offset): string {
		// Negative offsets can't reach the database from a stale count.
		$offset = max(0, $offset);

		// Walks idx_posts_thread_no backwards, so only the unread range is read.
		return "(SELECT p.thread_uid AS thread_uid, p.no AS no
			FROM {$this->postTable} p
			WHERE p.thread_uid = ?
			  AND NOT " . openDeletionExistsCondition($this->deletedPostsTable, 'p.post_uid') . "
			ORDER BY p.no DESC
			LIMIT 1 OFFSET {$offset})";
	}

	/** SQL fragment + params for excluding blacklisted board UIDs. Returns ['', []] when empty. */
	private function buildBlacklistClause(array $blacklist): array {
		$blacklist = array_values(array_filter(array_map('intval', $blacklist)));
		if (empty($blacklist)) {
			return ['', []];
		}
		$placeholders = $this->buildInClause($blacklist);
		return [" AND t.boardUID NOT IN {$placeholders}", $blacklist];
	}

	/**
	 * Return the creation time of the newest non-deleted thread across all listed boards,
	 * ignoring the blacklist. This is the client's "last seen thread" high-water marker:
	 * it must advance past blacklisted boards too, so re-enabling a board doesn't replay
	 * the threads created while it was hidden.
	 */
	public function getLatestThreadTime(): string {
		$query = "
			SELECT t.thread_created_time
			FROM {$this->table} t
			JOIN {$this->boardTable} b ON b.board_uid = t.boardUID AND b.listed = 1
			WHERE NOT " . openDeletionExistsCondition($this->deletedPostsTable, 't.post_op_post_uid') . "
			ORDER BY t.thread_created_time DESC
			LIMIT 1
		";

		$value = $this->queryColumn($query);
		return $value !== null ? (string) $value : '';
	}

	/**
	 * Fetch threads created after $since on listed, non-blacklisted boards, newest first,
	 * with the OP's board title/identifier, subject, comment and first attachment filename.
	 * Deleted-OP threads are excluded.
	 *
	 * @param string $since     Timestamp ('YYYY-MM-DD HH:MM:SS') to fetch threads newer than.
	 * @param int[]  $blacklist Board UIDs to exclude.
	 * @param int    $limit     Max rows to return.
	 * @return array Rows with: boardUID, thread_uid, post_op_number, thread_created_time,
	 *               board_title, board_identifier, subject, comment, op_file_name
	 */
	public function getNewThreadsSince(string $since, array $blacklist, int $limit): array {
		[$blacklistSql, $blacklistParams] = $this->buildBlacklistClause($blacklist);
		$limit = max(1, min(100, $limit));

		$query = "
			SELECT
				t.boardUID,
				t.thread_uid,
				t.post_op_number,
				t.thread_created_time,
				b.board_title,
				b.board_identifier,
				COALESCE(p.sub, '') AS subject,
				COALESCE(p.com, '') AS comment,
				COALESCE((
					SELECT f.file_name
					FROM {$this->fileTable} f
					WHERE f.post_uid = t.post_op_post_uid AND f.is_deleted = 0
					ORDER BY f.id ASC
					LIMIT 1
				), '') AS op_file_name
			FROM {$this->table} t
			JOIN {$this->boardTable} b ON b.board_uid = t.boardUID AND b.listed = 1
			JOIN {$this->postTable} p ON p.post_uid = t.post_op_post_uid
			WHERE t.thread_created_time > ?
			  AND NOT " . openDeletionExistsCondition($this->deletedPostsTable, 't.post_op_post_uid') . "
			  {$blacklistSql}
			ORDER BY t.thread_created_time DESC
			LIMIT {$limit}
		";

		$params = array_merge([$since], $blacklistParams);
		return $this->queryAll($query, $params);
	}
}
