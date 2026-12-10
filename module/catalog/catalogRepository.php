<?php

namespace Kokonotsuba\Modules\catalog;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\OrderFieldWhitelistTrait;
use Kokonotsuba\database\filter\likePattern;
use Kokonotsuba\database\query\conditionGroup;
use Kokonotsuba\database\query\postVisibility;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;
use Kokonotsuba\database\query\sqlExpr;

/**
 * Lightweight repository for catalog-specific queries.
 * 
 * Unlike the full threadRepository, this only fetches the minimum data
 * required for catalog display: OP subject, comment, thumbnail info, and reply count.
 */
class catalogRepository extends baseRepository {
	use OrderFieldWhitelistTrait;

	private array $allowedOrderFields;

	/** Thumbnail column => output alias. */
	private const FILE_COLUMNS = [
		'id' => 'file_id',
		'stored_filename' => 'file_stored_name',
		'file_ext' => 'file_extension',
		'file_width' => 'file_width',
		'file_height' => 'file_height',
		'thumb_file_width' => 'file_thumb_width',
		'thumb_file_height' => 'file_thumb_height',
		'mime_type' => 'file_mime_type',
		'is_hidden' => 'file_is_hidden',
	];

	public function __construct(
		databaseConnection $databaseConnection,
		string $threadTable,
		private readonly string $postTable,
		private readonly string $fileTable,
		private readonly string $deletedPostsTable,
	) {
		parent::__construct($databaseConnection, $threadTable);
		self::validateTableNames($postTable, $fileTable, $deletedPostsTable);
		$this->allowedOrderFields = ['last_bump_time', 'thread_created_time'];
	}

	/**
	 * Fetch lightweight catalog entries for a board.
	 *
	 * Returns only the data needed for catalog display: thread number, OP subject,
	 * OP comment, reply count, and first attachment info for the thumbnail.
	 *
	 * @param int    $boardUID   Board UID to fetch threads from.
	 * @param int    $limit      Maximum number of threads to return.
	 * @param int    $offset     Pagination offset.
	 * @param string $orderBy    Column to sort by (validated against allowlist).
	 * @param string $direction  Sort direction ('ASC' or 'DESC').
	 * @param string[] $needles  Text the OP subject or comment must contain, any one of them; empty for every thread.
	 * @param bool   $caseSensitive Compare bytes instead of the column collation.
	 * @return array Array of associative arrays with catalog entry data.
	 */
	public function getCatalogEntries(
		int $boardUID,
		int $limit,
		int $offset = 0,
		string $orderBy = 'last_bump_time',
		string $direction = 'DESC',
		array $needles = [],
		bool $caseSensitive = false
	): array {
		$limit = max(0, $limit);
		$offset = max(0, $offset);
		$orderBy = $this->validateOrderField($orderBy, 'last_bump_time');

		$direction = self::sortDirection($direction);

		// Fetch thread metadata + OP post data + first attachment in a single query.
		// Uses a lateral-style subquery to grab only the first file per OP post.
		$query = $this->from(null, 't')
			->select('t.thread_uid', 't.post_op_number', 't.is_sticky', 't.last_bump_time', 't.thread_created_time')
			->selectAs('op.sub', 'op_subject')
			->selectAs('op.com', 'op_comment')
			->selectAs('op.text_format', 'op_text_format')
			->selectAs($this->replyCount(), 'reply_count');

		// thumbnail columns, then the board
		$this->selectFileColumns($query)->selectAs('op.boardUID', 'boardUID');

		$query->join($this->postTable, 'op', 'op.post_uid', '=', 't.post_op_post_uid')
			->leftJoin($this->fileTable, 'f', fn(conditionGroup $on) => $this->firstFileOn($on))
			->where('t.boardUID', $boardUID);

		// catalog search
		$this->applyOpTextSearch($query, $needles, $caseSensitive);

		// live threads, stickies first
		postVisibility::whereThreadVisible($query, $this->deletedPostsTable)
			->orderBy('t.is_sticky', 'DESC')
			->orderBy("t.{$orderBy}", $direction);

		if ($limit > 0) {
			$query->limit($limit, $offset);
		}

		return $query->get();
	}

	/**
	 * Select the thumbnail columns of file alias f.
	 *
	 * @param queryBuilder $query Catalog query.
	 * @return queryBuilder The query.
	 */
	private function selectFileColumns(queryBuilder $query): queryBuilder {
		// one aliased column per field
		foreach (self::FILE_COLUMNS as $column => $alias) {
			$query->selectAs("f.{$column}", $alias);
		}

		return $query;
	}

	/**
	 * Live replies of the outer thread t: COUNT(*) - 1 over its visible posts.
	 *
	 * @return queryBuilder Scalar subquery.
	 */
	private function replyCount(): queryBuilder {
		$count = $this->from($this->postTable, 'cp')
			->select(sql::op(sql::count(), '-', sql::value(1)))
			->whereColumn('cp.thread_uid', '=', 't.thread_uid');

		// deleted replies do not count
		postVisibility::whereVisible($count, $count, $this->deletedPostsTable, 'cp.post_uid');

		return $count;
	}

	/**
	 * ON for the OP's thumbnail: the oldest file still on the post, falling back to a deleted
	 * one when a replacement never arrived, so a file dropped and re-uploaded shows the new one.
	 *
	 * @param conditionGroup $on Join condition.
	 * @return void
	 */
	private function firstFileOn(conditionGroup $on): void {
		$firstFile = $this->from($this->fileTable, 'f2')
			->select('f2.id')
			->whereColumn('f2.post_uid', '=', 'op.post_uid')
			->orderBy('f2.is_deleted', 'ASC')
			->orderBy('f2.id', 'ASC')
			->limit(1);

		$on->whereColumn('f.post_uid', '=', 'op.post_uid')->where('f.id', $firstFile);
	}

	/**
	 * Count total visible threads for a board.
	 *
	 * @param int      $boardUID      Board UID.
	 * @param string[] $needles       Text the OP subject or comment must contain; empty for every thread.
	 * @param bool     $caseSensitive Compare bytes instead of the column collation.
	 * @return int Thread count.
	 */
	public function countCatalogEntries(int $boardUID, array $needles = [], bool $caseSensitive = false): int {
		$query = $this->from(null, 't')->where('t.boardUID', $boardUID);

		// the OP is only joined when its text is searched
		if ($needles !== []) {
			$query->join($this->postTable, 'op', 'op.post_uid', '=', 't.post_op_post_uid');

			$this->applyOpTextSearch($query, $needles, $caseSensitive);
		}

		return postVisibility::whereThreadVisible($query, $this->deletedPostsTable)->count();
	}

	/**
	 * Narrow to threads whose OP subject or comment contains any needle.
	 *
	 * @param queryBuilder $query         Catalog query with the OP joined as op.
	 * @param string[]     $needles       Substrings to look for.
	 * @param bool         $caseSensitive Compare bytes instead of the column collation.
	 * @return void
	 */
	private function applyOpTextSearch(queryBuilder $query, array $needles, bool $caseSensitive): void {
		// no search
		if ($needles === []) {
			return;
		}

		$query->whereGroup(fn(conditionGroup $any) => $this->matchOpText($any, $needles, $caseSensitive));
	}

	/**
	 * OR every needle over the OP subject and comment.
	 *
	 * @param conditionGroup $any           Group to fill.
	 * @param string[]       $needles       Substrings to look for.
	 * @param bool           $caseSensitive Compare bytes instead of the column collation.
	 * @return void
	 */
	private function matchOpText(conditionGroup $any, array $needles, bool $caseSensitive): void {
		// both searched columns
		$columns = [$this->searchColumn('op.sub', $caseSensitive), $this->searchColumn('op.com', $caseSensitive)];

		foreach ($needles as $needle) {
			$this->matchColumns($any, $columns, likePattern::contains($needle));
		}
	}

	/**
	 * OR one LIKE pattern over several columns.
	 *
	 * @param conditionGroup $any     Group to fill.
	 * @param array          $columns Column references or expressions.
	 * @param string         $pattern LIKE pattern.
	 * @return void
	 */
	private function matchColumns(conditionGroup $any, array $columns, string $pattern): void {
		foreach ($columns as $column) {
			$any->orWhere($column, 'LIKE', $pattern);
		}
	}

	/**
	 * A searched column, cast to BINARY when case matters.
	 *
	 * @param string $column        Column reference.
	 * @param bool   $caseSensitive Compare bytes instead of the column collation.
	 * @return sqlExpr|string
	 */
	private function searchColumn(string $column, bool $caseSensitive): sqlExpr|string {
		// the collation is case-insensitive, bytes are not
		return $caseSensitive ? sql::cast($column, 'BINARY') : $column;
	}
}
