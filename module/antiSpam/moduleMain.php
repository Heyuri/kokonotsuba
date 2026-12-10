<?php

namespace Kokonotsuba\Modules\antiSpam;

require_once __DIR__ . '/antiSpamRepository.php';
require_once __DIR__ . '/antiSpamService.php';
require_once __DIR__ . '/antiSpamLib.php';
require_once __DIR__ . '/spamRuleMatcher.php';
require_once __DIR__ . '/spamHitRepository.php';

use Kokonotsuba\ip\ipNetwork;
use Kokonotsuba\action_log\actionLogReferences;
use Kokonotsuba\ban\banCheckpoint;
use Kokonotsuba\error\BoardException;
use Kokonotsuba\module_classes\traits\AuditableTrait;
use Kokonotsuba\module_classes\traits\BanCheckpointTrait;
use Kokonotsuba\ip\IPAddress;
use Kokonotsuba\module_classes\abstractModuleMain;
use Kokonotsuba\Modules\antiSpam\antiSpamService;

use function Kokonotsuba\libraries\_T;
use function Kokonotsuba\Modules\antiSpam\getAntiSpamService;
use function Kokonotsuba\Modules\antiSpam\getSpamHitRepository;
use function Puchiko\json\renderJsonErrorPage;
use function Puchiko\json\sendJsonResponse;
use function Puchiko\request\redirect;

use const Kokonotsuba\GLOBAL_BOARD_UID;

class moduleMain extends abstractModuleMain {
	use AuditableTrait;
	use BanCheckpointTrait;

	/** Action log type a tripped filter is recorded under. */
	public const FILTER_ACTION_TYPE = 'spam.filter';

	private antiSpamService $antiSpamService;

	private spamRuleMatcher $matcher;

	private spamHitRepository $hitRepository;

	public function getName(): string {
		return 'Anti-spam checking system';
	}

	public function getVersion(): string {
		return 'NEW YEARZ';
	}

	public function initialize(): void {
		// a tripped filter is its own kind of event, so it gets its own checkbox on the action
		// log filter form
		$this->registerActionType(self::FILTER_ACTION_TYPE, 'Spam filter tripped');

		// add to the regist before commit hook point
		// this is ran before a post is inserted
		$this->moduleContext->moduleEngine->addListener('RegistBegin', function (&$registInfo) {
			$this->onBeforeCommit(
				$registInfo['name'],
				$registInfo['com'],
				$registInfo['email'],
				$registInfo['sub'],
				$registInfo['files'] ?? [],
				!empty($registInfo['isThreadSubmit'])
			); 
		});

		// set antispam service instance
		$this->antiSpamService = getAntiSpamService();

		// rule matcher
		$this->matcher = new spamRuleMatcher();

		// where hits are recorded
		$this->hitRepository = getSpamHitRepository();

	}
	
	/**
	 * Check a submission against every active rule; the first match refuses it.
	 *
	 * @param string|null $name    Poster name.
	 * @param string|null $comment Comment.
	 * @param string|null $email   Email.
	 * @param string|null $subject Subject.
	 * @param array       $files   Attachment metadata.
	 * @param bool        $isOp    Whether this starts a thread.
	 * @return void
	 */
	private function onBeforeCommit(?string $name, ?string $comment, ?string $email, ?string $subject, array $files = [], bool $isOp = false): void{
		// Extract file names from attachments
		$fileNames = $this->extractFileNames($files);

		// Fetch all active spam string rules
		$spamRules = $this->antiSpamService->getActiveSpamStringRules($subject, $comment, $name, $email, !empty($fileNames), $isOp) ?: [];

		// every text field, keyed by the name its rule flag uses (apply_{field})
		$fields = [
			'subject' => $subject ?? '',
			'comment' => html_entity_decode($comment ?? ''),
			'name' => $name ?? '',
			'email' => $email ?? ''
		];

		// the first rule that matches ends the request
		foreach($spamRules as $rule){
			$this->checkRule($rule, $fields, $fileNames);
		}
	}

	private function extractFileNames(array $files): array {
		$fileNames = [];
		foreach ($files as $file) {
			if (isset($file['fileName']) && is_string($file['fileName'])) {
				$fileNames[] = $file['fileName'];
			}
		}
		return $fileNames;
	}

	/**
	 * Check one rule against every field and file name it applies to.
	 *
	 * @param array                 $rule      Rule row.
	 * @param array<string, string> $fields    Text fields by name.
	 * @param array<int, string>    $fileNames Attachment file names.
	 * @return void
	 */
	private function checkRule(array $rule, array $fields, array $fileNames): void {
		// Skip inactive rules (extra safety)
		if(!$rule['is_active']){
			return;
		}

		// the texts this rule is configured to look at
		$targets = array_merge($this->fieldTargets($rule, $fields), $this->fileNameTargets($rule, $fileNames));

		foreach ($targets as $target) {
			$this->checkTarget($rule, $target, $fields, $fileNames);
		}
	}

	/**
	 * The non-empty text fields a rule applies to.
	 *
	 * @param array                 $rule   Rule row.
	 * @param array<string, string> $fields Text fields by name.
	 * @return array<int, array{field: string, value: string, index: int}>
	 */
	private function fieldTargets(array $rule, array $fields): array {
		$targets = [];

		// a field is checked when it has text and the rule's apply_ flag is set
		foreach ($fields as $field => $value) {
			if ($value !== '' && !empty($rule['apply_' . $field])) {
				$targets[] = ['field' => $field, 'value' => $value, 'index' => 0];
			}
		}

		return $targets;
	}

	/**
	 * The file names a rule applies to.
	 *
	 * @param array              $rule      Rule row.
	 * @param array<int, string> $fileNames Attachment file names.
	 * @return array<int, array{field: string, value: string, index: int}>
	 */
	private function fileNameTargets(array $rule, array $fileNames): array {
		// the rule does not look at file names
		if (empty($rule['apply_filename'])) {
			return [];
		}

		$targets = [];

		// each name, with its place in the list for the hit record
		foreach ($fileNames as $index => $fileName) {
			$targets[] = ['field' => 'filename', 'value' => $fileName, 'index' => $index];
		}

		return $targets;
	}

	/**
	 * Check one text against a rule, refusing the post on a match.
	 *
	 * @param array                 $rule      Rule row.
	 * @param array                 $target    Field name, value and file name index.
	 * @param array<string, string> $fields    Text fields by name.
	 * @param array<int, string>    $fileNames Attachment file names.
	 * @return void
	 */
	private function checkTarget(array $rule, array $target, array $fields, array $fileNames): void {
		// the text as this rule sees it
		$seen = $this->matcher->seenText($target['value'], $rule);

		// where it matched, if it did
		$span = $this->findOrRefuse($seen, $rule);

		if ($span === null) {
			return;
		}

		// the whole post as the rule saw it, for the hit record
		$hit = $this->buildHitRow($rule, $target, $span, $fields, $fileNames);

		$this->executeRuleAction($rule, $target['field'], $hit);
	}

	/**
	 * Find a rule's match, refusing the post when a regex cannot answer.
	 *
	 * @param string $seen Text as the rule sees it.
	 * @param array  $rule Rule row.
	 * @return array{start: int, length: int}|null
	 */
	private function findOrRefuse(string $seen, array $rule): ?array {
		try {
			return $this->matcher->find($seen, $rule);
		} catch (spamCheckUnanswerable) {
			// unanswerable: refuse the post, never ban or mute for it
			$this->loudReject(_T('anti_spam_check_failed'));
		}
	}

	/**
	 * The hit record for a match: every field as the rule saw it, and the matched span.
	 *
	 * @param array                          $rule      Rule row.
	 * @param array                          $target    Field name, value and file name index.
	 * @param array{start: int, length: int} $span      Match in the target's text.
	 * @param array<string, string>          $fields    Text fields by name.
	 * @param array<int, string>             $fileNames Attachment file names.
	 * @return array<string, mixed> Hit row.
	 */
	private function buildHitRow(array $rule, array $target, array $span, array $fields, array $fileNames): array {
		// every field and file name as the rule saw it
		$seenFields = $this->seenTexts($fields, $rule);

		$seenFileNames = $this->seenTexts($fileNames, $rule);

		// file names are stored one per line, so a name's span moves to where that name sits
		$offset = $target['field'] === 'filename' ? $this->lineOffset($seenFileNames, $target['index']) : 0;

		return [
			'rule_id' => (int)$rule['id'],
			'rule_pattern' => (string)$rule['pattern'],
			'match_type' => (string)$rule['match_type'],
			'rule_action' => (string)$rule['action'],
			'board_uid' => $this->moduleContext->board->getBoardUID(),
			'hit_field' => $target['field'],
			'match_start' => $offset + $span['start'],
			'match_length' => $span['length'],
			'name' => $seenFields['name'],
			'email' => $seenFields['email'],
			'subject' => $seenFields['subject'],
			'comment' => $seenFields['comment'],
			'filenames' => implode("\n", $seenFileNames),
			'ip_address' => (string)$this->moduleContext->request->userIp(),
			'hit_at' => date('Y-m-d H:i:s', $this->moduleContext->request->getRequestTime()),
		];
	}

	/**
	 * Each text as a rule sees it.
	 *
	 * @param array<string|int, string> $texts Texts.
	 * @param array                     $rule  Rule row.
	 * @return array<string|int, string> Same keys.
	 */
	private function seenTexts(array $texts, array $rule): array {
		return array_map(fn(string $text): string => $this->matcher->seenText($text, $rule), $texts);
	}

	/**
	 * Byte offset of one line in the lines joined with "\n".
	 *
	 * @param array<int, string> $lines Lines.
	 * @param int                $index Line wanted.
	 * @return int
	 */
	private function lineOffset(array $lines, int $index): int {
		// every earlier line plus its newline
		$earlier = array_slice($lines, 0, $index);

		return $index > 0 ? strlen(implode("\n", $earlier)) + 1 : 0;
	}

	/**
	 * Refuse the post for a matched rule; the punishment, hit record and log entry are written
	 * once the post's transaction has rolled back, or the rollback would take them with it.
	 *
	 * @param array                $rule  Rule row.
	 * @param string               $field Field that matched.
	 * @param array<string, mixed> $hit   Hit row.
	 * @return never
	 */
	private function executeRuleAction(array $rule, string $field, array $hit): never {
		// Use custom user message if provided, otherwise fallback
		$message = $rule['user_message'] ?: _T('anti_spam_message');

		// deferred past the rollback that refuses the post
		$this->moduleContext->transactionManager->afterRollback(fn() => $this->recordRuleHit($rule, $field, $hit, $message));

		// reject the submission
		$this->rejectSubmission($message, !empty($rule['silent_reject']));
	}

	/**
	 * File the rule's punishment, store the hit and log it.
	 *
	 * @param array                $rule    Rule row.
	 * @param string               $field   Field that matched.
	 * @param array<string, mixed> $hit     Hit row.
	 * @param string               $message Ban reason.
	 * @return void
	 */
	private function recordRuleHit(array $rule, string $field, array $hit, string $message): void {
		// the ban or mute the rule calls for, linked from the hit
		$hit['ban_id'] = $this->punishPoster($rule, $message);

		$hitId = $this->hitRepository->insertHit($hit);

		// keep the table inside its retention window
		$this->pruneOldHits();

		$this->logRuleHit($rule, $field, $hit['ban_id'], $hitId);
	}

	/**
	 * File the ban or mute a rule's action calls for.
	 *
	 * @param array  $rule    Rule row.
	 * @param string $message Ban reason.
	 * @return int|null Ban id, or null when the rule only rejects.
	 */
	private function punishPoster(array $rule, string $message): ?int {
		return match ($rule['action']) {
			// minutes, 20 by default
			'mute' => $this->banUser($message, (int)$this->getConfig('modules.adminDel.JANIMUTE_LENGTH', 20) * 60, true),
			// hours, 24 by default
			'ban' => $this->banUser($message, (int)$this->getModuleConfig('FILTER_BAN_TIME', 24) * 3600),
			// nothing is filed against the poster, the post just does not go through
			default => null,
		};
	}

	/**
	 * Delete hits older than the retention setting; 0 keeps them all.
	 *
	 * @return void
	 */
	private function pruneOldHits(): void {
		$days = (int)$this->getModuleConfig('HIT_RETENTION_DAYS', 30);

		// kept forever
		if ($days <= 0) {
			return;
		}

		// on PHP's clock, like hit_at
		$cutoff = date('Y-m-d H:i:s', $this->moduleContext->request->getRequestTime() - $days * 86400);

		$this->hitRepository->deleteHitsBefore($cutoff);
	}

	/**
	 * Note in the action log that a rule matched.
	 *
	 * Logged as the poster rather than as staff, and referencing the rule and the hit record so
	 * the entry links straight to both.
	 *
	 * @param array    $rule  Rule row.
	 * @param string   $field Field that matched.
	 * @param int|null $banId Ban or mute the rule filed, or null.
	 * @param int      $hitId Hit record id.
	 * @return void
	 */
	private function logRuleHit(array $rule, string $field, ?int $banId, int $hitId): void {
		$reference = actionLogReferences::reference('spamrule', (int)$rule['id'], 'Spam filter #' . (int)$rule['id']);

		$outcome = match ($rule['action']) {
			'ban' => 'poster banned',
			'mute' => 'poster muted',
			default => 'post rejected',
		};

		// the ban the rule just filed, so the entry links to it as well as to the rule
		if ($banId !== null) {
			$outcome .= ' (' . actionLogReferences::reference('ban', $banId, 'ban #' . $banId) . ')';
		}

		// the stored hit, with the matched text highlighted
		$outcome .= ', ' . actionLogReferences::reference('spamhit', $hitId, 'hit #' . $hitId);

		$this->logAction(
			"{$reference} matched on {$field}, {$outcome}",
			$this->moduleContext->board->getBoardUID(),
			self::FILTER_ACTION_TYPE,
			true
		);
	}

	/**
	 * Refuse the post and end the request.
	 *
	 * @param string $message Message for the poster.
	 * @param bool   $silent  Pretend the post went through.
	 * @return never
	 */
	private function rejectSubmission(string $message, bool $silent): never {
		// end the posting transaction now: the silent and JSON paths exit without unwinding to
		// it, and the writes deferred to its rollback must still run
		$this->moduleContext->transactionManager->rollback();

		if($silent){
			$this->silentReject();
		}

		$this->loudReject($message);
	}

	private function silentReject(): void {
		$boardUrl = $this->moduleContext->board->getBoardURL();

		// for JS requests, send a JSON response that mimics a successful post
		// the client will redirect to the board index as if nothing happened
		if($this->moduleContext->request->isAjax()){
			sendJsonResponse(['redirectUrl' => $boardUrl]);
			exit;
		}

		// for normal requests, just redirect
		redirect($boardUrl);
		exit;
	}

	private function loudReject(string $message): never {
		// for JS requests, send a JSON error response
		if($this->moduleContext->request->isAjax()){
			renderJsonErrorPage(strip_tags($message));
			exit;
		}

		// for normal requests, throw a board exception (caught by the global handler)
		throw new BoardException($message);
	}

	/**
	 * Ban the poster who tripped a rule.
	 *
	 * Posting only: a spam filter should stop the flood, not silently cut the poster off from
	 * reporting or appealing. A rule's 'mute' action files a mute, which is swept out of the ban
	 * table once it lapses - a filter firing on a flood would otherwise bury the real bans.
	 */
	private function banUser(string $reason, int $durationSeconds, bool $isMute = false): ?int {
		$expires = $this->moduleContext->request->getRequestTime() + $durationSeconds;

		// an IPv6 poster is banned on the whole /64 they could rotate through
		$banId = $this->getBanService()->fileBan(
			ipNetwork::banPatternFor((string) $this->moduleContext->request->userIp()),
			GLOBAL_BOARD_UID,
			[banCheckpoint::POST->value],
			$expires,
			$reason,
			null,
			null,
			false,
			false,
			$isMute
		);

		if ($isMute) {
			$this->getBanService()->pruneExpiredMutes();
		}

		return $banId;
	}
}
