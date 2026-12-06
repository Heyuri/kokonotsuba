<?php

namespace Kokonotsuba\Modules\threadWatcher;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\conditionGroup;
use Kokonotsuba\database\query\postVisibility;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;
use Kokonotsuba\database\query\sqlExpr;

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

		// Index lookups only: one thread row and one OP row per watched thread. The newest post
		// number is one seek down idx_posts_thread_no, taken only for recently replied threads
		// (CASE evaluates the subquery for those rows alone).
		$query = $this->from(null, 't')
			->select('t.thread_uid', 't.boardUID', 't.thread_created_time', 't.last_reply_time')
			->selectAs($this->orEmpty('p_op.status'), 'status')
			->selectAs(sql::case()->when($this->recentlyReplied(), $this->newestPostNumber()), 'recent_max_no')
			->leftJoin($this->postTable, 'p_op', 'p_op.post_uid', '=', 't.post_op_post_uid')
			->whereIn('t.thread_uid', array_values($threadUids));

		// Run it with the watch list bound.
		return $this->whereThreadLive($query)->get();
	}

	/**
	 * Whether the thread was replied to within RECENT_ACTIVITY_SECONDS.
	 *
	 * @return sqlExpr t.last_reply_time >= NOW() - INTERVAL n SECOND
	 */
	private function recentlyReplied(): sqlExpr {
		// window for treating a thread as still changing
		$windowStart = sql::op(sql::now(), '-', sql::interval(self::RECENT_ACTIVITY_SECONDS, 'SECOND'));

		return sql::op('t.last_reply_time', '>=', $windowStart);
	}

	/**
	 * Newest post number of the outer thread t.
	 *
	 * @return queryBuilder Scalar subquery.
	 */
	private function newestPostNumber(): queryBuilder {
		return $this->from($this->postTable, 'p_max')
			->select(sql::max('p_max.no'))
			->whereColumn('p_max.thread_uid', '=', 't.thread_uid');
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

		$uids = array_values($threadUids);

		// Post counts come from one grouped scan joined in, rather than a correlated
		// COUNT(*) re-run per watched thread.
		$query = $this->from(null, 't')
			->select('t.thread_uid', 't.boardUID', 't.post_op_number')
			->selectAs($this->orEmpty('b.board_title'), 'board_title')
			->selectAs($this->orEmpty('p_op.sub'), 'subject')
			->selectAs($this->orEmpty('p_op.com'), 'comment')
			->selectAs($this->orEmpty($this->firstLiveFileName()), 'op_file_name')
			->selectAs(sql::coalesce('counts.post_count', sql::value(0)), 'post_count')
			->leftJoin($this->postTable, 'p_op', 'p_op.post_uid', '=', 't.post_op_post_uid')
			->leftJoin($this->boardTable, 'b', 'b.board_uid', '=', 't.boardUID')
			->leftJoin($this->livePostCounts($uids), 'counts', 'counts.thread_uid', '=', 't.thread_uid')
			->whereIn('t.thread_uid', $uids);

		return $this->whereThreadLive($query)->get();
	}

	/**
	 * Live post count per thread of the list, as a derived table.
	 *
	 * @param string[] $threadUids Thread uids.
	 * @return queryBuilder Rows of thread_uid, post_count.
	 */
	private function livePostCounts(array $threadUids): queryBuilder {
		$counts = $this->from($this->postTable, 'p_cnt')
			->selectAs('p_cnt.thread_uid', 'thread_uid')
			->selectAs(sql::count(), 'post_count')
			->whereIn('p_cnt.thread_uid', $threadUids);

		// deleted posts do not count
		postVisibility::whereVisible($counts, $counts, $this->deletedPostsTable, 'p_cnt.post_uid');

		return $counts->groupBy('p_cnt.thread_uid');
	}

	/**
	 * Name of the OP's oldest live attachment, for the outer thread t.
	 *
	 * @return queryBuilder Scalar subquery.
	 */
	private function firstLiveFileName(): queryBuilder {
		return $this->from($this->fileTable, 'f')
			->select('f.file_name')
			->whereColumn('f.post_uid', '=', 't.post_op_post_uid')
			->where('f.is_deleted', 0)
			->orderBy('f.id', 'ASC')
			->limit(1);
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

		// quoting posts grouped by thread
		$rows = $this->quotingPosts(array_values($threadUids), $ownPosts)
			->selectAs('host.thread_uid', 'thread_uid')
			->selectAs(sql::count(), 'quote_count')
			->groupBy('host.thread_uid')
			->get();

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

		// quoting posts numbered per thread, oldest first
		$rank = sql::over(sql::fn('ROW_NUMBER'))->partitionBy('host.thread_uid')->orderBy('host.no', 'ASC');
		$ranked = $this->quotingPosts(array_map('strval', array_keys($quoteSeenMap)), $ownPosts)
			->selectAs('host.thread_uid', 'thread_uid')
			->selectAs('host.no', 'no')
			->selectAs($rank, 'rn');

		// the one right after the seen ones
		$rows = $this->fromDerived($ranked, 'ranked')
			->selectAs('ranked.thread_uid', 'thread_uid')
			->selectAs('ranked.no', 'no')
			->whereRowIn(['ranked.thread_uid', 'ranked.rn'], $this->firstUnreadRanks($quoteSeenMap))
			->get();

		$out = [];
		foreach ($rows as $row) {
			$out[(string) $row['thread_uid']] = (int) $row['no'];
		}
		return $out;
	}

	/**
	 * [thread uid, rank of the first unread quoting post] per thread.
	 *
	 * @param array<string,int> $quoteSeenMap thread_uid => quoting posts already seen
	 * @return array<int, array{0: string, 1: int}>
	 */
	private function firstUnreadRanks(array $quoteSeenMap): array {
		$ranks = [];

		// seen + 1, never below 1
		foreach ($quoteSeenMap as $uid => $seen) {
			$ranks[] = [(string) $uid, max(0, (int) $seen) + 1];
		}

		return $ranks;
	}

	/**
	 * Live posts of the threads that quote one of the user's own posts, excluding self-quotes.
	 * Quote links aliased q, quoting post host, quoted post target.
	 *
	 * @param string[] $threadUids Thread uids to search.
	 * @param int[][]  $ownPosts   [boardUID, no] pairs of the user's own posts.
	 * @return queryBuilder
	 */
	private function quotingPosts(array $threadUids, array $ownPosts): queryBuilder {
		$ownPairs = $this->ownPostPairs($ownPosts);

		$query = $this->from($this->quoteLinkTable, 'q')
			->join($this->postTable, 'host', 'q.host_post_uid', '=', 'host.post_uid')
			->join($this->postTable, 'target', 'q.target_post_uid', '=', 'target.post_uid')
			->whereIn('host.thread_uid', $threadUids)
			->whereRowIn(['target.boardUID', 'target.no'], $ownPairs)
			->whereRowNotIn(['host.boardUID', 'host.no'], $ownPairs);

		// deleted quoting posts do not count
		postVisibility::whereVisible($query, $query, $this->deletedPostsTable, 'host.post_uid');

		return $query;
	}

	/**
	 * Own posts as integer [boardUID, no] pairs.
	 *
	 * @param int[][] $ownPosts Pairs as sent by the client.
	 * @return array<int, array{0: int, 1: int}>
	 */
	private function ownPostPairs(array $ownPosts): array {
		$pairs = [];

		// cast both halves
		foreach ($ownPosts as $pair) {
			$pairs[] = [(int) $pair[0], (int) $pair[1]];
		}

		return $pairs;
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
		foreach ($offsetsFromNewest as $uid => $offset) {
			$selects[] = $this->buildFirstUnreadSelect((string) $uid, (int) $offset);
		}

		// A lone seek runs as is; several are one union.
		$query = count($selects) === 1
			? $selects[0]
			: $this->fromDerived(sql::unionAll(...$selects), 'unread')->select('unread.thread_uid', 'unread.no');

		// Index the answers by thread.
		return array_column($query->get(), 'no', 'thread_uid');
	}

	/**
	 * One thread's newest-first seek, offset past the posts newer than the first unread.
	 *
	 * @param string $threadUid Thread uid.
	 * @param int $offset Live posts newer than the first unread.
	 * @return queryBuilder
	 */
	private function buildFirstUnreadSelect(string $threadUid, int $offset): queryBuilder {
		$query = $this->from($this->postTable, 'p')
			->selectAs('p.thread_uid', 'thread_uid')
			->selectAs('p.no', 'no')
			->where('p.thread_uid', $threadUid);

		// Walks idx_posts_thread_no backwards, so only the unread range is read; negative
		// offsets can't reach the database from a stale count.
		postVisibility::whereVisible($query, $query, $this->deletedPostsTable, 'p.post_uid');

		return $query->orderBy('p.no', 'DESC')->limit(1, max(0, $offset));
	}

	/**
	 * Blacklisted board UIDs as non-zero ints.
	 *
	 * @param array $blacklist Board UIDs from the client.
	 * @return int[]
	 */
	private function cleanBlacklist(array $blacklist): array {
		return array_values(array_filter(array_map('intval', $blacklist)));
	}

	/**
	 * Return the creation time of the newest non-deleted thread across all listed boards,
	 * ignoring the blacklist. This is the client's "last seen thread" high-water marker:
	 * it must advance past blacklisted boards too, so re-enabling a board doesn't replay
	 * the threads created while it was hidden.
	 *
	 * @return string Timestamp, or '' when there is no thread.
	 */
	public function getLatestThreadTime(): string {
		$query = $this->joinListedBoard($this->from(null, 't')->select('t.thread_created_time'));

		$value = $this->whereThreadLive($query)
			->orderBy('t.thread_created_time', 'DESC')
			->limit(1)
			->value();

		return $value !== null && $value !== false ? (string) $value : '';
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
		$query = $this->from(null, 't')
			->select('t.boardUID', 't.thread_uid', 't.post_op_number', 't.thread_created_time', 'b.board_title', 'b.board_identifier')
			->selectAs($this->orEmpty('p.sub'), 'subject')
			->selectAs($this->orEmpty('p.com'), 'comment')
			->selectAs($this->orEmpty($this->firstLiveFileName()), 'op_file_name');

		// listed boards, the OP post, newer than $since and not blacklisted
		$this->joinListedBoard($query)
			->join($this->postTable, 'p', 'p.post_uid', '=', 't.post_op_post_uid')
			->where('t.thread_created_time', '>', $since)
			->whereNotIn('t.boardUID', $this->cleanBlacklist($blacklist));

		return $this->whereThreadLive($query)
			->orderBy('t.thread_created_time', 'DESC')
			->limit(max(1, min(100, $limit)))
			->get();
	}

	/**
	 * JOIN boards b on the thread's board, listed boards only.
	 *
	 * @param queryBuilder $query Query on threads aliased t.
	 * @return queryBuilder The query.
	 */
	private function joinListedBoard(queryBuilder $query): queryBuilder {
		return $query->join($this->boardTable, 'b', fn(conditionGroup $on) => $on->whereColumn('b.board_uid', '=', 't.boardUID')->where('b.listed', 1));
	}

	/**
	 * Leave out threads whose OP is deleted.
	 *
	 * @param queryBuilder $query Query on threads aliased t.
	 * @return queryBuilder The query.
	 */
	private function whereThreadLive(queryBuilder $query): queryBuilder {
		return postVisibility::whereThreadVisible($query, $this->deletedPostsTable);
	}

	/**
	 * COALESCE(expr, '').
	 *
	 * @param sqlExpr|string $expression Column or expression.
	 * @return sqlExpr
	 */
	private function orEmpty(sqlExpr|string $expression): sqlExpr {
		return sql::coalesce($expression, sql::value(''));
	}
}
