<?php

namespace Kokonotsuba\post;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\filter\postFilters;
use Kokonotsuba\database\OrderFieldWhitelistTrait;
use Kokonotsuba\database\query\basePostQuery;
use Kokonotsuba\database\query\caseExpr;
use Kokonotsuba\database\query\conditionGroup;
use Kokonotsuba\database\query\funcExpr;
use Kokonotsuba\database\query\postQueryTables;
use Kokonotsuba\database\query\postVisibility;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;

use function Kokonotsuba\libraries\mergeMultiplePostRows;

/** Repository for post records, supporting full-text retrieval, batch insertion, and deletion. */
class postRepository extends baseRepository {
	use OrderFieldWhitelistTrait;

	private array $allowedOrderFields;

	public function __construct(
		databaseConnection $databaseConnection, 
		string $postTable, 
		private readonly string $threadTable,
		private readonly string $deletedPostsTable,
		private readonly string $fileTable,
		private readonly string $soudaneTable,
		private readonly string $noteTable,
		private readonly string $accountTable,
		private readonly string $countryFlagTable = '',
		private readonly string $displayIpTable = '',
		private readonly string $reportTable = '',
		private readonly string $boardTable = '',
	) {
		parent::__construct($databaseConnection, $postTable);
		self::validateTableNames($threadTable, $deletedPostsTable, $fileTable, $soudaneTable, $noteTable, $accountTable);
		$this->allowedOrderFields = ['root' , 'no', 'post_uid'];
	}

	/**
	 * Return the post_uid of the most recently inserted post.
	 *
	 * @return mixed Last inserted post_uid value.
	 */
	public function getLastInsertPostUid(): mixed {
		return $this->lastInsertId();
	}

	/**
	 * Return the post count for a board, or for a specific thread within a board.
	 *
	 * @param mixed  $board     Board object with a getBoardUID() method.
	 * @param int    $threadUID Thread UID to count replies for, or 0 for board-wide count.
	 * @return int Post count (thread count includes +1 for the OP).
	 */
	public function postCountFromBoard($board, $threadUID = 0) {
		if ($threadUID) {
			return $this->countBy('thread_uid', $threadUID) + 1;
		} else {
			return $this->countBy('boardUID', $board->getBoardUID());
		}
	}

	/**
	 * Return the total post count, optionally filtered by the given criteria.
	 *
	 * @param array $filters Optional key/value filter criteria.
	 * @return int Post count.
	 */
	public function postCount($filters = []) {
		// count the posts table
		$query = $this->from()->select(sql::count('post_uid'));

		// narrowed by the request filters
		postFilters::rules()->apply($query, $filters);

		return $query->value();
	}

	/**
	 * Table names for the shared post-centric query.
	 *
	 * @return postQueryTables
	 */
	private function postQueryTables(): postQueryTables {
		return new postQueryTables(
			$this->table,
			$this->deletedPostsTable,
			$this->fileTable,
			$this->threadTable,
			$this->soudaneTable,
			$this->noteTable,
			$this->accountTable,
			$this->countryFlagTable,
			$this->displayIpTable,
			$this->reportTable,
		);
	}

	/**
	 * The full post query (alias p): attachments, votes, notes, deletion and optional columns.
	 *
	 * @param bool $viewDeleted Whether deleted posts are returned too.
	 * @return queryBuilder
	 */
	private function fullPostQuery(bool $viewDeleted): queryBuilder {
		return basePostQuery::postCentric($this->selectWithoutTable(), $this->postQueryTables(), $viewDeleted);
	}

	/**
	 * Run a full post query and fold its attachment rows into posts.
	 *
	 * @param queryBuilder $query Query from fullPostQuery().
	 * @return array|false Merged posts, or false when there are none.
	 */
	private function fetchMergedPosts(queryBuilder $query): array|false {
		return mergeMultiplePostRows($query->get());
	}

	/**
	 * Fetch a filtered, paginated list of posts with merged attachment rows.
	 *
	 * @param int    $amount         Number of posts to return.
	 * @param int    $offset         Pagination offset.
	 * @param array  $filters        Optional filter criteria array.
	 * @param bool   $includeDeleted Whether to include soft-deleted posts.
	 * @param string $order          Column to order by (validated against allowed list).
	 * @return array|false Array of merged post data arrays, or false/empty if none.
	 */
	public function getFilteredPosts(int $amount, int $offset = 0, array $filters = [], bool $includeDeleted = false, string $order = 'post_uid'): false|array {
		if(!$this->isValidOrderField($order)) return [];

		// Retrieve just the post_uids for this page with a lightweight query.
		// This avoids materialising the full soudane aggregate and all other JOINs across
		// the entire posts table before LIMIT is applied.
		$postUids = $this->getFilteredPostUids($amount, $offset, $filters, $includeDeleted, $order);

		if (empty($postUids)) {
			return [];
		}

		// Fetch the full join data for only those post_uids.
		$query = $this->fullPostQuery($includeDeleted)
			->whereIn('p.post_uid', $postUids)
			->orderBy("p.{$order}", 'DESC');

		$posts = $this->fetchMergedPosts($query);

		return $posts ?? [];
	}

	/**
	 * Return the post_uid values for a paginated, filtered list of posts.
	 *
	 * Uses a simple single-table query so the database can apply the boardUID index
	 * and ORDER BY post_uid LIMIT efficiently, without materialising any of the
	 * expensive JOINs (soudane aggregate, notes, files, etc.) from the full post query.
	 *
	 * @param int    $amount         Number of post_uids to return.
	 * @param int    $offset         Pagination offset.
	 * @param array  $filters        Filter criteria (same format as getFilteredPosts).
	 * @param bool   $includeDeleted When false, soft-deleted posts are excluded.
	 * @param string $order          Column to order by (already validated by caller).
	 * @return array Flat array of post_uid integers.
	 */
	private function getFilteredPostUids(int $amount, int $offset, array $filters, bool $includeDeleted, string $order): array {
		$query = $this->from($this->table, 'p')->select('p.post_uid');

		// Exclude posts with an open post-level deletion, matching the full post query.
		if (!$includeDeleted) {
			postVisibility::whereVisible($query, $query, $this->deletedPostsTable, 'p.post_uid');
		}

		// request filters, then one page in the requested order
		postFilters::rules()->apply($query, $filters);

		return $query
			->orderBy("p.{$order}", 'DESC')
			->limit($amount, $offset)
			->pluck();
	}

	/**
	 * Fetch posts belonging to the specified boards and threads, with merged attachment rows.
	 *
	 * @param array<int, array<int>>  $boardThreadMap Map of boardUID => array of thread/post UIDs.
	 * @return array Array of merged post data arrays.
	 */
	public function fetchPostsFromBoardsAndThreads(array $boardThreadMap, bool $viewDeleted = false): array {
		// one (board AND (post OR thread)) group per board with ids
		$conditions = $this->boardThreadConditions($boardThreadMap);

		// nothing to look up
		if ($conditions->isEmpty()) {
			return array();
		}

		// any of the board groups
		$posts = $this->fetchMergedPosts($this->fullPostQuery($viewDeleted)->whereExpr($conditions));

		// no match comes back as false, never a list
		return $posts ?: [];
	}

	/**
	 * OR of one board group per board that lists thread/post UIDs.
	 *
	 * @param array<int, array<int>> $boardThreadMap Map of boardUID => array of thread/post UIDs.
	 * @return conditionGroup Empty when no board lists any.
	 */
	private function boardThreadConditions(array $boardThreadMap): conditionGroup {
		$conditions = new conditionGroup();

		// a board without ids adds nothing
		foreach ($boardThreadMap as $boardUID => $threadIDs) {
			if (!empty($threadIDs)) {
				$conditions->orWhereExpr($this->boardThreadCondition($boardUID, $threadIDs));
			}
		}

		return $conditions;
	}

	/**
	 * p.boardUID = ? AND (p.post_uid IN (...) OR p.thread_uid IN (...)).
	 *
	 * @param int|string $boardUID Board UID.
	 * @param array $threadIDs Thread or post UIDs on that board.
	 * @return conditionGroup
	 */
	private function boardThreadCondition(int|string $boardUID, array $threadIDs): conditionGroup {
		// the ids match either the post itself or its thread
		$either = (new conditionGroup())
			->whereIn('p.post_uid', $threadIDs)
			->orWhereIn('p.thread_uid', $threadIDs);

		return (new conditionGroup())
			->where('p.boardUID', $boardUID)
			->whereExpr($either);
	}

	/**
	 * Fetch a single post by its UID, with merged attachment rows.
	 *
	 * @param int  $post_uid     Post UID.
	 * @param bool $viewDeleted  Include deletion metadata in the query.
	 * @return Post|false Merged post object, or false if not found.
	 */
	public function getPostByUid(int $post_uid, bool $viewDeleted = false): Post|false {
		// the full post query, by post uid
		$query = $this->fullPostQuery($viewDeleted)->where('p.post_uid', $post_uid);

		// fetch all rows (one per attachment) and merge them into the post
		$post = $this->fetchMergedPosts($query);

		// return row
		// make sure to return the first
		return $post[0] ?? false;
	}

	/**
	 * Fetch a single visible post by UID with attachments, skipping soudane/notes JOINs.
	 * A post with an open deletion is not found.
	 *
	 * @param int $post_uid Post UID.
	 * @return Post|false Merged post object, or false if not found or deleted.
	 */
	public function getCorePostByUid(int $post_uid): Post|false {
		// the post with its thread's OP number, one row per attachment
		$query = $this->from($this->table, 'p')
			->select('p.*', 't.post_op_number')
			->join($this->threadTable, 't', 'p.thread_uid', '=', 't.thread_uid')
			->leftJoin($this->fileTable, 'f', 'f.post_uid', '=', 'p.post_uid')
			->where('p.post_uid', $post_uid);

		// a deleted post is not served
		postVisibility::whereVisible($query, $query, $this->deletedPostsTable, 'p.post_uid');

		// attachment columns under their attachment_ aliases
		$this->selectAttachmentColumns($query);

		// fold the attachment rows into one post
		$post = mergeMultiplePostRows($query->get());

		return $post[0] ?? false;
	}

	/**
	 * Attachment columns of the file table (alias f) and the alias each is read under.
	 */
	private const ATTACHMENT_COLUMNS = [
		'f.id' => 'attachment_id',
		'f.file_name' => 'attachment_file_name',
		'f.stored_filename' => 'attachment_stored_filename',
		'f.file_ext' => 'attachment_file_ext',
		'f.file_md5' => 'attachment_file_md5',
		'f.file_size' => 'attachment_file_size',
		'f.file_width' => 'attachment_file_width',
		'f.file_height' => 'attachment_file_height',
		'f.thumb_file_width' => 'attachment_thumb_width',
		'f.thumb_file_height' => 'attachment_thumb_height',
		'f.mime_type' => 'attachment_mime_type',
		'f.is_hidden' => 'attachment_is_hidden',
		'f.is_animated' => 'attachment_is_animated',
		'f.is_spoilered' => 'attachment_is_spoilered',
		'f.is_deleted' => 'attachment_is_deleted',
		'f.timestamp_added' => 'attachment_timestamp_added',
	];

	/**
	 * Add the attachment columns to a query that joins the file table as f.
	 *
	 * @param queryBuilder $query Query to extend.
	 * @return void
	 */
	private function selectAttachmentColumns(queryBuilder $query): void {
		$columns = self::ATTACHMENT_COLUMNS;

		// each column under its attachment_ alias
		foreach ($columns as $column => $alias) {
			$query->selectAs($column, $alias);
		}
	}

	/**
	 * Resolve a post number (no) from a post UID.
	 *
	 * @param mixed $post_uid Post UID.
	 * @return mixed Post number (no), or null if not found.
	 */
	public function resolvePostNumberFromUID($post_uid) {
		return $this->pluck('no', 'post_uid', strval($post_uid));
	}
	
	/**
	 * Resolve multiple post UIDs from their post numbers (no) within a specific board.
	 *
	 * @param mixed $board       Board object with getBoardUid().
	 * @param array $postNumbers Array of post numbers to resolve.
	 * @return array Map of post_number => post_uid.
	 */
	public function resolvePostUidsFromArray($board, array $postNumbers): array {
		if (empty($postNumbers)) {
			return [];
		}

		$board_uid = $board->getBoardUid();
	
		// Sanitize and deduplicate post numbers
		$sanitizedNumbers = array_values(array_unique(array_map('intval', $postNumbers)));

		// those numbers on this board
		$rows = $this->from()
			->select('no', 'post_uid')
			->whereIn('no', $sanitizedNumbers)
			->where('boardUID', $board_uid)
			->get();

		// Map post_number (no) => post_uid
		$resolved = [];
		foreach ($rows as $row) {
			$resolved[(int)$row['no']] = (int)$row['post_uid'];
		}
	
		return $resolved;
	}

	/**
	 * Resolve a single post UID from a post number within a specific board.
	 *
	 * @param mixed $board      Board object with getBoardUID().
	 * @param mixed $postNumber Post number (no) to look up.
	 * @return mixed Post UID, or null if not found.
	 */
	public function resolvePostUidFromPostNumber($board, $postNumber) {
		// the uid of that number on this board
		return $this->from()
			->select('post_uid')
			->where('no', strval($postNumber))
			->where('boardUID', $board->getBoardUID())
			->value();
	}

	/**
	 * Update the status column for the given post.
	 *
	 * @param mixed $post_uid  Post UID.
	 * @param mixed $newStatus New status value.
	 * @return true Always returns true.
	 */
	public function setPostStatus($post_uid, $newStatus) {
		$this->updateWhere(['status' => $newStatus], 'post_uid', strval($post_uid));
		return true;
	}

	/**
	 * Update the status column of many posts at once.
	 *
	 * Every post carries its own flag string, so the new values ride in a CASE rather than as one
	 * assignment — a selection of any size costs a statement per chunk instead of one per post.
	 *
	 * @param array<int, string> $statusesByUid post UID => new status value.
	 * @return void
	 */
	public function setPostStatuses(array $statusesByUid): void {
		if (!$statusesByUid) {
			return;
		}

		$chunks = array_chunk($statusesByUid, 200, true);

		// one statement per chunk
		foreach ($chunks as $chunk) {
			$this->from()
				->whereIn('post_uid', array_keys($chunk))
				->update(['status' => $this->statusCase($chunk)]);
		}
	}

	/**
	 * CASE picking each post's new status by its uid.
	 *
	 * @param array<int, string> $statusesByUid post UID => new status value.
	 * @return caseExpr
	 */
	private function statusCase(array $statusesByUid): caseExpr {
		$case = sql::case();

		// one branch per post
		foreach ($statusesByUid as $postUid => $status) {
			$case->when(sql::op('post_uid', '=', sql::value($postUid)), sql::value($status));
		}

		return $case;
	}

	/**
	 * Update arbitrary columns for the given post UID.
	 *
	 * @param mixed $post_uid   Post UID.
	 * @param array $newValues  Associative array of column => new value pairs.
	 * @return void
	 */
	public function updatePost($post_uid, $newValues) {
		$this->updateWhere($newValues, 'post_uid', strval($post_uid));
	}

	/**
	 * Insert a new post row using the given parameter array.
	 *
	 * @param array $params Named parameter array matching the posts table columns.
	 * @return int The post_uid the row was given.
	 */
	public function insertPost(array $params): int {
		// insert returns the new post_uid
		return (int)$this->from()->insert($this->postRowFromParams($params));
	}

	/**
	 * Columns a post insert writes, in the order postRegistData::toParams() emits them.
	 */
	private const INSERT_COLUMNS = [
		'no', 'poster_hash', 'boardUID', 'thread_uid', 'post_position', 'is_op',
		'root', 'category', 'tag', 'pwd', 'now', 'name', 'tripcode', 'secure_tripcode',
		'capcode', 'email', 'sub', 'com', 'host', 'visitor_token_hash', 'status', 'text_format'
	];

	/**
	 * Turn a parameter array keyed ':column' or 'column' into an insert row.
	 *
	 * @param array $params Parameter array.
	 * @return array<string, mixed> column => value
	 */
	private function postRowFromParams(array $params): array {
		$columns = self::INSERT_COLUMNS;
		$row = [];

		// each column from its ':column' key, falling back to the bare name
		foreach ($columns as $column) {
			$row[$column] = array_key_exists(":{$column}", $params) ? $params[":{$column}"] : $params[$column];
		}

		return $row;
	}

	/**
	 * Return the highest post_position value in the given thread.
	 *
	 * @param string $threadUID Thread UID.
	 * @return int|null Maximum position, or null if the thread has no posts.
	 */
	public function getMaxPostPosition(string $threadUID): ?int {
		// highest position in the thread
		return $this->from()
			->select(sql::max('post_position'))
			->where('thread_uid', $threadUID)
			->value();
	}

	/**
	 * Return the email and status columns of the OP post for the given thread.
	 *
	 * @param string $threadUID Thread UID.
	 * @return array|false Associative row with 'email' and 'status', or false if not found.
	 */
	public function getOpPostEmailAndStatus(string $threadUID): array|false {
		// the OP's uid, read off the thread row
		$opPostUid = $this->from($this->threadTable)
			->select('post_op_post_uid')
			->where('thread_uid', $threadUID);

		// that post's email and status
		return $this->from()
			->select('email', 'status')
			->where('post_uid', $opPostUid)
			->limit(1)
			->first();
	}

	/**
	 * Fetch multiple posts by their UIDs, with merged attachment rows.
	 *
	 * @param int[] $postUIDsList Array of post UIDs.
	 * @param bool  $viewDeleted  Whether deleted posts are returned too.
	 * @return array|false Array of merged post data arrays, or false if not found.
	 */
	public function getPostsByUids(array $postUIDsList, bool $viewDeleted = false): array|false {
		// the full post query for those uids
		$query = $this->fullPostQuery($viewDeleted)->whereIn('p.post_uid', $postUIDsList);

		// fetch and merge the attachment rows
		return $this->fetchMergedPosts($query);
	}

	/**
	 * Return the distinct thread_uid for the given post UIDs (only the first match).
	 *
	 * @param int[] $postUIDsList Array of post UIDs.
	 * @return string|null Thread UID, or null if none found.
	 */
	public function getThreadUIDsByPostUIDs(array $postUIDsList): ?string {
		// first distinct thread of those posts
		return $this->from()
			->distinct()
			->select('thread_uid')
			->whereIn('post_uid', $postUIDsList)
			->value();
	}

	/**
	 * Permanently delete posts for the given post UIDs.
	 *
	 * @param int[] $postUIDsList Array of post UIDs to delete.
	 * @return void
	 */
	public function deletePostsByUIDs(array $postUIDsList): void {
		$this->deleteWhereIn('post_uid', $postUIDsList);
	}
	
	/**
	 * Fetch all posts belonging to the given thread UIDs, with merged attachment rows.
	 *
	 * @param string[] $threadUids     Array of thread UIDs.
	 * @param bool     $includeDeleted Whether to include soft-deleted posts.
	 * @return array|false Array of merged post data arrays, or false if none found.
	 */
	public function getPostsByThreadUIDs(array $threadUids, bool $includeDeleted = false): array|false {	
		// the full post query for those threads
		$query = $this->fullPostQuery($includeDeleted)->whereIn('p.thread_uid', $threadUids);

		// fetch and merge the attachment rows
		return $this->fetchMergedPosts($query);
	}

	/**
	 * Fetch the minimal per-post state the deletion cascade needs for whole threads: identity,
	 * OP-ness and the post's current open deletion row.
	 *
	 * Deliberately not built on basePostQuery::postCentric(). The cascade only ever reads post_uid, is_op,
	 * open_flag and by_proxy, while the base query also carries attachments, staff notes, account
	 * names, three vote aggregates and a correlated objective_position COUNT(*) — and that last one
	 * costs O(replies^2) index probes, so deleting a thread got dramatically slower the longer the
	 * thread was.
	 *
	 * @param string[] $threadUids Thread UIDs.
	 * @return Post[] One Post per currently visible post in those threads.
	 */
	public function getThreadPostsForDeletion(array $threadUids): array {
		$threadUids = array_values(array_unique($threadUids));

		// nothing to fetch
		if (empty($threadUids)) {
			return [];
		}

		// each post with its open deletion rows
		$query = $this->from($this->table, 'p')
			->select('p.post_uid', 'p.thread_uid', 'p.is_op', 'dp.open_flag', 'dp.by_proxy')
			->leftJoin($this->deletedPostsTable, 'dp', $this->openDeletionRowsOn(...))
			->whereIn('p.thread_uid', $threadUids);

		// Visible posts only, matching the full post query's $viewDeleted = false filter: a post that
		// already has an open post-level deletion is gone and must not be flagged again. Every open
		// row that survives that filter is therefore attachment-level, which is exactly what
		// open_flag/by_proxy reported here before.
		postVisibility::whereVisible($query, $query, $this->deletedPostsTable, 'p.post_uid');

		$rows = $query->get();

		if (!$rows) {
			return [];
		}

		// a post with several deleted attachments has one row per attachment-level deletion;
		// first row wins, as it did under mergeMultiplePostRows()
		$posts = [];

		foreach ($rows as $row) {
			$posts[$row['post_uid']] ??= new Post($row);
		}

		return array_values($posts);
	}

	/**
	 * ON for the open deletion rows of post p: dp.post_uid = p.post_uid AND dp.open_flag = 1.
	 *
	 * @param conditionGroup $on Join condition.
	 * @return void
	 */
	private function openDeletionRowsOn(conditionGroup $on): void {
		$on->whereColumn('dp.post_uid', '=', 'p.post_uid')->where('dp.open_flag', 1);
	}

	/**
	 * Return a flat array of all post UIDs belonging to the given thread.
	 *
	 * @param string $threadUid Thread UID.
	 * @return bool|array Flat array of post UIDs, or false if none found.
	 */
	public function getPostUidsFromThread(string $threadUid): bool|array {
		return $this->pluckAll('post_uid', 'thread_uid', $threadUid);
	}

	/**
	 * Fetch the OP (opening post) for the given thread, with merged attachment rows.
	 *
	 * @param string $threadUid Thread UID.
	 * @param bool   $includeDeleted Whether to include soft-deleted posts.
	 * @return bool|Post Merged post data array, or false if not found.
	 */
	public function getOpeningPostFromThread(string $threadUid, bool $includeDeleted = false): bool|Post {
		// the OP's uid, read off the thread row
		$opPostUid = $this->from($this->threadTable)
			->select('post_op_post_uid')
			->where('thread_uid', $threadUid);

		// the full post query for that post
		$query = $this->fullPostQuery($includeDeleted)->where('p.post_uid', $opPostUid);

		// merge data
		return $this->fetchMergedPosts($query)[0] ?? false;
	}

	/**
	 * Return distinct (thread_uid, boardUID) pairs for the given post UIDs.
	 *
	 * @param int[] $postUIDsList Array of post UIDs.
	 * @return array|false Array of rows with 'thread_uid' and 'boardUID', or false if none found.
	 */
	/**
	 * The threads these posts are drawn in, each row carrying the board's storage directory name so
	 * the caller needs no board object. Quoting a post does not change its markup: backlinks are
	 * drawn client-side, so a quoted thread is not included.
	 *
	 * @param int[] $postUids
	 * @return array<array{thread_uid: string, boardUID: int, storage_directory_name: string}>
	 */
	public function getThreadsTouchedByPosts(array $postUids): array {
		$postUids = array_values(array_filter(array_map('intval', $postUids)));
		if ($postUids === [] || $this->boardTable === '') {
			return [];
		}
		// each thread with its board's storage directory
		$rows = $this->from($this->table, 'p')
			->distinct()
			->select('p.thread_uid', 'p.boardUID', 'b.storage_directory_name')
			->join($this->boardTable, 'b', 'b.board_uid', '=', 'p.boardUID')
			->whereIn('p.post_uid', $postUids)
			->get();

		return array_map($this->touchedThreadRow(...), $rows);
	}

	/**
	 * Cast a touched-thread row to its declared types.
	 *
	 * @param array $row Row from getThreadsTouchedByPosts().
	 * @return array{thread_uid: string, boardUID: int, storage_directory_name: string}
	 */
	private function touchedThreadRow(array $row): array {
		return [
			'thread_uid' => (string)$row['thread_uid'],
			'boardUID' => (int)$row['boardUID'],
			'storage_directory_name' => (string)$row['storage_directory_name'],
		];
	}

	public function getUniquePairFromPostUids(array $postUIDsList): array|false {
		// distinct thread and board pairs of those posts
		return $this->from()
			->distinct()
			->select('thread_uid', 'boardUID')
			->whereIn('post_uid', $postUIDsList)
			->get();
	}


	/**
	 * Insert posts in batch (DTO params) and return assigned post_uids.
	 *
	 * @param array $posts Array of param arrays from postRegistData::toParams()
	 * @return array post_uids in same order
	 */
	public function insertPostsBatch(array $posts): array {
		if (empty($posts)) return [];

		// toParams() emits the columns in INSERT_COLUMNS order, so position decides the column
		$rows = array_map($this->postRowFromPositions(...), array_values($posts));

		// one multi-row insert
		$this->from()->insertMany($rows);

		// Get the first inserted ID and generate the range of post_uids
		$firstId = $this->lastInsertId();
		return range($firstId, $firstId + count($posts) - 1);
	}



	/**
	 * Key a positional post parameter array by INSERT_COLUMNS.
	 *
	 * @param array $post Param array from postRegistData::toParams().
	 * @return array<string, mixed> column => value
	 */
	private function postRowFromPositions(array $post): array {
		return array_combine(self::INSERT_COLUMNS, array_values($post));
	}

	/**
	 * Fetch post UIDs that have the exact same comment content within a given time window.
	 *
	 * This is primarily used for spam detection by identifying repeated posts
	 * made in a short period of time.
	 *
	 * - Matches posts by exact comment equality
	 * - Restricts results to posts newer than the given time window (in seconds)
	 * - Optionally excludes a known default comment if provided
	 *
	 * @param string      $comment        The comment content to match against existing posts
	 * @param string|null $defaultComment A default/boilerplate comment to exclude, or null to disable exclusion
	 * @param int         $timeWindow     Time window in seconds to look back from now
	 *
	 * @return array|null Returns an array of matching post UIDs, or null if none are found
	 */
	public function getRepeatedPosts(string $comment, ?string $defaultComment, int $timeWindow, ?string $host = null): ?array {
		// posts with the same comment within the time window
		$query = $this->repeatedCommentQuery($comment, $defaultComment, $timeWindow, $host);

		// Normalize empty result sets to null for easier upstream handling
		return $query->pluck() ?: null;
	}

	/**
	 * Post uids with this exact comment made within the time window.
	 *
	 * @param string      $comment        Comment to match.
	 * @param string|null $defaultComment Boilerplate comment to exclude, or null.
	 * @param int         $timeWindow     Seconds to look back from now.
	 * @param string|null $host           Only posts from this host, or null for any.
	 * @return queryBuilder
	 */
	private function repeatedCommentQuery(string $comment, ?string $defaultComment, int $timeWindow, ?string $host): queryBuilder {
		// same comment, recent enough
		$windowStart = sql::op(sql::fn('UTC_TIMESTAMP'), '-', sql::interval($timeWindow, 'SECOND'));
		$query = $this->from()
			->select('post_uid')
			->where('com', $comment)
			->where('root', '>=', $windowStart);

		// If a default comment is provided, explicitly exclude it
		// This allows callers to skip spam checks for known boilerplate content
		if ($defaultComment !== null) {
			$query->where('com', '!=', $defaultComment);
		}

		// only this poster
		if ($host !== null) {
			$query->where('host', $host);
		}

		return $query;
	}

	/**
	 * Return OP posts within the given time window that have the same comment.
	 *
	 * @param string      $comment        The comment content to match against existing OP posts
	 * @param string|null $defaultComment A default/boilerplate comment to exclude, or null to disable exclusion
	 * @param int         $timeWindow     Time window in seconds to look back from now
	 *
	 * @return array|null Returns an array of matching post UIDs, or null if none are found
	 */
	public function getRepeatedOpPosts(string $comment, ?string $defaultComment, int $timeWindow, ?string $host = null): ?array {
		// repeated comments, opening posts only
		$query = $this->repeatedCommentQuery($comment, $defaultComment, $timeWindow, $host)
			->where('is_op', 1);

		return $query->pluck() ?: null;
	}

	/**
	 * Return the distinct board UIDs for the given post UIDs.
	 *
	 * @param int[] $postUids Array of post UIDs.
	 * @return array|false Flat array of board UIDs, or false if none found.
	 */
	public function getBoardUidsFromPostUids(array $postUids): false|array {
		return $this->pluckWhereIn('boardUID', 'post_uid', $postUids) ?: false;
	}

	/**
	 * Return the host (IP/hostname) for the given post UID.
	 *
	 * @param int $postUid Post UID.
	 * @return string|null Host string, or null if not found.
	 */
	public function resolveHostFromPostUid(int $postUid): ?string {
		return $this->pluck('host', 'post_uid', $postUid);
	}

	/**
	 * The thread each of these post numbers sits in, which is what a link to one needs.
	 *
	 * Deleted posts are included: a log line about a post that has since gone still points at
	 * the thread it was in, which is where a moderator is looking for it.
	 *
	 * @param array<int, list<int>> $numbersByBoard Board UID => post numbers on that board.
	 * @return array<int, array<int, int>> Board UID => post number => its thread's OP number.
	 */
	public function findThreadNumbersForPostNumbers(array $numbersByBoard): array {
		// one (board AND numbers) group per board
		$boardConditions = $this->boardNumberConditions($numbersByBoard);

		// nothing to look up
		if ($boardConditions === []) {
			return [];
		}

		// each post with its thread's OP number
		$query = $this->from($this->table, 'p')
			->select('p.boardUID', 'p.no', 't.post_op_number')
			->join($this->threadTable, 't', 'p.thread_uid', '=', 't.thread_uid');

		// any of the board groups
		foreach ($boardConditions as $condition) {
			$query->orWhereExpr($condition);
		}

		return $this->indexThreadNumbers($query->get());
	}

	/**
	 * One "p.boardUID = ? AND p.no IN (...)" group per board with numbers.
	 *
	 * @param array<int, list<int>> $numbersByBoard Board UID => post numbers on that board.
	 * @return conditionGroup[]
	 */
	private function boardNumberConditions(array $numbersByBoard): array {
		$conditions = [];

		foreach ($numbersByBoard as $boardUid => $postNumbers) {
			$postNumbers = array_values(array_unique(array_map('intval', $postNumbers)));

			// a board with no numbers adds nothing
			if ($postNumbers === []) {
				continue;
			}

			// those numbers on that board
			$conditions[] = (new conditionGroup())
				->where('p.boardUID', (int)$boardUid)
				->whereIn('p.no', $postNumbers);
		}

		return $conditions;
	}

	/**
	 * Index thread-number rows as board UID => post number => OP number.
	 *
	 * @param array $rows Rows with boardUID, no and post_op_number.
	 * @return array<int, array<int, int>>
	 */
	private function indexThreadNumbers(array $rows): array {
		$threadNumbers = [];

		// file each row under its board and number
		foreach ($rows as $row) {
			$threadNumbers[(int)$row['boardUID']][(int)$row['no']] = (int)$row['post_op_number'];
		}

		return $threadNumbers;
	}

	/**
	 * Count live posts on the given boards made since two UTC times, in one pass over idx_post_root.
	 *
	 * @param int[]  $boardUids Boards to count.
	 * @param string $hourSince UTC 'Y-m-d H:i:s'; posts at or after it count toward 'hour'.
	 * @param string $daySince  UTC 'Y-m-d H:i:s', earlier than $hourSince; the 'day' window.
	 * @return array{hour: int, day: int}
	 */
	public function countRecentPosts(array $boardUids, string $hourSince, string $daySince): array {
		if ($boardUids === []) {
			return ['hour' => 0, 'day' => 0];
		}

		// live posts of the day window, those of the hour counted inside it
		$row = $this->livePostsOnBoards($boardUids)
			->selectAs($this->countPostedSince($hourSince), 'hour_count')
			->selectAs(sql::count(), 'day_count')
			->where('p.root', '>=', $daySince)
			->first();

		return ['hour' => (int)($row['hour_count'] ?? 0), 'day' => (int)($row['day_count'] ?? 0)];
	}

	/**
	 * Per-board activity for the front page board list, counting live posts only.
	 * A user is a distinct visitor token fingerprint, or the address for a post without one.
	 *
	 * @param int[]  $boardUids  Boards to count.
	 * @param string $hourSince  UTC 'Y-m-d H:i:s' start of the 'hour' window.
	 * @param string $daySince   UTC 'Y-m-d H:i:s' start of the 'day' window.
	 * @param string $usersSince UTC 'Y-m-d H:i:s' start of the 'users' window.
	 * @return array<int, array{hour: int, day: int, users: int, posts: int}> Keyed by board uid; boards without posts are missing.
	 */
	public function boardActivity(array $boardUids, string $hourSince, string $daySince, string $usersSince): array {
		if ($boardUids === []) {
			return [];
		}

		// totals stay on the board index; reading root or host for every row is several times slower
		$totals = $this->boardPostTotals($boardUids);

		// hour, day and user counts of the users window
		$recent = $this->boardRecentActivity($boardUids, $hourSince, $daySince, $usersSince);

		$activity = [];
		foreach ($totals as $row) {
			$activity[(int)$row['boardUID']] = ['hour' => 0, 'day' => 0, 'users' => 0, 'posts' => (int)$row['post_count']];
		}
		foreach ($recent as $row) {
			$uid = (int)$row['boardUID'];
			$activity[$uid] = [
				'hour'  => (int)$row['hour_count'],
				'day'   => (int)$row['day_count'],
				'users' => (int)$row['user_count'],
				'posts' => $activity[$uid]['posts'] ?? 0,
			];
		}

		return $activity;
	}

	/**
	 * Live posts (alias p) on the given boards.
	 *
	 * @param int[] $boardUids Boards.
	 * @return queryBuilder
	 */
	private function livePostsOnBoards(array $boardUids): queryBuilder {
		// posts of those boards
		$query = $this->from($this->table, 'p')->whereIn('p.boardUID', array_map('intval', $boardUids));

		// without an open post-level deletion
		return postVisibility::whereVisible($query, $query, $this->deletedPostsTable, 'p.post_uid');
	}

	/**
	 * COALESCE(SUM(p.root >= ?), 0): posts at or after a time.
	 *
	 * @param string $since UTC 'Y-m-d H:i:s'.
	 * @return funcExpr
	 */
	private function countPostedSince(string $since): funcExpr {
		return sql::coalesce(sql::sum(sql::op('p.root', '>=', sql::value($since))), sql::literalInt(0));
	}

	/**
	 * Live post count per board.
	 *
	 * @param int[] $boardUids Boards.
	 * @return array Rows with boardUID and post_count.
	 */
	private function boardPostTotals(array $boardUids): array {
		return $this->livePostsOnBoards($boardUids)
			->select('p.boardUID')
			->selectAs(sql::count(), 'post_count')
			->groupBy('p.boardUID')
			->get();
	}

	/**
	 * Per-board hour, day and distinct-user counts of live posts since $usersSince.
	 *
	 * @param int[]  $boardUids  Boards.
	 * @param string $hourSince  Start of the 'hour' window.
	 * @param string $daySince   Start of the 'day' window.
	 * @param string $usersSince Start of the 'users' window.
	 * @return array Rows with boardUID, hour_count, day_count and user_count.
	 */
	private function boardRecentActivity(array $boardUids, string $hourSince, string $daySince, string $usersSince): array {
		// a user is a token fingerprint, or the address for a post without one
		$user = sql::coalesce(
			sql::fn('CONCAT', sql::value('t:'), 'p.visitor_token_hash'),
			sql::fn('CONCAT', sql::value('i:'), 'p.host'),
		);

		return $this->livePostsOnBoards($boardUids)
			->select('p.boardUID')
			->selectAs($this->countPostedSince($hourSince), 'hour_count')
			->selectAs($this->countPostedSince($daySince), 'day_count')
			->selectAs(sql::countDistinct($user), 'user_count')
			->where('p.root', '>=', $usersSince)
			->groupBy('p.boardUID')
			->get();
	}
}