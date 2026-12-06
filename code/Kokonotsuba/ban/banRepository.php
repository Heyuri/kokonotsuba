<?php

namespace Kokonotsuba\ban;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\conditionGroup;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;

/**
 * Storage for bans and warnings.
 *
 * Every timestamp here is written and compared using PHP's clock, never the database's: a DATETIME
 * written by PHP and compared against NOW() silently misreads by the offset between the two
 * whenever they disagree, which would expire bans the moment they were filed.
 *
 * Enforcement reads through findEnforceableFor(), which narrows to the rows that could possibly
 * apply — an exact address match, any wildcard pattern, or a ban tied to one of the visitor's
 * token — and leaves the wildcard comparison itself to banService. Every other query here
 * serves the admin table, which is why they all carry the same join set.
 */
class banRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $banTable,
		private readonly string $banAppealTable,
		private readonly string $accountTable,
		private readonly string $postTable,
		private readonly string $boardTable,
	) {
		parent::__construct($databaseConnection, $banTable);
		self::validateTableNames($banAppealTable, $accountTable, $postTable, $boardTable);
	}

	/**
	 * The token hash of the browser that made a post, for tying a ban to it.
	 *
	 * '' when the post recorded that the browser kept no token, null when it predates the column.
	 */
	public function findVisitorTokenHashForPost(int $postUid): ?string {
		// the post's recorded token hash
		$row = $this->from($this->postTable)->select('visitor_token_hash')->where('post_uid', $postUid)->first();

		return $row === false || $row['visitor_token_hash'] === null ? null : (string) $row['visitor_token_hash'];
	}

	/**
	 * A ban row plus the staff usernames, post number, board title and appeal counts every view wants.
	 *
	 * @return queryBuilder
	 */
	private function baseSelect(): queryBuilder {
		// ban columns, joined names and appeal tallies
		return $this->from($this->table, 'b')
			->select('b.*')
			->selectAs('fa.username', 'filed_by_username')
			->selectAs('ra.username', 'revoked_by_username')
			->selectAs('p.no', 'post_number')
			->selectAs('bo.board_title', 'board_title')
			->selectAs($this->appealsOf()->select(sql::count()), 'appeal_count')
			->selectAs($this->appealsOf(banAppealStatus::PENDING->value)->select(sql::count()), 'pending_appeal_count')
			->leftJoin($this->accountTable, 'fa', 'fa.id', '=', 'b.filed_by')
			->leftJoin($this->accountTable, 'ra', 'ra.id', '=', 'b.revoked_by')
			->leftJoin($this->postTable, 'p', 'p.post_uid', '=', 'b.post_uid')
			->leftJoin($this->boardTable, 'bo', 'bo.board_uid', '=', 'b.board_uid');
	}

	/**
	 * Address, wildcard or known token: the rows that could apply to a visitor.
	 *
	 * @param string       $ip          Visitor address.
	 * @param list<string> $tokenHashes Visitor tokens.
	 * @return conditionGroup
	 */
	private function matchesVisitor(string $ip, array $tokenHashes): conditionGroup {
		// exact address or any wildcard
		$matches = (new conditionGroup())
			->where('b.ip_pattern', $ip)
			->orWhere('b.is_wildcard', 1);

		// a ban tied to one of the tokens
		if ($tokenHashes !== []) {
			$matches->orWhereIn('b.visitor_token_hash', $tokenHashes);
		}

		return $matches;
	}

	/**
	 * Lapsed, but its expiry notice is still owed.
	 *
	 * @return conditionGroup
	 */
	private function expiryNoticeOwed(): conditionGroup {
		// never seen, never told, and a real ban
		return (new conditionGroup())
			->whereNull('b.seen_at')
			->whereNull('b.expiry_seen_at')
			->where('b.is_warning', 0)
			->where('b.is_mute', 0);
	}

	/**
	 * Rows that still hold something over this visitor: not revoked, scoped to one of the given
	 * boards, and matching either the address, any wildcard pattern, or a known token.
	 *
	 * A lapsed ban comes back too while its expiry notice is still owed - it stops nothing, but
	 * it has one interruption left in it to say so. banService tells the two apart.
	 *
	 * @param list<int>    $boardUids Board scopes to consider (the current board plus the global scope).
	 * @param list<string> $tokenHashes Token of the browser making this request, if any.
	 * @return list<banEntry>
	 */
	public function findEnforceableFor(string $ip, array $boardUids, array $tokenHashes = []): array {
		// still running, or lapsed with its notice owed
		$stillHolds = $this->notYetExpired()->orWhereExpr($this->expiryNoticeOwed());

		// unrevoked rows in scope that match the visitor, newest first
		$rows = $this->baseSelect()
			->whereNull('b.revoked_at')
			->whereExpr($stillHolds)
			->whereIn('b.board_uid', $boardUids)
			->whereExpr($this->matchesVisitor($ip, $tokenHashes))
			->orderBy('b.filed_at', 'DESC')
			->get();

		return $this->hydrateAll($rows);
	}

	/** The current moment as a DATETIME literal, on PHP's clock. */
	public static function now(): string {
		return date('Y-m-d H:i:s');
	}

	public function findById(int $banId): ?banEntry {
		// one ban by id
		$row = $this->baseSelect()->where('b.ban_id', $banId)->first();

		return $row === false ? null : banEntry::fromRow($row);
	}

	/**
	 * @param array<string, mixed> $data Column => value for the new row.
	 * @return int The new ban's id.
	 */
	public function insertBan(array $data): int {
		$this->insert($data);

		return (int) $this->lastInsertId();
	}

	/**
	 * Filters shared by listBans() and countBans().
	 *
	 * Every filter is optional and they narrow together. Anything that needs a table other than
	 * the ban table is asked as a subquery rather than a join, so the count can share this
	 * without growing joins it has no other use for.
	 *
	 * @param queryBuilder $query Query on the ban table aliased b.
	 * @param array{
	 *     banId?: int|null, boards?: list<int>, boardUid?: int|null, status?: string,
	 *     kind?: string, ip?: string, token?: string, general?: string, search?: string,
	 *     reason?: string, staff?: string, postNumber?: int|null, checkpoints?: list<string>,
	 *     dateAfter?: string, dateBefore?: string, searchAddresses?: bool
	 * } $filters
	 * @return queryBuilder The same query, narrowed.
	 */
	private function applyFilters(queryBuilder $query, array $filters): queryBuilder {
		// Addresses are hidden from staff who may not see them, so a text search must not reach
		// them either - it would answer "is this address banned" for someone who cannot ask.
		$searchAddresses = ($filters['searchAddresses'] ?? true) !== false;

		// each filter group narrows the same query
		$this->applyIdentityFilters($query, $filters, $searchAddresses);
		$this->applyStatusFilter($query, (string) ($filters['status'] ?? 'all'));
		$this->applyKindFilter($query, (string) ($filters['kind'] ?? 'all'));
		$this->applyDetailFilters($query, $filters);
		$this->applyCheckpointFilter($query, $filters['checkpoints'] ?? []);
		$this->applyDateFilters($query, $filters);
		$this->applyGeneralSearch($query, $filters, $searchAddresses);

		return $query;
	}

	/**
	 * Narrow by ban id, board scopes, exact address and token.
	 *
	 * @param queryBuilder $query           Query on the ban table aliased b.
	 * @param array        $filters         As applyFilters() takes them.
	 * @param bool         $searchAddresses Whether address filters may apply.
	 * @return void
	 */
	private function applyIdentityFilters(queryBuilder $query, array $filters, bool $searchAddresses): void {
		$banId = (int) ($filters['banId'] ?? 0);

		// one ban by id
		if ($banId > 0) {
			$query->where('b.ban_id', $banId);
		}

		$boards = $this->filterBoards($filters);

		// board scopes
		if ($boards !== []) {
			$query->whereIn('b.board_uid', $boards);
		}

		// Exact rather than a LIKE: filtering for 192.0.2.1 must not drag in 192.0.2.10.
		$ip = $searchAddresses ? trim((string) ($filters['ip'] ?? '')) : '';

		if ($ip !== '') {
			$query->where('b.ip_pattern', $ip);
		}

		$token = $searchAddresses ? trim((string) ($filters['token'] ?? '')) : '';

		// exact token
		if ($token !== '') {
			$query->where('b.visitor_token_hash', $token);
		}
	}

	/**
	 * Board scopes asked for, deduplicated.
	 *
	 * @param array $filters As applyFilters() takes them.
	 * @return list<int>
	 */
	private function filterBoards(array $filters): array {
		// boardUid is the one-scope shorthand; the filter form sends a list.
		$boards = array_map('intval', $filters['boards'] ?? []);

		if (($filters['boardUid'] ?? null) !== null) {
			$boards[] = (int) $filters['boardUid'];
		}

		return array_values(array_unique($boards));
	}

	/**
	 * Narrow by lifecycle state.
	 *
	 * @param queryBuilder $query  Query on the ban table aliased b.
	 * @param string       $status 'active', 'expired', 'revoked', 'appealed' or 'all'.
	 * @return void
	 */
	private function applyStatusFilter(queryBuilder $query, string $status): void {
		// 'all' adds nothing
		switch ($status) {
			case 'active':
				$query->whereNull('b.revoked_at')->whereExpr($this->notYetExpired());
				break;
			case 'expired':
				$query->whereNull('b.revoked_at')->whereNotNull('b.expires_at')->where('b.expires_at', '<=', self::now());
				break;
			case 'revoked':
				$query->whereNotNull('b.revoked_at');
				break;
			case 'appealed':
				$query->whereExists($this->appealsOf(banAppealStatus::PENDING->value)->select(sql::value(1)));
				break;
		}
	}

	/**
	 * Narrow to one kind of row.
	 *
	 * A warning and a mute are ban rows with a flag on them, so the table can be narrowed to
	 * one kind the same way it is narrowed to one status.
	 *
	 * @param queryBuilder $query Query on the ban table aliased b.
	 * @param string       $kind  'ban', 'warning', 'mute' or 'all'.
	 * @return void
	 */
	private function applyKindFilter(queryBuilder $query, string $kind): void {
		// 'all' adds nothing
		switch ($kind) {
			case 'ban':
				$query->where('b.is_warning', 0)->where('b.is_mute', 0);
				break;
			case 'warning':
				$query->where('b.is_warning', 1);
				break;
			case 'mute':
				$query->where('b.is_mute', 1);
				break;
		}
	}

	/**
	 * Narrow by reason text, filing staff member and post number.
	 *
	 * @param queryBuilder $query   Query on the ban table aliased b.
	 * @param array        $filters As applyFilters() takes them.
	 * @return void
	 */
	private function applyDetailFilters(queryBuilder $query, array $filters): void {
		// Any of the three reasons: which one a moderator wrote in is not something they should
		// have to remember to search it back out.
		$reason = trim((string) ($filters['reason'] ?? ''));

		if ($reason !== '') {
			$query->whereExpr($this->reasonMatches('%' . $reason . '%'));
		}

		$staff = trim((string) ($filters['staff'] ?? ''));

		// filed by a matching username
		if ($staff !== '') {
			$query->whereIn('b.filed_by', $this->staffIdsLike('%' . $staff . '%'));
		}

		$postNumber = (int) ($filters['postNumber'] ?? 0);

		// tied to a post with this number
		if ($postNumber > 0) {
			$query->whereExists($this->postNumbered($postNumber));
		}
	}

	/**
	 * Narrow to bans blocking any of the ticked checkpoints.
	 *
	 * Checkpoints are stored as the comma list the ban form built, so a ban matches when it
	 * blocks any of the ticked ones. A warning blocks nothing and so matches none of them.
	 *
	 * @param queryBuilder $query       Query on the ban table aliased b.
	 * @param array        $checkpoints Checkpoint names.
	 * @return void
	 */
	private function applyCheckpointFilter(queryBuilder $query, array $checkpoints): void {
		$checkpoints = array_filter(array_map('strval', $checkpoints));

		// nothing ticked
		if ($checkpoints === []) {
			return;
		}

		$matches = new conditionGroup();

		// any ticked checkpoint in the stored list
		foreach ($checkpoints as $checkpoint) {
			$matches->orWhereExpr(sql::fn('FIND_IN_SET', sql::value($checkpoint), 'b.checkpoints'));
		}

		$query->whereExpr($matches);
	}

	/**
	 * Narrow to a filing date range.
	 *
	 * @param queryBuilder $query   Query on the ban table aliased b.
	 * @param array        $filters As applyFilters() takes them.
	 * @return void
	 */
	private function applyDateFilters(queryBuilder $query, array $filters): void {
		$dateAfter = self::toDateBound((string) ($filters['dateAfter'] ?? ''), false);

		// lower bound
		if ($dateAfter !== null) {
			$query->where('b.filed_at', '>=', $dateAfter);
		}

		$dateBefore = self::toDateBound((string) ($filters['dateBefore'] ?? ''), true);

		// upper bound
		if ($dateBefore !== null) {
			$query->where('b.filed_at', '<=', $dateBefore);
		}
	}

	/**
	 * The catch-all field: everything the specific ones ask, asked at once. "search" is what
	 * the old single-box form called it, and links to it are still in people's histories.
	 *
	 * @param queryBuilder $query           Query on the ban table aliased b.
	 * @param array        $filters         As applyFilters() takes them.
	 * @param bool         $searchAddresses Whether the address may be searched.
	 * @return void
	 */
	private function applyGeneralSearch(queryBuilder $query, array $filters, bool $searchAddresses): void {
		$general = trim((string) ($filters['general'] ?? $filters['search'] ?? ''));

		// nothing typed
		if ($general === '') {
			return;
		}

		$pattern = '%' . $general . '%';

		// reasons or filing staff member
		$matches = $this->reasonMatches($pattern)->orWhereIn('b.filed_by', $this->staffIdsLike($pattern));

		// the address too, when the viewer may see it
		if ($searchAddresses) {
			$matches->orWhere('b.ip_pattern', 'LIKE', $pattern);
		}

		$query->whereExpr($matches);
	}

	/**
	 * Any of the three reasons LIKE a pattern.
	 *
	 * @param string $pattern LIKE pattern.
	 * @return conditionGroup
	 */
	private function reasonMatches(string $pattern): conditionGroup {
		// public, private or legacy reason
		return (new conditionGroup())
			->where('b.reason', 'LIKE', $pattern)
			->orWhere('b.public_reason', 'LIKE', $pattern)
			->orWhere('b.private_reason', 'LIKE', $pattern);
	}

	/**
	 * Account ids whose username is LIKE a pattern.
	 *
	 * @param string $pattern LIKE pattern.
	 * @return queryBuilder
	 */
	private function staffIdsLike(string $pattern): queryBuilder {
		// matching account ids
		return $this->from($this->accountTable)->select('id')->where('username', 'LIKE', $pattern);
	}

	/**
	 * Correlated probe for the ban's post having a given number.
	 *
	 * @param int $postNumber Post number.
	 * @return queryBuilder
	 */
	private function postNumbered(int $postNumber): queryBuilder {
		// the ban's post with that number
		return $this->from($this->postTable, 'fp')
			->select(sql::value(1))
			->whereColumn('fp.post_uid', '=', 'b.post_uid')
			->where('fp.no', $postNumber);
	}

	/**
	 * Correlated appeals of the outer ban row, optionally in one state.
	 *
	 * @param int|null $status Appeal status, or null for every appeal.
	 * @return queryBuilder
	 */
	private function appealsOf(?int $status = null): queryBuilder {
		// appeals on the outer ban
		$appeals = $this->from($this->banAppealTable, 'ap')->whereColumn('ap.ban_id', '=', 'b.ban_id');

		// one state only
		if ($status !== null) {
			$appeals->where('ap.status', $status);
		}

		return $appeals;
	}

	/**
	 * No expiry, or an expiry still to come.
	 *
	 * @return conditionGroup
	 */
	private function notYetExpired(): conditionGroup {
		// open-ended or future expiry
		return (new conditionGroup())
			->whereNull('b.expires_at')
			->orWhere('b.expires_at', '>', self::now());
	}

	/**
	 * One end of a date range as the ban table stores its timestamps.
	 *
	 * A date names a whole day, so the upper bound is its last second rather than its first.
	 */
	private static function toDateBound(string $date, bool $isUpper): ?string {
		$date = trim($date);

		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
			return null;
		}

		return $date . ($isUpper ? ' 23:59:59' : ' 00:00:00');
	}

	/**
	 * @param array $filters As applyFilters() takes them.
	 * @return list<banEntry>
	 */
	public function listBans(array $filters, int $limit, int $offset): array {
		// one page, newest first
		$query = $this->baseSelect()
			->orderBy('b.filed_at', 'DESC')
			->orderBy('b.ban_id', 'DESC')
			->limit(max(1, $limit), max(0, $offset));

		return $this->hydrateAll($this->applyFilters($query, $filters)->get());
	}

	/** @param array $filters As applyFilters() takes them. */
	public function countBans(array $filters): int {
		// matching rows on the bare table
		$query = $this->from($this->table, 'b')->select(sql::count());

		return (int) $this->applyFilters($query, $filters)->value();
	}

	/**
	 * Lift the given bans, ignoring any that were already lifted.
	 *
	 * @param list<int> $banIds
	 * @return list<banEntry> The rows that were actually revoked, for the action log.
	 */
	public function revokeBans(array $banIds, ?int $accountId): array {
		if ($banIds === []) {
			return [];
		}

		// the given bans not yet lifted
		$revoked = $this->hydrateAll($this->baseSelect()
			->whereIn('b.ban_id', $banIds)
			->whereNull('b.revoked_at')
			->get());

		if ($revoked === []) {
			return [];
		}

		$ids = array_map(fn(banEntry $ban): int => $ban->id, $revoked);

		// lift exactly those
		$this->from()
			->whereIn('ban_id', $ids)
			->update(['revoked_at' => self::now(), 'revoked_by' => $accountId]);

		return $revoked;
	}

	/**
	 * Apply an edit to an existing ban.
	 *
	 * @param array<string, mixed> $data Column => value for the columns being changed.
	 */
	public function updateBan(int $banId, array $data): void {
		if ($data === []) {
			return;
		}

		$this->updateWhere($data, 'ban_id', $banId);
	}

	/**
	 * Public ban notices for a batch of posts, keyed by post UID.
	 *
	 * The notice is rendered under the post from here rather than written into its comment, so
	 * editing a ban's public reason changes what every reader sees. The notice outlives the ban,
	 * whether it expires or is revoked.
	 *
	 * @param list<int> $postUids
	 * @return array<int, string>
	 */
	public function findPublicReasonsForPosts(array $postUids): array {
		if ($postUids === []) {
			return [];
		}

		// non-empty public reasons, oldest first so later ones win
		$rows = $this->from()
			->select('post_uid', 'public_reason')
			->whereNotNull('public_reason')
			->where('public_reason', '<>', '')
			->whereIn('post_uid', $postUids)
			->orderBy('filed_at', 'ASC')
			->get();

		$reasons = [];

		foreach ($rows as $row) {
			$reasons[(int) $row['post_uid']] = (string) $row['public_reason'];
		}

		return $reasons;
	}

	/**
	 * Throw away mutes that have lapsed.
	 *
	 * A mute is a short automatic ban filed in bulk during a flood; once it is over it is only
	 * clutter in the table, and nothing hangs off it (mutes cannot be appealed).
	 *
	 * @return int Rows removed.
	 */
	public function deleteExpiredMutes(): int {
		// lapsed mutes
		return $this->from()
			->where('is_mute', 1)
			->whereNotNull('expires_at')
			->where('expires_at', '<=', self::now())
			->delete();
	}

	/**
	 * Move a ban's expiry, used when an appeal is approved with a reduced sentence.
	 *
	 * An expiry that has not passed yet takes the notice back with it: the ban runs again, so the
	 * telling it owes when it next lapses has not happened.
	 */
	public function setExpiry(int $banId, ?int $expiresAt): void {
		$stillToCome = $expiresAt === null || $expiresAt > time();

		$assignments = ['expires_at' => $expiresAt === null ? null : date('Y-m-d H:i:s', $expiresAt)];

		// the notice is owed again
		if ($stillToCome) {
			$assignments['expiry_seen_at'] = null;
		}

		$this->from()->where('ban_id', $banId)->update($assignments);
	}

	/**
	 * Record that the banned party has now seen the ban, and whether their browser carried a
	 * token cookie when they did. Only the first sighting is kept.
	 */
	public function markSeen(int $banId, bool $withCookies): void {
		// first sighting only
		$this->from()
			->where('ban_id', $banId)
			->whereNull('seen_at')
			->update(['seen_at' => self::now(), 'seen_cookies' => $withCookies ? 1 : 0]);
	}

	/**
	 * Record that the banned party has now been told this ban ran out, which is what lets go of
	 * it. Only the first telling is kept.
	 */
	public function markExpirySeen(int $banId): void {
		// first telling only
		$this->from()
			->where('ban_id', $banId)
			->whereNull('expiry_seen_at')
			->update(['expiry_seen_at' => self::now()]);
	}

	/**
	 * Active, non-warning bans matching this address, for the user's own ban page.
	 *
	 * Unlike findEnforceableFor() this is not scoped to a board — the ban page shows everything
	 * currently held against the visitor.
	 *
	 * @param list<string> $tokenHashes
	 * @return list<banEntry>
	 */
	public function findVisibleFor(string $ip, array $tokenHashes = []): array {
		// unrevoked rows matching the visitor, newest first
		$rows = $this->baseSelect()
			->whereNull('b.revoked_at')
			->whereExpr($this->matchesVisitor($ip, $tokenHashes))
			->orderBy('b.filed_at', 'DESC')
			->get();

		return $this->hydrateAll($rows);
	}

	/** @return list<banEntry> */
	private function hydrateAll(array $rows): array {
		return array_map(fn(array $row): banEntry => banEntry::fromRow($row), $rows);
	}
}
