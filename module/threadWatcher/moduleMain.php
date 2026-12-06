<?php

namespace Kokonotsuba\Modules\threadWatcher;

use Kokonotsuba\board\board;
use Kokonotsuba\board\overboardBoardFilter;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\module_classes\abstractModuleMain;
use Kokonotsuba\module_classes\traits\listeners\IncludeScriptTrait;
use Kokonotsuba\module_classes\traits\listeners\ModuleHeaderListenerTrait;
use Kokonotsuba\module_classes\traits\listeners\OpeningPostListenerTrait;
use Kokonotsuba\module_classes\traits\listeners\TopLinksListenerTrait;
use Kokonotsuba\post\FlagHelper;
use Kokonotsuba\post\Post;

use function Kokonotsuba\libraries\_T;
use function Kokonotsuba\libraries\searchBoardArrayForBoard;
use function Puchiko\json\renderJsonPage;
use function Puchiko\json\renderJsonErrorPage;
use function Puchiko\strings\sanitizeStr;

require_once __DIR__ . '/threadWatcherRepository.php';

class moduleMain extends abstractModuleMain {
	use IncludeScriptTrait;
	use ModuleHeaderListenerTrait;
	use OpeningPostListenerTrait;
	use TopLinksListenerTrait;

	/** Max characters for a generated thread label (subject / comment preview / filename). */
	private const LABEL_MAX_LENGTH = 25;

	/** oldThread's own fallback, used when a board's config has no reply age limit stored. */
	private const DEFAULT_REPLY_LIMIT_HOURS = 336;

	/** @var array<int,int> Reply age limit in hours per board, read once per request. */
	private array $replyLimitHours = [];

	/**
	 * Max watched threads answered for in one poll (and the matching cap on the seen-count
	 * list). The client sends its most recently watched threads first, so this bounds the
	 * query work without silently dropping whichever threads happened to sort last.
	 */
	private const MAX_WATCHED_THREADS = 300;

	/**
	 * Max own-post tokens read from one poll. The client sends its newest posts first and
	 * caps itself to the same number, so the quote-count query stays bounded and the
	 * request URI can't grow with the poster's history.
	 */
	private const MAX_OWN_POSTS = 300;

	/**
	 * Inline SVG for the watch toggle: a regular 5-pointed star in a 24x24 viewBox.
	 * Rendered hollow (CSS stroke, no fill) by default; the ".twStarWatched" class the
	 * client adds fills it in. A single geometry serves both states so they line up.
	 */
	private const WATCH_STAR_SVG =
		// The viewBox is padded above the star (min-y = -2, so the coordinate window is
		// y = -2..22 while the star spans y = 2..20). Since it stays square it renders at
		// the same size but lower in its box, adding empty space on top so the star lines
		// up with the checkbox next to it instead of sitting a touch high.
		'<svg class="threadWatchStarIcon" viewBox="0 -2 24 24" width="20" height="20" aria-hidden="true" focusable="false">'
		. '<path d="M12 2L14.35 8.76L21.51 8.91L15.8 13.24L17.88 20.09L12 16L6.12 20.09L8.2 13.24L2.49 8.91L9.65 8.76Z"/>'
		. '</svg>';

	public function getName(): string {
		return 'Thread watcher';
	}

	public function getVersion(): string {
		return '1.0';
	}

	public function initialize(): void {
		// The watcher window is opened from a top-link in the admin bar.
		$this->listenTopLinks('onRenderTopLinks');
		$this->registerScript('threadWatcher.js?v=29');
		$this->listenModuleHeader('onGenerateModuleHeader');
		$this->listenOpeningPost('onRenderOpeningPost');
	}

	/**
	 * Batch counts endpoint, polled with POST so a whole watch list fits in one request:
	 *   ?mode=module&load=threadWatcher&pageName=counts
	 *   thread_uids=a,b&stamps=a:stamp,b:stamp&you=board:no,...&seen=a:n,...&qseen=a:n,...
	 *
	 * Every listed thread is checked for deletion and closure. Only threads whose stamp
	 * differs from the client's get the per-post work, so a poll without stamps is a full sync.
	 *
	 * Each returned thread has: post_count, board_title, label, url, quote_count,
	 * first_unread_no, first_unread_quote_no, stamp and closed.
	 */
	public function ModulePage(): void {
		// The poll endpoint is the only page here.
		$pageName = $this->moduleContext->request->getParameter('pageName', 'GET', '');

		// Anything else is a bad link.
		if ($pageName !== 'counts') {
			renderJsonErrorPage('Not found', 404);
		}

		// The response is specific to this visitor's watch list, own posts and read counts.
		header('Cache-Control: no-store');

		// Answer the poll.
		renderJsonPage($this->buildPollResponse());
	}

	/** Build the whole poll answer: watched threads plus any new-thread alerts. */
	private function buildPollResponse(): array {
		// One repository serves the whole poll.
		$repo = $this->createRepository();
		// Used to skip the board's placeholder comment in labels.
		$defaultComment = (string) $this->getConfig('DEFAULT_NOCOMMENT', '');
		// The watch list as sent, sanitized and capped.
		$threadUids = $this->parseThreadUids($this->pollParameter('thread_uids'));

		// Watched-thread counts and quote-replies.
		$response = $this->buildWatchedThreads($repo, $threadUids, $defaultComment);

		// New-thread alerts across listed, non-blacklisted boards.
		if ($this->pollParameter('newthreads') !== '') {
			$response['newThreads'] = $this->buildNewThreads($repo, $defaultComment);
		}

		return $response;
	}

	/** Read one poll field from the body or the query string, as a string. */
	private function pollParameter(string $name): string {
		// Null source: query string first, then POST body.
		$value = $this->moduleContext->request->getParameter($name, null, '');
		
		// An array-shaped field (name[]=x) is treated as absent.
		return is_string($value) ? $value : '';
	}

	/** Build the watcher repository from this install's table names. */
	private function createRepository(): threadWatcherRepository {
		// Logical names resolved for this install.
		$tableNames = $this->moduleContext->getTableNames();

		return new threadWatcherRepository(
			databaseConnection::getInstance(),
			$tableNames['THREAD_TABLE'],
			$tableNames['POST_TABLE'],
			$tableNames['DELETED_POSTS_TABLE'],
			$tableNames['BOARD_TABLE'],
			$tableNames['FILE_TABLE'],
			$tableNames['QUOTE_LINK_TABLE']
		);
	}

	/**
	 * Check every watched thread cheaply, then do the per-post work for changed ones only.
	 *
	 * @param string[] $threadUids
	 * @return array{threads: array, deleted: string[]}
	 */
	private function buildWatchedThreads(threadWatcherRepository $repo, array $threadUids, string $defaultComment): array {
		// Nothing watched: skip the queries.
		if (empty($threadUids)) {
			return ['threads' => [], 'deleted' => []];
		}

		// One cheap row per thread that still exists.
		$stateRows = $repo->batchGetThreadState($threadUids);
		// Stamp, closure and whether each thread needs refreshing.
		$states = $this->resolveThreadStates($stateRows);

		return [
			'threads' => $this->buildThreadDetails($repo, $states, $defaultComment),
			// Any requested UID without a state row is deleted or non-existent.
			'deleted' => array_values(array_diff($threadUids, array_keys($states))),
		];
	}

	/**
	 * Work out each thread's stamp, closure and whether it needs refreshing.
	 *
	 * @return array<string,array{stamp: string, closed: bool, refresh: bool}>
	 */
	private function resolveThreadStates(array $stateRows): array {
		// What the client already holds, per thread.
		$clientStamps = $this->parseStamps($this->pollParameter('stamps'));

		// Filled in per thread below.
		$states = [];
		foreach ($stateRows as $row) {
			$states[(string) $row['thread_uid']] = $this->resolveThreadState($row, $clientStamps);
		}

		return $states;
	}

	/**
	 * Resolve one thread's stamp, closure and whether it needs refreshing.
	 *
	 * @param array $row          One batchGetThreadState() row.
	 * @param array $clientStamps thread_uid => stamp the client already holds.
	 * @return array{stamp: string, closed: bool, refresh: bool}
	 */
	private function resolveThreadState(array $row, array $clientStamps): array {
		// Changes whenever the thread gets a reply.
		$stamp = $this->buildThreadStamp($row);

		// Closed threads leave the client's poll list once it hears about them.
		$closed = $this->isThreadClosed($row);

		// What the client last saw for this thread, if anything.
		$clientStamp = $clientStamps[(string) $row['thread_uid']] ?? '';

		return [
			'stamp'   => $stamp,
			'closed'  => $closed,
			'refresh' => $closed || $clientStamp !== $stamp,
		];
	}

	/**
	 * A thread's change stamp: its last reply time as 14 digits, plus "-{newest post no}" while
	 * it was replied to recently, since two replies can land in the same second. The suffix
	 * dropping off later costs one extra refresh, not a missed reply.
	 *
	 * @param array $row One batchGetThreadState() row.
	 * @return string
	 */
	private function buildThreadStamp(array $row): string {
		// The last reply time, as digits.
		$stamp = (string) preg_replace('/\D+/', '', (string) $row['last_reply_time']);

		// Only set for recently replied threads.
		$recentMaxNo = $row['recent_max_no'] ?? null;

		return $recentMaxNo === null ? $stamp : $stamp . '-' . (int) $recentMaxNo;
	}

	/** Whether a thread can no longer be replied to: locked, or past its board's age limit. */
	private function isThreadClosed(array $row): bool {
		// lockThread keeps its flag on the OP.
		$flags = new FlagHelper((string) $row['status']);

		// A locked thread needs no age check.
		if ($flags->value('stop')) {
			return true;
		}

		return $this->isPastReplyAgeLimit((int) $row['boardUID'], (string) $row['thread_created_time']);
	}

	/** The same age test oldThread applies to replies, for a thread on any board. */
	private function isPastReplyAgeLimit(int $boardUid, string $createdTime): bool {
		// Zero means this board has no limit.
		$limitHours = $this->getReplyLimitHours($boardUid);
		if ($limitHours <= 0) {
			return false;
		}

		// An unreadable creation time can't be judged old.
		$createdAt = strtotime($createdTime);
		if ($createdAt === false) {
			return false;
		}

		return (time() - $createdAt) >= $limitHours * 3600;
	}

	/** A board's reply age limit in hours, 0 when none applies. Read once per board per request. */
	private function getReplyLimitHours(int $boardUid): int {
		// Boards repeat heavily across a watch list.
		if (!isset($this->replyLimitHours[$boardUid])) {
			$this->replyLimitHours[$boardUid] = $this->readReplyLimitHours($boardUid);
		}

		return $this->replyLimitHours[$boardUid];
	}

	/** Read a board's reply age limit from its config, 0 when oldThread is off there. */
	private function readReplyLimitHours(int $boardUid): int {
		// The thread may live on any board.
		$board = searchBoardArrayForBoard($boardUid);

		// No board, or the module is off: no limit is enforced.
		if ($board === null || !$board->getConfigValue('ModuleList.oldThread', false)) {
			return 0;
		}

		return (int) $board->getConfigValue('modules.oldThread.THREAD_REPLY_TIME_LIMIT', self::DEFAULT_REPLY_LIMIT_HOURS);
	}

	/** Build the per-thread answers for the threads that need refreshing. */
	private function buildThreadDetails(threadWatcherRepository $repo, array $states, string $defaultComment): array {
		// Only these get per-post work.
		$uids = $this->selectThreadsToRefresh($states);

		// A quiet poll ends here.
		if (empty($uids)) {
			return [];
		}

		// The caller's own posts, for quote detection.
		$ownPosts = $this->parseOwnPosts($this->pollParameter('you'));
		// Live post counts, labels and links.
		$rows = $repo->batchGetThreadMeta($uids);
		// Replies quoting the caller, per thread.
		$quoteCounts = $repo->batchGetQuoteCounts($uids, $ownPosts);
		// First unread post per thread.
		$firstUnread = $this->resolveFirstUnread($repo, $rows);
		// First unread quoting post per thread.
		$firstUnreadQuote = $this->resolveFirstUnreadQuote($repo, $quoteCounts, $ownPosts);

		// Filled in per thread below.
		$details = [];
		foreach ($rows as $row) {
			$details[(string) $row['thread_uid']] = $this->formatThreadDetail($row, $states, $quoteCounts, $firstUnread, $firstUnreadQuote, $defaultComment);
		}

		return $details;
	}

	/** Pick the UIDs flagged for refreshing, as strings. */
	private function selectThreadsToRefresh(array $states): array {
		// Filled in per thread below.
		$uids = [];
		foreach ($states as $uid => $state) {
			if ($state['refresh']) {
				$uids[] = (string) $uid;
			}
		}

		return $uids;
	}

	/** Resolve first-unread post numbers for the refreshed threads that have unread posts. */
	private function resolveFirstUnread(threadWatcherRepository $repo, array $rows): array {
		// How far each client has read.
		$seenMap = $this->parseSeen($this->pollParameter('seen'));

		// Filled in per thread below.
		$offsets = [];
		foreach ($rows as $row) {
			$uid = (string) $row['thread_uid'];
			// Fully read threads (the common case) need no lookup.
			if (isset($seenMap[$uid]) && $seenMap[$uid] < (int) $row['post_count']) {
				// Live posts newer than the first unread one.
				$offsets[$uid] = (int) $row['post_count'] - $seenMap[$uid] - 1;
			}
		}

		return $repo->batchGetFirstUnreadNo($offsets);
	}

	/** Resolve first-unread quote numbers for the threads with quotes the client hasn't seen. */
	private function resolveFirstUnreadQuote(threadWatcherRepository $repo, array $quoteCounts, array $ownPosts): array {
		// How many quotes each client has already seen.
		$quoteSeenMap = $this->parseSeen($this->pollParameter('qseen'));

		// Filled in per thread below.
		$quoteSeenScoped = [];
		foreach ($quoteCounts as $uid => $count) {
			if (isset($quoteSeenMap[$uid]) && $quoteSeenMap[$uid] < $count) {
				$quoteSeenScoped[$uid] = $quoteSeenMap[$uid];
			}
		}

		return $repo->batchGetFirstUnreadQuoteNo($quoteSeenScoped, $ownPosts);
	}

	/** Shape one refreshed thread for the client. */
	private function formatThreadDetail(array $row, array $states, array $quoteCounts, array $firstUnread, array $firstUnreadQuote, string $defaultComment): array {
		$uid = (string) $row['thread_uid'];
		// Each thread's link is built from its own board, so a thread on another subdomain
		// keeps pointing at that subdomain whichever board the list is read on.
		$threadBoard = searchBoardArrayForBoard((int) $row['boardUID']);

		return [
			'post_count'  => (int) $row['post_count'],
			'board_title' => (string) $row['board_title'],
			'label'       => $this->buildThreadLabel(
				(string) $row['subject'],
				(string) $row['comment'],
				(string) $row['op_file_name'],
				$defaultComment
			),
			'url'         => $threadBoard !== null
				? $this->absoluteThreadUrl(
					$threadBoard->getBoardThreadURL((int) $row['post_op_number']),
					$threadBoard
				)
				: null,
			'quote_count' => $quoteCounts[$uid] ?? 0,
			// Post number of the first unread reply (null when nothing is unread).
			'first_unread_no' => isset($firstUnread[$uid]) ? (int) $firstUnread[$uid] : null,
			// Post number of the first unread reply quoting the caller (null when none).
			'first_unread_quote_no' => $firstUnreadQuote[$uid] ?? null,
			// Sent back on later polls to skip this thread while it is unchanged.
			'stamp'  => $states[$uid]['stamp'],
			// A closed thread is greyed out and dropped from background polls.
			'closed' => $states[$uid]['closed'],
		];
	}

	/**
	 * Build the new-threads payload: the newest thread time (high-water marker) and any
	 * threads created since the client's last marker. Boards on the user's overboard
	 * blacklist are excluded server-side.
	 */
	private function buildNewThreads(threadWatcherRepository $repo, string $defaultComment): array {
		$blacklist = $this->getBoardBlacklist();
		$since = $this->pollParameter('since');

		// First run (or malformed marker): seed silently with the current newest time.
		if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $since)) {
			return ['latest' => $repo->getLatestThreadTime(), 'items' => []];
		}

		// Items to notify about are blacklist-filtered, but the marker advances past every
		// board (blacklist included) so a re-enabled board doesn't replay its backlog.
		$rows = $repo->getNewThreadsSince($since, $blacklist, 25);
		// The marker never moves backwards: deleting the newest thread would otherwise lower
		// it, and restoring that thread would then announce it as new a second time.
		$latest = $repo->getLatestThreadTime();
		if ($latest === '' || $latest < $since) {
			$latest = $since;
		}

		$items = [];
		foreach ($rows as $row) {
			// Each thread's link is built from its own board, whose config carries that board's
			// WEBSITE_URL — a board on its own subdomain must not be linked on this board's host.
			$threadBoard = searchBoardArrayForBoard((int) $row['boardUID']);
			if ($threadBoard === null) {
				continue;
			}

			$items[] = [
				'board_uid'      => (int) $row['boardUID'],
				'board_title'    => (string) $row['board_title'],
				'thread_uid'     => (string) $row['thread_uid'],
				// OP post number, so the client can skip notifying for its own new threads.
				'post_op_number' => (int) $row['post_op_number'],
				'label'       => $this->buildThreadLabel(
					(string) $row['subject'],
					(string) $row['comment'],
					(string) $row['op_file_name'],
					$defaultComment
				),
				'url'         => $this->absoluteThreadUrl(
					$threadBoard->getBoardThreadURL((int) $row['post_op_number']),
					$threadBoard
				),
			];
		}

		return ['latest' => $latest, 'items' => $items];
	}

	/**
	 * Anchor a board's thread URL to the host that board is actually served from.
	 *
	 * board::getBoardThreadURL() already builds its URL from the target board's own config,
	 * whose WEBSITE_URL carries that board's subdomain — but only when WEBSITE_URL is
	 * absolute. On the default relative WEBSITE_URL ('/') there is no host to attach a
	 * subdomain to, so every board's URL comes out host-relative and the browser resolves it
	 * against whichever subdomain the reader happens to be on: a notification for a thread on
	 * cgi.example.net, opened while reading dis.example.net, lands on dis.example.net.
	 *
	 * The watcher's URLs cross boards by nature (new-thread alerts and the watch list both
	 * span the whole site), so root-relative ones are given an explicit host here. The site's
	 * base host is the current request's host with the *current* board's subdomain label
	 * removed — we know exactly which label was prepended, so nothing is guessed — and the
	 * target board's subdomain is then put back on top of it.
	 *
	 * Anything already absolute is returned untouched, so an install with an absolute
	 * WEBSITE_URL keeps the URLs the board itself built.
	 */
	private function absoluteThreadUrl(string $url, board $threadBoard): string {
		// Only a root-relative URL can be given a host without guessing at a base path.
		if (!str_starts_with($url, '/') || str_starts_with($url, '//')) {
			return $url;
		}

		$request = $this->moduleContext->request;
		$host = strtolower($request->getHttpHost());

		// No Host header (a CLI context): nothing to anchor to, so leave the URL alone.
		if ($host === '') {
			return $url;
		}

		$currentSubdomain = $this->moduleContext->board->getBoardSubdomain();
		if ($currentSubdomain !== '') {
			// The board is being read from a host that doesn't carry its subdomain label (an
			// alias, or an IP). Stripping nothing and prepending the target's label would
			// invent a host that doesn't exist, so leave the URL root-relative instead.
			if (!str_starts_with($host, $currentSubdomain . '.')) {
				return $url;
			}
			$host = substr($host, strlen($currentSubdomain) + 1);
		}

		$threadSubdomain = $threadBoard->getBoardSubdomain();
		if ($threadSubdomain !== '') {
			$host = $threadSubdomain . '.' . $host;
		}

		return ($request->isHttps() ? 'https' : 'http') . '://' . $host . $url;
	}

	/** Read the user's overboard board blacklist (cookie) as an array of board UIDs. */
	private function getBoardBlacklist(): array {
		$cookieService = $this->moduleContext->getContainer()->get('cookieService');
		return overboardBoardFilter::parseCookie((string) $cookieService->get(overboardBoardFilter::COOKIE_NAME, ''));
	}

	/** Parse, sanitize and cap the comma-separated list of watched thread UIDs. */
	private function parseThreadUids(string $raw): array {
		if ($raw === '') {
			return [];
		}

		$threadUids = [];
		foreach (array_slice(explode(',', $raw), 0, self::MAX_WATCHED_THREADS) as $part) {
			$uid = trim($part);
			// thread_uid is VARCHAR(255); allow alphanumeric, dash, underscore only
			if ($uid !== '' && preg_match('/^[a-zA-Z0-9_\-]{1,255}$/', $uid)) {
				$threadUids[] = $uid;
			}
		}
		return $threadUids;
	}

	/**
	 * Parse the client's per-thread seen counts from a "uid:count,uid:count,..." list into a
	 * thread_uid => count map. Counts how many posts (OP + replies) the client has already read.
	 *
	 * @return array<string,int>
	 */
	private function parseSeen(string $raw): array {
		// Counts are small non-negative integers.
		return array_map('intval', $this->parseUidPairs($raw, '/^\d{1,9}$/'));
	}

	/**
	 * Parse the client's per-thread stamps from a "uid:stamp,uid:stamp,..." list.
	 *
	 * @return array<string,string> thread_uid => stamp
	 */
	private function parseStamps(string $raw): array {
		// A stamp is a timestamp reduced to its 14 digits, with an optional "-{post no}".
		return $this->parseUidPairs($raw, '/^\d{14}(?:-\d{1,10})?$/');
	}

	/**
	 * Parse a capped "uid:value,uid:value,..." list, skipping malformed entries.
	 *
	 * @return array<string,string>
	 */
	private function parseUidPairs(string $raw, string $valuePattern): array {
		// Empty field, empty map.
		if ($raw === '') {
			return [];
		}

		// Capped to keep the work per poll bounded.
		$parts = array_slice(explode(',', $raw), 0, self::MAX_WATCHED_THREADS);

		// Filled in per entry below.
		$pairs = [];
		foreach ($parts as $part) {
			$this->addUidPair($pairs, $part, $valuePattern);
		}

		return $pairs;
	}

	/** Add one "uid:value" entry to the map when both halves are well formed. */
	private function addUidPair(array &$pairs, string $part, string $valuePattern): void {
		// Split on the first colon only.
		$bits = explode(':', trim($part), 2);
		if (count($bits) !== 2) {
			return;
		}

		$uid = trim($bits[0]);
		$value = trim($bits[1]);
		// thread_uid is VARCHAR(255) of alphanumerics, dashes and underscores.
		$uidIsValid = preg_match('/^[a-zA-Z0-9_\-]{1,255}$/', $uid) === 1;
		// The value's shape depends on the list.
		$valueIsValid = preg_match($valuePattern, $value) === 1;

		if ($uidIsValid && $valueIsValid) {
			$pairs[$uid] = $value;
		}
	}

	/**
	 * Parse the caller's own posts from a "board:no,board:no,..." list into [boardUID, no] pairs.
	 * Capped so the quote-count query stays bounded.
	 */
	private function parseOwnPosts(string $raw): array {
		if ($raw === '') {
			return [];
		}

		$ownPosts = [];
		foreach (array_slice(explode(',', $raw), 0, self::MAX_OWN_POSTS) as $part) {
			if (preg_match('/^(\d{1,10}):(\d{1,10})$/', trim($part), $m)) {
				$ownPosts[] = [(int) $m[1], (int) $m[2]];
			}
		}
		return $ownPosts;
	}

	/**
	 * Build the display label for a watched thread:
	 *   1. the OP subject, else
	 *   2. a plain-text preview of the OP comment (unless it's the board's default comment), else
	 *   3. the OP's first attachment filename.
	 * The result is truncated to LABEL_MAX_LENGTH characters.
	 */
	private function buildThreadLabel(string $subject, string $comment, string $fileName, string $defaultComment): string {
		$subject = trim($subject);
		if ($subject !== '') {
			// Subjects are stored HTML-escaped (they're emitted raw into post markup).
			// The client renders this label as plain text (textContent), so decode the
			// entities here or apostrophes/ampersands show up as "&#039;"/"&amp;".
			return $this->truncateLabel(html_entity_decode($subject, ENT_QUOTES, 'UTF-8'));
		}

		// Normalize the stored (HTML) comment down to a single line of plain text.
		$plain = str_replace(['<br>', '<br/>', '<br />'], ' ', $comment);
		$plain = html_entity_decode(strip_tags($plain), ENT_QUOTES, 'UTF-8');
		$plain = trim(preg_replace('/\s+/u', ' ', $plain));

		$isDefault = $defaultComment !== '' && $plain === trim($defaultComment);

		if ($plain !== '' && !$isDefault) {
			return $this->truncateLabel($plain);
		}

		$fileName = trim($fileName);
		if ($fileName !== '') {
			return $this->truncateLabel($fileName);
		}

		// Nothing else to show (e.g. default comment with no file): fall back to the plain text.
		return $this->truncateLabel($plain);
	}

	private function truncateLabel(string $text): string {
		if (mb_strlen($text, 'UTF-8') <= self::LABEL_MAX_LENGTH) {
			return $text;
		}
		return mb_substr($text, 0, self::LABEL_MAX_LENGTH - 1, 'UTF-8') . "\u{2026}";
	}

	private function onRenderTopLinks(string &$topLinkHtml, $isReply): void {
		$linkText = sanitizeStr(_T('thread_watch_link'));
		$topLinkHtml .= ' [<a id="threadWatcherToplink" class="threadWatcherToplink" href="javascript:void(0)">' . $linkText . '</a>]';
	}

	private function onGenerateModuleHeader(string &$moduleHeader): void {
		$this->includeStylesheet('threadWatcher.css', $moduleHeader);
		$watchLabel = sanitizeStr(_T('thread_watch_label'));
		$unwatchLabel = sanitizeStr(_T('thread_unwatch_label'));

		$apiUrl = sanitizeStr($this->getModulePageURL(['pageName' => 'counts'], false));
		$moduleHeader .= '<meta name="threadWatcherApiUrl" content="' . $apiUrl . '">';

		$moduleHeader .= '<meta name="threadWatcherWatchLabel" content="' . $watchLabel . '">';
		$moduleHeader .= '<meta name="threadWatcherUnwatchLabel" content="' . $unwatchLabel . '">';

		// Max label length, so the client can truncate its own subject fallback to match the
		// server-side truncation until the first poll supplies the server-computed label.
		$moduleHeader .= '<meta name="threadWatcherLabelMaxLength" content="' . self::LABEL_MAX_LENGTH . '">';

		// How many threads a single poll may ask about, so the client sends its most recent
		// ones rather than having the server truncate an arbitrary tail.
		$moduleHeader .= '<meta name="threadWatcherMaxThreads" content="' . self::MAX_WATCHED_THREADS . '">';

		// How many of the visitor's own posts a poll may carry, so the client trims the list
		// to what the server reads instead of sending a query string that can't be answered.
		$moduleHeader .= '<meta name="threadWatcherMaxOwnPosts" content="' . self::MAX_OWN_POSTS . '">';

		// Tooltip for a greyed-out thread that can no longer be replied to.
		$moduleHeader .= '<meta name="threadWatcherClosedTitle" content="' . sanitizeStr(_T('thread_watch_closed_title')) . '">';

		// Current board's title, so watching from a single-board page (thread/index) can
		// label the entry "Board - Subject" immediately (the overboard uses its per-thread
		// labels instead). The poll refines this from the server afterwards.
		$boardTitle = sanitizeStr($this->moduleContext->board->getBoardTitle());
		$moduleHeader .= '<meta name="boardTitle" content="' . $boardTitle . '">';

		// Empty state template
		$emptyHtml = $this->moduleContext->templateEngine->ParseBlock('THREAD_WATCHER_EMPTY', [
			'{$EMPTY_TEXT}' => sanitizeStr(_T('thread_watch_empty')),
		]);
		$moduleHeader .= $this->generateTemplate('threadWatcherEmptyTpl', $emptyHtml);

		// Watch list row template (placeholders filled by JS)
		$rowHtml = $this->moduleContext->templateEngine->ParseBlock('THREAD_WATCHER_ROW', [
			'{$UNWATCH_TITLE}' => sanitizeStr(_T('thread_watch_unwatch_title')),
			'{$REMOVE_ICON}' => "\u{2716}",
			'{$MARK_READ_TITLE}' => sanitizeStr(_T('thread_watch_mark_read_title')),
			'{$MARK_READ_ICON}' => "\u{2713}",
		]);
		$moduleHeader .= $this->generateTemplate('threadWatcherRowTpl', $rowHtml);

		// Content wrapper template
		$contentHtml = $this->moduleContext->templateEngine->ParseBlock('THREAD_WATCHER_CONTENT', [
			'{$REFRESH_TITLE}' => sanitizeStr(_T('thread_watch_refresh_title')),
			'{$REFRESH_ICON}' => "\u{27F3}",
			'{$MARK_ALL_READ_TITLE}' => sanitizeStr(_T('thread_watch_mark_all_read_title')),
			'{$MARK_ALL_READ_ICON}' => "\u{2611}",
			'{$CLEAR_ALL_TITLE}' => sanitizeStr(_T('thread_watch_clear_all_title')),
			'{$CLEAR_ALL_ICON}' => "\u{1F5D1}\u{FE0E}",
			'{$UPDATED_LABEL}' => sanitizeStr(_T('thread_watch_updated_label')),
		]);
		$moduleHeader .= $this->generateTemplate('threadWatcherContentTpl', $contentHtml);
	}

	/**
	 * Pre-render the watch toggle (a star) into each opening post, next to the deletion
	 * checkbox via the {$WATCH_STAR} template slot. The star ships hollow because whether a
	 * thread is watched lives in the visitor's localStorage, which the server can't see; the
	 * client fills in stars for watched threads on load and handles clicks.
	 */
	private function onRenderOpeningPost(array &$templateValues, Post &$openingPost, array &$threadPosts): void {
		$threadUid = sanitizeStr($openingPost->getThreadUid());
		$watchLabel = sanitizeStr(_T('thread_watch_label'));

		$star = '<a class="threadWatchStar js-only" href="javascript:void(0)"'
			. ' data-thread-uid="' . $threadUid . '"'
			. ' role="button" aria-pressed="false"'
			. ' title="' . $watchLabel . '" aria-label="' . $watchLabel . '">'
			. self::WATCH_STAR_SVG
			. '</a>';

		$templateValues['{$WATCH_STAR}'] = $star;
	}

}
