<?php

namespace Kokonotsuba\Modules\threadCache;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\conditionGroup;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;

/**
 * All-time hit and miss counts of the thread fragment cache, per board, thread and variant.
 *
 * Timestamps are written on PHP's clock, like the rest of the staff-facing ledgers.
 */
class threadCacheHitRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $hitTable,
		private readonly string $threadTable,
	) {
		parent::__construct($databaseConnection, $hitTable);
		self::validateTableName($threadTable);
	}

	/**
	 * Add one request's counts in a single statement.
	 *
	 * @param list<array{boardUid: int, threadUid: string, variant: string, hits: int, misses: int}> $rows
	 *        Sorted by key, so two requests touching the same rows lock them in the same order.
	 */
	public function record(array $rows): void {
		if ($rows === []) {
			return;
		}

		// existing counters grow by this request's counts
		$addCounts = [
			'hits' => sql::op('hits', '+', sql::inserted('hits')),
			'misses' => sql::op('misses', '+', sql::inserted('misses')),
			'last_hit_at' => sql::coalesce(sql::inserted('last_hit_at'), 'last_hit_at'),
		];

		// upsert every row in one statement
		$this->from()
			->onDuplicate($addCounts)
			->insertMany($this->hitRows($rows));
	}

	/**
	 * Table rows for one request's counts, stamped with the hit time when there was a hit.
	 *
	 * @param list<array{boardUid: int, threadUid: string, variant: string, hits: int, misses: int}> $rows
	 * @return list<array<string, mixed>> column => value
	 */
	private function hitRows(array $rows): array {
		// PHP's clock, like the other staff-facing ledgers
		$now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');

		$tableRows = [];

		// one table row per counted key
		foreach ($rows as $row) {
			$tableRows[] = [
				'board_uid' => $row['boardUid'],
				'thread_uid' => $row['threadUid'],
				'variant' => $row['variant'],
				'hits' => $row['hits'],
				'misses' => $row['misses'],
				'last_hit_at' => $row['hits'] > 0 ? $now : null,
			];
		}

		return $tableRows;
	}

	/**
	 * Totals per board and kind of variant (index, thread, overboard).
	 *
	 * @return list<array{board_uid: int, kind: string, hits: int, misses: int, last_hit_at: ?string}>
	 */
	public function totalsByBoardAndKind(): array {
		// the variant's prefix names its kind
		$kind = sql::fn('SUBSTRING_INDEX', 'variant', sql::value('-'), sql::value(1));

		// sum every variant of a kind per board
		return $this->from()
			->select('board_uid')
			->selectAs($kind, 'kind')
			->selectAs(sql::sum('hits'), 'hits')
			->selectAs(sql::sum('misses'), 'misses')
			->selectAs(sql::max('last_hit_at'), 'last_hit_at')
			->groupBy('board_uid', 'kind')
			->get();
	}

	/**
	 * The threads served from the cache most, every variant summed. Threads no longer in the
	 * thread table are left out; their counts still go into the totals.
	 *
	 * @return list<array{board_uid: int, thread_uid: string, post_op_number: int, hits: int, misses: int, last_hit_at: ?string}>
	 */
	public function mostHitThreads(int $limit, ?int $boardUid = null): array {
		// per-thread sums joined to threads that still exist, most hit first
		return $this->fromDerived($this->threadTotals($boardUid), 'a')
			->select('a.board_uid', 'a.thread_uid', 't.post_op_number', 'a.hits', 'a.misses', 'a.last_hit_at')
			->join($this->threadTable, 't', fn(conditionGroup $on) => $on
				->whereColumn('t.thread_uid', '=', 'a.thread_uid')
				->whereColumn('t.boardUID', '=', 'a.board_uid'))
			->orderBy('a.hits', 'DESC')
			->orderBy('a.last_hit_at', 'DESC')
			->limit(max(1, $limit), 0)
			->get();
	}

	/**
	 * Counts summed over every variant of each thread, optionally for one board only.
	 *
	 * @param int|null $boardUid Board to keep, null for every board.
	 * @return queryBuilder
	 */
	private function threadTotals(?int $boardUid): queryBuilder {
		// sums per board and thread
		$totals = $this->from()
			->select('board_uid', 'thread_uid')
			->selectAs(sql::sum('hits'), 'hits')
			->selectAs(sql::sum('misses'), 'misses')
			->selectAs(sql::max('last_hit_at'), 'last_hit_at')
			->groupBy('board_uid', 'thread_uid');

		// narrow to the board
		if ($boardUid !== null) {
			$totals->where('board_uid', $boardUid);
		}

		return $totals;
	}
}
