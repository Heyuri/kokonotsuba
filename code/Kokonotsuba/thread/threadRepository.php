<?php

namespace Kokonotsuba\thread;

use Exception;
use RuntimeException;
use Kokonotsuba\board\board;
use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\OrderFieldWhitelistTrait;
use Kokonotsuba\database\filter\threadFilters;
use Kokonotsuba\database\query\basePostQuery;
use Kokonotsuba\database\query\postQueryTables;
use Kokonotsuba\database\query\postVisibility;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;
use Kokonotsuba\database\query\sqlExpr;
use Kokonotsuba\post\Post;
use Kokonotsuba\thread\Thread;
use function Kokonotsuba\libraries\mergeMultiplePostRows;

/** Repository for thread records and multi-post queries used to serve board and thread pages. */
class threadRepository extends baseRepository {
	use OrderFieldWhitelistTrait;

	/** Fields a board's thread list may be sorted by; threadService validates against this too. */
	public const ORDER_FIELDS = ['last_bump_time', 'last_reply_time', 'thread_created_time', 'post_op_number', 'number_of_posts'];

	private array $allowedOrderFields;

	public function __construct(
		databaseConnection $databaseConnection, 
		private string $postTable, 
		string $threadTable, 
		private string $threadThemeTable,
		private string $deletedPostsTable,
		private string $fileTable,
		private string $accountTable,
		private string $soudaneTable,
		private string $noteTable,
		private string $countryFlagTable = '',
		private string $displayIpTable = '',
		private string $reportTable = ''
	) {
		parent::__construct($databaseConnection, $threadTable);
		self::validateTableNames($postTable, $threadThemeTable, $deletedPostsTable, $fileTable, $accountTable, $soudaneTable, $noteTable);
		$this->allowedOrderFields = self::ORDER_FIELDS;
	}

	/**
	 * Builder for full thread rows aliased t: thread columns, the OP's deletion state, the theme
	 * and the post count.
	 *
	 * @param bool $includeDeletedCount Whether deleted posts count toward number_of_posts.
	 * @return queryBuilder
	 */
	private function threadRowQuery(bool $includeDeletedCount = true): queryBuilder {
		// thread table with the OP's open deletion row
		$query = $this->from($this->table, 't');
		postVisibility::leftJoinOpenDeletion($query, $this->deletedPostsTable, 't.post_op_post_uid', 'dp');

		// attachment-level deletions are independent of whether the OP itself is deleted, so they
		// are tested separately rather than read off the deletion row joined above
		$attachmentDeleted = postVisibility::openFileDeletionExists($query, $this->deletedPostsTable, 't.post_op_post_uid');

		// thread and deletion columns
		$query->select('t.*')
			->selectAs('dp.open_flag', 'thread_deleted')
			->selectAs($attachmentDeleted, 'thread_attachment_deleted')
			->select('dp.by_proxy');

		// theme columns and joins
		$this->selectThreadTheme($query);

		// post count of the thread
		$query->selectAs($this->threadPostCount($query, $includeDeletedCount), 'number_of_posts');

		return $query;
	}

	/**
	 * Select the thread theme columns and the username of whoever added it, joining both.
	 *
	 * @param queryBuilder $query Thread query aliased t.
	 * @return void
	 */
	private function selectThreadTheme(queryBuilder $query): void {
		// theme columns
		$query->select(
			'theme.background_hex_color',
			'theme.reply_background_hex_color',
			'theme.text_hex_color',
			'theme.background_image_url',
			'theme.raw_styling',
			'theme.audio'
		);

		// when and by whom it was added
		$query->selectAs('theme.date_added', 'theme_date_added')
			->selectAs('a.username', 'theme_added_by');

		// theme row and its account
		$query->leftJoin($this->threadThemeTable, 'theme', 'theme.thread_uid', '=', 't.thread_uid')
			->leftJoin($this->accountTable, 'a', 'theme.added_by', '=', 'a.id');
	}

	/**
	 * Scalar subquery counting the posts of thread t.
	 *
	 * @param queryBuilder $query Enclosing thread query, used to start the subquery.
	 * @param bool $includeDeletedCount Whether deleted posts are counted.
	 * @return queryBuilder
	 */
	private function threadPostCount(queryBuilder $query, bool $includeDeletedCount): queryBuilder {
		// every post of the thread
		$count = $query->sub($this->postTable, 'p')
			->select(sql::count())
			->whereColumn('p.thread_uid', '=', 't.thread_uid');

		// optionally only the visible ones
		if (!$includeDeletedCount) {
			postVisibility::whereVisible($count, $query, $this->deletedPostsTable, 'p.post_uid');
		}

		return $count;
	}

	/**
	 * Builder counting threads aliased t. Deletion state is applied by the caller.
	 *
	 * @return queryBuilder
	 */
	private function threadCountQuery(): queryBuilder {
		return $this->from($this->table, 't')->select(sql::count());
	}

	/**
	 * Fetch a single thread row (with theme and deletion state) by thread UID.
	 *
	 * @param string $thread_uid    Thread UID.
	 * @param bool   $includeDeleted Whether to include the thread if its OP is deleted.
	 * @return Thread|false Thread object, or false if not found.
	 */
	public function getThreadByUid(string $thread_uid, bool $includeDeleted = false): Thread|false {
		// the thread by uid
		$query = $this->threadRowQuery($includeDeleted)->where('t.thread_uid', (string)$thread_uid);

		// exclude deleted threads if needed
		if (!$includeDeleted) {
			postVisibility::whereNotDeletedJoined($query, 'dp');
		}

		// first matching row
		$threadData = $query->getAs(Thread::class)[0] ?? null;

		return $threadData ?: false;
	}

	/**
	 * Map an array of thread UIDs to their post_op_number and boardUID.
	 *
	 * @param array $threadUidArray Array of thread UIDs.
	 * @return array Array of rows with 'post_op_number' and 'boardUID'.
	 */
	public function mapThreadUidListToPostNumber(array $threadUidArray) {
		if (empty($threadUidArray)) {
			return array(); // early return if no thread UIDs
		}
	
		// newest bump first
		return $this->from()
			->select('post_op_number', 'boardUID')
			->whereIn('thread_uid', $threadUidArray)
			->orderBy('last_bump_time', 'DESC')
			->get();
	}

	/**
	 * Fetch a paged list of thread UIDs for the given board, excluding deleted threads.
	 *
	 * @param string $boardUID  Board UID.
	 * @param int    $start     Pagination start (LIMIT offset).
	 * @param int    $amount    Number of thread UIDs to return (0 = all).
	 * @param string $orderBy   Column to order by (validated against allowlist).
	 * @param string $direction Sort direction (ASC or DESC).
	 * @return array Flat array of thread_uid strings.
	 */
	public function fetchThreadUIDsByBoard(
		string $boardUID,
		int $start = 0,
		int $amount = 0,
		string $orderBy = 'last_bump_time',
		string $direction = 'DESC'): array {
			
		// Validate orderBy against allowlist
		$orderBy = $this->validateOrderField($orderBy, 'last_bump_time');

		// Validate direction
		$direction = self::sortDirection($direction);

		// the board's threads
		$query = $this->from($this->table, 't')
			->select('t.thread_uid')
			->where('t.boardUID', $boardUID);

		// exclude threads whose OP post is deleted
		postVisibility::whereThreadVisible($query, $this->deletedPostsTable);

		// order, then page when asked
		$query->orderBy($this->threadUidOrderExpr($query, $orderBy), $direction);
		if ($amount > 0) {
			$query->limit($amount, $start);
		}

		return $query->pluck();
	}

	/**
	 * The ORDER BY expression for an allowlisted field of the bare thread table.
	 * number_of_posts is not a column there, so it sorts by the visible post count.
	 *
	 * @param queryBuilder $query The thread query aliased t.
	 * @param string $orderBy Allowlisted order field.
	 * @return sqlExpr|string
	 */
	private function threadUidOrderExpr(queryBuilder $query, string $orderBy): sqlExpr|string {
		// computed column: count the thread's visible posts
		if ($orderBy === 'number_of_posts') {
			return $this->threadPostCount($query, false);
		}

		// a real column of the thread table
		return "t.{$orderBy}";
	}
	
	/**
	 * Insert a new thread row for the given board and OP post.
	 *
	 * @param mixed  $boardUID       Board UID.
	 * @param mixed  $post_uid       OP post UID.
	 * @param mixed  $thread_uid     New thread UID.
	 * @param mixed  $post_op_number OP post number (no).
	 * @return void
	 */
	// insert a new thread into the thread table
	public function addThread($boardUID, $post_uid, $thread_uid, $post_op_number) {
		$this->insert([
			'boardUID' => $boardUID,
			'post_op_post_uid' => $post_uid,
			'post_op_number' => $post_op_number,
			'thread_uid' => $thread_uid,
		]);
	}

	/**
	 * Batch insert threads and return auto-incremented post_op_post_uid values.
	 *
	 * @param array $threads Each item:
	 *   [
	 *      'board_uid' => int,
	 *      'post_op_number' => int,
	 *      'thread_uid' => string
	 *   ]
	 * @return array Returned post_op_post_uid values in same order
	 */
	public function addThreadsBatch(array $threads): array {
		if (empty($threads)) return [];

		// Execute insert
		$this->from()->insertMany($this->buildThreadBatchRows($threads));

		// Retrieve the INSERT IDs
		$firstId = $this->lastInsertId();
		$count = count($threads);

		return range($firstId, $firstId + $count - 1);
	}

	/**
	 * Thread rows for a batch insert, each with a placeholder OP post UID of 0.
	 *
	 * @param array $threads Items with 'board_uid', 'post_op_number' and 'thread_uid'.
	 * @return array<int, array<string, mixed>> Rows keyed by column.
	 */
	private function buildThreadBatchRows(array $threads): array {
		$rows = [];

		// one row per thread, in input order
		foreach ($threads as $thread) {
			$rows[] = [
				'boardUID' => $thread['board_uid'],
				'post_op_post_uid' => 0,
				'post_op_number' => $thread['post_op_number'],
				'thread_uid' => $thread['thread_uid'],
			];
		}

		return $rows;
	}

	/**
	 * Return the creation timestamp of the most recently created thread on the given board.
	 *
	 * @param mixed $board Board object with getBoardUID().
	 * @return string|null Timestamp string, or null if no threads exist.
	 */
	public function getLastThreadTimeFromBoard($board) {
		$boardUID = $board->getBoardUID();

		// newest creation time on the board
		return $this->from()
			->select(sql::max('thread_created_time'))
			->where('boardUID', $boardUID)
			->value();
	}

	/**
	 * Return the count of threads, optionally filtered and optionally including deleted threads.
	 *
	 * @param array $filters        Optional filter criteria.
	 * @param bool  $includeDeleted Whether to include threads whose OP is deleted.
	 * @return int Thread count.
	 */
	public function getFilteredThreadCount(array $filters = [], bool $includeDeleted = false): int {
		// count every thread, then narrow it
		$query = $this->threadCountQuery();
		$this->applyThreadListFilters($query, $filters, $includeDeleted);

		return (int)$query->value();
	}

	/**
	 * Narrow a thread query aliased t by the listing filters and, unless asked, to live threads.
	 * Shared by the count and the page so the pager and the page agree.
	 *
	 * @param queryBuilder $query Thread query aliased t.
	 * @param array $filters Filter criteria.
	 * @param bool $includeDeleted Whether to keep threads whose OP is deleted.
	 * @return void
	 */
	private function applyThreadListFilters(queryBuilder $query, array $filters, bool $includeDeleted): void {
		// exclude the threads where the op post was deleted
		if (!$includeDeleted) {
			postVisibility::whereThreadVisible($query, $this->deletedPostsTable);
		}

		// the filter form
		threadFilters::rules()->apply($query, $filters, 't');
	}

	/**
	 * Fetch a filtered, paginated list of full thread rows (with theme and soft-delete state).
	 *
	 * @param array  $filters        Filter criteria (e.g. board UIDs).
	 * @param string $order          Column to order by (validated against allowlist).
	 * @param int    $amount         Number of threads to return.
	 * @param int    $offset         Pagination offset.
	 * @param bool   $includeDeleted Whether to include threads whose OP is deleted.
	 * @return array Array of thread data rows.
	 */
	public function fetchFilteredThreads(array $filters, string $order, int $amount, int $offset, bool $includeDeleted = false): array {
		// Whitelist allowed ORDER BY fields
		$allowedOrderFields = ['thread_uid', 'post_op_number', 'boardUID', 'last_bump_time', 'last_reply_time', 'thread_created_time'];
		if (!in_array($order, $allowedOrderFields, true)) {
			$order = 'last_bump_time';
		}

		// full thread rows, narrowed like getFilteredThreadCount()
		$query = $this->threadRowQuery($includeDeleted);
		$this->applyThreadListFilters($query, $filters, $includeDeleted);

		// one page, newest first on the chosen column
		$rows = $query->orderBy("t.{$order}", 'DESC')
			->limit($amount, $offset)
			->get();

		return array_map(fn($row) => new Thread($row), $rows);
	}

	/**
	 * Check whether a thread with the given UID exists.
	 *
	 * @param mixed $threadID Thread UID to check.
	 * @return bool True if the thread exists.
	 */
	public function isThread($threadID) {
		return $this->exists('thread_uid', strval($threadID));
	}

	/**
	 * Resolve the thread UID from an OP post number (resno) on the given board.
	 *
	 * @param mixed $board Board object with getBoardUID().
	 * @param mixed $resno OP post number.
	 * @return mixed Thread UID, or null/false if not found.
	 */
	public function resolveThreadUidFromResno($board, $resno) {
		// the route and the renderer both ask for the same number; only a hit is remembered, so a
		// thread created later in the request is still found
		$key = $board->getBoardUID() . ':' . intval($resno);
		if (isset(self::$resolvedThreadUids[$key])) {
			return self::$resolvedThreadUids[$key];
		}

		// look the OP number up on this board
		$thread_uid = $this->from()
			->select('thread_uid')
			->where('post_op_number', intval($resno))
			->where('boardUID', $board->getBoardUID())
			->value();

		// remember hits only
		if ($thread_uid) {
			self::$resolvedThreadUids[$key] = $thread_uid;
		}

		return $thread_uid;
	}

	/** @var array<string, string> Thread uids resolved this request, by board and OP number. */
	private static array $resolvedThreadUids = [];

	/**
	 * Resolve the OP post number from a thread UID.
	 *
	 * @param mixed $thread_uid Thread UID.
	 * @return mixed OP post number, or null if not found.
	 */
	public function resolveThreadNumberFromUID($thread_uid) {
		return $this->pluck('post_op_number', 'thread_uid', strval($thread_uid));
	}

	/**
	 * Update both the last bump time and last reply time for a thread.
	 *
	 * @param string $threadUID Thread UID.
	 * @param mixed  $time      New timestamp value.
	 * @return void
	 */
	public function updateThreadBumpAndReplyTime(string $threadUID, $time): void {
		$this->updateWhere(
			['last_bump_time' => $time, 'last_reply_time' => $time],
			'thread_uid', $threadUID
		);
	}

	/**
	 * Permanently delete a thread (and cascade to its posts) by thread UID.
	 *
	 * @param string $threadUID Thread UID to delete.
	 * @return void
	 */
	public function deleteThreadByUID(string $threadUID): void {
		$this->deleteWhere('thread_uid', $threadUID);
	}

	/**
	 * Reparent every post of the given threads onto another thread, demoting their OPs to replies.
	 *
	 * @param string[] $sourceThreadUIDs   Threads whose posts are being absorbed.
	 * @param string   $destinationThreadUID Thread that receives them.
	 * @return void
	 */
	public function reparentPostsToThread(array $sourceThreadUIDs, string $destinationThreadUID): void {
		if (empty($sourceThreadUIDs)) {
			return;
		}

		$sourceThreadUIDs = array_map('strval', array_unique($sourceThreadUIDs));

		// move every post over and demote the old OPs
		$this->from($this->postTable)
			->whereIn('thread_uid', $sourceThreadUIDs)
			->update(['thread_uid' => strval($destinationThreadUID), 'is_op' => 0]);
	}

	/**
	 * Renumber post_position across a thread so the OP is 0 and replies follow in chronological order.
	 * Needed after posts from another thread are absorbed, since their stored positions collide.
	 *
	 * @param string $threadUID Thread to renumber.
	 * @return void
	 */
	public function reindexPostPositions(string $threadUID): void {
		$threadUID = strval($threadUID);

		// the outer where repeats the join's scope so the update is never unscoped
		$this->from($this->postTable, 'p')
			->join($this->buildReindexedPositions($threadUID), 'ordered', 'ordered.post_uid', '=', 'p.post_uid')
			->where('p.thread_uid', $threadUID)
			->update(['p.post_position' => sql::col('ordered.new_position')]);
	}

	/**
	 * Derived table of post_uid => new_position for one thread: OP first, then replies by time.
	 *
	 * @param string $threadUID Thread to number.
	 * @return queryBuilder Select of post_uid, new_position.
	 */
	private function buildReindexedPositions(string $threadUID): queryBuilder {
		// zero-based ordinal: OP, then oldest reply first
		$rowNumber = sql::over(sql::fn('ROW_NUMBER'))
			->orderBy('is_op', 'DESC')
			->orderBy('root', 'ASC')
			->orderBy('post_uid', 'ASC');

		return $this->from($this->postTable)
			->select('post_uid')
			->selectAs(sql::op($rowNumber, '-', sql::value(1)), 'new_position')
			->where('thread_uid', $threadUID);
	}


	/**
	 * Update only the last reply time of a thread (no bump).
	 *
	 * @param string $threadUID Thread UID.
	 * @param mixed  $time      New timestamp value.
	 * @return void
	 */
	public function updateThreadReplyTime(string $threadUID, $time): void {
		$this->updateWhere(['last_reply_time' => $time], 'thread_uid', $threadUID);
	}

	/**
	 * Fetch the OP (first) post for each thread in the given UID array, indexed by thread_uid.
	 *
	 * @param string[] $threadUIDs Array of thread UIDs.
	 * @return array Map of thread_uid => merged post data array.
	 */
	// get all OPs from threads
	public function getFirstPostsFromThreads(array $threadUIDs): array {
		if (empty($threadUIDs)) {
				return [];
		}

		// Ensure values are unique and sanitized
		$threadUIDs = array_map('strval', array_unique($threadUIDs));

		// The opening post of each thread. Ranked on is_op rather than MIN(post_uid): a merged
		// thread holds posts older than its own OP, and the flag is what actually marks it.
		// is_op is an explicit flag, so the (thread_uid, is_op, post_uid) index answers this directly
		$results = $this->from($this->postTable, 'p')
			->select('p.*')
			->where('p.is_op', 1)
			->whereIn('p.thread_uid', $threadUIDs)
			->get();

		// merge rows (in cases of multiple attachments)
		$results = mergeMultiplePostRows($results);

		// Index results by thread_uid for fast lookup
		$indexed = [];
		foreach ($results as $row) {
				$indexed[$row->getThreadUid()] = $row;
		}

		return $indexed;
	}

	/**
	 * Return the OP post UIDs (post_op_post_uid) for an array of thread UIDs.
	 *
	 * @param string[] $threadUIDs Array of thread UIDs.
	 * @return int[] Flat array of OP post UIDs.
	 */
	public function getOpPostUidsFromThreads(array $threadUIDs): array {
		if (empty($threadUIDs)) {
				return [];
		}

		return $this->pluckWhereIn('post_op_post_uid', 'thread_uid', $threadUIDs);
	}

	/**
	 * Bump a discussion thread to the top.
	*/
	public function bumpThread(string $threadID): void {
		/*
			We fetch the latest post time using MAX(root).
			This gets the newest post's timestamp without needing ORDER BY or LIMIT.
		*/
		$this->from()
			->where('thread_uid', $threadID)
			->update([
				'last_bump_time' => $this->buildLatestPostTime($threadID),
				'last_reply_time' => $this->buildLatestPostTime($threadID),
			]);
	}

	/**
	 * Scalar subquery: the newest post time (MAX(root)) in a thread.
	 *
	 * @param string $threadUID Thread UID.
	 * @return queryBuilder Single-value select.
	 */
	private function buildLatestPostTime(string $threadUID): queryBuilder {
		return $this->from($this->postTable, 'p')
			->select(sql::max('p.root'))
			->where('p.thread_uid', $threadUID);
	}

	/**
	 * Fetch threads for a board with full post-count metadata.
	 *
	 * @param int    $boardUid       Board UID.
	 * @param int    $limit          Maximum number of threads to return.
	 * @param int    $offset         Pagination offset.
	 * @param string $orderBy        Column to sort by (validated against allowlist).
	 * @param string $direction      Sort direction (ASC or DESC).
	 * @param bool   $includeDeleted Whether to include threads whose OP is deleted.
	 * @return array|null Array of thread data rows, or null if none found.
	 */
	public function getThreadsFromBoard(
		int $boardUid,
		int $limit = 50,
		int $offset = 0,
		string $orderBy = 'last_bump_time',
		string $direction = 'DESC',
		bool $includeDeleted = false,
	): array|null {
		// sanitize limit and offset
		$limit = max(0, (int)$limit);
		$offset = max(0, (int)$offset);

		// santitize/validate direction
		$direction = self::sortDirection($direction);

		// validate order by
		if (!$this->isValidOrderField($orderBy)) {
			throw new RuntimeException("Invalid order by field.");
		}

		// build the base thread query (includes number_of_posts)
		$base = $this->threadRowQuery($includeDeleted);

		// the board's rows of the derived thread table
		$query = $this->fromDerived($base, 't')
			->select('*')
			->where('t.boardUID', $boardUid);

		// optionally exclude threads where the OP post itself is deleted. thread_deleted already
		// means "open post-level deletion", which excludes attachment-level ones by construction,
		// so a thread that merely lost a file is still visible without testing for it separately
		if (!$includeDeleted) {
			$query->where(sql::coalesce('t.thread_deleted', sql::literalInt(0)), 0);
		}

		// add ordering (sticky first)
		$query->orderBy('t.is_sticky', 'DESC')->orderBy("t.{$orderBy}", $direction);

		// add limits
		if ($limit) {
			$query->limit($limit, $offset);
		}

		// return db query fetching the thread data
		$rows = $query->get();
		return $rows ? array_map(fn($row) => new Thread($row), $rows) : null;
	}

	/**
	 * Table names of the full post query.
	 *
	 * @return postQueryTables
	 */
	private function postQueryTables(): postQueryTables {
		return new postQueryTables(
			$this->postTable, $this->deletedPostsTable, $this->fileTable, $this->table,
			$this->soudaneTable, $this->noteTable, $this->accountTable,
			$this->countryFlagTable, $this->displayIpTable, $this->reportTable
		);
	}

	/**
	 * Full post query (posts p, thread t), without objective positions.
	 *
	 * @param bool $includeDeleted Whether soft-deleted posts are included.
	 * @return queryBuilder
	 */
	private function postRowQuery(bool $includeDeleted): queryBuilder {
		return basePostQuery::postCentric($this->selectWithoutTable(), $this->postQueryTables(), $includeDeleted, false);
	}

	/**
	 * Order a post query OP first, then by post_uid.
	 *
	 * @param queryBuilder $query Post query aliased p.
	 * @return queryBuilder The query.
	 */
	private function orderOpFirst(queryBuilder $query): queryBuilder {
		return $query->orderBy('p.is_op', 'DESC')->orderBy('p.post_uid', 'ASC');
	}

	/**
	 * Run a full post query and merge its attachment rows into posts.
	 *
	 * @param queryBuilder $query Full post query.
	 * @return Post[]
	 */
	private function fetchMergedPosts(queryBuilder $query): array {
		// no rows merge to false
		return mergeMultiplePostRows($query->get()) ?: [];
	}

	/**
	 * Post uids of one thread joined to its thread row, with deleted posts and deleted threads
	 * left out unless asked.
	 *
	 * @param string $threadUID Thread UID.
	 * @param bool $includeDeleted Whether deleted posts and threads are kept.
	 * @return queryBuilder
	 */
	private function threadPostUidQuery(string $threadUID, bool $includeDeleted): queryBuilder {
		// the thread's posts
		$query = $this->from($this->postTable, 'p')
			->select('p.post_uid')
			->join($this->table, 't', 't.thread_uid', '=', 'p.thread_uid')
			->where('p.thread_uid', $threadUID);

		// visible posts of a live thread
		if (!$includeDeleted) {
			postVisibility::whereVisible($query, $query, $this->deletedPostsTable, 'p.post_uid');
			postVisibility::whereThreadVisible($query, $this->deletedPostsTable);
		}

		return $query;
	}

	/**
	 * Fetch posts from a single thread, with the OP always included and replies paginated.
	 *
	 * @param string $threadUID      Thread UID.
	 * @param bool   $includeDeleted Whether to include soft-deleted posts.
	 * @param int    $amount         Max number of reply posts to return (0 = all).
	 * @param int    $offset         Reply pagination offset.
	 * @return array|null Array of merged post data arrays, or null if none found.
	 */
	public function getPostsFromThread(string $threadUID, bool $includeDeleted = false, int $amount = 500, int $offset = 0): ?array {
		$amount = max(0, (int)$amount);
		$offset = max(0, (int)$offset);

		// Step 1: lightweight query — fetch only the post UIDs we need
		$postUIDs = $this->fetchPostUIDsForThread($threadUID, $includeDeleted, $amount, $offset);

		if (empty($postUIDs)) {
			return null;
		}

		// Step 2: single full query for those UIDs
		$query = $this->postRowQuery($includeDeleted)->whereIn('p.post_uid', $postUIDs);

		// is_op first: a merge reparents an older thread's posts onto a newer one, so the OP is
		// not the lowest post_uid in the thread and ordering on that alone buries it under them
		$posts = $this->fetchMergedPosts($this->orderOpFirst($query));

		if ($posts) {
			$this->attachObjectivePositions($posts, $includeDeleted);
		}

		return $posts ?: null;
	}

	/**
	 * Eager-load each post's objective position and set it on the Post objects.
	 *
	 * The objective position is a post's true ordinal within its thread (OP = 0, replies
	 * numbered by their order among the currently-visible replies) - the position that
	 * pagination actually slices on, as opposed to the drift-prone stored post_position
	 * column. A single window-function query covers every thread present in the batch, so
	 * there is no per-post lookup even when rendering many threads (e.g. the board index).
	 *
	 * @param Post[] $posts          Posts to annotate (mutated in place).
	 * @param bool   $includeDeleted Whether deleted replies count toward the ordinal; must
	 *                               match the visibility the posts were fetched with.
	 */
	private function attachObjectivePositions(array $posts, bool $includeDeleted): void {
		if (empty($posts)) {
			return;
		}

		$threadUIDs = array_values(array_unique(array_map(
			static fn(Post $post): string => $post->getThreadUid(),
			$posts
		)));

		$postUIDs = array_values(array_map(
			static fn(Post $post): int => $post->getUid(),
			$posts
		));

		$positions = $this->getObjectivePositions($threadUIDs, $includeDeleted, $postUIDs);

		foreach ($posts as $post) {
			$post->setObjectivePosition($positions[$post->getUid()] ?? 0);
		}
	}

	/**
	 * Map each post_uid in the given threads to its objective position (OP = 0, replies
	 * numbered 1..N in post_uid order among the currently-visible posts). One
	 * window-function query for the whole set of threads.
	 *
	 * @param string[] $threadUIDs     Thread UIDs to compute positions for.
	 * @param bool     $includeDeleted Whether deleted replies count toward the ordinal.
	 * @param string[] $restrictToPostUIDs Return only these posts' positions. The ordinals are
	 *                                 unchanged - see below - so this is purely a way to avoid
	 *                                 hauling back a whole thread to position a preview.
	 * @return array<int,int> post_uid => objective position
	 */
	public function getObjectivePositions(array $threadUIDs, bool $includeDeleted = false, array $restrictToPostUIDs = []): array {
		if (empty($threadUIDs)) {
			return [];
		}

		// one window over every post of the threads
		$query = $this->objectivePositionQuery($threadUIDs, $includeDeleted);

		// ROW_NUMBER has to see every post in the partition to number correctly, so the restriction
		// is applied *outside* the window rather than in its WHERE - the ordinals are identical
		// either way. Callers rendering a handful of preview posts would otherwise get back a row
		// for every post in every thread on the page, only to index and discard almost all of them.
		if (!empty($restrictToPostUIDs)) {
			$query = $this->fromDerived($query, 'positioned')
				->select('positioned.post_uid', 'positioned.objective_position')
				->whereIn('positioned.post_uid', array_values($restrictToPostUIDs));
		}

		$rows = $query->get();

		$map = [];
		foreach ($rows as $row) {
			$map[(int)$row['post_uid']] = (int)$row['objective_position'];
		}

		return $map;
	}

	/**
	 * post_uid and objective_position of every post in the given threads.
	 *
	 * @param string[] $threadUIDs Thread UIDs.
	 * @param bool $includeDeleted Whether deleted replies count toward the ordinal.
	 * @return queryBuilder
	 */
	private function objectivePositionQuery(array $threadUIDs, bool $includeDeleted): queryBuilder {
		// OP first (is_op DESC) then replies by post_uid ASC: the exact order pagination
		// slices on. Subtracting 1 places the OP at position 0.
		$rowNumber = sql::over(sql::fn('ROW_NUMBER'))
			->partitionBy('p.thread_uid')
			->orderBy('p.is_op', 'DESC')
			->orderBy('p.post_uid', 'ASC');

		// posts of the threads with their ordinal
		$query = $this->from($this->postTable, 'p')
			->select('p.post_uid')
			->selectAs(sql::op($rowNumber, '-', sql::literalInt(1)), 'objective_position')
			->whereIn('p.thread_uid', $threadUIDs);

		// Same latest-post-level-deletion filter pagination uses, so the ordinal matches
		// the set of replies actually rendered.
		if (!$includeDeleted) {
			postVisibility::whereVisible($query, $query, $this->deletedPostsTable, 'p.post_uid');
		}

		return $query;
	}

	/**
	 * Fetch the post UIDs needed for getPostsFromThread: always the OP, plus paginated replies.
	 *
	 * @param string $threadUID Thread UID.
	 * @param bool $includeDeleted Whether deleted posts and threads are kept.
	 * @param int $amount Replies to return.
	 * @param int $offset Replies to skip.
	 * @return array Post uids.
	 */
	private function fetchPostUIDsForThread(string $threadUID, bool $includeDeleted, int $amount, int $offset): array {
		// the OP
		$op = $this->threadPostUidQuery($threadUID, $includeDeleted)->where('p.is_op', 1);

		// one page of replies
		$replies = $this->threadPostUidQuery($threadUID, $includeDeleted)
			->where('p.is_op', 0)
			->orderBy('p.post_uid', 'ASC')
			->limit($amount, $offset);

		// both, in one round trip
		return $this->fromDerived(sql::unionAll($op, $replies), 'ids')
			->select('ids.post_uid')
			->pluck();
	}

	/**
	 * Fetch thread replies newer than a given post UID, oldest-first.
	 *
	 * Used by the incremental thread updater: the client sends the UID of the newest
	 * post it already has, and only genuinely new replies are returned. The OP is never
	 * included (it's always already on the page). Returns an empty array — not null —
	 * when the thread exists but has no newer replies, so callers can distinguish
	 * "nothing new" from "thread gone" with a separate existence check.
	 *
	 * @param string $threadUID      Thread UID.
	 * @param int    $afterPostUid   Only return replies with post_uid greater than this.
	 * @param bool   $includeDeleted Whether to include soft-deleted posts.
	 * @param int    $amount         Safety cap on how many replies to return at once.
	 * @return Post[] Array of Post objects (possibly empty).
	 */
	public function getRepliesFromThreadAfterUid(string $threadUID, int $afterPostUid, bool $includeDeleted = false, int $amount = 500): array {
		$amount       = max(0, (int)$amount);
		$afterPostUid = max(0, (int)$afterPostUid);

		$postUIDs = $this->fetchReplyUIDsAfter($threadUID, $afterPostUid, $includeDeleted, $amount);

		if (empty($postUIDs)) {
			return [];
		}

		// full rows of those replies, oldest first
		$query = $this->postRowQuery($includeDeleted)
			->whereIn('p.post_uid', $postUIDs)
			->orderBy('p.post_uid', 'ASC');

		$posts = $this->fetchMergedPosts($query);

		if ($posts) {
			$this->attachObjectivePositions($posts, $includeDeleted);
		}

		return $posts ?: [];
	}

	/**
	 * Fetch the UIDs of replies newer than a given post UID (for incremental updates).
	 *
	 * @param string $threadUID Thread UID.
	 * @param int $afterPostUid Only replies with a greater post_uid.
	 * @param bool $includeDeleted Whether deleted posts and threads are kept.
	 * @param int $amount Most replies to return.
	 * @return array Post uids.
	 */
	private function fetchReplyUIDsAfter(string $threadUID, int $afterPostUid, bool $includeDeleted, int $amount): array {
		// newer replies, oldest first, capped
		return $this->threadPostUidQuery($threadUID, $includeDeleted)
			->where('p.is_op', 0)
			->where('p.post_uid', '>', $afterPostUid)
			->orderBy('p.post_uid', 'ASC')
			->limit($amount)
			->pluck();
	}

	/**
	 * Fetch all posts from a thread without pagination.
	 *
	 * @param string $threadUID      Thread UID.
	 * @param bool   $includeDeleted Whether to include soft-deleted posts.
	 * @return Post[]|null Array of Post objects, or null if none found.
	 */
	public function getAllPostsFromThread(string $threadUID, bool $includeDeleted = false): ?array {
		// the thread's posts
		$query = $this->postRowQuery($includeDeleted)->where('p.thread_uid', $threadUID);

		// Exclude deleted threads if requested
		if (!$includeDeleted) {
			postVisibility::whereThreadVisible($query, $this->deletedPostsTable);
		}

		// Order OP first, then replies by post id - see getPostsFromThread on why is_op leads
		$posts = $this->fetchMergedPosts($this->orderOpFirst($query));

		// Return null when empty
		if(!$posts) {
			return null;
		}

		$this->attachObjectivePositions($posts, $includeDeleted);

		// Return all posts
		return $posts;
	}

	/**
	 * Fetch all non-deleted posts from a thread, even if the thread's OP is deleted.
	 * This allows retrieving visible replies from a deleted thread.
	 *
	 * @param string $threadUID Thread UID.
	 * @return Post[]|null Array of Post objects, or null if none found.
	 */
	public function getVisiblePostsFromDeletedThread(string $threadUID): ?array {
		// viewDeleted=false filters out deleted posts in the subquery; intentionally no thread
		// visibility test, so the query works even when the OP is deleted
		$query = $this->postRowQuery(false)->where('p.thread_uid', $threadUID);

		$posts = $this->fetchMergedPosts($this->orderOpFirst($query));

		if ($posts) {
			// deleted-thread view still hides post-level-deleted replies (viewDeleted=false)
			$this->attachObjectivePositions($posts, false);
		}

		return $posts ?: null;
	}

	/**
	 * Fetch replies from a thread with post number greater than a given value.
	 * Excludes the OP. Used for incremental reply loading.
	 *
	 * @param string $threadUID      Thread UID.
	 * @param int    $afterPostNo    Only return replies with no > this value.
	 * @param bool   $includeDeleted Whether to include soft-deleted posts.
	 * @return Post[]|null Array of Post objects, or null if none found.
	 */
	public function getRepliesAfterPostNumber(string $threadUID, int $afterPostNo, bool $includeDeleted = false): ?array {
		// replies of the thread past the number
		$query = $this->postRowQuery($includeDeleted)
			->where('p.thread_uid', $threadUID)
			->where('p.is_op', 0)
			->where('p.no', '>', $afterPostNo);

		// live threads only, unless asked
		if (!$includeDeleted) {
			postVisibility::whereThreadVisible($query, $this->deletedPostsTable);
		}

		$posts = $this->fetchMergedPosts($query->orderBy('p.post_uid', 'ASC'));

		if ($posts) {
			$this->attachObjectivePositions($posts, $includeDeleted);
		}

		return $posts ?: null;
	}

	/**
	 * Fetch the latest N posts from each of the given threads.
	 * Results always include the OP and up to ($previewCount - 1) most-recent replies.
	 *
	 * Takes Thread objects rather than bare UIDs because each thread's number_of_posts is what
	 * makes the posts' objective positions derivable without re-reading the thread - see
	 * deriveObjectivePositions(). Those counts must therefore come from a thread query run with
	 * the same $includeDeleted visibility as this call, which is how all callers use it.
	 *
	 * @param Thread[] $threads       Threads to fetch previews for.
	 * @param int      $previewCount  Number of posts to return per thread (including OP).
	 * @param bool     $includeDeleted Whether to include soft-deleted posts.
	 * @return array Array of merged post data arrays across all threads.
	 */
	public function getPostsForThreads(array $threads, int $previewCount, bool $includeDeleted = false): array {
		if (empty($threads)) return [];

		// include OP
		$previewCount++;

		// postVisibility::whereThreadVisible() tests for an open post-level deletion on the thread's
		// OP, which is exactly what thread_deleted already records on the row in hand - so the
		// thread-level filter is applied here rather than joining the deleted-posts table into
		// every branch of the query below.
		// $threadUIDs is kept alongside the map rather than recovered from its keys: thread_uid is a
		// VARCHAR, but PHP silently turns a numeric-string array key into an int, and bindTypedParams()
		// then binds it as PDO::PARAM_INT. Comparing a varchar column against an integer makes MariaDB
		// convert the column instead of probing idx_posts_thread_rank, turning a 45-row ref lookup
		// into a full scan with a filesort. Hold on to the strings.
		$threadUIDs = [];
		$visiblePostCounts = [];
		foreach ($threads as $thread) {
			if (!$includeDeleted && $thread->isThreadDeleted()) {
				continue;
			}
			$threadUID = $thread->getUid();
			$threadUIDs[] = $threadUID;
			$visiblePostCounts[$threadUID] = $thread->getPostCount();
		}

		if (empty($threadUIDs)) {
			return [];
		}

		// read just the preview posts. This was once joined to the full post query below as
		// two derived tables, but that query carries no restriction of its own and its inner derived
		// tables stop the optimiser pushing "rn <= N" down into it, so the database built every post
		// on the site and then threw all but the preview away. Resolving the UIDs first and passing
		// them as an IN list keeps the expensive query bounded to the rows actually rendered.
		$previewRows = $this->fetchPreviewPostRows($threadUIDs, $previewCount, $includeDeleted);

		if (empty($previewRows)) {
			return [];
		}

		$positions = $this->deriveObjectivePositions($previewRows, $visiblePostCounts);
		$postUIDs = array_keys($positions);

		// single full query for exactly those UIDs. is_op first for the same reason as
		// getPostsFromThread: after a merge the OP does not hold the thread's lowest post number either
		$query = $this->postRowQuery($includeDeleted)
			->whereIn('p.post_uid', $postUIDs)
			->orderBy('p.is_op', 'DESC')
			->orderBy('p.no', 'ASC');

		$posts = $this->fetchMergedPosts($query);

		// Step 1 already knows each post's ordinal, so there is no attachObjectivePositions() call
		// here - that would re-scan the same threads a second time to recompute what we have.
		foreach ($posts as $post) {
			$post->setObjectivePosition($positions[$post->getUid()] ?? 0);
		}

		return $posts ?: [];
	}

	/**
	 * Read the preview posts for each thread: the OP, then the most recent replies, capped per
	 * thread.
	 *
	 * One branch per thread rather than a single ROW_NUMBER() over all of them. The window form
	 * has to materialise and rank every visible post in every thread on the page before the outer
	 * "rn <= N" throws almost all of them away; a per-thread ORDER BY ... LIMIT walks
	 * idx_posts_thread_rank (thread_uid, is_op DESC, post_uid DESC) backwards and stops after N
	 * rows. Same rows, same order, but the work is bounded by what is rendered instead of by how
	 * long the threads happen to be.
	 *
	 * @param string[] $threadUIDs     Thread UIDs to read, already filtered for thread-level deletion.
	 * @param int      $rankLimit      Posts to keep per thread, OP included.
	 * @param bool     $includeDeleted Whether soft-deleted posts are returned.
	 * @return array Rows of post_uid, thread_uid, is_op.
	 */
	private function fetchPreviewPostRows(array $threadUIDs, int $rankLimit, bool $includeDeleted): array {
		// one capped branch per thread
		$branches = [];
		foreach ($threadUIDs as $threadUID) {
			$branches[] = $this->previewBranch($threadUID, $rankLimit, $includeDeleted);
		}

		// a single thread needs no union
		if (count($branches) === 1) {
			return $branches[0]->get();
		}

		// every branch in one round trip
		return $this->fromDerived(sql::unionAll(...$branches), 'preview')
			->select('preview.post_uid', 'preview.thread_uid', 'preview.is_op')
			->get();
	}

	/**
	 * One thread's preview rows: the OP, then the newest replies, capped.
	 *
	 * @param string $threadUID Thread UID.
	 * @param int $rankLimit Posts to keep, OP included.
	 * @param bool $includeDeleted Whether soft-deleted posts are returned.
	 * @return queryBuilder
	 */
	private function previewBranch(string $threadUID, int $rankLimit, bool $includeDeleted): queryBuilder {
		// the thread's posts, OP then newest first
		$query = $this->from($this->postTable, 'p')
			->select('p.post_uid', 'p.thread_uid', 'p.is_op')
			->where('p.thread_uid', $threadUID)
			->orderBy('p.is_op', 'DESC')
			->orderBy('p.post_uid', 'DESC')
			->limit(max(0, $rankLimit));

		// visible posts only, unless asked
		if (!$includeDeleted) {
			postVisibility::whereVisible($query, $query, $this->deletedPostsTable, 'p.post_uid');
		}

		return $query;
	}

	/**
	 * Work out each preview post's objective position without going back to the database.
	 *
	 * The position is a post's ordinal among its thread's currently-visible posts, OP = 0. Ranking
	 * the posts to find that out means reading the whole thread, but the same ordinal falls out of
	 * arithmetic: for a thread of N visible posts of which O are the OP (one, or none once the OP
	 * itself is deleted), a reply lying D places from the newest end sits at position N + O - D.
	 * N is the thread row's number_of_posts, counted with the very same visibility filter, so the
	 * preview posts can be positioned from the handful of rows already in hand.
	 *
	 * Rows are re-sorted here rather than trusted to arrive in order: UNION ALL gives no guarantee
	 * that a branch's ORDER BY survives into the combined result.
	 *
	 * @param array          $previewRows       Rows from fetchPreviewPostRows().
	 * @param array<int|string,int> $visiblePostCounts thread_uid => number_of_posts.
	 * @return array<int,int> post_uid => objective position.
	 */
	private function deriveObjectivePositions(array $previewRows, array $visiblePostCounts): array {
		$byThread = [];
		foreach ($previewRows as $row) {
			$byThread[$row['thread_uid']][] = $row;
		}

		$positions = [];

		foreach ($byThread as $threadUID => $rows) {
			// OP first, then newest reply downwards - the order the ranking used.
			usort($rows, static fn(array $a, array $b): int =>
				[(int)$b['is_op'], (int)$b['post_uid']] <=> [(int)$a['is_op'], (int)$a['post_uid']]);

			// A thread absent from the counts cannot be positioned by arithmetic; falling back to
			// the rows in hand keeps the OP at 0 rather than inventing an offset.
			$visibleCount = $visiblePostCounts[$threadUID] ?? count($rows);
			$hasOp        = (int)($rows[0]['is_op'] ?? 0) === 1 ? 1 : 0;

			foreach ($rows as $index => $row) {
				$positions[(int)$row['post_uid']] = (int)$row['is_op'] === 1
					? 0
					: $visibleCount + $hasOp - ($index + 1);
			}
		}

		return $positions;
	}

	/**
	 * Return the thread count for the given board.
	 *
	 * @param board $board          Board object.
	 * @param bool  $includeDeleted Whether to count threads whose OP is deleted.
	 * @return int Thread count.
	 */
	/* Get number of discussion threads */
	public function threadCountFromBoard(board $board, bool $includeDeleted = false) {
		// get board uid
		$boardUid = $board->getBoardUID();

		// count the board's threads
		$query = $this->threadCountQuery()->where('t.boardUID', $boardUid);

		// live threads only, unless asked
		if (!$includeDeleted) {
			postVisibility::whereThreadVisible($query, $this->deletedPostsTable);
		}

		// fetch column from db
		return $query->value();
	}

	/**
	 * Every post each thread holds, deleted ones included.
	 *
	 * @param string[] $threadUIDs
	 * @return array<string, int> thread_uid => post count
	 */
	public function getAllPostCounts(array $threadUIDs): array {
		if (empty($threadUIDs)) {
			return [];
		}

		$threadUIDs = array_values(array_map('strval', array_unique($threadUIDs)));

		// one count per thread
		$rows = $this->from($this->postTable, 'p')
			->select('p.thread_uid')
			->selectAs(sql::count(), 'post_count')
			->whereIn('p.thread_uid', $threadUIDs)
			->groupBy('p.thread_uid')
			->get();

		$counts = [];
		foreach ($rows as $row) {
			$counts[(string)$row['thread_uid']] = (int)$row['post_count'];
		}

		return $counts;
	}

	/**
	 * Return the reply count for a single thread.
	 *
	 * @param mixed $threadUID Thread UID.
	 * @return int Reply count.
	 * @throws Exception If $threadUID is empty.
	 */
	public function getPostCountFromThread($threadUID) {
		if(!$threadUID) throw new Exception("Invalid thread UID in ".__METHOD__);

		// every post row in the thread
		return $this->from($this->postTable)
			->select(sql::count('post_uid'))
			->where('thread_uid', $threadUID)
			->value();
	}

	/**
	 * Update the last reply time of a thread to the current timestamp.
	 *
	 * @param mixed $threadID Thread UID.
	 * @return void
	 */
	public function updateThreadLastReplyTime($threadID) {
		// stamp with the database clock
		$this->from()
			->where('thread_uid', $threadID)
			->update(['last_reply_time' => sql::fn('CURRENT_TIMESTAMP')]);
	}

	/**
	 * Insert a thread row with a placeholder OP post UID of -1 (to be updated after post insertion).
	 *
	 * @param mixed $threadUid    Thread UID.
	 * @param mixed $postOpNumber OP post number.
	 * @param mixed $boardUID     Board UID.
	 * @return void
	 */
	public function insertThread($threadUid, $postOpNumber, $boardUID) {
		$this->insert([
			'thread_uid' => $threadUid,
			'post_op_number' => $postOpNumber,
			'post_op_post_uid' => -1,
			'boardUID' => $boardUID,
		]);
	}
	
	/**
	 * Update the post_op_post_uid for the given thread UID.
	 *
	 * @param string $threadUid   Thread UID.
	 * @param string $postOpUid   New OP post UID.
	 * @return void
	 */
	public function updateThreadOpPostUid(string $threadUid, string $postOpUid): void {
		$this->updateWhere(['post_op_post_uid' => $postOpUid], 'thread_uid', $threadUid);
	}

	/**
	 * Update the post number, board UID, and comment content of a post when it is moved to another board.
	 *
	 * @param mixed  $postUid      Post UID.
	 * @param mixed  $newPostNumber New post number in destination board.
	 * @param mixed  $newBoardUID  Destination board UID.
	 * @param mixed  $updatedCom   Updated comment with remapped quote links.
	 * @return void
	 */
	public function updatePostForBoardMove($postUid, $newPostNumber, $newBoardUID, $updatedCom): void {
		// renumber and rehome the post
		$this->from($this->postTable)
			->where('post_uid', $postUid)
			->update([
				'no' => intval($newPostNumber),
				'boardUID' => intval($newBoardUID),
				'com' => $updatedCom,
			]);
	}

	/**
	 * Update the board UID and OP post number of a thread when it is moved to another board.
	 *
	 * @param mixed $threadUid         Thread UID.
	 * @param mixed $newBoardUID       Destination board UID.
	 * @param mixed $newPostOpNumber   New OP post number in destination board.
	 * @return void
	 */
	public function updateThreadForBoardMove($threadUid, $newBoardUID, $newPostOpNumber): void {
		$this->updateWhere(
			['boardUID' => intval($newBoardUID), 'post_op_number' => intval($newPostOpNumber)],
			'thread_uid', $threadUid
		);
	}

	/**
	 * Set the is_sticky flag to true on the given thread.
	 *
	 * @param string $thread_uid Thread UID.
	 * @return void
	 */
	public function stickyThread(string $thread_uid): void {
		$this->updateWhere(['is_sticky' => true], 'thread_uid', $thread_uid);
	}

	/**
	 * Clear the is_sticky flag on the given thread.
	 *
	 * @param string $thread_uid Thread UID.
	 * @return void
	 */
	public function unstickyThread(string $thread_uid): void {
		$this->updateWhere(['is_sticky' => false], 'thread_uid', $thread_uid);
	}

	/**
	 * Update the post_op_post_uid in the thread table for a given thread.
	 *
	 * @param string $threadUid The unique identifier for the thread
	 * @param int $postOpPostUid The post UID for the thread OP (original post)
	 * @return void
	 */
	public function updatePostOpUid(string $threadUid, int $postOpPostUid): void {
		$this->updateWhere(['post_op_post_uid' => $postOpPostUid], 'thread_uid', $threadUid);
	}

	/**
	 * Return the 1-based page number that the given thread appears on.
	 *
	 * @param string $threadUid      Thread UID.
	 * @param int    $threadsPerPage Number of threads per page.
	 * @return int|null|false Page number, or null/false if not found.
	 */
	public function getPageOfThread(string $threadUid, int $threadsPerPage): null|false|int {
		// threads bumped no later than this one, split into pages
		$page = sql::fn('CEIL', sql::op($this->buildThreadsBumpedBefore(), '/', sql::value($threadsPerPage)));

		// fetch value
		return $this->from($this->table, 't1')
			->selectAs($page, 'page')
			->where('t1.thread_uid', $threadUid)
			->value();
	}

	/**
	 * Scalar subquery: how many threads were bumped no later than outer thread t1.
	 *
	 * @return queryBuilder Correlated COUNT(*) select.
	 */
	private function buildThreadsBumpedBefore(): queryBuilder {
		return $this->from($this->table, 't2')
			->select(sql::count())
			->whereColumn('t2.last_bump_time', '<=', 't1.last_bump_time');
	}

	/**
	 * UIDs of a board's threads created in [$from, $until), as 'Y-m-d H:i:s' times.
	 *
	 * @return string[]
	 */
	public function getThreadUidsCreatedBetween(int $boardUID, string $from, string $until): array {
		// half-open creation window on one board
		return $this->from()
			->select('thread_uid')
			->where('boardUID', $boardUID)
			->where('thread_created_time', '>=', $from)
			->where('thread_created_time', '<', $until)
			->pluck();
	}
}