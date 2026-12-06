<?php
// by komeo

namespace Kokonotsuba\Modules\antiFlood;

require_once __DIR__ . '/submissionRepository.php';
require_once __DIR__ . '/submissionService.php';
require_once __DIR__ . '/submissionLib.php';
require_once __DIR__ . '/floodRepository.php';
require_once __DIR__ . '/floodPoster.php';
require_once __DIR__ . '/../lockDown/lockDownFlag.php';

use Kokonotsuba\ban\banCheckpoint;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\error\BoardException;
use DateTime;
use DateTimeZone;
use Kokonotsuba\ip\ipNetwork;
use Kokonotsuba\module_classes\abstractModuleMain;
use Kokonotsuba\module_classes\traits\BanCheckpointTrait;
use Kokonotsuba\module_classes\traits\listeners\RegistBeforeCommitListenerTrait;
use Kokonotsuba\module_classes\traits\listeners\RegistGateListenerTrait;
use Kokonotsuba\Modules\antiFlood\submissionService;
use Kokonotsuba\Modules\lockDown\lockDownFlag;

use function Kokonotsuba\libraries\getBoardsByUIDs;
use function Kokonotsuba\libraries\rebuildBoardsByArray;
use function Puchiko\json\sendAjaxAndDetach;
use function Puchiko\request\redirect;
use function Kokonotsuba\Modules\antiFlood\getSubmissionService;
use function Kokonotsuba\libraries\_T;

use const Kokonotsuba\GLOBAL_BOARD_UID;

class moduleMain extends abstractModuleMain {
	use BanCheckpointTrait;
	use RegistGateListenerTrait;
	use RegistBeforeCommitListenerTrait;

	/** Window the board's post rate is measured over, in seconds. */
	private const SURGE_WINDOW = 60;

	private submissionService $submissionService;
	private floodRepository $floodRepository;

	/** Set by RegistGate, which runs first and is the only hook handed the poster's role. */
	private bool $posterIsStaff = false;

	public function getName(): string {
		return 'Anti-flood module';
	}

	public function getVersion(): string {
		return 'Koko BBS Release 1';
	}

	public function initialize(): void {
		// Initialize submission service for thread flood tracking
		$this->submissionService = getSubmissionService();

		$this->floodRepository = new floodRepository(
			databaseConnection::getInstance(),
			$this->moduleContext->getTableName('POST_TABLE'),
			$this->moduleContext->getTableName('FILE_TABLE')
		);

		$this->listenRegistGate('onRegistGate');
		$this->listenRegistBeforeCommit('onBeforeCommit');
	}

	/** Per-address cooldowns and burst cap, tightened while the board is surging. Staff are exempt. */
	public function onRegistGate(array &$registInfo): void {
		$this->posterIsStaff = $registInfo['roleLevel']->isStaff();
		if ($this->posterIsStaff) {
			return;
		}

		$boardUid = $this->moduleContext->board->getBoardUID();
		$now = $this->moduleContext->request->getRequestTime();
		$factor = $this->surgeFactor($boardUid, $now);

		$isThread = (bool) $registInfo['isThreadSubmit'];
		$hasFile = (bool) $registInfo['hasFile'];

		// [seconds, withFile, opOnly]; a check that does not apply to this post is 0
		$cooldowns = [
			[$this->limit('POST_COOLDOWN') * $factor, false, false],
			[$hasFile ? $this->limit('FILE_POST_COOLDOWN') * $factor : 0, true, false],
			[$isThread ? $this->limit('THREAD_COOLDOWN') * $factor : 0, false, true],
		];

		$burstPosts = $this->limit('BURST_POSTS');
		if ($burstPosts > 0) {
			$burstPosts = max(1, intdiv($burstPosts, $factor));
		}
		$burstWindow = $this->limit('BURST_WINDOW');

		$anyCooldown = max(array_column($cooldowns, 0)) > 0;
		$anyBurst = $burstPosts > 0 && $burstWindow > 0;

		if (!$anyCooldown && !$anyBurst) {
			return;
		}

		// the poster: address, IPv6 /64 and browser token
		$ip = (string) $registInfo['ip'];
		$poster = floodPoster::from($ip, $this->moduleContext->banService->hashIncomingToken());

		// one post in flight per network and per browser
		$this->lockPoster($boardUid, $ip, $poster->tokenHash);

		foreach ($cooldowns as [$seconds, $withFile, $opOnly]) {
			if ($seconds > 0 && $this->floodRepository->postedSince($boardUid, $poster, $this->utcAgo($now, $seconds), $withFile, $opOnly)) {
				throw new BoardException(_T('antiflood_too_fast'), 429);
			}
		}

		if ($anyBurst && $this->floodRepository->countPostsFrom($boardUid, $poster, $this->utcAgo($now, $burstWindow)) >= $burstPosts) {
			$this->muteForBurst($ip, $now);
			throw new BoardException(_T('antiflood_too_fast'), 429);
		}
	}

	/**
	 * One post per network (address, or IPv6 /64) and per browser token in flight at a time, so
	 * parallel requests cannot all pass the checks before any of them commits.
	 *
	 * @param int $boardUid Board uid.
	 * @param string $ip Poster's address.
	 * @param string $tokenHash Visitor token hash, '' for none.
	 * @return void
	 */
	private function lockPoster(int $boardUid, string $ip, string $tokenHash): void {
		// the network
		$this->takeFloodLock($boardUid, 'ip:' . ipNetwork::rateKey($ip));

		// the browser, when it has a token
		if ($tokenHash !== '') {
			$this->takeFloodLock($boardUid, 'token:' . $tokenHash);
		}
	}

	/**
	 * Take one named flood lock, held until the request ends, after the commit.
	 *
	 * @param int $boardUid Board uid.
	 * @param string $key What the lock is for.
	 * @return void
	 * @throws BoardException When another request holds it.
	 */
	private function takeFloodLock(int $boardUid, string $key): void {
		$name = 'koko_flood:' . $boardUid . ':' . sha1($key);

		if (!$this->floodRepository->tryLock($name)) {
			throw new BoardException(_T('antiflood_too_fast'), 429);
		}

		$repository = $this->floodRepository;
		register_shutdown_function(static fn() => $repository->releaseLock($name));
	}

	/** Filed once the rejected post rolls back, or the mute would be rolled back with it. */
	private function muteForBurst(string $ip, int $now): void {
		$seconds = $this->limit('BURST_MUTE_SECONDS');
		if ($seconds <= 0) {
			return;
		}

		$banService = $this->getBanService();

		// an IPv6 poster is muted on the whole /64 they could rotate through
		$pattern = ipNetwork::banPatternFor($ip);

		$this->moduleContext->transactionManager->afterRollback(static function () use ($banService, $pattern, $now, $seconds) {
			$banService->fileBan(
				$pattern,
				GLOBAL_BOARD_UID,
				[banCheckpoint::POST->value],
				$now + $seconds,
				_T('antiflood_burst_mute_reason'),
				null,
				isMute: true
			);
			$banService->pruneExpiredMutes();
		});
	}

	/**
	 * How many times stricter the limits are right now: SURGE_FACTOR past the surge threshold,
	 * otherwise 1. Past the lock threshold the board also locks down to returning posters.
	 */
	private function surgeFactor(int $boardUid, int $now): int {
		// which of the two surge responses this board has switched on
		$surgeEnabled = (bool) $this->getModuleConfig('SURGE_ENABLED', false);
		$lockEnabled = (bool) $this->getModuleConfig('SURGE_LOCK_ENABLED', false);

		if (!$surgeEnabled && !$lockEnabled) {
			return 1;
		}

		// board-wide posts in the last minute
		$rate = $this->floodRepository->countBoardPosts($boardUid, $this->utcAgo($now, self::SURGE_WINDOW));

		if ($lockEnabled && $rate >= $this->threshold('SURGE_LOCK_PER_MINUTE')) {
			$this->startSurgeLockDown($now);
		}

		return ($surgeEnabled && $rate >= $this->threshold('SURGE_POSTS_PER_MINUTE')) ? max(1, $this->limit('SURGE_FACTOR')) : 1;
	}

	/**
	 * A posts-per-minute threshold, never below 1 so a switched-on check cannot fire on every post.
	 *
	 * @param string $key The module config key.
	 * @return int
	 */
	private function threshold(string $key): int {
		return max(1, $this->limit($key));
	}

	/** Back-dated to before the surge window, so whoever is flooding is not a returning poster. */
	private function startSurgeLockDown(int $now): void {
		if (!$this->getConfig('ModuleList.lockDown', false)) {
			return;
		}

		$minutes = $this->limit('SURGE_LOCK_MINUTES');
		if ($minutes <= 0) {
			return;
		}

		(new lockDownFlag($this->moduleContext->board->getBoardStoragePath()))->start(
			_T('antiflood_surge_lock_by'),
			$now + $minutes * 60,
			$now - self::SURGE_WINDOW
		);
	}

	private function limit(string $key): int {
		return max(0, (int) $this->getModuleConfig($key, 0));
	}

	private function utcAgo(int $now, int $seconds): string {
		return gmdate('Y-m-d H:i:s', $now - $seconds);
	}
	
	private function onBeforeCommit(&$name, &$email, &$emailForInsertion, &$sub, &$com, &$category, &$age, $files, $isReply, $status, $thread): void{
		// flood/spam-prevention logic for posts (replies and threads) as a whole
		$this->preventFloodPost($com);
		
		// reply-specific logic
		// Commented out for now
		if($isReply) {
			//$this->preventFloodReply();
		}
		// prevent flooding for thread submissions
		else {
			$this->preventFloodThreadComment($com);

			if (!$this->posterIsStaff) {
				$this->preventFloodThread();
			}
		}
		return;
	}

	private function preventFloodPost(string $comment): void {
		$timeWindow = $this->getModuleConfig('SAME_COMMENT_TIME_WINDOW', 10);

		if(!$timeWindow || $timeWindow <= 0) {
			return;
		}

		$defaultComment = $this->getConfig('DEFAULT_NOCOMMENT');
		$host = (string) $this->moduleContext->request->userIp();

		// check if the comment is repeated in a certain time period instance-wide, scoped to the poster's IP
		$repeatedPosts = $this->moduleContext->postService->getRepeatedPosts($comment, $defaultComment, $timeWindow, $host);

		$this->deleteRepeatedPostsAndRedirect($repeatedPosts, $this->getModuleConfig('ALLOWED_COMMENT_REPETITIONS', 5));
	}

	private function preventFloodThreadComment(string $comment): void {
		$timeWindow = $this->getModuleConfig('SAME_THREAD_COMMENT_TIME_WINDOW', 0);

		if(!$timeWindow || $timeWindow <= 0) {
			return;
		}

		$defaultComment = $this->getConfig('DEFAULT_NOCOMMENT');
		$host = (string) $this->moduleContext->request->userIp();

		// check if the comment is repeated among recent OP posts, scoped to the poster's IP
		$repeatedOps = $this->moduleContext->postService->getRepeatedOpPosts($comment, $defaultComment, $timeWindow, $host);

		$this->deleteRepeatedPostsAndRedirect($repeatedOps, 0);
	}

	/**
	 * Delete repeated posts and silently redirect if the count exceeds the given threshold.
	 * Deleted posts remain visible to moderators so false-positives can be restored.
	 * No error is surfaced to avoid giving bots a detectable signal.
	 *
	 * @param array|null $posts     Post UIDs to evaluate and delete.
	 * @param int        $threshold Delete and redirect only when count exceeds this value.
	 */
	private function deleteRepeatedPostsAndRedirect(?array $posts, int $threshold): void {
		if(!is_countable($posts) || sizeof($posts) <= $threshold) {
			return;
		}

		$this->moduleContext->postService->removePosts($posts);

		$index = $this->getConfig('LIVE_INDEX_FILE', 'back');

		if($this->moduleContext->request->isAjax()) {
			sendAjaxAndDetach(['redirectUrl' => $index]);
			$this->handlePageRebuilding($posts);
			exit;
		} else {
			$this->handlePageRebuilding($posts);
			redirect($index);
		}
	}

	private function handlePageRebuilding(array $postUids): void {
		// get the board uids of posts
		$boardUids = $this->moduleContext->postRepository->getBoardUidsFromPostUids($postUids);

		// dont bother if they dont exist
		if(!$boardUids) {
			return;
		}

		// now get the boards
		$boardsToRebuild = getBoardsByUIDs($boardUids);

		// then rebuild
		rebuildBoardsByArray($boardsToRebuild);
	}

	private function preventFloodThread(): void {	
		$boardCooldown = $this->limit('BOARD_THREAD_COOLDOWN');
		if ($boardCooldown <= 0) {
			return;
		}

		// get time difference from latest thread from board
		$timeDifference = $this->calculateTimeDifference();

		if (is_numeric($timeDifference) && $timeDifference < $boardCooldown) {
			throw new BoardException(_T('antiflood_thread_too_fast'), 429);
		}
		// otherwise, record the submission so the next thread can check against it
		 else {
			$this->submissionService->recordSubmission($this->moduleContext->board->getBoardUID());
		}
	}

	private function calculateTimeDifference(): ?float {
		// Fetch the last submission timestamp for this board from the submission table.
		// Database stores millisecond precision (TIMESTAMP(3)), so we calculate
		// the difference accounting for microseconds to get accurate millisecond-level granularity.
		$lastSubmissionTimestamp = $this->submissionService->getLastSubmissionTimeForBoard($this->moduleContext->board->getBoardUID());

		// Don't bother if there's no last submission - there's no anti-flooding to calculate
		if(!$lastSubmissionTimestamp) return null;
		
		// Initialize UTC timezone
		$utcTimezone = new DateTimeZone('UTC');

		$currentTimestamp = new DateTime('now', $utcTimezone);
		$timestampFromDatabase = new DateTime($lastSubmissionTimestamp, $utcTimezone);

		// Calculate difference including microsecond precision
		// This gives accurate millisecond-level granularity for flood prevention
		$currentSeconds = $currentTimestamp->getTimestamp();
		$currentMicros = (int)$currentTimestamp->format('u');
		
		$databaseSeconds = $timestampFromDatabase->getTimestamp();
		$databaseMicros = (int)$timestampFromDatabase->format('u');

		// Difference in seconds with microsecond precision (fractional seconds)
		$differenceInSeconds = ($currentSeconds - $databaseSeconds) + 
							   (($currentMicros - $databaseMicros) / 1000000.0);

		return (float)$differenceInSeconds;
	}
}