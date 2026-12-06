<?php

namespace Kokonotsuba\Modules\postStats;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\conditionGroup;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;
use Throwable;

/**
 * Queries behind the post statistics page.
 *
 * Everything counts posts through the per-board `no` sequence rather than through row counts.
 * A number is handed out once per post and never reused, so the distance between two points in
 * the sequence is the number of posts *made* between them, including the ones deleted since.
 *
 * The surviving posts come back as runs of consecutive numbers on one day, which together with
 * the recorded counter readings is all the evidence there is of when a number was handed out.
 *
 * Day bucketing happens in the database (DATE(root), CURDATE()) so that the boundaries match
 * the timestamps as they are stored and read back everywhere else.
 */
class postStatsRepository extends baseRepository {
	/** Set once per request if the readings table turns out not to be usable. */
	private static bool $historyUnavailable = false;

	public function __construct(
		databaseConnection $databaseConnection,
		string $postTable,
		private readonly string $postNumberTable,
		private readonly string $postNumberHistoryTable = '',
	) {
		parent::__construct($databaseConnection, $postTable);
		self::validateTableNames($postNumberTable);

		if ($postNumberHistoryTable !== '') {
			self::validateTableNames($postNumberHistoryTable);
		}
	}

	/**
	 * Readings of each board's counter, by day.
	 *
	 * These are the only record of activity that pruning cannot erase: a post's row can go, but
	 * the reading taken that day still says where the sequence had got to. Where they exist the
	 * daily figures are exact; where they do not, the surviving posts are all there is to go on.
	 *
	 * @return array Rows of ['board_uid', 'day', 'post_number'].
	 */
	public function getCounterHistory(array $boardUids): array {
		if (!$boardUids || !$this->historyAvailable()) {
			return [];
		}

		try {
			// every reading of the listed boards, by board then day
			return $this->from($this->postNumberHistoryTable)
				->select('board_uid', 'day', 'post_number')
				->whereIn('board_uid', $boardUids)
				->orderBy('board_uid')
				->orderBy('day')
				->get();
		} catch (Throwable $error) {
			$this->historyFailed($error);

			return [];
		}
	}

	/**
	 * Record where each board's counter stands today.
	 *
	 * Written on the way past rather than on a schedule: the last reading taken on a day becomes
	 * that day's closing figure. Posts made after it roll into the next day, which is a few hours
	 * of drift rather than the open-ended error that reading pruned history gives.
	 */
	public function recordCounterHistory(array $numbers, string $day): void {
		if (!$numbers || !$this->historyAvailable()) {
			return;
		}

		// one reading row per board
		$rows = $this->counterHistoryRows($numbers, $day);

		// a reading only ever moves forward
		$keepHighest = ['post_number' => sql::fn('GREATEST', 'post_number', sql::inserted('post_number'))];

		try {
			// upsert today's readings
			$this->from($this->postNumberHistoryTable)
				->onDuplicate($keepHighest)
				->insertMany($rows);
		} catch (Throwable $error) {
			$this->historyFailed($error);
		}
	}

	/**
	 * Reading rows for the history table.
	 *
	 * @param array<int, int> $numbers board uid => counter value
	 * @param string $day Day the readings belong to.
	 * @return array<int, array{board_uid: int, day: string, post_number: int}>
	 */
	private function counterHistoryRows(array $numbers, string $day): array {
		$rows = [];

		// one row per board
		foreach ($numbers as $uid => $number) {
			$rows[] = ['board_uid' => (int)$uid, 'day' => $day, 'post_number' => (int)$number];
		}

		return $rows;
	}

	/**
	 * Whether the readings table can be used.
	 *
	 * It is the one part of this that needs a table creating by hand, so an install that has the
	 * setting but not the table is a real possibility. That should cost the readings, not the
	 * page: without them the figures fall back to what the surviving posts say, which is what
	 * every install had before the table existed.
	 */
	private function historyAvailable(): bool {
		return $this->postNumberHistoryTable !== '' && !self::$historyUnavailable;
	}

	private function historyFailed(Throwable $error): void {
		if (!self::$historyUnavailable) {
			self::$historyUnavailable = true;
			error_log(
				'postStats: counter readings unavailable (' . $error->getMessage() . '). '
				. 'Statistics will fall back to surviving posts; create the '
				. $this->postNumberHistoryTable . ' table to record them.'
			);
		}
	}

	/**
	 * Today's date and the latest number handed out per board.
	 *
	 * The numbers come from the counter table rather than from MAX(no), so they survive the tail
	 * of a board being deleted — which is the case the page exists to report honestly. The date
	 * rides along on the same round trip because every caller needs both.
	 *
	 * @return array{today: string, secondsToday: int, numbers: array<int, int>}
	 */
	public function getSnapshot(array $boardUids): array {
		$boardUids = array_values($boardUids);

		// LEFT JOIN from a one-row derived table so the date still comes back for a board with
		// no counter row yet, or for no boards at all.
		$present = $this->selectWithoutTable()->selectAs(sql::value(1), 'present_row');

		// the date plus each listed board's counter
		$rows = $this->fromDerived($present, 'present')
			->selectAs(sql::fn('CURDATE'), 'today')
			->selectAs(sql::fn('TIME_TO_SEC', sql::fn('CURTIME')), 'seconds_today')
			->select('counter.board_uid', 'counter.post_number')
			->leftJoin($this->postNumberTable, 'counter', fn(conditionGroup $on) => $on->whereIn('counter.board_uid', $boardUids))
			->get();

		$numbers = [];
		foreach ($rows as $row) {
			if ($row['board_uid'] !== null) {
				$numbers[(int)$row['board_uid']] = (int)$row['post_number'];
			}
		}

		return [
			'today' => (string)($rows[0]['today'] ?? ''),
			'secondsToday' => (int)($rows[0]['seconds_today'] ?? 0),
			'numbers' => $numbers,
		];
	}

	/**
	 * Surviving posts past each board's cut, as runs of consecutive numbers made on one day.
	 *
	 * @param array $cuts [board uid => highest number already accounted for].
	 * @return array Rows of ['board_uid', 'day', 'first_no', 'last_no'], by board then number.
	 */
	public function getRuns(array $cuts): array {
		if (!$cuts) {
			return [];
		}

		// Consecutive numbers on the same day share no - ROW_NUMBER() within that day.
		return $this->fromDerived($this->numberedPostsPastCuts($cuts), 'numbered')
			->selectAs('boardUID', 'board_uid')
			->select('day')
			->selectAs(sql::min('no'), 'first_no')
			->selectAs(sql::max('no'), 'last_no')
			->groupBy('boardUID', 'day', 'island')
			->orderBy('board_uid')
			->orderBy('first_no')
			->get();
	}

	/**
	 * Posts past each board's cut with their day and island key (no minus its rank that day).
	 *
	 * @param array $cuts [board uid => highest number already accounted for].
	 * @return queryBuilder
	 */
	private function numberedPostsPastCuts(array $cuts): queryBuilder {
		// the day a post was made
		$day = sql::fn('DATE', 'root');

		// rank of the post among its board's posts that day
		$rank = sql::over(sql::fn('ROW_NUMBER'))->partitionBy('boardUID', $day)->orderBy('no');

		// every post past its board's cut
		return $this->from()
			->select('boardUID', 'no')
			->selectAs($day, 'day')
			->selectAs(sql::op('no', '-', $rank), 'island')
			->whereGroup(fn(conditionGroup $group) => $this->addCutConditions($group, $cuts));
	}

	/**
	 * OR together one (board, number past the cut) condition per board.
	 *
	 * @param conditionGroup $group Group to fill.
	 * @param array $cuts [board uid => highest number already accounted for].
	 * @return void
	 */
	private function addCutConditions(conditionGroup $group, array $cuts): void {
		// one condition per board
		foreach ($cuts as $uid => $cutNo) {
			$group->orWhereGroup(fn(conditionGroup $cut) => $cut->where('boardUID', (int)$uid)->where('no', '>', (int)$cutNo));
		}
	}
}
