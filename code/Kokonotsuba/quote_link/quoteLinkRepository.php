<?php

namespace Kokonotsuba\quote_link;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\conditionGroup;
use Kokonotsuba\database\query\postVisibility;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;

/** Repository for quote-link records that track post-to-post reply references. */
class quoteLinkRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $quoteLinkTable,
		private readonly string $postTable,
		private readonly string $threadTable,
		private readonly string $deletedPostsTable
	) {
		parent::__construct($databaseConnection, $quoteLinkTable);
		self::validateTableNames($postTable, $threadTable, $deletedPostsTable);
	}

	private function indexQuoteLinksByHostPostUid(array $quoteLinks): array {
		$indexed = [];
		foreach ($quoteLinks as $entry) {
			if (isset($entry['host_post']['post_uid'])) {
				$hostPostUid = $entry['host_post']['post_uid'];
				$indexed[$hostPostUid][] = $entry;
			}
		}
		return $indexed;
	}

	private function prepareResults(array $rows): array {
		$results = [];
		foreach ($rows as $row) {
			$results[] = [
				'quote_link' => [
					'quotelink_id' => (int)$row['quotelink_id'],
					'board_uid' => (int)$row['board_uid'],
					'host_post_uid' => (int)$row['host_post_uid'],
					'target_post_uid' => (int)$row['target_post_uid'],
				],
				'target_post' => [
					'post_uid' => (int)$row['target_post_uid'],
					'no' => (int)$row['target_no'],
					'post_op_number' => (int)$row['target_post_op_number'],
					'post_position' => (int)$row['target_post_position'],
					'board_uid' => (int)$row['target_board_uid'],
				],
				// only the uid: the entry is filed under it, and nothing reads any other
				// host-side field, so the query no longer joins the host post or its thread
				'host_post' => [
					'post_uid' => (int)$row['host_post_uid'],
				]
			];
		}

		// index the results by host_post_uid
		$indexedQuoteLinks = $this->indexQuoteLinksByHostPostUid($results);

		return $indexedQuoteLinks;
	}

	/**
	 * Quote links aliased q with their target post, its thread and both sides' open deletion rows.
	 *
	 * @param bool $deletedInPositions Count deleted posts in target positions.
	 * @return queryBuilder
	 */
	private function getQuoteLinkQuery(bool $deletedInPositions = false): queryBuilder {
		$query = $this->from(null, 'q');

		// Objective position of the quoted (target) post within its thread: this is what
		// the quote-link URL's page number is derived from. Using the stored post_position
		// column here would point links at the wrong page once replies have been deleted.
		$targetObjectivePosition = postVisibility::objectivePosition($query, $this->postTable, $this->deletedPostsTable, 'tp', $deletedInPositions);

		$query->select('q.quotelink_id', 'q.board_uid', 'q.target_post_uid', 'q.host_post_uid')
			->selectAs('tp.no', 'target_no')
			->selectAs('tt.post_op_number', 'target_post_op_number')
			->selectAs('tp.boardUID', 'target_board_uid')
			->selectAs($targetObjectivePosition, 'target_post_position')
			->selectAs('hdp.open_flag', 'host_open_flag')
			->selectAs('tdp.open_flag', 'target_open_flag')
			->selectAs('hdp.file_only', 'host_file_only')
			->selectAs('tdp.file_only', 'target_file_only')
			->join($this->postTable, 'tp', 'q.target_post_uid', '=', 'tp.post_uid')
			->join($this->threadTable, 'tt', 'tp.thread_uid', '=', 'tt.thread_uid');

		// No join onto the host post or its thread: prepareResults() keeps only
		// host_post_uid, which the quote-link row already carries. The deletion state below
		// hangs off q.host_post_uid directly.
		$this->joinOpenDeletionRows($query, 'hdp', 'q.host_post_uid');
		$this->joinOpenDeletionRows($query, 'tdp', 'q.target_post_uid');

		return $query;
	}

	/**
	 * LEFT JOIN every open deletion row (post or file level) of one side of the link.
	 *
	 * @param queryBuilder $query Quote link query.
	 * @param string $alias Alias of the joined deletion rows.
	 * @param string $postUidColumn Column holding that side's post uid.
	 * @return void
	 */
	private function joinOpenDeletionRows(queryBuilder $query, string $alias, string $postUidColumn): void {
		$query->leftJoin($this->deletedPostsTable, $alias, fn(conditionGroup $on) => $on->whereColumn($postUidColumn, '=', "{$alias}.post_uid")->where("{$alias}.open_flag", 1));
	}

	/**
	 * Fetch the quote-links *originating from* the given post UIDs, with target post-number metadata.
	 *
	 * Links pointing *at* these posts are not returned. Results are indexed by host_post_uid and
	 * every caller looks them up with the uid of a post it is about to render, so an entry whose
	 * host lies outside $postUids can never be read back out.
	 *
	 * @param array $postUids                     Array of post UIDs to look up.
	 * @param bool  $includeDeletedPostQuotelinks Whether to include links where a post is deleted.
	 * @param bool  $deletedInPositions           Count deleted posts in target positions, as pages drawn with them do.
	 * @return array Quote-link results indexed by host_post_uid.
	 */
	public function getQuoteLinksByPostUids(array $postUids, bool $includeDeletedPostQuotelinks = false, bool $deletedInPositions = false): array {
		if (empty($postUids)) {
			return [];
		}

		// Host side only. This used to also match "OR q.target_post_uid IN (...)", which on a board
		// whose rendered posts are popular quote targets pulled back every post that had ever
		// quoted them - thousands of rows, each costing a correlated position subquery and an
		// array in prepareResults(), all of them filed under a host uid nobody looks up.
		$query = $this->getQuoteLinkQuery($deletedInPositions)->whereIn('q.host_post_uid', array_values($postUids));

		// if we want to exclude quote links from deleted posts
		if(!$includeDeletedPostQuotelinks) {
			$query->whereGroup(fn(conditionGroup $group) => $this->neitherSideDeleted($group));
		}

		return $this->prepareResults($query->get());
	}

	/**
	 * Neither side has an open deletion row, or one of them is only a file deletion.
	 *
	 * @param conditionGroup $group Group to fill.
	 * @return void
	 */
	private function neitherSideDeleted(conditionGroup $group): void {
		// COALESCE(hdp.open_flag, tdp.open_flag) IS NULL
		$group->whereNull(sql::coalesce('hdp.open_flag', 'tdp.open_flag'));

		// OR (COALESCE(hdp.file_only, 0) = 1 OR COALESCE(tdp.file_only, 0) = 1)
		$group->orWhereGroup(fn(conditionGroup $fileOnly) => $fileOnly
			->where(sql::coalesce('hdp.file_only', sql::value(0)), 1)
			->orWhere(sql::coalesce('tdp.file_only', sql::value(0)), 1));
	}

	/**
	 * Fetch all quote-links belonging to the given board UID.
	 *
	 * @param int $boardUid Board UID to filter by.
	 * @return array Quote-link results indexed by host_post_uid.
	 */
	public function getQuoteLinksByBoardUid(int $boardUid): array {
		$rows = $this->getQuoteLinkQuery()->where('q.board_uid', $boardUid)->get();
		return $this->prepareResults($rows);
	}

	/**
	 * Batch-insert quote-link records and return the number of rows affected.
	 * Each item must have 'board_uid', 'host_post_uid', and 'target_post_uid' keys.
	 *
	 * @param array $quoteLinks Array of link data arrays.
	 * @return int Number of rows inserted.
	 */
	public function insertQuoteLinks(array $quoteLinks): int {
		if (empty($quoteLinks)) {
			return 0;
		}

		// keep only well-formed links
		$rows = $this->quoteLinkRows($quoteLinks);

		// insertMany() writes nothing for an empty list and returns the affected rows
		return $this->from()->insertMany($rows);
	}

	/**
	 * Turn link data into insert rows, skipping any with a missing or non-numeric uid.
	 *
	 * @param array $quoteLinks Array of link data arrays.
	 * @return array<int, array{board_uid: int, host_post_uid: int, target_post_uid: int}>
	 */
	private function quoteLinkRows(array $quoteLinks): array {
		$rows = [];

		foreach ($quoteLinks as $link) {
			// skip malformed entries
			if (!$this->isValidQuoteLink($link)) {
				continue;
			}

			// one row per link
			$rows[] = [
				'board_uid' => (int) $link['board_uid'],
				'host_post_uid' => (int) $link['host_post_uid'],
				'target_post_uid' => (int) $link['target_post_uid'],
			];
		}

		return $rows;
	}

	/**
	 * Whether a link entry has all three uids and each is numeric.
	 *
	 * @param mixed $link Link data.
	 * @return bool
	 */
	private function isValidQuoteLink(mixed $link): bool {
		// all three keys present
		if (!isset($link['host_post_uid'], $link['target_post_uid'], $link['board_uid'])) {
			return false;
		}

		// and numeric
		return is_numeric($link['host_post_uid'])
			&& is_numeric($link['target_post_uid'])
			&& is_numeric($link['board_uid']);
	}

	/**
	 * Move a set of quote-links to a different board.
	 *
	 * @param array $quoteLinkIds Array of quotelink_id values to update.
	 * @param int   $boardUid     Destination board UID.
	 * @return void
	 */
	public function updateQuoteLinkBoardUids(array $quoteLinkIds, int $boardUid): void {
		if (empty($quoteLinkIds)) {
			return;
		}

		$this->updateWhereIn(['board_uid' => $boardUid], 'quotelink_id', $quoteLinkIds);
	}

	/**
	 * Fetch all quote-links where the host post is one of the given post UIDs, as hydrated quoteLink objects.
	 *
	 * @param array $postUids Array of host post UIDs.
	 * @return quoteLink[] Array of hydrated quoteLink objects.
	 */
	public function getQuoteLinksFromHostPostUids(array $postUids): array {
		return $this->findAllWhereIn('host_post_uid', $postUids, '\Kokonotsuba\quote_link\quoteLink');
	}

	/**
	 * Delete every quote-link a post hosts, so an edited comment can be linked afresh.
	 *
	 * @param int $postUid Host post UID.
	 * @return void
	 */
	public function deleteQuoteLinksFromHostPostUid(int $postUid): void {
		$this->deleteWhere('host_post_uid', $postUid);
	}
}
