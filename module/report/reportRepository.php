<?php

namespace Kokonotsuba\Modules\report;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\conditionGroup;
use Kokonotsuba\database\query\funcExpr;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;
use Kokonotsuba\ip\ipAnonymizer;

/**
 * Repository for user-filed post reports and the per-staff read receipts attached to them.
 *
 * The read receipts live in their own table but are only ever queried alongside reports
 * (an "unread" report is one with no receipt row for the viewing account), so both tables
 * are owned here rather than split across two repositories.
 */
class reportRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $reportTable,
		private readonly string $reportReadTable,
		private readonly string $accountTable,
		private readonly string $postTable,
		private readonly string $boardTable,
	) {
		parent::__construct($databaseConnection, $reportTable);
		self::validateTableNames($reportReadTable, $accountTable, $postTable, $boardTable);
	}

	/**
	 * Report rows enriched with the data every view needs: the actioning staff member's
	 * username, the reported post's number, and the board's title.
	 *
	 * @return queryBuilder Builder on the report table aliased "r".
	 */
	private function enrichedReports(): queryBuilder {
		// report columns plus the joined display fields
		$query = $this->from($this->table, 'r')
			->select('r.*')
			->selectAs('a.username', 'actioned_by_username')
			->selectAs('p.no', 'post_number')
			->selectAs('p.host', 'post_ip')
			->selectAs('b.board_title', 'board_title');

		// staff account, post and board lookups
		$query->leftJoin($this->accountTable, 'a', 'a.id', '=', 'r.actioned_by');

		return $this->joinPostAndBoard($query);
	}

	/**
	 * Left join the reported post ("p") and its board ("b") onto a builder over reports "r".
	 *
	 * @param queryBuilder $query Builder on the report table aliased "r".
	 * @return queryBuilder The same builder.
	 */
	private function joinPostAndBoard(queryBuilder $query): queryBuilder {
		// post number and board title
		return $query
			->leftJoin($this->postTable, 'p', 'p.post_uid', '=', 'r.post_uid')
			->leftJoin($this->boardTable, 'b', 'b.board_uid', '=', 'r.board_uid');
	}

	/**
	 * Store a new pending report.
	 *
	 * @param int         $postUid  UID of the post being reported.
	 * @param int         $boardUid UID of the board the post lives on.
	 * @param string      $ip       IP address of the reporter.
	 * @param string|null $reason   Free-text reason, or null when the reporter left it blank.
	 * @return int The new report's id.
	 */
	public function insertReport(int $postUid, int $boardUid, string $ip, ?string $reason): int {
		// the insert returns the new id
		return (int) $this->from()->insert([
			'post_uid' => $postUid,
			'board_uid' => $boardUid,
			'reporter_ip' => $ip,
			'reporter_reason' => $reason,
			'status' => reportStatus::PENDING->value,
		]);
	}

	/**
	 * The anonIp module rewrites stored IPs in place as a salted hash, so a row filed before
	 * anonymization holds the raw address and the same row afterwards holds the hash. Every
	 * lookup by reporter IP has to accept both forms or it silently stops matching.
	 *
	 * Only the raw address when no salt is configured: nothing has been anonymized then.
	 *
	 * @param string $ip Reporter IP address.
	 * @return array Stored forms to match with IN ().
	 */
	private function ipForms(string $ip): array {
		// raw address and, when salted, its hash
		return ipAnonymizer::fromSettings()->storedForms($ip);
	}

	/**
	 * Whether this IP already has an un-actioned report open against the given post.
	 * Used to keep the queue free of the same person reporting the same post repeatedly.
	 */
	public function hasPendingReportFromIp(int $postUid, string $ip): bool {
		// a pending report on this post from either stored IP form
		return $this->from()
			->where('post_uid', $postUid)
			->whereIn('reporter_ip', $this->ipForms($ip))
			->where('status', reportStatus::PENDING->value)
			->exists();
	}

	/** Fetch one report by id, or null when it doesn't exist. */
	public function getReportById(int $reportId): ?array {
		// one enriched report row
		$row = $this->enrichedReports()->where('r.report_id', $reportId)->first();

		return $row === false ? null : $row;
	}

	/**
	 * Apply the filters shared by the paged queue and its counter.
	 *
	 * @param queryBuilder $query    Builder on the report table aliased "r".
	 * @param int|null     $status   Restrict to one reportStatus value, or null for any.
	 * @param int|null     $boardUid Restrict to one board, or null for every board.
	 * @return queryBuilder The same builder.
	 */
	private function applyReportFilters(queryBuilder $query, ?int $status, ?int $boardUid): queryBuilder {
		// one status only
		if ($status !== null) {
			$query->where('r.status', $status);
		}

		// one board only
		if ($boardUid !== null) {
			$query->where('r.board_uid', $boardUid);
		}

		return $query;
	}

	/**
	 * Fetch a page of reports newest-first, optionally filtered by status and/or board.
	 *
	 * @return array Report rows.
	 */
	public function getReportsPaged(int $limit, int $offset, ?int $status = null, ?int $boardUid = null): array {
		// filtered queue, newest first
		$query = $this->applyReportFilters($this->enrichedReports(), $status, $boardUid);

		return $query
			->orderBy('r.date_reported', 'DESC')
			->orderBy('r.report_id', 'DESC')
			->limit($limit, $offset)
			->get();
	}

	/** Total number of reports matching the same filters as getReportsPaged(). */
	public function countReports(?int $status = null, ?int $boardUid = null): int {
		// same filters on the bare report table
		return $this->applyReportFilters($this->from($this->table, 'r'), $status, $boardUid)->count();
	}

	/** Every report filed against a post, newest first. */
	public function getReportsForPost(int $postUid): array {
		// enriched rows for one post
		return $this->enrichedReports()
			->where('r.post_uid', $postUid)
			->orderBy('r.date_reported', 'DESC')
			->get();
	}

	/** Ids of the still-pending reports on a post. */
	public function getPendingReportIdsForPost(int $postUid): array {
		// pending ids for one post
		$ids = $this->pendingReportIds()->where('post_uid', $postUid)->pluck();

		return array_map('intval', $ids);
	}

	/** Ids of the still-pending reports filed from an IP. */
	public function getPendingReportIdsForIp(string $ip): array {
		// pending ids from either stored IP form
		$ids = $this->pendingReportIds()->whereIn('reporter_ip', $this->ipForms($ip))->pluck();

		return array_map('intval', $ids);
	}

	/**
	 * Builder selecting the ids of pending reports.
	 *
	 * @return queryBuilder
	 */
	private function pendingReportIds(): queryBuilder {
		// report_id of every pending row
		return $this->from()->select('report_id')->where('status', reportStatus::PENDING->value);
	}

	/**
	 * Apply a moderator decision to a set of reports.
	 *
	 * @param array       $reportIds     Report ids to action.
	 * @param int         $status        Target reportStatus value.
	 * @param int|null    $accountId     Staff account performing the action.
	 * @param string|null $publicReason  Reason the reporter is allowed to see.
	 * @param string|null $privateReason Reason only staff can see.
	 */
	public function actionReports(
		array $reportIds,
		int $status,
		?int $accountId,
		?string $publicReason,
		?string $privateReason
	): void {
		if (empty($reportIds)) {
			return;
		}

		// stamp the decision on every listed report
		$this->from()
			->whereIn('report_id', array_map('intval', $reportIds))
			->update([
				'status' => $status,
				'actioned_by' => $accountId,
				'actioned_at' => sql::now(),
				'public_reason' => $publicReason,
				'private_reason' => $privateReason,
			]);
	}

	/** A page of the reports filed from one IP, newest first. */
	public function getReportsByIp(string $ip, int $limit, int $offset): array {
		// enriched rows from either stored IP form
		return $this->enrichedReports()
			->whereIn('r.reporter_ip', $this->ipForms($ip))
			->orderBy('r.date_reported', 'DESC')
			->limit($limit, $offset)
			->get();
	}

	/** Total reports filed from one IP. */
	public function countReportsByIp(string $ip): int {
		// rows from either stored IP form
		return $this->from()->whereIn('reporter_ip', $this->ipForms($ip))->count();
	}

	/**
	 * A page of distinct reported posts with their per-post report tallies, ordered by the
	 * most recently reported post first.
	 */
	public function getReportedPostsPaged(int $limit, int $offset): array {
		// one row per reported post
		$query = $this->from($this->table, 'r')
			->select('r.post_uid', 'r.board_uid')
			->selectAs('b.board_title', 'board_title')
			->selectAs('p.no', 'post_number');

		// tallies and recency
		$this->selectStatusTallies($query, 'r.status')
			->selectAs(sql::max('r.date_reported'), 'last_reported');

		return $this->joinPostAndBoard($query)
			->groupBy('r.post_uid', 'r.board_uid', 'b.board_title', 'p.no')
			->orderBy('last_reported', 'DESC')
			->limit($limit, $offset)
			->get();
	}

	/** Number of distinct posts that have ever been reported. */
	public function countReportedPosts(): int {
		// distinct reported post uids
		return (int) $this->from()->selectAs(sql::countDistinct('post_uid'), 'post_count')->value();
	}

	/**
	 * Add report_count and the per-status tallies to a select list.
	 *
	 * @param queryBuilder $query        Builder to extend.
	 * @param string       $statusColumn Status column reference.
	 * @return queryBuilder The same builder.
	 */
	private function selectStatusTallies(queryBuilder $query, string $statusColumn): queryBuilder {
		// total, then one SUM per status
		return $query
			->selectAs(sql::count(), 'report_count')
			->selectAs($this->statusTally($statusColumn, reportStatus::PENDING), 'pending_count')
			->selectAs($this->statusTally($statusColumn, reportStatus::APPROVED), 'approved_count')
			->selectAs($this->statusTally($statusColumn, reportStatus::DISMISSED), 'dismissed_count');
	}

	/**
	 * SUM(status = value): how many rows hold one status.
	 *
	 * @param string       $statusColumn Status column reference.
	 * @param reportStatus $status       Status to count.
	 * @return funcExpr
	 */
	private function statusTally(string $statusColumn, reportStatus $status): funcExpr {
		// boolean comparison summed per group
		return sql::sum(sql::op($statusColumn, '=', sql::value($status->value)));
	}

	/**
	 * Total and per-status tallies over whatever subset the filtered builder selects.
	 *
	 * @param queryBuilder $query Builder on the report table with its filters applied.
	 * @return array{report_count: int, pending_count: int, approved_count: int, dismissed_count: int}
	 */
	private function getStats(queryBuilder $query): array {
		// one aggregate row
		$row = $this->selectStatusTallies($query, 'status')->first();

		return [
			'report_count' => (int) ($row['report_count'] ?? 0),
			'pending_count' => (int) ($row['pending_count'] ?? 0),
			'approved_count' => (int) ($row['approved_count'] ?? 0),
			'dismissed_count' => (int) ($row['dismissed_count'] ?? 0),
		];
	}

	/** Report tallies for a single post: total, and a breakdown by status. */
	public function getPostReportStats(int $postUid): array {
		// tallies for one post
		return $this->getStats($this->from()->where('post_uid', $postUid));
	}

	/** Report tallies for everything filed from one IP. */
	public function getIpReportStats(string $ip): array {
		// tallies for either stored IP form
		return $this->getStats($this->from()->whereIn('reporter_ip', $this->ipForms($ip)));
	}

	// ─── Read receipts ────────────────────────────────────────────

	/**
	 * How many pending reports this account has not opened yet.
	 * Only pending reports count — an already-actioned report is not something to chase.
	 */
	public function countUnreadForAccount(int $accountId): int {
		// pending reports without a receipt
		return $this->unreadPendingReports($accountId)->count();
	}

	/**
	 * Pending reports (aliased "r") that this account has no read receipt for.
	 *
	 * @param int $accountId Staff account id.
	 * @return queryBuilder
	 */
	private function unreadPendingReports(int $accountId): queryBuilder {
		// receipt join scoped to this account
		$query = $this->from($this->table, 'r')
			->leftJoin($this->reportReadTable, 'rr', $this->receiptJoin($accountId));

		// pending and unmatched
		return $query
			->where('r.status', reportStatus::PENDING->value)
			->whereNull('rr.id');
	}

	/**
	 * ON clause matching a report to this account's read receipt.
	 *
	 * @param int $accountId Staff account id.
	 * @return callable Join condition builder.
	 */
	private function receiptJoin(int $accountId): callable {
		// rr.report_id = r.report_id AND rr.account_id = :account
		return static fn(conditionGroup $on): conditionGroup => $on
			->whereColumn('rr.report_id', '=', 'r.report_id')
			->where('rr.account_id', $accountId);
	}

	/**
	 * Pending reports filed since the given time that this account has not read yet.
	 * Backs the browser notifications, hence the recency window.
	 *
	 * @param string $since SQL datetime string; reports older than this are ignored.
	 */
	public function getUnreadForAccountSince(int $accountId, string $since, int $limit): array {
		// unread pending reports with their display fields
		$query = $this->unreadPendingReports($accountId)
			->select('r.report_id', 'r.post_uid', 'r.board_uid', 'r.reporter_reason', 'r.date_reported')
			->selectAs('p.no', 'post_number')
			->selectAs('b.board_title', 'board_title');

		// recent ones, newest first
		return $this->joinPostAndBoard($query)
			->where('r.date_reported', '>=', $since)
			->orderBy('r.date_reported', 'DESC')
			->limit($limit)
			->get();
	}

	/**
	 * Record that this account has seen the given reports. Re-marking an already-read report
	 * is a no-op thanks to the unique (report_id, account_id) key.
	 */
	public function markReportsRead(array $reportIds, int $accountId): void {
		if (empty($reportIds)) {
			return;
		}

		// one receipt row per report
		$rows = $this->receiptRows(array_map('intval', $reportIds), $accountId);

		// duplicates are skipped by the unique key
		$this->from($this->reportReadTable)->ignore()->insertMany($rows);
	}

	/**
	 * Receipt rows for a list of report ids.
	 *
	 * @param array $reportIds Report ids.
	 * @param int   $accountId Staff account id.
	 * @return array Rows of report_id and account_id.
	 */
	private function receiptRows(array $reportIds, int $accountId): array {
		$rows = [];

		// pair each id with the account
		foreach ($reportIds as $reportId) {
			$rows[] = ['report_id' => $reportId, 'account_id' => $accountId];
		}

		return $rows;
	}

	/** Mark every currently pending report as read for this account. */
	public function markAllPendingRead(int $accountId): void {
		// one INSERT ... SELECT, so no id list is read first or bound per row
		$this->from($this->reportReadTable)
			->ignore()
			->insertFrom(['report_id', 'account_id'], $this->pendingReceiptRows($accountId));
	}

	/**
	 * (report_id, account_id) for every pending report.
	 *
	 * @param int $accountId Reading account ID.
	 * @return queryBuilder
	 */
	private function pendingReceiptRows(int $accountId): queryBuilder {
		// pending report ids paired with the account
		return $this->pendingReportIds()->selectAs(sql::value($accountId), 'account_id');
	}
}
