<?php

namespace Kokonotsuba\Modules\antiSpam;

require_once __DIR__ . '/antiSpamRepository.php';
require_once __DIR__ . '/antiSpamService.php';
require_once __DIR__ . '/antiSpamLib.php';
require_once __DIR__ . '/spamHitRepository.php';
require_once __DIR__ . '/spamHitView.php';

use Kokonotsuba\error\BoardException;
use Kokonotsuba\module_classes\abstractModuleAdmin;
use Kokonotsuba\module_classes\traits\AuditableTrait;
use Kokonotsuba\module_classes\traits\listeners\PostControlHooksTrait;
use Kokonotsuba\post\Post;
use Kokonotsuba\post\helper\postDateFormatter;
use Kokonotsuba\userRole;

use function Kokonotsuba\libraries\_T;
use function Kokonotsuba\libraries\getCsrfHiddenInput;
use function Kokonotsuba\libraries\generateModerateButton;
use function Kokonotsuba\libraries\html\drawPager;
use function Puchiko\json\renderJsonErrorPage;
use function Puchiko\regex\isValidRegex;
use function Puchiko\regex\regexStaysWithinLimits;
use function Puchiko\regex\regexStressSamples;
use function Puchiko\regex\wrapRegexBody;
use function Puchiko\json\sendJsonResponse;
use function Puchiko\request\redirect;
use function Puchiko\strings\sanitizeStr;
use function Kokonotsuba\Modules\antiSpam\getSpamHitRepository;

class moduleAdmin extends abstractModuleAdmin {
	use AuditableTrait;
	use PostControlHooksTrait;

	private antiSpamService $antiSpamService;

	private spamHitRepository $hitRepository;
	private string $moduleUrl;

	public function getRequiredRole(): userRole {
		return $this->getConfig('AuthLevels.CAN_MANAGE_ANTI_SPAM_SYSTEM', userRole::LEV_MODERATOR);
	}

	public function getName(): string {
		return 'Anti-spam management system';
	}

	public function getVersion(): string {
		return 'NEW YEARZ';
	}

	public function initialize(): void {
		$this->moduleUrl = $this->getModulePageURL([], false);

		$this->registerPostControlPair('renderFilterPostButton');
		$this->registerSimplePostWidget(
			fn(Post $post) => $this->generateFilterPostUrl($post->getUid()),
			'filterPost',
			'Filter post'
		);
		$this->registerLinksAboveBarHook(_T('admin_nav_anti_spam_title'), $this->moduleUrl, _T('admin_nav_anti_spam'));
		$this->registerAdminHeaderHook('onGenerateModuleHeader');

		// makes a tripped filter clickable in the action log
		$this->registerActionReference('spamrule', fn(string $id): string => $this->getEntryUrl((int)$id));

		// and the hit record it left
		$this->registerActionReference('spamhit', fn(string $id): string => $this->getHitUrl((int)$id));

		// set antispam service instance
		$this->antiSpamService = getAntiSpamService();

		// filter hit records
		$this->hitRepository = getSpamHitRepository();

		$this->moduleContext->moduleEngine->addRoleProtectedListener($this->getRequiredRole(), 'ModuleHeader', function (string &$moduleHeader): void {
			$this->includeStylesheet('antiSpam.css', $moduleHeader);
		});
	}
	
	public function renderFilterPostButton(string &$modfunc, Post $post, bool $noScript): void {
		// generate filer post url
		$filterPostUrl = $this->generateFilterPostUrl($post->getUid());

		// generate the filter post button html and append it to the modfunc string
		$modfunc .= generateModerateButton(
			$filterPostUrl, 
			'FP', 
			'Filter post content', 
			'adminFilterPostFunction',
			$noScript
		);
	}

	/**
	 * Ship the filter form to the board page so the post menu's "Filter post" entry can open it
	 * in a window instead of navigating away. The form is cloned client-side and its pattern
	 * field filled with the post's own comment.
	 */
	private function onGenerateModuleHeader(string &$moduleHeader): void {
		// include the filter window js
		$this->includeScript('antiSpam.js', $moduleHeader);

		// render an empty new entry form for the window to clone
		$form = $this->moduleContext->adminPageRenderer->ParseBlock('NEW_ENTRY_FORM',
			[
				'{$MODULE_URL}' => sanitizeStr($this->moduleUrl),
				'{$PATTERN_VALUE}' => '',
				'{$CSRF_TOKEN}' => getCsrfHiddenInput(),
			]
		);

		$moduleHeader .= $this->generateTemplate('filterPostFormTemplate', $form);
	}

	private function generateFilterPostUrl(int $postUid): string {
		// generate and return url for 'newEntryForm' page
		return $this->getModulePageURL(['viewPage' => 'newEntryForm', 'post_uid' => $postUid], false, true);
	}

	public function ModulePage(): void {
		// handle POST requests.
		// these requests change something in the database, either deleting, creating, or modifying entries
		if($this->moduleContext->request->isPost()) {
			$this->handleRequests();
		}
		// handle GET requests
		// these are typically pages for viewing entries, or forms
		elseif ($this->moduleContext->request->isGet()) {
			$this->handlePages();
		}
	}

	private function handleRequests(): void {
		// get the action parameter
		$action = $this->moduleContext->request->getParameter('action', 'POST', '');

		// add an entry
		if($action === 'addEntry') {
			$this->handleNewEntry();
		}
		// delete entries
		elseif($action === 'delete') {
			$this->handleDeletions();
		}
		// handle modifications
		elseif($action === 'update') {
			$this->handleModification();
		}

		// invalid action
		else {
			throw new BoardException("Invalid action.");
		}
	}

	private function handleNewEntry(): void {
		// normalize and validate input
		$fields = $this->normalizeSpamRuleInput($this->moduleContext->request->allPost());

		// require a non-empty pattern
		if ($fields['pattern'] === '') {
			// the filter window needs the reason, not a redirect it cannot follow
			if ($this->moduleContext->request->isAjax()) {
				renderJsonErrorPage('A pattern is required.');
			}

			redirect($this->moduleUrl);
		}

		// a regex must compile before it is stored
		$this->assertRegexCompiles($fields);

		// get the current staff's user id
		$createdBy = $this->moduleContext->currentUserId;

		$this->moduleContext->transactionManager->run(function() use ($fields, $createdBy) {
			// add the entry
			$this->antiSpamService->addEntry(
				$fields['pattern'],
				$fields['matchType'],
				$fields['applySubject'],
				$fields['applyComment'],
				$fields['applyName'],
				$fields['applyEmail'],
				$fields['applyFilename'],
				$fields['applyOpOnly'],
				$fields['silentReject'],
				$fields['caseSensitive'],
				$fields['userMessage'],
				$fields['description'],
				$fields['action'],
				$fields['maxDistance'],
				$createdBy
			);
		});

		// submissions from the filter window only need to know it worked
		if ($this->moduleContext->request->isAjax()) {
			sendJsonResponse(['pattern' => $fields['pattern']]);
		}

		// then redirect
		redirect($this->moduleUrl);
	}

	private function handleDeletions(): void {
		// get all the IDs from the requests for entries that are to be deleted
		$entryIDs = $this->moduleContext->request->getParameter('entryIDs', 'POST');
		
		// database transaction to prevent potential race conditions
		$this->moduleContext->transactionManager->run(function() use($entryIDs) {
			// just redirect back to the index if none were selected
			if(empty($entryIDs)) {
				redirect($this->moduleUrl);
			}

			// delete the entries
			$this->antiSpamService->deleteEntries($entryIDs);
		});

		// redirect to index
		redirect($this->moduleUrl);
	}

	private function handleModification(): void {
		// get the target ID
		$entryId = $this->moduleContext->request->getParameter('entryId', 'POST');

		// just redirect if its null
		if (empty($entryId)) {
			redirect($this->moduleUrl);
		}

		// make sure its an integer
		$entryId = (int)$entryId;

		// normalize and validate input for update
		$fields = $this->normalizeSpamRuleInput($this->moduleContext->request->allPost(), true);

		// a regex must compile before it is stored
		$this->assertRegexCompiles($fields);

		$this->moduleContext->transactionManager->run(function() use ($entryId, $fields) {
			// modify entry
			$this->antiSpamService->modifyEntry($entryId, $fields);
		});

		// redirect to the entry
		redirect($this->getEntryUrl($entryId));
	}

	/**
	 * Refuse a regex rule whose pattern does not compile, or that exhausts the engine on
	 * ordinary text, so neither reaches the posting path. Fields without both a pattern and the
	 * regex type are left to the other checks.
	 *
	 * @param array $fields Normalized rule fields.
	 * @return void
	 * @throws BoardException When the pattern is not a valid regex or backtracks too much.
	 */
	private function assertRegexCompiles(array $fields): void {
		// only regex rules with a pattern in this submission
		if (($fields['matchType'] ?? '') !== 'regex' || !isset($fields['pattern'])) {
			return;
		}

		// the flags the posting path matches with, case folding included
		$pattern = wrapRegexBody($fields['pattern'], 'iu');

		if (!isValidRegex($pattern)) {
			$this->refuseRule('The regex pattern does not compile.');
		}

		// texts that almost match are where nested repeats blow up
		$samples = regexStressSamples($fields['pattern']);

		if (!regexStaysWithinLimits($pattern, $samples)) {
			$this->refuseRule(_T('anti_spam_pattern_too_slow'));
		}
	}

	/**
	 * Refuse a rule submission with a reason.
	 *
	 * @param string $message Why the rule was refused.
	 * @return never
	 * @throws BoardException For a non-AJAX request.
	 */
	private function refuseRule(string $message): never {
		// the filter window shows the reason instead of following a redirect
		if ($this->moduleContext->request->isAjax()) {
			renderJsonErrorPage($message);
			exit;
		}

		throw new BoardException($message);
	}

	private function normalizeSpamRuleInput(array $post, bool $isUpdate = false): array {
		$fields = [];

		// pattern
		if (!$isUpdate || array_key_exists('pattern', $post)) {
			$fields['pattern'] = isset($post['pattern'])
				? trim((string)$post['pattern'])
				: '';
		}

		// match type
		if (!$isUpdate || array_key_exists('matchType', $post)) {
			$allowedMatchTypes = ['contains', 'exact', 'fuzzy', 'regex'];
			$fields['matchType'] = in_array($post['matchType'] ?? '', $allowedMatchTypes, true)
				? $post['matchType']
				: 'contains';
		}

		// max distance
		if (!$isUpdate || array_key_exists('maxDistance', $post)) {
			if (array_key_exists('maxDistance', $post)) {
				$fields['maxDistance'] = $post['maxDistance'] === ''
					? null
					: max(0, (int)$post['maxDistance']);

				// prevent values greater than 5, as those are prone to false positives
				$fields['maxDistance'] = min(4, $fields['maxDistance']);
			} else {
				$fields['maxDistance'] = null;
			}
		}

		// match fields checkboxes
		if (!$isUpdate || array_key_exists('matchField', $post)) {
			$matchField = $post['matchField'] ?? [];

			if (!is_array($matchField)) {
				$matchField = [];
			}

			$fields['applySubject'] = in_array('subject', $matchField, true) ? 1 : 0;
			$fields['applyComment'] = in_array('comment', $matchField, true) ? 1 : 0;
			$fields['applyName']    = in_array('name', $matchField, true) ? 1 : 0;
			$fields['applyEmail']   = in_array('email', $matchField, true) ? 1 : 0;
			$fields['applyFilename'] = in_array('filename', $matchField, true) ? 1 : 0;
		}

		// opening post only
		$fields['applyOpOnly'] = !empty($post['applyOpOnly']) ? 1 : 0;

		// silent reject
		$fields['silentReject'] = !empty($post['silentReject']) ? 1 : 0;

		// case sensitivity
		$fields['caseSensitive'] = !empty($post['matchCase']) ? 1 : 0;

		// enabled/disable
		$fields['isActive'] = !empty($post['isActive']) ? 1 : 0;

		// action
		if (!$isUpdate || array_key_exists('spamAction', $post)) {
			$allowedActions = ['reject', 'mute', 'ban'];
			$fields['action'] = in_array($post['spamAction'] ?? '', $allowedActions, true)
				? $post['spamAction']
				: 'reject';
		}

		// description
		if (!$isUpdate || array_key_exists('description', $post)) {
			$fields['description'] = array_key_exists('description', $post) && trim($post['description']) !== ''
				? trim($post['description'])
				: null;
		}

		// user message
		if (!$isUpdate || array_key_exists('userMessage', $post)) {
			$fields['userMessage'] = array_key_exists('userMessage', $post) && trim($post['userMessage']) !== ''
				? trim($post['userMessage'])
				: null;
		}

		return $fields;
	}

	private function handlePages(): void {
		// get the page view
		$viewPage = $this->moduleContext->request->getParameter('viewPage', 'GET', '');
		
		// view the entry creation form
		if($viewPage === 'newEntryForm') {
			$this->drawNewEntryForm();
		}
		// handle viewing a specific entry
		elseif($viewPage === 'view') {
			$this->drawView();
		}
		// filter hits, all or one rule's
		elseif($viewPage === 'hits') {
			$this->drawHits();
		}
		// one filter hit
		elseif($viewPage === 'hit') {
			$this->drawHit();
		}

		// handle index
		else {
			$this->drawIndex();
		}
	}

	private function drawNewEntryForm(): void {
		// initialize pattern value as an empty string so we can set it if we need to
		$patternValue = '';
		
		// get the target post uid from request we so can optionally auto-fill the pattern field
		$postUid = $this->moduleContext->request->getParameter('post_uid', 'GET');

		// if the post uid is set then try to get the comment and set the pattern value to it
		if(!empty($postUid)) {
			// get the post
			$post = $this->moduleContext->postRepository->getPostByUid($postUid, true);

			// set the pattern value to the comment so it shows up the comment in the form
			$patternValue = $post->getComment() ?? '';

			// replace breaklines with new lines so line breaks are preserved
			$patternValue = str_replace(
				['<br>', '<br/>', '<br />'],
				"\n",
				$patternValue
			);

			// strip it of tags
			$patternValue = strip_tags($patternValue);

			// decode html elements just in case
			$patternValue = html_entity_decode($patternValue);

			// re-escape for the textarea, or a decoded </textarea> would close it
			$patternValue = sanitizeStr($patternValue);
		}

		// generate the form
		$form = $this->moduleContext->adminPageRenderer->ParseBlock('NEW_ENTRY_FORM', 
			[
				'{$MODULE_URL}' => sanitizeStr($this->moduleUrl),
				'{$PATTERN_VALUE}' => $patternValue,
				'{$CSRF_TOKEN}' => getCsrfHiddenInput(),
			]
		);

		// then render the page
		$this->renderPage($form);
	}

	private function drawView(): void {
		// get the id
		$id = $this->moduleContext->request->getParameter('id', 'GET');

		// fetch entry from database
		$entry = $this->antiSpamService->getEntry($id);

		// get template values
		$templateValues = $this->generateTemplateRowValues($entry);

		// add module url
		$templateValues['{$MODULE_URL}'] = sanitizeStr($this->moduleUrl);
		$templateValues['{$CSRF_TOKEN}'] = getCsrfHiddenInput();

		// this rule's hits
		$templateValues['{$RULE_HITS_URL}'] = sanitizeStr($this->getHitsUrl((int)$entry['id']));

		// add the edit form-specific templates
		$templateValues = array_merge(
			$templateValues, 
			$this->generateEditFormTemplateValues($entry)
		);

		// generate the table html
		$entryHtml = $this->moduleContext->adminPageRenderer->ParseBlock('ANTI_SPAM_ENTRY', $templateValues);

		// render the page
		$this->renderPage($entryHtml);
	}

	private function generateEditFormTemplateValues(array $entry): array {
		$values = [];

		// spam_string_rules.match_type
		$values['{$CONTAINS_SELECTED}'] = ($entry['match_type'] === 'contains');
		$values['{$EXACT_SELECTED}']    = ($entry['match_type'] === 'exact');
		$values['{$FUZZY_SELECTED}']    = ($entry['match_type'] === 'fuzzy');
		$values['{$REGEX_SELECTED}']    = ($entry['match_type'] === 'regex');

		// spam_string_rules.apply_subject
		$values['{$SUBJECT_SELECTED}'] = !empty($entry['apply_subject']);

		// spam_string_rules.apply_comment
		$values['{$COMMENT_SELECTED}'] = !empty($entry['apply_comment']);

		// spam_string_rules.apply_name
		$values['{$NAME_SELECTED}'] = !empty($entry['apply_name']);

		// spam_string_rules.apply_email
		$values['{$EMAIL_SELECTED}'] = !empty($entry['apply_email']);

		// spam_string_rules.apply_filename
		$values['{$FILENAME_SELECTED}'] = !empty($entry['apply_filename']);

		// spam_string_rules.apply_op_only
		$values['{$OP_ONLY_SELECTED}'] = !empty($entry['apply_op_only']);

		// spam_string_rules.silent_reject
		$values['{$SILENT_REJECT_SELECTED}'] = !empty($entry['silent_reject']);

		// spam_string_rules.case_sensitive
		$values['{$CASE_SENSITIVE}'] = !empty($entry['case_sensitive']);

		// spam_string_rules.action
		$values['{$REJECT_SELECTED}'] = ($entry['action'] === 'reject');
		$values['{$MUTE_SELECTED}']   = ($entry['action'] === 'mute');
		$values['{$BAN_SELECTED}']    = ($entry['action'] === 'ban');

		return $values;
	}

	private function drawIndex(): void {
		// get the entries per page config value
		// we'll just use the action log config value since they're similar html-wise
		$entriesPerPage = $this->getConfig('ACTIONLOG_MAX_PER_PAGE');

		// get current page
		$page = (int)$this->moduleContext->request->getParameter('page', 'GET', 1);

		// fetch anti-spam rule entries from database
		$entries = $this->antiSpamService->getEntries($entriesPerPage, $page);

		// get template values
		$templateValues = $this->generateIndexTemplateValues($entries);

		// generate the table html
		$indexHtml = $this->moduleContext->adminPageRenderer->ParseBlock('ANTI_SPAM_INDEX', $templateValues);

		// get the total number of spam rulesets
		$totalEntries = $this->antiSpamService->getTotalEntries();

		// generate pager
		$pagerHtml = drawPager($entriesPerPage, $totalEntries, $this->moduleUrl, $this->moduleContext->request);

		// render the page
		$this->renderPage($indexHtml, $pagerHtml);
	}

	private function generateIndexTemplateValues(array $entries): array {
		// init template array for loop
		$templateRows = [];

		// loop through and form template rows
		foreach($entries as $e) {
			// assemble template row
			$templateRows[] = $this->generateTemplateRowValues($e);
		}

		// return formed template values
		return [
			'{$ROWS}' => $templateRows,
			'{$MODULE_URL}' => sanitizeStr($this->moduleUrl),
			'{$CSRF_TOKEN}' => getCsrfHiddenInput(),
			'{$HITS_URL}' => sanitizeStr($this->getHitsUrl()),
		];
	}

	private function generateTemplateRowValues(array $entry): array {
		// generate url for viewing the whole entry
		$entryUrl = $this->getEntryUrl($entry['id']);
		
		// generate fields list
		$fieldsList = $this->generateAppliedFields($entry);

		// assemble values
		return
			[
				'{$ID}' => sanitizeStr($entry['id']),
				'{$PATTERN}' => sanitizeStr($entry['pattern']),
				'{$IS_ACTIVE}' => sanitizeStr($entry['is_active']),
				'{$DESCRIPTION}' => sanitizeStr($entry['description']),
				'{$ACTION}' => sanitizeStr($entry['action']),
				'{$MATCH_TYPE}' => sanitizeStr($entry['match_type']),
				'{$CREATED_BY}' => sanitizeStr($entry['created_by_username']),
				'{$CREATED_AT}' => sanitizeStr($entry['created_at']),
				'{$APPLIED_FIELDS}' => sanitizeStr($fieldsList),
				'{$CASE_SENSITIVE}' => sanitizeStr($entry['case_sensitive']),
				'{$USER_MESSAGE}' => sanitizeStr($entry['user_message']),
				'{$MAX_DISTANCE}' => sanitizeStr($entry['max_distance']),
				'{$VIEW_ENTRY_URL}' => sanitizeStr($entryUrl)
			];
	}

	private function getEntryUrl(int $entryId): string {
		return $this->getModulePageURL([
			'viewPage' => 'view',
			'id' => $entryId
		], false);
	}

	/**
	 * List filter hits, newest first, optionally only one rule's.
	 *
	 * @return void
	 */
	private function drawHits(): void {
		// same page size as the rule list
		$hitsPerPage = (int)$this->getConfig('ACTIONLOG_MAX_PER_PAGE');

		$page = max(1, (int)$this->moduleContext->request->getParameter('page', 'GET', 1));

		// only one rule's hits when asked
		$ruleId = $this->requestedRuleId();

		$hits = $this->hitRepository->getHits($hitsPerPage, ($page - 1) * $hitsPerPage, $ruleId);

		// the list
		$listHtml = $this->moduleContext->adminPageRenderer->ParseBlock('SPAM_HIT_LIST', $this->hitListValues($hits, $ruleId));

		// pager over the same filter
		$pagerHtml = drawPager($hitsPerPage, $this->hitRepository->countHits($ruleId), $this->getHitsUrl($ruleId), $this->moduleContext->request);

		$this->renderPage($listHtml, $pagerHtml);
	}

	/**
	 * Show one filter hit.
	 *
	 * @return void
	 * @throws BoardException When there is no such hit.
	 */
	private function drawHit(): void {
		$id = (int)$this->moduleContext->request->getParameter('id', 'GET', 0);

		$hit = $this->hitRepository->getHit($id);

		// pruned, or never was
		if (!$hit) {
			throw new BoardException('Filter hit not found.', 404);
		}

		// a list of one, so it draws the same as on the list page
		$hitHtml = $this->moduleContext->adminPageRenderer->ParseBlock('SPAM_HIT_LIST', $this->hitListValues([$hit], null));

		$this->renderPage($hitHtml);
	}

	/**
	 * The rule id the hit list is narrowed to, if any.
	 *
	 * @return int|null
	 */
	private function requestedRuleId(): ?int {
		$ruleId = (int)$this->moduleContext->request->getParameter('rule', 'GET', 0);

		return $ruleId > 0 ? $ruleId : null;
	}

	/**
	 * Template values for the hit list.
	 *
	 * @param array<int, array<string, mixed>> $hits   Hit rows.
	 * @param int|null                         $ruleId Rule the list is narrowed to, or null.
	 * @return array<string, mixed>
	 */
	private function hitListValues(array $hits, ?int $ruleId): array {
		// hit times drawn like post dates
		$view = new spamHitView(new postDateFormatter($this->getConfig('TIME_ZONE', 0)));

		$rows = [];

		// each hit's values
		foreach ($hits as $hit) {
			$rows[] = $view->templateValues($hit, $this->getHitUrl((int)$hit['id']), $this->ruleUrlOf($hit));
		}

		return [
			'{$MODULE_URL}' => sanitizeStr($this->moduleUrl),
			'{$HITS}' => $rows,
			'{$FILTER_NOTE}' => $this->hitFilterNote($ruleId),
			'{$EMPTY_NOTE}' => $rows ? '' : '<p>No hits recorded.</p>',
		];
	}

	/**
	 * Note above a list narrowed to one rule, with a way back to all hits.
	 *
	 * @param int|null $ruleId Rule id or null.
	 * @return string HTML.
	 */
	private function hitFilterNote(?int $ruleId): string {
		// not narrowed
		if ($ruleId === null) {
			return '';
		}

		return '<p>Showing hits of <a href="' . sanitizeStr($this->getEntryUrl($ruleId)) . '">rule #' . $ruleId . '</a> only. [<a href="' . sanitizeStr($this->getHitsUrl()) . '">All hits</a>]</p>';
	}

	/**
	 * Link to a hit's rule, or null once the rule is deleted.
	 *
	 * @param array<string, mixed> $hit Hit row.
	 * @return string|null
	 */
	private function ruleUrlOf(array $hit): ?string {
		return $hit['rule_id'] === null ? null : $this->getEntryUrl((int)$hit['rule_id']);
	}

	/**
	 * URL of the hit list, optionally one rule's.
	 *
	 * @param int|null $ruleId Rule id or null.
	 * @return string
	 */
	private function getHitsUrl(?int $ruleId = null): string {
		// the rule filter only when narrowing
		$params = $ruleId === null ? ['viewPage' => 'hits'] : ['viewPage' => 'hits', 'rule' => $ruleId];

		return $this->getModulePageURL($params, false);
	}

	/**
	 * URL of one hit.
	 *
	 * @param int $hitId Hit id.
	 * @return string
	 */
	private function getHitUrl(int $hitId): string {
		return $this->getModulePageURL(['viewPage' => 'hit', 'id' => $hitId], false);
	}

	private function generateAppliedFields(array $entry): string {
		$fields = [];

		// Map rule flags to human-readable field names
		$map = [
			'apply_subject' => 'subject',
			'apply_comment' => 'comment',
			'apply_name' => 'name',
			'apply_email' => 'email',
			'apply_filename' => 'filename'
		];

		// Collect enabled fields
		foreach($map as $flag => $label){
			if(!empty($entry[$flag])){
				$fields[] = $label;
			}
		}

		// Return comma-separated list (or empty string if none apply)
		return implode(', ', $fields);
	}

	private function renderPage(string $pageContentHtml, string $pagerHtml = ''): void {
		// assign placeholder values
		$pageContent = [
			'{$PAGE_CONTENT}' => $pageContentHtml,
			'{$PAGER}' => $pagerHtml
		];

		// parse the page
		$pageHtml = $this->moduleContext->adminPageRenderer->ParsePage('GLOBAL_ADMIN_PAGE_CONTENT', $pageContent, true);
		
		// echo output to browser
		echo $pageHtml;
	}
}