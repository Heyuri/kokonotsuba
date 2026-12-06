<?php

namespace Kokonotsuba\post\deletion;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\OrderFieldWhitelistTrait;
use Kokonotsuba\database\query\basePostQuery;
use Kokonotsuba\database\query\conditionGroup;
use Kokonotsuba\database\query\postQueryTables;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;
use Kokonotsuba\database\query\sqlExpr;

use function Kokonotsuba\libraries\mergeDeletedPostRows;
use function Kokonotsuba\libraries\mergeMultiplePostRows;
use Kokonotsuba\database\filter\deletedPostFilters;

/** Repository for tracking soft-deleted and purged post records, with paged retrieval and restoration support. */
class deletedPostsRepository extends baseRepository {
	use OrderFieldWhitelistTrait;

	/** Maximum post uids per multi-row statement, so a huge thread cascade stays well under the
	 *  server's prepared-statement placeholder limit. */
	private const BATCH_ROW_LIMIT = 1000;

	private array $allowedOrderFields;

	public function __construct(
		databaseConnection $databaseConnection,
		string $deletedPostsTable,
		private readonly string $postTable,
		private readonly string $accountTable,
		private readonly string $fileTable,
		private readonly string $threadTable,
		private readonly string $soudaneTable,
		private readonly string $noteTable,
		private readonly string $boardTable = '',
	) {
		parent::__construct($databaseConnection, $deletedPostsTable);
		self::validateTableNames($postTable, $accountTable, $fileTable, $threadTable, $soudaneTable, $noteTable);
		$this->allowedOrderFields = [
			'id',
			'post_uid',
			'deleted_at',
			'restored_at'
		];
	}

	/**
	 * Delete all deletion records associated with the given account ID.
	 *
	 * @param int $accountId Account ID.
	 * @return void
	 */
	public function purgeDeletedPostsByAccountId(int $accountId): void {
		$this->deleteWhere('deleted_by', $accountId);
	}

	/**
	 * Return all post UIDs from records deleted by the given account ID.
	 *
	 * @param int $accountId Account ID.
	 * @return array|false Flat array of post UIDs, or false if none found.
	 */
	public function getAllPostUidsFromAccountId(int $accountId): array|false {
		return $this->pluckAll('post_uid', 'deleted_by', $accountId) ?: false;
	}

	/**
	 * Mark a specific deletion record as restored by the given account.
	 *
	 * @param int $deletedPostId Deletion record ID to restore.
	 * @param int $accountId     Account ID performing the restore.
	 * @return void
	 */
	public function restorePostData(int $deletedPostId, int $accountId): void {
		// mark the deletion record as restored
		$this->from()
			->where('id', $deletedPostId)
			->update($this->restoreAssignments($accountId, ''));
	}

	/**
	 * Mark all open file-only deletion entries for the given post UID as restored.
	 *
	 * @param int $postUid    Post UID.
	 * @param int $accountId  Account performing the restore.
	 * @return void
	 */
	public function restoreFileOnlyEntriesByPostUid(int $postUid, int $accountId): void {
		// mark open file-only entries as restored
		$this->from()
			->where('post_uid', $postUid)
			->where('file_only', 1)
			->where('open_flag', 1)
			->update($this->restoreAssignments($accountId, ''));
	}

	/**
	 * Restore all deletion entries for posts in the given thread (proxy-deleted replies and OP).
	 *
	 * @param string $threadUid Thread UID.
	 * @param int    $accountId Account performing the restore.
	 * @return void
	 */
	public function restorePostsByThreadUid(string $threadUid, int $accountId): void {
		// proxy-deleted replies and the OP of the thread
		$this->from(null, 'dp')
			->join($this->postTable, 'p', 'p.post_uid', '=', 'dp.post_uid')
			->where('p.thread_uid', $threadUid)
			->whereGroup(fn($group) => $group->where('dp.by_proxy', 1)->orWhere('p.is_op', 1))
			->update($this->restoreAssignments($accountId, 'dp.'));
	}

	/**
	 * SET assignments that mark deletion records as restored.
	 *
	 * @param int    $accountId Account performing the restore.
	 * @param string $prefix    Column prefix ('' or an alias followed by a dot).
	 * @return array<string, mixed> column => value or sqlExpr
	 */
	private function restoreAssignments(int $accountId, string $prefix): array {
		// stamp the restore time and account, and clear the file-only flag
		return [
			$prefix . 'restored_at' => sql::fn('CURRENT_TIMESTAMP'),
			$prefix . 'restored_by' => $accountId,
			$prefix . 'file_only' => 0,
		];
	}

	/**
	 * Permanently delete a post from the posts table via its deletion record ID.
	 * Relies on ON DELETE CASCADE to clean up the deletedPosts row automatically.
	 *
	 * @param int $deletedPostId Deletion record ID.
	 * @return void
	 */
	public function purgeDeletedPostById(int $deletedPostId): void {
		// there's a foreign key with ON DELETE CASCADE on the deleted posts table so we only need to delete the post from the post table and it'll handle the associated row on its own
		$this->purgePostsByDeletionIds([$deletedPostId]);
	}

	/**
	 * Delete the posts behind the given deletion record IDs from the posts table.
	 *
	 * @param int[] $deletedPostIds Deletion record IDs.
	 * @return void
	 */
	private function purgePostsByDeletionIds(array $deletedPostIds): void {
		// post uids behind the deletion records
		$postUids = $this->from()->select('post_uid')->whereIn('id', $deletedPostIds);

		// delete those posts; the cascade removes the deletion rows
		$this->from($this->postTable)
			->whereIn('post_uid', $postUids)
			->delete();
	}

	/**
	 * Fetch fully merged post data arrays for an array of post UIDs.
	 *
	 * @param int[] $postUids Array of post UIDs.
	 * @return array|false Array of merged post data arrays, or false if none found.
	 */
	public function getPostsByIdList(array $postUids): array|false {
		// the posts behind those deletion ids
		$deletedPostUids = $this->from()
			->select('post_uid')
			->whereIn('id', $postUids);

		// full post query, deleted posts included
		$query = basePostQuery::postCentric($this->selectWithoutTable(), $this->postQueryTables(), true)
			->whereIn('p.post_uid', $deletedPostUids);

		// fetch and merge attachment rows
		return mergeMultiplePostRows($query->get());
	}

	/**
	 * Table names for the shared post queries.
	 *
	 * @return postQueryTables
	 */
	private function postQueryTables(): postQueryTables {
		return new postQueryTables(
			$this->postTable,
			$this->table,
			$this->fileTable,
			$this->threadTable,
			$this->soudaneTable,
			$this->noteTable,
			$this->accountTable,
		);
	}

	/**
	 * Deletion-centric query (alias dp): each deletion row with its post, attachment, accounts and notes.
	 *
	 * @return queryBuilder
	 */
	private function deletionRowQuery(): queryBuilder {
		return basePostQuery::deletionCentric($this->selectWithoutTable(), $this->postQueryTables());
	}

	/**
	 * Run a deletion-centric query and return its first merged deletion entry.
	 *
	 * @param queryBuilder $query Query from deletionRowQuery().
	 * @return DeletedPost|false
	 */
	private function firstMergedDeletion(queryBuilder $query): DeletedPost|false {
		// one entry per deleted_post_id, notes and attachments folded in
		$deletedPost = mergeDeletedPostRows($query->get());

		return $deletedPost[0] ?? false;
	}

	/**
	 * Retrieve a paginated list of deleted posts. Pagination is done by post_uid
	 * (logical posts), not by individual deleted_posts rows. For each post_uid on
	 * the page, we load all related deleted_posts rows (post-level + attachment-level)
	 * and then merge them.
	 *
	 * @param int      $amount       Number of top-level posts to return.
	 * @param int      $offset       Pagination offset.
	 * @param string   $orderBy      Column to order by (validated).
	 * @param string   $direction    ASC/DESC.
	 * @param bool     $restoredOnly Whether to show restored instead of open.
	 * @param int|null $accountId    Optional filter for deleted_by.
	 *
	 * @return array|false           Merged deleted-post entries or false if none.
	 */
	public function getPagedEntries(
		int $amount,
		int $offset,
		string $orderBy = 'id',
		string $direction = 'DESC',
		bool $restoredOnly = false,
		?int $accountId = null,
		array $filters = []
	): array|false {

		// Validate ordering field
		$orderBy = $this->validateOrderField($orderBy, 'id');

		// Validate direction
		$direction = self::sortDirection($direction);

		// Step 1: get a page of post_uid values representing logical deleted posts
		$postUids = $this->getPagedPostUids(
			$amount,
			$offset,
			$orderBy,
			$direction,
			$this->filteredDeletedPostsQuery($restoredOnly, $accountId, $filters)
		);

		if (!$postUids) {
			return false;
		}

		// Step 2: fetch all deleted_posts rows for those post_uids, under the same filters
		$filteredRows = $this->deletionRowQuery();
		$this->applyListingFilters($filteredRows, $restoredOnly, $accountId, $filters);
		$rows = $this->fetchDeletedPostsForUids($filteredRows, $postUids, $orderBy, $direction);

		// Step 3: merge into proper post entries with attachments + deletion metadata
		$merged = mergeDeletedPostRows($rows);

		return $merged ?: false;
	}

	/**
	 * Retrieve a single "page" of post_uid values. Each post_uid represents one
	 * logical deleted-post entry for the UI. We group deleted_posts rows by post_uid
	 * and order by a chosen field so pagination is stable.
	 *
	 * @param int    $amount       Number of entries to load.
	 * @param int    $offset       Starting offset.
	 * @param string $orderBy      Column name to order by (validated beforehand).
	 * @param string       $direction ASC or DESC.
	 * @param queryBuilder $query     Filtered deleted-posts query from filteredDeletedPostsQuery().
	 *
	 * @return array|false         A flat array of post_uid values, or false if none.
	 */
	private function getPagedPostUids(
		int $amount,
		int $offset,
		string $orderBy,
		string $direction,
		queryBuilder $query
	): array|false {
		// one post_uid per logical deleted entry, one page of them
		$postUids = $query
			->select('dp.post_uid')
			->groupBy('dp.post_uid')
			->orderBy($this->groupedSortExpression($orderBy), $direction)
			->limit($amount, $offset)
			->pluck();

		// Flat list of post_uid values, or false when the page is empty
		return $postUids ?: false;
	}

	/**
	 * Map a validated order field onto its grouped-by-post_uid expression.
	 *
	 * @param string $orderBy Validated order field.
	 * @return sqlExpr Sort expression.
	 */
	private function groupedSortExpression(string $orderBy): sqlExpr {
		// post_uid is the group key itself, every other field takes the newest row
		return match ($orderBy) {
			'post_uid' => sql::col('dp.post_uid'),
			'deleted_at' => sql::max('dp.deleted_at'),
			'restored_at' => sql::max('dp.restored_at'),
			default => sql::max('dp.id'),
		};
	}

	/**
	 * Deleted-posts query (alias dp) with the tables the filters need and the listing filters applied.
	 *
	 * @param bool     $restoredOnly If true, only restored rows; otherwise only open rows.
	 * @param int|null $accountId    Optional filter for dp.deleted_by.
	 * @param array    $filters      deleted_by_type, post_type, ip_address, staff_username.
	 * @return queryBuilder Filtered query.
	 */
	private function filteredDeletedPostsQuery(bool $restoredOnly, ?int $accountId, array $filters): queryBuilder {
		$query = $this->from(null, 'dp');

		// the post and account tables, when a filter reads them
		$this->joinFilterTables($query, $filters);

		// open vs restored, account and request filters
		$this->applyListingFilters($query, $restoredOnly, $accountId, $filters);

		return $query;
	}

	/**
	 * The listing conditions shared by the page query and the row fetch: open vs restored, never
	 * proxy records, the deleting account, and the request filters (on dp, p and da).
	 *
	 * @param conditionGroup $where    Query with dp, and p / da where the filters need them.
	 * @param bool     $restoredOnly If true, only restored rows; otherwise only open rows.
	 * @param int|null $accountId    Optional filter for dp.deleted_by.
	 * @param array    $filters      deleted_by_type, post_type, ip_address, staff_username.
	 * @return void
	 */
	private function applyListingFilters(conditionGroup $where, bool $restoredOnly, ?int $accountId, array $filters): void {
		// open vs restored, never proxy records
		$where->where('dp.open_flag', $restoredOnly ? 0 : 1)
			->where('dp.by_proxy', 0);

		// optionally filter by the deleting account
		if ($accountId !== null) {
			$where->where('dp.deleted_by', $accountId);
		}

		// request filters (deletion source, post type, IP, staff name)
		deletedPostFilters::rules()->apply($where, $filters);
	}

	/**
	 * Join the tables the request filters read.
	 *
	 * @param queryBuilder $query Deleted-posts query (alias dp).
	 * @param array $filters Filter values.
	 * @return void
	 */
	private function joinFilterTables(queryBuilder $query, array $filters): void {
		// the post behind each deletion row
		if (deletedPostFilters::needsPostJoin($filters)) {
			$query->join($this->postTable, 'p', 'p.post_uid', '=', 'dp.post_uid');
		}

		// the deleting account
		if (deletedPostFilters::needsAccountJoin($filters)) {
			$query->join($this->accountTable, 'da', 'dp.deleted_by', '=', 'da.id');
		}
	}

	/**
	 * Given a page of post_uid values, fetch all deleted_posts rows (post-level
	 * and attachment-level) for those posts. Then the caller merges them.
	 *
	 * @param queryBuilder $query     Deletion-centric query with the listing filters applied.
	 * @param array        $postUids  Array of post_uid integers.
	 * @param string       $orderBy   Validated order-by field.
	 * @param string       $direction ASC/DESC.
	 *
	 * @return array               Raw rows for merging.
	 */
	private function fetchDeletedPostsForUids(queryBuilder $query, array $postUids, string $orderBy, string $direction): array {
		// restrict to the selected post_uid list, with a deterministic order of the detailed rows
		return $query
			->whereIn('dp.post_uid', $postUids)
			->orderBy("dp.{$orderBy}", $direction)
			->orderBy('dp.id', $direction)
			->get();
	}

	/**
	 * Fetch a single deleted-posts row by its primary deletion record ID.
	 *
	 * @param int $deletedPostId Deletion record ID.
	 * @return DeletedPost|false Merged deletion row, or false if not found.
	 */
	public function getDeletedPostRowById(int $deletedPostId): DeletedPost|false {
		// the deletion row by id (notes/attachments produce multiple rows per dp entry)
		return $this->firstMergedDeletion($this->deletionRowQuery()->where('dp.id', $deletedPostId));
	}

	/**
	 * Fetch only the core columns needed for purge/restore operations.
	 * Avoids the heavy JOINs to files, soudane, notes, and accounts.
	 *
	 * @param int $deletedPostId Deletion record ID.
	 * @return DeletedPost|false Lightweight DeletedPost, or false if not found.
	 */
	public function getDeletedPostCoreById(int $deletedPostId): DeletedPost|false {
		// deletion row plus the few post columns purge/restore need
		$row = $this->from(null, 'dp')
			->selectAs('dp.id', 'deleted_post_id')
			->select('dp.post_uid', 'dp.by_proxy', 'dp.open_flag', 'dp.file_id')
			->selectAs('dp.file_only', 'file_only_deleted')
			->select('p.is_op', 'p.thread_uid', 'p.no', 'p.boardUID')
			->leftJoin($this->postTable, 'p', 'p.post_uid', '=', 'dp.post_uid')
			->where('dp.id', $deletedPostId)
			->first();

		return $row ? new DeletedPost($row) : false;
	}

	/**
	 * Return the total count of open (non-restored) deletion records.
	 *
	 * @return int Total count.
	 */
	public function getTotalAmountOfDeletedPosts(): int {
		return $this->openRecords()->count();
	}

	/**
	 * Return the count of open deletion records for a specific account.
	 *
	 * @param int $accountId Account ID to filter by.
	 * @return int Total count.
	 */
	public function getTotalAmountOfDeletedPostsByAccountId(int $accountId): int {
		return $this->openRecords()->where('deleted_by', $accountId)->count();
	}

	/**
	 * Open deletion records made directly rather than by proxy.
	 *
	 * @return queryBuilder
	 */
	private function openRecords(): queryBuilder {
		return $this->from()
			->where('open_flag', 1)
			->where('by_proxy', 0);
	}

	/**
	 * Return the total count of deletion records, optionally filtered by account or restoration status.
	 *
	 * @param int|null $accountId    Optional account ID to filter by.
	 * @param bool     $restoredOnly If true, count only restored records; otherwise count only open ones.
	 * @return int Total count.
	 */
	public function getTotalAmount(?int $accountId = null, bool $restoredOnly = false): int {
		// open (1) or restored (0) rows, never proxy records
		$query = $this->from()
			->where('open_flag', $restoredOnly ? 0 : 1)
			->where('by_proxy', 0);

		// if an account id is selected then filter on who deleted it
		if($accountId) {
			$query->where('deleted_by', $accountId);
		}

		// fetch the count value
		return $query->count();
	}

	/**
	 * Return the total count of deletion records with support for advanced filters.
	 *
	 * @param bool     $restoredOnly If true, count only restored records; otherwise count only open ones.
	 * @param int|null $accountId    Optional account ID to filter by.
	 * @param array    $filters      Additional filters (deleted_by_type, post_type, ip_address).
	 * @return int Total count.
	 */
	public function getTotalAmountFiltered(bool $restoredOnly = false, ?int $accountId = null, array $filters = []): int {
		// count distinct post_uids to match pagination grouping
		return (int)$this->filteredDeletedPostsQuery($restoredOnly, $accountId, $filters)
			->selectAs(sql::countDistinct('dp.post_uid'), 'total')
			->value();
	}

	/**
	 * Check whether an open deletion record exists for the given ID under the given account.
	 *
	 * @param int $deletedPostId Deletion record ID.
	 * @param int $accountId     Account ID to match against deleted_by.
	 * @return bool True if the record exists and belongs to the account.
	 */
	public function deletedPostExistsByAccountId(int $deletedPostId, int $accountId): bool {
		// whether the account owns this deletion record
		return $this->from()
			->where('id', $deletedPostId)
			->where('deleted_by', $accountId)
			->exists();
	}

	/**
	 * Return which of the given deletion records belong to the account.
	 *
	 * One query for a whole selection, so authorising a mass restore does not cost a round trip
	 * per post.
	 *
	 * @param int[] $deletedPostIds Deletion record IDs.
	 * @param int   $accountId      Account ID to match against deleted_by.
	 * @return int[] The subset of IDs the account deleted.
	 */
	public function filterDeletedPostIdsByAccountId(array $deletedPostIds, int $accountId): array {
		if (!$deletedPostIds) {
			return [];
		}

		$owned = [];

		// batched to stay under the placeholder limit
		$chunks = array_chunk(array_values($deletedPostIds), self::BATCH_ROW_LIMIT);
		foreach ($chunks as $chunk) {
			$ids = $this->from()->select('id')->whereIn('id', $chunk)->where('deleted_by', $accountId)->pluck();
			array_push($owned, ...array_map('intval', $ids));
		}

		return $owned;
	}

	/**
	 * Permanently delete posts (and their deletion records) for the given list of deletion record IDs.
	 *
	 * @param int[] $deletedPostsList Array of deletion record IDs.
	 * @return void
	 */
	public function purgeDeletedPostsFromList(array $deletedPostsList): void {
		// purge the posts behind these deletion records
		$this->purgePostsByDeletionIds($deletedPostsList);
	}

	/**
	 * Insert a new deletion record for a post.
	 *
	 * @param int      $postUid    Post UID being deleted.
	 * @param int|null $deletedBy  Account ID performing the deletion, or null if anonymous.
	 * @param bool     $fileOnly   True if only an attachment is deleted (post remains).
	 * @param bool     $byProxy    True if this record was created because the thread OP was deleted.
	 * @param int|null $fileId     File ID for file-only deletion entries.
	 * @param int|null $restoredBy Account ID that restored the entry (for pre-restored records).
	 * @return void
	 */
	public function insertDeletedPostEntry(
		int $postUid, 
		?int $deletedBy, 
		bool $fileOnly, 
		bool $byProxy,
		?int $fileId = null,
		?int $restoredBy = null, 
	): void {
		$this->insert([
			'post_uid'    => $postUid,
			'deleted_by'  => $deletedBy,
			'file_only'   => (int)$fileOnly,
			'by_proxy'    => (int)$byProxy,
			'restored_by' => $restoredBy,
			'file_id'     => $fileId,
		]);
	}

	/**
	 * Insert deletion records for multiple posts, batched into multi-row inserts.
	 * All rows share the same deleted_by / file_only / by_proxy values.
	 *
	 * @param int[]    $postUids  Post UIDs being deleted.
	 * @param int|null $deletedBy Account ID performing the deletion, or null if anonymous.
	 * @param bool     $fileOnly  True if only attachments are deleted (posts remain).
	 * @param bool     $byProxy   True if these records were created because the thread OP was deleted.
	 * @return void
	 */
	public function insertDeletedPostEntries(array $postUids, ?int $deletedBy, bool $fileOnly, bool $byProxy): void {
		// nothing to insert
		if(empty($postUids)) {
			return;
		}

		// deleting a several-thousand-reply thread would otherwise build one statement with four
		// placeholders per reply, which runs into the server's prepared-statement parameter limit
		$chunks = array_chunk($postUids, self::BATCH_ROW_LIMIT);
		foreach($chunks as $chunk) {
			// insert this batch of deletion records in one statement
			$this->from()->insertMany($this->deletionRowsFor($chunk, $deletedBy, $fileOnly, $byProxy));
		}
	}

	/**
	 * Build one deletion row per post UID, all sharing the same metadata.
	 *
	 * @param int[]    $postUids  Post UIDs.
	 * @param int|null $deletedBy Deleting account, or null.
	 * @param bool     $fileOnly  File-only deletion.
	 * @param bool     $byProxy   Proxy record.
	 * @return array<int, array<string, mixed>> Rows for insertMany().
	 */
	private function deletionRowsFor(array $postUids, ?int $deletedBy, bool $fileOnly, bool $byProxy): array {
		$rows = [];

		// same metadata on every row
		foreach($postUids as $postUid) {
			$rows[] = ['post_uid' => $postUid, 'deleted_by' => $deletedBy, 'file_only' => (int)$fileOnly, 'by_proxy' => (int)$byProxy];
		}

		return $rows;
	}

	/**
	 * Return the board UID for the post referenced by the given deletion record ID.
	 *
	 * @param int $deletedPostId Deletion record ID.
	 * @return int|false Board UID, or false if not found.
	 */
	/**
	 * Return the distinct board UIDs behind the given deletion records.
	 *
	 * @param int[] $deletedPostIds Deletion record IDs.
	 * @return int[] Board UIDs.
	 */
	/**
	 * The threads of the posts behind these deletion records. Rows carry the board's storage
	 * directory name when the board table is known.
	 *
	 * @param int[] $deletedPostIds
	 * @return array<array{thread_uid: string, boardUID: int, storage_directory_name: string}>
	 */
	public function getThreadPairsByDeletedPostIds(array $deletedPostIds): array {
		$pairs = [];

		// batched to stay under the placeholder limit
		$chunks = array_chunk(array_values($deletedPostIds), self::BATCH_ROW_LIMIT);
		foreach ($chunks as $chunk) {
			$rows = $this->threadPairsQuery($chunk)->get();
			foreach ($rows as $row) {
				$pairs[$row['thread_uid'] . ':' . $row['boardUID']] = [
					'thread_uid' => (string)$row['thread_uid'],
					'boardUID' => (int)$row['boardUID'],
					'storage_directory_name' => (string)$row['storage_directory_name'],
				];
			}
		}

		return array_values($pairs);
	}

	/**
	 * Distinct thread/board pairs behind a chunk of deletion records, with the board's storage
	 * directory when the board table is known (empty string otherwise).
	 *
	 * @param int[] $deletedPostIds Deletion record IDs.
	 * @return queryBuilder Query selecting thread_uid, boardUID, storage_directory_name.
	 */
	private function threadPairsQuery(array $deletedPostIds): queryBuilder {
		$hasBoards = $this->boardTable !== '';

		// thread and board of each post behind the records
		$query = $this->from(null, 'dp')
			->distinct()
			->select('p.thread_uid', 'p.boardUID')
			->selectAs($hasBoards ? sql::col('b.storage_directory_name') : sql::value(''), 'storage_directory_name')
			->join($this->postTable, 'p', 'p.post_uid', '=', 'dp.post_uid')
			->whereIn('dp.id', $deletedPostIds);

		// storage directory comes from the board table
		if ($hasBoards) {
			$query->join($this->boardTable, 'b', 'b.board_uid', '=', 'p.boardUID');
		}

		return $query;
	}

	public function getBoardUidsByDeletedPostIds(array $deletedPostIds): array {
		if (!$deletedPostIds) {
			return [];
		}

		$boardUids = [];

		// batched to stay under the placeholder limit
		$chunks = array_chunk(array_values($deletedPostIds), self::BATCH_ROW_LIMIT);
		foreach ($chunks as $chunk) {
			$uids = $this->from(null, 'dp')
				->distinct()
				->select('p.boardUID')
				->join($this->postTable, 'p', 'p.post_uid', '=', 'dp.post_uid')
				->whereIn('dp.id', $chunk)
				->pluck();
			array_push($boardUids, ...array_map('intval', $uids));
		}

		return array_values(array_unique($boardUids));
	}

	public function getBoardUidByDeletedPostId(int $deletedPostId): false|int {
		// boardUID from post table via post_uid in deletedPosts table
		return $this->from(null, 'dp')
			->select('p.boardUID')
			->join($this->postTable, 'p', 'p.post_uid', '=', 'dp.post_uid')
			->where('dp.id', $deletedPostId)
			->value();
	}

	/**
	 * Fetch the most-recent deleted_post ID for the given post UID.
	 *
	 * @param int $postUid Post UID.
	 * @return int|false Deleted post ID, or false if not found.
	 */
	public function getDeletedPostIdByPostUid(int $postUid): int|false {
		// newest post-level record
		$id = $this->from()->select('id')->where('post_uid', $postUid)->whereNull('file_id')->orderBy('id', 'DESC')->limit(1)->value();

		return $id !== false ? (int)$id : false;
	}

	/**
	 * Find the open deletion record the given account owns for a post number on a board.
	 *
	 * Staff who cannot see deleted posts can still see their own deletions, so a thread they took
	 * down has an entry they are entitled to reach even though the thread itself is gone for them.
	 *
	 * A reply that went down with its thread carries only a by-proxy row, which is not viewable on
	 * its own — the OP's record is the one that represents the deletion, so it is matched too. The
	 * post's own record wins when both exist.
	 *
	 * @param int $postNumber Post number (`no`) being accessed.
	 * @param int $boardUid   Board the post number belongs to.
	 * @param int $accountId  Account whose deletions to match against.
	 * @return int|false Deletion record ID, or false if the account owns no such record.
	 */
	public function findOwnOpenDeletionIdForPostNumber(int $postNumber, int $boardUid, int $accountId): int|false {
		// open_key is only set on open, post-level rows, so it filters out restored and file-only
		// entries without a second condition
		$id = $this->from(null, 'dp')
			->select('dp.id')
			->join($this->postTable, 'p', 'p.post_uid', '=', 'dp.post_uid')
			->join($this->postTable, 'target', fn($on) => $on->where('target.no', $postNumber)->where('target.boardUID', $boardUid))
			->where('dp.deleted_by', $accountId)
			->where('dp.by_proxy', 0)
			->whereNotNull('dp.open_key')
			->whereGroup(fn($group) => $this->matchOwnRecordOrThreadOp($group))
			->orderBy($this->ownRecordFirst(), 'ASC')
			->orderBy('dp.id', 'DESC')
			->limit(1)
			->value();

		return $id !== false ? (int)$id : false;
	}

	/**
	 * The post's own record, or the record of the OP of its thread.
	 *
	 * @param conditionGroup $group Group to fill.
	 * @return void
	 */
	private function matchOwnRecordOrThreadOp(conditionGroup $group): void {
		// own record, or the thread's OP record
		$group->whereColumn('dp.open_key', '=', 'target.post_uid')
			->orWhereGroup(fn($op) => $op->where('p.is_op', 1)->whereColumn('p.thread_uid', '=', 'target.thread_uid'));
	}

	/**
	 * Sort key that puts the post's own record before its thread OP's record.
	 *
	 * @return sqlExpr 0 for the own record, 1 otherwise.
	 */
	private function ownRecordFirst(): sqlExpr {
		// own record sorts first
		return sql::case()
			->when(sql::op('dp.open_key', '=', 'target.post_uid'), sql::value(0))
			->else(sql::value(1));
	}

	/**
	 * Fetch the most-recent post-level deleted_post ID for each of the given post UIDs.
	 *
	 * One query for the whole selection, which is what the mass moderation window needs to answer
	 * with a link per deleted post.
	 *
	 * @param int[] $postUids Post UIDs.
	 * @return array<int, int> post UID => deleted post ID, for the UIDs that have an entry.
	 */
	public function getDeletedPostIdsByPostUids(array $postUids): array {
		if (!$postUids) {
			return [];
		}

		$ids = [];

		// batched to stay under the placeholder limit
		$chunks = array_chunk(array_values($postUids), self::BATCH_ROW_LIMIT);
		foreach ($chunks as $chunk) {
			$rows = $this->latestIdPerKeyQuery('post_uid', $chunk)->whereNull('file_id')->getRows();
			$ids = array_replace($ids, $this->intPairs($rows));
		}

		return $ids;
	}

	/**
	 * Fetch the most-recent deleted_post ID for each of the given file IDs.
	 *
	 * The file-level counterpart of getDeletedPostIdsByPostUids: one query for a whole selection
	 * of attachments, so a mass file deletion can answer with a link per file.
	 *
	 * @param int[] $fileIds File row IDs.
	 * @return array<int, int> file ID => deleted post ID, for the IDs that have an entry.
	 */
	public function getDeletedPostIdsByFileIds(array $fileIds): array {
		if (!$fileIds) {
			return [];
		}

		$ids = [];

		// batched to stay under the placeholder limit
		$chunks = array_chunk(array_values($fileIds), self::BATCH_ROW_LIMIT);
		foreach ($chunks as $chunk) {
			$rows = $this->latestIdPerKeyQuery('file_id', $chunk)->getRows();
			$ids = array_replace($ids, $this->intPairs($rows));
		}

		return $ids;
	}

	/**
	 * Newest deletion record id per key value: SELECT key, MAX(id) ... WHERE key IN (...) GROUP BY key.
	 *
	 * @param string $keyColumn Column to group on (post_uid or file_id).
	 * @param int[]  $keys      Key values.
	 * @return queryBuilder Query returning [key, max id] rows.
	 */
	private function latestIdPerKeyQuery(string $keyColumn, array $keys): queryBuilder {
		// newest record id per key
		return $this->from()
			->select($keyColumn)
			->selectAs(sql::max('id'), 'id')
			->whereIn($keyColumn, $keys)
			->groupBy($keyColumn);
	}

	/**
	 * Turn [key, value] index rows into an int => int map.
	 *
	 * @param array<int, array{0: mixed, 1: mixed}> $rows Index rows.
	 * @return array<int, int> key => value.
	 */
	private function intPairs(array $rows): array {
		$pairs = [];

		// cast both sides
		foreach ($rows as $row) {
			$pairs[(int)$row[0]] = (int)$row[1];
		}

		return $pairs;
	}

	/**
	 * Fetch the most-recent deleted_post ID for the given file ID.
	 *
	 * @param int $fileId File row ID.
	 * @return int|false Deleted post ID, or false if not found.
	 */
	public function getDeletedPostIdByFileId(int $fileId): int|false {
		// newest record for the file
		$id = $this->from()->select('id')->where('file_id', $fileId)->orderBy('id', 'DESC')->limit(1)->value();

		return $id !== false ? (int)$id : false;
	}

	/**
	 * Fetch the open (not yet restored) deletion record for the given file ID.
	 *
	 * @param int $fileId File row ID.
	 * @return int|false Deletion record ID, or false if the file has no open record of its own.
	 */
	public function getOpenEntryIdByFileId(int $fileId): int|false {
		// newest open record for the file
		$id = $this->from()->select('id')->where('file_id', $fileId)->where('open_flag', 1)->orderBy('id', 'DESC')->limit(1)->value();

		return $id !== false ? (int)$id : false;
	}

	/**
	 * Fetch the most-recent deletion row for the given post UID.
	 *
	 * @param int $postUid Post UID.
	 * @return DeletedPost|false Merged deletion row, or false if not found.
	 */
	public function getDeletedPostRowByPostUid(int $postUid): DeletedPost|false {
		// newest deletion rows first
		$query = $this->deletionRowQuery()
			->where('p.post_uid', $postUid)
			->orderBy('dp.id', 'DESC');

		// merged by deleted_post_id, so each dp entry stays separate
		return $this->firstMergedDeletion($query);
	}

	/**
	 * Fetch the most-recent deletion row associated with the given file ID.
	 *
	 * @param int $fileId File row ID.
	 * @return DeletedPost|false Merged deletion row, or false if not found.
	 */
	public function getDeletedPostRowByFileId(int $fileId): DeletedPost|false {
		// newest deletion rows first
		$query = $this->deletionRowQuery()
			->where('dp.file_id', $fileId)
			->orderBy('dp.id', 'DESC');

		// merged by deleted_post_id, so each dp entry stays separate
		return $this->firstMergedDeletion($query);
	}

	/**
	 * Return deletion record IDs older than the given hour limit.
	 *
	 * @param int  $timeLimit       Cutoff age in hours.
	 * @param bool $attachmentsOnly If true, return only file-only deletion entries; otherwise post-level entries.
	 * @return array|false Flat array of deletion record IDs, or false if none.
	 */
	public function getExpiredEntryIDs(int $timeLimit, bool $attachmentsOnly = false): false|array {
		// query to get entries older than the time limit (in hours)
		// open_flag is a STORED generated column (IF(restored_at IS NULL, 1, 0)) so it is never
		// NULL — comparing it directly rather than through COALESCE lets idx_dp_prune apply
		$cutoff = sql::fn('DATE_SUB', sql::now(), sql::interval($timeLimit, 'HOUR'));

		// attachment-level (file_only = 1) or post-level (file_only = 0) entries, as a flat list
		return $this->from()
			->select('id')
			->whereExpr(sql::op('deleted_at', '<', $cutoff))
			->where('open_flag', 1)
			->where('file_only', $attachmentsOnly ? 1 : 0)
			->pluck();
	}

	/**
	 * Return whether a post has ever been restored by staff.
	 *
	 * @param int $postUid Post UID.
	 * @return bool True if the post has been restored at least once.
	 */
	public function hasBeenRestored(int $postUid): bool {
		// any restored, non-proxy record
		return $this->from()
			->where('post_uid', $postUid)
			->where('open_flag', 0)
			->where('by_proxy', 0)
			->exists();
	}

	/**
	 * Delete a deletion record by its primary key.
	 *
	 * @param int $id Deletion record ID to remove.
	 * @return void
	 */
	public function removeRowById(int $id): void {
		$this->deleteWhere('id', $id);
	}

	/**
	 * Delete all open (non-restored, non-file-only) deletion records for the given post UIDs.
	 * Called before inserting new deletion entries to avoid conflicts.
	 *
	 * @param int[] $postUids Post UIDs.
	 * @return void
	 */
	public function removeOpenRows(array $postUids): void {
		// nothing to remove
		if(empty($postUids)) {
			return;
		}

		// batched for the same reason as insertDeletedPostEntries()
		foreach(array_chunk(array_values($postUids), self::BATCH_ROW_LIMIT) as $chunk) {
			// remove open post deletions under these post uids
			$this->from()
				->whereIn('post_uid', $chunk)
				->where('open_flag', 1)
				->where('file_only', 0)
				->delete();
		}
	}

	/**
	 * Columns written when deletion rows are copied to new posts, in select order.
	 */
	private const COPIED_DELETION_COLUMNS = ['post_uid', 'deleted_by', 'deleted_at', 'file_only', 'by_proxy', 'restored_at', 'restored_by', 'file_id'];

	/**
	 * Inline mapping table of old to new identifiers: one bound row per pair, UNION ALL'd when
	 * there is more than one (SELECT ? AS old_uid, ? AS new_uid UNION ALL ...).
	 *
	 * @param array $oldValues Old identifiers.
	 * @param array $newValues New identifiers, under the same keys.
	 * @param string $oldKey Output column of the old identifier.
	 * @param string $newKey Output column of the new identifier.
	 * @return sqlExpr Derived-table source.
	 */
	private function mappingTable(array $oldValues, array $newValues, string $oldKey, string $newKey): sqlExpr {
		$rows = [];

		// one row per pair, matched by key
		foreach ($oldValues as $i => $oldValue) {
			$rows[] = $this->mappingRow($oldValue, $newValues[$i], $oldKey, $newKey);
		}

		// a single row needs no union
		return count($rows) === 1 ? $rows[0] : sql::unionAll(...$rows);
	}

	/**
	 * SELECT ? AS old, ? AS new.
	 *
	 * @param mixed $oldValue Old identifier.
	 * @param mixed $newValue New identifier.
	 * @param string $oldKey Output column of the old identifier.
	 * @param string $newKey Output column of the new identifier.
	 * @return queryBuilder
	 */
	private function mappingRow(mixed $oldValue, mixed $newValue, string $oldKey, string $newKey): queryBuilder {
		return $this->selectWithoutTable()
			->selectAs(sql::value($oldValue), $oldKey)
			->selectAs(sql::value($newValue), $newKey);
	}

	/**
	 * Select the deletion metadata copied from the old row dp.
	 *
	 * @param queryBuilder $query Query with the old deletion row as dp.
	 * @return queryBuilder
	 */
	private function selectCopiedMetadata(queryBuilder $query): queryBuilder {
		return $query->select('dp.deleted_by', 'dp.deleted_at', 'dp.file_only', 'dp.by_proxy', 'dp.restored_at', 'dp.restored_by');
	}

	/**
	 * Copy post-level deletion rows (no file_id) of the old posts onto the new ones.
	 *
	 * @param array $oldPostUids Old post UIDs.
	 * @param array $newPostUids New post UIDs, under the same keys.
	 * @return void
	 */
	private function insertPostLevelDeletions(array $oldPostUids, array $newPostUids): void {
		// old deletion rows through the post mapping, under the new post uid
		$select = $this->fromDerived($this->mappingTable($oldPostUids, $newPostUids, 'old_uid', 'new_uid'), 'pm')
			->select('pm.new_uid');

		// metadata as it was, file_id stays NULL at post level
		$this->selectCopiedMetadata($select)
			->select(sql::keyword('NULL'))
			->join($this->table, 'dp', 'dp.post_uid', '=', 'pm.old_uid')
			->whereNull('dp.file_id');

		$this->from()->insertFrom(self::COPIED_DELETION_COLUMNS, $select);
	}

	/**
	 * Copy file-level deletion rows of the old files onto the new files and their new posts.
	 *
	 * @param array $oldPostUids Old post UIDs.
	 * @param array $newPostUids New post UIDs, under the same keys.
	 * @param array $oldFileIDs Old file IDs.
	 * @param array $newFileIDs New file IDs, under the same keys.
	 * @return void
	 */
	private function insertFileLevelDeletions(
		array $oldPostUids,
		array $newPostUids,
		array $oldFileIDs,
		array $newFileIDs
	): void {
		// file mapping fm, the old deletion row dp, the old file f and the post mapping pm
		$select = $this->fromDerived($this->mappingTable($oldFileIDs, $newFileIDs, 'old_fid', 'new_fid'), 'fm')
			->select('pm.new_uid');

		// metadata as it was, under the new file id
		$this->selectCopiedMetadata($select)
			->select('fm.new_fid')
			->join($this->table, 'dp', 'dp.file_id', '=', 'fm.old_fid')
			->join($this->fileTable, 'f', 'f.id', '=', 'dp.file_id')
			->join($this->mappingTable($oldPostUids, $newPostUids, 'old_uid', 'new_uid'), 'pm', 'pm.old_uid', '=', 'f.post_uid');

		$this->from()->insertFrom(self::COPIED_DELETION_COLUMNS, $select);
	}

	public function copyDeletionEntries(
		array $oldPostUids,
		array $newPostUids,
		array $oldFileIDs,
		array $newFileIDs
	): void {

		/*
			POST LEVEL DELETIONS
			(file_id IS NULL)

			The following block copies deletion entries tied directly to posts,
			such as when a post was soft-deleted.
		*/
		if (!empty($oldPostUids)) {
			$this->insertPostLevelDeletions($oldPostUids, $newPostUids);
		}

		/*
			ATTACHMENT LEVEL DELETIONS
			(file_id IS NOT NULL)

			This block handles the replication of deletion entries for attached files.
			It ensures that each copied file inherits prior deletion metadata.
		*/
		if (!empty($oldFileIDs)) {
			$this->insertFileLevelDeletions($oldPostUids, $newPostUids, $oldFileIDs, $newFileIDs);
		}
	}


}
