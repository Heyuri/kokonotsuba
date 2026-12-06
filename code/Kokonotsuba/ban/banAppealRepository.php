<?php

namespace Kokonotsuba\ban;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\conditionGroup;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;

/**
 * Storage for appeals filed against bans, and the moderator queue that works through them.
 *
 * Timestamps come from PHP's clock, matching banRepository - see the note there.
 */
class banAppealRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $banAppealTable,
		private readonly string $banTable,
		private readonly string $accountTable,
		private readonly string $boardTable,
	) {
		parent::__construct($databaseConnection, $banAppealTable);
		self::validateTableNames($banTable, $accountTable, $boardTable);
	}

	/**
	 * An appeal joined to the ban it argues with, so the queue needs no second query.
	 *
	 * @return queryBuilder
	 */
	private function baseSelect(): queryBuilder {
		// appeal columns plus the moderator, ban and board details
		return $this->from($this->table, 'ap')
			->select('ap.*')
			->selectAs('a.username', 'actioned_by_username')
			->selectAs('b.ip_pattern', 'ban_ip_pattern')
			->selectAs('b.reason', 'ban_reason')
			->selectAs('bo.board_title', 'board_title')
			->leftJoin($this->accountTable, 'a', 'a.id', '=', 'ap.actioned_by')
			->leftJoin($this->banTable, 'b', 'b.ban_id', '=', 'ap.ban_id')
			->leftJoin($this->boardTable, 'bo', 'bo.board_uid', '=', 'b.board_uid');
	}

	public function insertAppeal(int $banId, string $ip, string $reason): int {
		$this->insert([
			'ban_id' => $banId,
			'appellant_ip' => $ip,
			'reason' => $reason,
			'status' => banAppealStatus::PENDING->value,
			'filed_at' => banRepository::now(),
		]);

		return (int) $this->lastInsertId();
	}

	public function findById(int $appealId): ?banAppeal {
		// one appeal by id
		$row = $this->baseSelect()->where('ap.appeal_id', $appealId)->first();

		return $row === false ? null : banAppeal::fromRow($row);
	}

	/** @return list<banAppeal> Newest first, so a ban's own page can show its appeal history. */
	public function findForBan(int $banId): array {
		// every appeal on the ban, newest first
		$rows = $this->baseSelect()
			->where('ap.ban_id', $banId)
			->orderBy('ap.filed_at', 'DESC')
			->get();

		return $this->hydrateAll($rows);
	}

	public function findPendingForBan(int $banId): ?banAppeal {
		// newest pending appeal on the ban
		$row = $this->baseSelect()
			->where('ap.ban_id', $banId)
			->where('ap.status', banAppealStatus::PENDING->value)
			->orderBy('ap.filed_at', 'DESC')
			->first();

		return $row === false ? null : banAppeal::fromRow($row);
	}

	/** When this ban was last denied an appeal, which is what the re-appeal cooldown runs from. */
	public function getLastDeniedAt(int $banId): ?int {
		// latest denial on the ban
		$value = $this->from()
			->select(sql::max('actioned_at'))
			->where('ban_id', $banId)
			->where('status', banAppealStatus::DENIED->value)
			->value();

		if ($value === null || $value === false || $value === '') {
			return null;
		}

		$timestamp = strtotime((string) $value);

		return $timestamp === false ? null : $timestamp;
	}

	/**
	 * @param string $status 'pending', 'actioned' or 'all'.
	 * @return list<banAppeal>
	 */
	public function listAppeals(string $status, int $limit, int $offset): array {
		// one page of the queue, newest first
		$query = $this->baseSelect()
			->orderBy('ap.filed_at', 'DESC')
			->orderBy('ap.appeal_id', 'DESC')
			->limit(max(1, $limit), max(0, $offset));

		return $this->hydrateAll($this->applyStatusFilter($query, $status)->get());
	}

	public function countAppeals(string $status): int {
		// appeals in the requested state
		$query = $this->from($this->table, 'ap')->select(sql::count());

		return (int) $this->applyStatusFilter($query, $status)->value();
	}

	/** Pending appeals on bans still in force; one on a lapsed ban has nothing left to ask for. */
	public function countPending(): int {
		// a ban with no expiry, or one still in the future
		$inForce = (new conditionGroup())
			->whereNull('b.expires_at')
			->orWhere('b.expires_at', '>', banRepository::now());

		// pending appeals on those bans
		return (int) $this->pendingWithBan()
			->select(sql::count())
			->whereExpr($inForce)
			->value();
	}

	/**
	 * Drop the pending appeals of bans that have run out: there is nothing left to lift.
	 *
	 * @return int Rows removed.
	 */
	public function deletePendingForLapsedBans(): int {
		// pending appeals whose ban has expired
		return $this->pendingWithBan()
			->whereNotNull('b.expires_at')
			->where('b.expires_at', '<=', banRepository::now())
			->delete();
	}

	/**
	 * Pending appeals joined to their ban.
	 *
	 * @return queryBuilder
	 */
	private function pendingWithBan(): queryBuilder {
		// only appeals that have a ban row
		return $this->from($this->table, 'ap')
			->join($this->banTable, 'b', 'b.ban_id', '=', 'ap.ban_id')
			->where('ap.status', banAppealStatus::PENDING->value);
	}

	/**
	 * Narrow an appeal query by queue state.
	 *
	 * @param queryBuilder $query  Query on the appeal table aliased ap.
	 * @param string       $status 'pending', 'actioned' or 'all'.
	 * @return queryBuilder
	 */
	private function applyStatusFilter(queryBuilder $query, string $status): queryBuilder {
		// 'all' adds nothing
		return match ($status) {
			'pending' => $query->where('ap.status', banAppealStatus::PENDING->value),
			'actioned' => $query->where('ap.status', '<>', banAppealStatus::PENDING->value),
			default => $query,
		};
	}

	/**
	 * Close the given appeals, skipping any a colleague already handled.
	 *
	 * @param list<int> $appealIds
	 * @return int Rows actually closed.
	 */
	public function decideAppeals(array $appealIds, banAppealStatus $decision, ?int $accountId, string $staffNote): int {
		if ($appealIds === []) {
			return 0;
		}

		// The status guard is the whole point of this being a count: appeals a colleague already
		// handled do not match, so the affected-row count is what was actually closed. Returning
		// count($appealIds) claimed every id had been.
		return $this->from()
			->whereIn('appeal_id', $appealIds)
			->where('status', banAppealStatus::PENDING->value)
			->update([
				'status' => $decision->value,
				'actioned_at' => banRepository::now(),
				'actioned_by' => $accountId,
				'staff_note' => $staffNote,
			]);
	}

	/** @return list<banAppeal> */
	private function hydrateAll(array $rows): array {
		return array_map(fn(array $row): banAppeal => banAppeal::fromRow($row), $rows);
	}
}
