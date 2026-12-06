<?php

namespace Kokonotsuba\log_in;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\conditionGroup;
use Kokonotsuba\database\query\sql;
use Kokonotsuba\database\query\sqlExpr;

/**
 * Ledger of failed staff logins.
 *
 * Two flags decide what a row is still good for:
 *  - `counted`  the failure still counts toward a lockout. Cleared by a successful login, so a
 *               staff member who eventually gets in is not held to their own typos.
 *  - `notified` the account holder has been shown the failure in the admin warning. Survives
 *               `counted` being cleared, which is the whole point: they get told about the
 *               attempts made against them even though they just logged in fine.
 *
 * Every window is measured in SQL against NOW(), never against PHP's clock, so a database in a
 * different time zone to the web server cannot skew a lockout.
 */
class loginAttemptRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $loginAttemptTable
	) {
		parent::__construct($databaseConnection, $loginAttemptTable);
	}

	/**
	 * Record one failed login.
	 *
	 * @param string   $username  Username exactly as typed.
	 * @param int|null $accountId Account it resolved to, null when no such account exists.
	 * @param string   $ip        Client IP.
	 * @param string   $userAgent Client user-agent, truncated to the column width.
	 * @return void
	 */
	public function recordFailure(string $username, ?int $accountId, string $ip, string $userAgent): void {
		$this->insert([
			'username' => mb_substr($username, 0, 255),
			'username_key' => $this->normalizeUsername($username),
			'account_id' => $accountId,
			'ip' => mb_substr($ip, 0, 45),
			'user_agent' => $userAgent === '' ? null : mb_substr($userAgent, 0, 255),
		]);
	}

	/**
	 * Count still-counting failures against a username inside the window.
	 *
	 * @param string $username      Username as typed; matched case-insensitively.
	 * @param int    $windowSeconds How far back to look.
	 * @return array{count:int, secondsSinceLast:?int}
	 */
	public function failureStatsForUsername(string $username, int $windowSeconds): array {
		return $this->failureStats('username_key', $this->normalizeUsername($username), $windowSeconds);
	}

	/**
	 * Count still-counting failures against an account inside the window: every failure typed as
	 * this username, and every failure that resolved to the account under any spelling the
	 * database collation folds onto it (so 'ádmin' shares 'admin''s counter).
	 *
	 * @param string   $username      Username as typed.
	 * @param int|null $accountId     Account the username resolved to, null when none.
	 * @param int      $windowSeconds How far back to look.
	 * @return array{count:int, secondsSinceLast:?int}
	 */
	public function failureStatsForAccount(string $username, ?int $accountId, int $windowSeconds): array {
		return $this->failureStatsMatching($this->accountMatch($username, $accountId), $windowSeconds);
	}

	/**
	 * After a successful login, the account's failures stop counting, from every address. The IP's
	 * failures against other accounts keep counting, so logging in to one account does not reset
	 * a spray against the rest.
	 *
	 * @param string $username  Username as typed.
	 * @param int    $accountId Account that authenticated.
	 * @return void
	 */
	public function clearCountedForLogin(string $username, int $accountId): void {
		// every failure against the account, from any address
		$this->from()
			->whereExpr($this->accountMatch($username, $accountId))
			->where('counted', 1)
			->update(['counted' => 0]);
	}

	/**
	 * (username_key = key OR account_id = id): the failures that count against one account.
	 *
	 * @param string   $username  Username as typed.
	 * @param int|null $accountId Resolved account, null when none.
	 * @return conditionGroup
	 */
	private function accountMatch(string $username, ?int $accountId): conditionGroup {
		// as typed, case folded
		$match = (new conditionGroup())->where('username_key', $this->normalizeUsername($username));

		// any spelling that reached the account
		if ($accountId !== null) {
			$match->orWhere('account_id', $accountId);
		}

		return $match;
	}

	/**
	 * Count still-counting failures from an IP inside the window, across every username it tried.
	 *
	 * @param string $ip            Client IP.
	 * @param int    $windowSeconds How far back to look.
	 * @return array{count:int, secondsSinceLast:?int}
	 */
	public function failureStatsForIp(string $ip, int $windowSeconds): array {
		return $this->failureStats('ip', $ip, $windowSeconds);
	}

	/**
	 * Stop a username's failures counting toward a lockout, after it authenticates successfully.
	 *
	 * @param string $username Username as typed.
	 * @return void
	 */
	public function clearCountedForUsername(string $username): void {
		$this->updateWhere(['counted' => 0], 'username_key', $this->normalizeUsername($username));
	}

	/**
	 * Stop an IP's failures counting toward a lockout, after someone authenticates from it.
	 *
	 * @param string $ip Client IP.
	 * @return void
	 */
	public function clearCountedForIp(string $ip): void {
		$this->updateWhere(['counted' => 0], 'ip', $ip);
	}

	/**
	 * Summarize the failures an account has not been warned about yet.
	 *
	 * @param int $accountId Account primary key.
	 * @return array{count:int, addresses:int, lastAttempt:?string}
	 */
	public function pendingWarningForAccount(int $accountId): array {
		// totals over the account's unwarned failures
		$row = $this->from()
			->selectAs(sql::count(), 'failures')
			->selectAs(sql::countDistinct('ip'), 'addresses')
			->selectAs(sql::max('attempted_at'), 'last_attempt')
			->where('account_id', $accountId)
			->where('notified', 0)
			->first();

		return [
			'count' => (int)($row['failures'] ?? 0),
			'addresses' => (int)($row['addresses'] ?? 0),
			'lastAttempt' => $row['last_attempt'] ?? null,
		];
	}

	/**
	 * Mark an account's outstanding failures as warned about, so the notice shows once.
	 *
	 * @param int $accountId Account primary key.
	 * @return void
	 */
	public function markNotifiedForAccount(int $accountId): void {
		// flag the outstanding rows
		$this->from()
			->where('account_id', $accountId)
			->where('notified', 0)
			->update(['notified' => 1]);
	}

	/**
	 * Drop rows older than the retention period, keeping the ledger from growing without bound.
	 *
	 * @param int $retentionDays Age past which a row is discarded.
	 * @return void
	 */
	public function pruneOlderThan(int $retentionDays): void {
		$days = max(1, $retentionDays);

		// rows older than the cutoff
		$this->from()
			->where('attempted_at', '<', $this->nowMinus($days, 'DAY'))
			->delete();
	}

	/**
	 * @param string $column        Indexed column to group the failures by.
	 * @param string $value         Value to match.
	 * @param int    $windowSeconds How far back to look.
	 * @return array{count:int, secondsSinceLast:?int}
	 */
	private function failureStats(string $column, string $value, int $windowSeconds): array {
		return $this->failureStatsMatching((new conditionGroup())->where($column, $value), $windowSeconds);
	}

	/**
	 * @param conditionGroup $who           Which failures to count.
	 * @param int            $windowSeconds How far back to look.
	 * @return array{count:int, secondsSinceLast:?int}
	 */
	private function failureStatsMatching(conditionGroup $who, int $windowSeconds): array {
		$seconds = max(1, $windowSeconds);

		// seconds between the latest failure and now
		$sinceLast = sql::fn('TIMESTAMPDIFF', sql::keyword('SECOND'), sql::max('attempted_at'), sql::now());

		// still-counting failures inside the window
		$row = $this->from()
			->selectAs(sql::count(), 'failures')
			->selectAs($sinceLast, 'seconds_since_last')
			->whereExpr($who)
			->where('counted', 1)
			->where('attempted_at', '>', $this->nowMinus($seconds, 'SECOND'))
			->first();

		return [
			'count' => (int)($row['failures'] ?? 0),
			'secondsSinceLast' => isset($row['seconds_since_last']) && $row['seconds_since_last'] !== null
				? (int)$row['seconds_since_last']
				: null,
		];
	}

	/**
	 * NOW() minus an interval, measured on the database clock.
	 *
	 * @param int    $amount Interval length.
	 * @param string $unit   Interval unit keyword (DAY, SECOND...).
	 * @return sqlExpr
	 */
	private function nowMinus(int $amount, string $unit): sqlExpr {
		return sql::op(sql::now(), '-', sql::interval($amount, $unit));
	}

	/** Fold a username to its lookup key so case variants share one lockout counter. */
	private function normalizeUsername(string $username): string {
		return mb_substr(mb_strtolower(trim($username)), 0, 255);
	}
}
