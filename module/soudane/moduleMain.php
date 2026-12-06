<?php

namespace Kokonotsuba\Modules\soudane;

use Kokonotsuba\cache\thread_fragment\threadFragments;

use Kokonotsuba\ban\banCheckpoint;
use Kokonotsuba\error\BoardException;
use Kokonotsuba\ip\ipAnonymizer;
use Kokonotsuba\ip\ipNetwork;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\module_classes\abstractModuleMain;
use Kokonotsuba\module_classes\traits\BanCheckpointTrait;
use Kokonotsuba\module_classes\traits\listeners\PostListenerTrait;
use Kokonotsuba\module_classes\traits\listeners\ModuleHeaderListenerTrait;
use Kokonotsuba\post\Post;
use function Kokonotsuba\libraries\_T;
use function Kokonotsuba\libraries\getOrCreateCsrfToken;
use function Kokonotsuba\libraries\requirePostWithCsrf;
use function Puchiko\json\renderJsonErrorPage;
use function Puchiko\json\renderJsonPage;
use function Puchiko\json\renderPrivateJsonPage;
use function Puchiko\strings\sanitizeStr;

require_once __DIR__ . '/soudaneRepository.php';
require_once __DIR__ . '/soudaneService.php';

class moduleMain extends abstractModuleMain {
	use BanCheckpointTrait;
	use PostListenerTrait;
	use ModuleHeaderListenerTrait;

	private string $moduleUrl;
	private bool $enableYeah;
	private bool $enableNope;
	private bool $enableScore;      // score
	private bool $showScoreOnly;    // property for showing "+" and "-" buttons only
	private soudaneService $soudaneService;

	public function getName(): string {
		return 'Soundane';
	}

	public function getVersion(): string  {
		return 'Koko BBS Release';
	}

	public function initialize(): void {
		// Load settings to enable/disable each button, score display, and score-only mode
		$this->enableYeah = $this->getModuleConfig('ENABLE_YEAH', true);
		$this->enableNope = $this->getModuleConfig('ENABLE_NOPE', true);
		$this->enableScore = $this->getModuleConfig('ENABLE_SCORE', false);        // Score display toggle
		$this->showScoreOnly = $this->getModuleConfig('SHOW_SCORE_ONLY', false);   // Score-only button mode

		$this->moduleUrl = $this->getModulePageURL([], false);

		// get database connection and table name
		$databaseConnection = databaseConnection::getInstance();
		$soudaneTable = $this->moduleContext->getTableName('SOUDANE_TABLE');

		// init soudane repo
		$soudaneRepository = new soudaneRepository($databaseConnection, $soudaneTable);

		// init soudane service
		$soudaneService = new soudaneService($soudaneRepository);

		// set property
		$this->soudaneService = $soudaneService;

		$this->listenPost('onRenderPost');
		
		$this->listenModuleHeader('onGenerateModuleHeader');
	}

	private function renderVoteButton(
		int $postUid,
		string $type, // 'yeah' | 'nope'
		?int $voteCount,
		string $title,
		string $wrapperClass
	): string {
		$class = $voteCount > 0 ? 'hasVotes' : 'noVotes';
		$buttonText = $this->getVoteButtonText($type, $voteCount);

		$postUidEsc = sanitizeStr((string) $postUid);
		$moduleUrlEsc = sanitizeStr($this->moduleUrl);

		return
			'<span class="' . sanitizeStr($wrapperClass) . '" title="' . sanitizeStr($title) . '">' .
				'<a id="vote_' . $type . '_' . $postUidEsc . '" ' .
				'class="sod ' . sanitizeStr($class) . '" ' .
				'href="javascript:soudane.vote(\'' . $postUidEsc . '\', \'' . $type . '\', \'' . $moduleUrlEsc . '\');">' .
					sanitizeStr($buttonText) .
				'</a>' .
			'</span>';
	}

	private function renderScore(int $postUid, string $scoreText): string {
    	return
    	    '<span class="soundaneScoreContainer">
				<span id="vote_score_' . sanitizeStr((string) $postUid) . '" ' .
    	          'class="voteScore">' .
    	        sanitizeStr($scoreText) . '
				</span>
			</span>';
	}

	private function onRenderPost(array &$arrLabels, Post $post): void {
		// Initialize an empty string to hold the HTML for the vote buttons
		$voteHtml = '';

		// get post uid
		$postUid = $post->getUid();

		// enable nope
		if ($this->enableNope) {
			// get nope count for this post
			$nopeCount = $post->getVotes()['nope_count'] ?? null;

			// render the nope button and append to post info extra
			$voteHtml .= $this->renderVoteButton(
				$postUid,
				'nope',
				$nopeCount,
				'Disagree with this post',
				'soudaneNope'
			);
		}

		// add a space so Nope & Yeah aren't touching each other
		if ($this->enableNope && $this->enableYeah) {
			$voteHtml .= ' ';
		}

		// yeah vote
		if ($this->enableYeah) {
			// get yeah count for this post
			$yeahCount = $post->getVotes()['yeah_count'] ?? null;

			// render the yeah button and append to post info extra
			$voteHtml .= $this->renderVoteButton(
				$postUid,
				'yeah',
				$yeahCount,
				'Agree with this post',
				'soudane'
			);
		}

		// score display
		if ($this->enableScore) {
			$scoreCount = $post->getVotes()['total_score'] ?? 0;

			$score = _T('score_pre_text', $scoreCount);
			$voteHtml .= ' ' . $this->renderScore($postUid, $score);
		}

		$arrLabels['{$POSTINFO_EXTRA}'] .= ' <span class="soudaneContainer js-only"> ' . $voteHtml . ' </span>';
	}

	private function onGenerateModuleHeader(string &$moduleHeader): void {
		$this->includeStylesheet('soudane.css', $moduleHeader);
		// generate the soudane js <script> include
		// Not deferred: the "Enable soudane" toggle runs in <head> and hides the
		// vote HTML before posts paint, so toggling is seamless.
		$this->includeScript('soudane.js?v=3', $moduleHeader, false);

		// now build a meta tag to store the API endpoint for fetching votes
		$moduleHeader .= '<meta name="soudaneUrl" content="' . $this->getModulePageURL(['modPage' => 'soudaneApi']) . '">';
	}
	
	private function loadVotes(int $postUid, string $type): ?array {
		// fetch the votes and return them based on type
		$votes = $this->soudaneService->getVotes($postUid, $type);

		// return the votes
		return $votes;
	}	

	private function getVoteButtonText(string $type, ?int $count): string {
		// If no votes exist, display "+" or "-" regardless of settings
		if ($count === 0 || is_null($count)) {
			return $type === 'yeah' ? '+' : '-';
		}
		// If SHOW_SCORE_ONLY is enabled, always show "+" or "-" without counts
		if ($this->showScoreOnly) {
			return $type === 'yeah' ? '+' : '-';
		}
		// Otherwise, show "Yeah x" or "Nope x" with counts
		return $type === 'yeah' ? "Yeah x$count" : "Nope x$count";
	}

	private function getScore(string $postUid): int {
		$yeahVotes = count($this->loadVotes($postUid, 'yeah'));
		$nopeVotes = count($this->loadVotes($postUid, 'nope'));
		return $yeahVotes - $nopeVotes;
	}

	private function handleSoudaneApi(): void {
		// extract the post uids from url
		$postUidsParameter = $this->moduleContext->request->getParameter('posts', 'GET', []);

		// exit if none are found
		if (empty($postUidsParameter)) {
			renderJsonErrorPage(['error' => _T('soudane_no_post_ids_provided')]);
			return;
		}

		// explode post uids to get array
		$postUids = explode(' ', $postUidsParameter);

		// sanitize for integers using array mapping
		$postUids = array_map('intval', $postUids);

		// fetch vote counts only for the buttons/score that are enabled
		$yeahCounts = $this->enableYeah ? $this->soudaneService->getYeahCounts($postUids) : [];
		$nopeCounts = $this->enableNope ? $this->soudaneService->getNopeCounts($postUids) : [];

		$data = [];
		foreach ($postUids as $uid) {
			$yeahCount = $yeahCounts[$uid] ?? 0;
			$nopeCount = $nopeCounts[$uid] ?? 0;

			$entry = [];

			if ($this->enableYeah) {
				$entry['yeah'] = $this->renderVoteButton($uid, 'yeah', $yeahCount, 'Agree with this post', 'soudane');
			}

			if ($this->enableNope) {
				$entry['nope'] = $this->renderVoteButton($uid, 'nope', $nopeCount, 'Disagree with this post', 'soudaneNope');
			}

			if ($this->enableScore) {
				// showScoreOnly: raw number; otherwise use the translated prefix
				$scoreText = _T('score_pre_text', $yeahCount - $nopeCount);
				$entry['score'] = $this->renderScore($uid, $scoreText);
			}

			$data[$uid] = $entry;
		}

		// now render the json page
		renderJsonPage($data);
	}

	public function ModulePage() {
		// get mod page parameter
		$modPage = $this->moduleContext->request->getParameter('modPage', 'GET', '');

		// if the mod page parameter is targetting the api endpoint then call a method to generate json
		if($modPage === 'soudaneApi') {
			$this->handleSoudaneApi();
		}

		// soudane.js asks for a token here; the vote buttons are in static HTML and can't carry one
		if($modPage === 'token') {
			renderPrivateJsonPage(['token' => getOrCreateCsrfToken()]);
		}

		// Retrieve the postUid from GET parameters, default to empty string if not provided
		$postUid = $this->moduleContext->request->getParameter('postUid', 'GET', '');

		// Retrieve the type from GET parameters, default to empty string if not provided
		$type = $this->moduleContext->request->getParameter('type', 'GET', '');
		
		// Validate that postUid is not empty and type is one of the allowed values
		if (!$postUid || !in_array($type, ['yeah', 'nope', 'score'])) {
			throw new BoardException('Invalid parameters.');
		}

		// Reading a score is not voting, so only the two vote types pass the checkpoint.
		if ($type !== 'score') {
			requirePostWithCsrf($this->moduleContext->request);
			$this->assertNotBanned(banCheckpoint::SOUDANE);
		}

		// the post, deleted ones excluded: nobody scores or votes on what readers cannot see
		$post = $this->moduleContext->postRepository->getPostByUid((int) $postUid);
		if ($post === false) {
			throw new BoardException(_T('error_post_not_found'));
		}

		$ip = $this->moduleContext->request->userIp();

		// A score is the same answer for everyone; the own-post check runs only for votes, so a
		// score request cannot be used to ask whether a post came from the caller's address
		if ($type === 'score') {
			$scoreValue = $this->getScore($postUid);
			$scoreText = _T('score_pre_text', $scoreValue);
			renderJsonPage(['score' => $scoreText]);
			exit;
		}

		// Prevent users from voting on their own posts
		if ($post->getIp() === (string) $ip) {
			renderJsonErrorPage(_T('soudane_vote_own_post'));
		}

		// Load existing votes for the post and type
		$log = $this->loadVotes($postUid, $type);

		$yeahIPs = !empty($log) ? array_column($log, 'ip_address') : [];

		// one vote per network: an IPv6 voter is filed under their /64, which they cannot rotate out of
		$ipStr = (string) $ip;
		$voterKey = ipNetwork::networkAddress($ipStr);

		// every stored form this voter may have: raw or anonymized, network key or a pre-/64 address
		$forms = $this->voterForms($ipStr, $voterKey);

		// Check if the current IP has already voted; if so, remove the vote (toggle off)
		if (array_intersect($forms, $yeahIPs) !== []) {
			// remove whichever form is stored so the updated count is correct
			$yeahIPs = array_values(array_filter($yeahIPs, fn($v) => !in_array($v, $forms, true)));

			// Remove the vote using the service
			$this->removeVoterVotes((int) $postUid, $ipStr, $voterKey, $type);
		} else {
			// add to yeah IPs so we can render changes upon a new vote right away
			$yeahIPs[] = $voterKey;

			// Save the new vote using the service
			$this->soudaneService->addVote($postUid, $voterKey, $type);
		}

		// the count is drawn into the post, so the thread's cached markup is stale
		threadFragments::forgetThreadPairs($this->moduleContext->postRepository->getUniquePairFromPostUids([(int) $postUid]));

		// Output the updated button text with the new vote count
		$buttonText = $this->getVoteButtonText($type, count($yeahIPs));

		if ($this->moduleContext->request->isAjax()) {
			renderJsonPage(['text' => $buttonText]);
			return;
		}

		echo $buttonText;
	}

	/**
	 * Every stored form of a voter's key: raw and anonymized, for the network key and for the
	 * full address that votes were filed under before keys moved to the /64.
	 *
	 * @param string $ip The voter's address.
	 * @param string $voterKey The voter's network address.
	 * @return string[]
	 */
	private function voterForms(string $ip, string $voterKey): array {
		$anonymizer = ipAnonymizer::fromSettings();

		// both keys, each raw or hashed
		return array_values(array_unique(array_merge($anonymizer->storedForms($voterKey), $anonymizer->storedForms($ip))));
	}

	/**
	 * Toggle a voter's vote off, wherever it was filed.
	 *
	 * @param int $postUid The post voted on.
	 * @param string $ip The voter's address (key of votes cast before the /64 change).
	 * @param string $voterKey The voter's network address.
	 * @param string $type Vote type.
	 * @return void
	 */
	private function removeVoterVotes(int $postUid, string $ip, string $voterKey, string $type): void {
		// the vote under the network key
		$this->soudaneService->removeVote($postUid, $voterKey, $type);

		// an older vote under the full address
		if ($ip !== $voterKey) {
			$this->soudaneService->removeVote($postUid, $ip, $type);
		}
	}
}
