<?php

namespace Kokonotsuba\Modules\edit;

require_once __DIR__ . '/editAttachments.php';
require_once __DIR__ . '/editPostFields.php';
require_once __DIR__ . '/editedPostRenderer.php';
require_once __DIR__ . '/postRevisionService.php';
require_once __DIR__ . '/editActionType.php';

use Kokonotsuba\ban\banCheckpoint;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\board\board;
use Kokonotsuba\error\BoardException;
use Kokonotsuba\module_classes\abstractModuleMain;
use Kokonotsuba\module_classes\traits\AuditableTrait;
use Kokonotsuba\module_classes\traits\BanCheckpointTrait;
use Kokonotsuba\module_classes\traits\listeners\BelowCommentListenerTrait;
use Kokonotsuba\module_classes\traits\listeners\ModuleHeaderListenerTrait;
use Kokonotsuba\module_classes\traits\listeners\PostsPrefetchListenerTrait;
use Kokonotsuba\module_classes\traits\listeners\PostWidgetListenerTrait;
use Kokonotsuba\post\Post;
use Kokonotsuba\post\postTextCleaner;
use Kokonotsuba\post\textFormat;
use Kokonotsuba\renderers\post\postMenu;
use Kokonotsuba\userRole;

use const Kokonotsuba\GLOBAL_BOARD_UID;

use function Kokonotsuba\libraries\_T;
use function Kokonotsuba\libraries\generateModerateButton;
use function Kokonotsuba\libraries\getCsrfHiddenInput;
use function Kokonotsuba\libraries\getOrCreateCsrfToken;
use function Kokonotsuba\libraries\getRoleLevelFromSession;
use function Kokonotsuba\libraries\html\buildTagSelectOptions;
use function Kokonotsuba\libraries\html\getPageForPostPosition;
use function Kokonotsuba\libraries\parseNameField;
use function Kokonotsuba\libraries\rebuildBoardsFromPosts;
use function Kokonotsuba\libraries\requirePostWithCsrf;
use function Kokonotsuba\libraries\searchBoardArrayForBoard;
use function Kokonotsuba\libraries\validatePostInput;
use function Puchiko\json\renderJsonErrorPage;
use function Puchiko\json\renderPrivateJsonPage;
use function Puchiko\json\sendAjaxAndDetach;
use function Puchiko\request\redirect;
use function Puchiko\strings\sanitizeStr;

/**
 * The post editor, for readers and staff alike.
 *
 * There is one menu entry, one form and one endpoint; who is asking decides the rules. A reader
 * proves the post is theirs with its password and edits one live post, on its own board, while it
 * is still young enough. Staff holding CAN_EDIT_POST edit any post, deleted ones included, with no
 * password, no time limits and the attachments always open. Edit history lives in moduleAdmin.
 */
class moduleMain extends abstractModuleMain {
	use AuditableTrait;
	use BanCheckpointTrait;
	use BelowCommentListenerTrait;
	use ModuleHeaderListenerTrait;
	use PostsPrefetchListenerTrait;
	use PostWidgetListenerTrait;

	/** GET pageName that answers with the post's editable fields as JSON. */
	private const FIELDS_PAGE = 'fields';

	/** GET pageName that draws a post's edit history for readers. */
	private const HISTORY_PAGE = 'history';

	/** The post menu action the edit entry carries; postEdit.js opens the window on it. */
	private const WIDGET_ACTION = 'editPost';

	private editAttachments $attachments;
	private postRevisionService $revisions;

	/** @var array<int, ?array> Each drawn post's newest edit by uid, null when never edited. */
	private array $latestEdits = [];

	/** Set while the history page draws its versions, so they carry no edited notice of their own. */
	private bool $drawingHistory = false;

	public function getName(): string {
		return 'Post editing';
	}

	public function getVersion(): string {
		return 'Koko BBS Release';
	}

	public function initialize(): void {
		$this->registerActionTypes(editActionType::class);

		$this->attachments = new editAttachments($this->moduleContext);

		$this->revisions = new postRevisionService(new postRevisionRepository(
			databaseConnection::getInstance(),
			$this->moduleContext->getTableName('POST_EDIT_REVISION_TABLE'),
			$this->moduleContext->getTableName('ACCOUNT_TABLE')
		));

		$this->listenModuleHeader('onGenerateModuleHeader');
		$this->listenPostsPrefetch('onPrefetchLatestEdits');
		$this->listenBelowComment('onRenderEditedNotice');

		$engine = $this->moduleContext->moduleEngine;

		$engine->addRoleProtectedListener($this->getStaffEditRole(), 'ModeratePostWidget', function(array &$widgetArray, Post &$post) {
			$this->onRenderModerateWidget($widgetArray, $post);
		});

		// noscript fallback in the admin controls row
		$engine->addRoleProtectedListener($this->getStaffEditRole(), 'PostAdminControls', function(string &$modControlSection, Post &$post) {
			$modControlSection .= generateModerateButton($this->getStaffEditUrl($post->getUid()), 'E', _T('edit_post'), 'adminEditFunction', true);
		});

		// With reader editing off the entry is staff-only, and ModulePage() refuses readers holding an old URL.
		if (!$this->userEditingEnabled()) {
			return;
		}

		$this->listenPostWidget('onRenderPostWidget');
	}

	// ─── Frontend hooks ───────────────────────────────────────────

	/** @param Post[] $posts Load the page's edits in one query instead of one per post. */
	private function onPrefetchLatestEdits(array $posts): void {
		$uids = [];
		foreach ($posts as $post) {
			if ($post instanceof Post && !array_key_exists($post->getUid(), $this->latestEdits)) {
				$uids[] = $post->getUid();
			}
		}

		if ($uids === []) {
			return;
		}

		$found = $this->revisions->getLatestEditsForPosts($uids);
		foreach ($uids as $uid) {
			$this->latestEdits[$uid] = $found[$uid] ?? null;
		}
	}

	/** "Post was edited on ... by user/staff" under the comment, from the post's newest edit. */
	private function onRenderEditedNotice(string &$belowComment, Post $post, array $threadPosts, bool $adminMode): void {
		if ($this->drawingHistory) {
			return;
		}

		$uid = $post->getUid();

		// drawn without a prefetch (a single post, the edit window's response)
		if (!array_key_exists($uid, $this->latestEdits)) {
			$this->onPrefetchLatestEdits([$post]);
		}

		$edit = $this->latestEdits[$uid];
		if ($edit === null) {
			return;
		}

		$date = $this->moduleContext->postDateFormatter->formatPlainFromDateString($edit['edited_at']);
		$key = $edit['edited_by'] === null ? 'post_edited_by_poster' : 'post_edited_by_staff';

		// a staff edit may have removed something, so only poster edits link their history
		$historyLink = $edit['edited_by'] === null
			? ' <a class="postEditedHistory" href="' . $this->getModulePageURL(['postUid' => $uid, 'pageName' => self::HISTORY_PAGE]) . '">' . sanitizeStr(_T('post_edited_view')) . '</a>'
			: '';

		$belowComment .= '<div class="postEditedNotice"><small>' . sanitizeStr(_T($key, $date)) . $historyLink . '</small></div>';
	}


	/**
	 * Add the edit entry to the post dropdown. The href is a working link on its own, so
	 * middle-click and JS-off both land on the form page.
	 */
	private function onRenderPostWidget(array &$widgetArray, Post &$post): void {
		if (!$this->isReaderEditable($post)) {
			return;
		}

		$widgetArray[] = $this->buildWidgetEntry(
			$this->getEditFormUrl($post->getUid()),
			self::WIDGET_ACTION,
			_T('edit_own_post'),
			'',
			[],
			postMenu::GROUP_EDIT
		);
	}

	/**
	 * Staff get the same entry on every post. Where the reader entry is already drawn it covers
	 * them too, since the endpoint decides by role, so it is only added where that one is not.
	 */
	private function onRenderModerateWidget(array &$widgetArray, Post $post): void {
		if ($this->userEditingEnabled() && $this->isReaderEditable($post)) {
			return;
		}

		// legacy posts cannot be edited, so they get no entry
		if ($this->isLegacyPost($post)) {
			return;
		}

		$widgetArray[] = $this->buildWidgetEntry($this->getStaffEditUrl($post->getUid()), self::WIDGET_ACTION, _T('edit_own_post'), '', [], postMenu::GROUP_EDIT);
	}

	/**
	 * Ship the window's script and its form markup.
	 *
	 * The form carries no usable CSRF token: this hook also runs while static HTML is generated,
	 * and a token baked into a cached page would be wrong for everyone who later reads it, so the
	 * fields response hands the window a fresh one when it opens.
	 */
	private function onGenerateModuleHeader(string &$moduleHeader): void {
		$this->includeStylesheet('edit.css', $moduleHeader);
		$this->includeScript('postEdit.js', $moduleHeader);

		$formHtml = $this->moduleContext->adminPageRenderer->ParseBlock(
			'POST_EDIT_FORM',
			$this->buildFormValues()
		);

		$moduleHeader .= $this->generateTemplate('postEditFormTemplate', $formHtml);
	}

	// ─── Routing ──────────────────────────────────────────────────

	public function ModulePage(): void {
		$isStaff = $this->isStaffEditor();
		$request = $this->moduleContext->request;
		$postUid = $request->getParameter('postUid');

		validatePostInput($postUid);

		// past edits stay readable after reader editing is switched off
		if (!$request->isPost() && (string)$request->getParameter('pageName', 'GET', '') === self::HISTORY_PAGE) {
			$this->drawHistoryPage((int)$postUid);
			return;
		}

		if (!$isStaff && !$this->userEditingEnabled()) {
			throw new BoardException(_T('edit_own_disabled'), 403);
		}

		if ($request->isPost()) {
			requirePostWithCsrf($request);

			if ($isStaff) {
				$this->handleStaffEditRequest((int)$postUid);
			} else {
				$this->handleEditRequest((int)$postUid);
			}
			return;
		}

		if ((string)$request->getParameter('pageName', 'GET', '') === self::FIELDS_PAGE) {
			if ($isStaff) {
				$this->sendStaffFields((int)$postUid);
			} else {
				$this->sendFields((int)$postUid);
			}
			return;
		}

		if ($isStaff) {
			$this->drawStaffEditFormPage((int)$postUid);
		} else {
			$this->drawEditFormPage((int)$postUid);
		}
	}

	/**
	 * The values the window puts in its fields, plus a token for the form it cloned.
	 *
	 * Everything here is already on the page the reader is looking at, so no password is asked
	 * for yet — that is checked when the edit is actually submitted.
	 */
	private function sendFields(int $postUid): void {
		$post = $this->getEditablePost($postUid);

		renderPrivateJsonPage($this->buildFieldsPayload($post) + ['csrfToken' => getOrCreateCsrfToken()]);
	}

	/** The plain edit form, for readers without JS. */
	private function drawEditFormPage(int $postUid): void {
		$post = $this->getEditablePost($postUid);

		$this->assertEditable($post);

		$contentHtml = $this->moduleContext->adminPageRenderer->ParseBlock('POST_EDIT_FORM', $this->buildFormValues(
			$post->getUid(),
			$post->getNumber(),
			sanitizeStr($post->getName()),
			sanitizeStr($post->getEmail()),
			sanitizeStr($post->getSubject()),
			sanitizeStr(editPostFields::commentToEditableText($post->getComment(), $post->getTextFormat())),
			buildTagSelectOptions($this->getConfig('TAGS', []), $post->getTag()),
			getCsrfHiddenInput(),
			$this->withinAttachmentWindow($post) && $this->attachments->enabledFor($post),
			$this->attachments->renderList($post)
		));

		echo $this->moduleContext->adminPageRenderer->ParsePage('GLOBAL_ADMIN_PAGE_CONTENT', [
			'{$PAGE_CONTENT}' => $contentHtml,
			'{$PAGER}' => '',
		], false);
	}

	/**
	 * A post's edit history for readers, each version drawn as the post it was, newest first.
	 *
	 * A staff edit may have removed something, so nothing before the newest one is shown, and a
	 * post whose newest edit is by staff has no reader history at all.
	 */
	private function drawHistoryPage(int $postUid): void {
		$post = $this->getEditablePost($postUid);

		// oldest first, so each revision's edit is what made the next version
		$revisions = array_reverse($this->revisions->getRevisionsForPost($postUid));

		$firstShown = 0;
		foreach ($revisions as $index => $revision) {
			if ($revision['edited_by'] !== null) {
				$firstShown = $index + 1;
			}
		}

		if ($firstShown === count($revisions) && $firstShown > 0) {
			throw new BoardException(_T('post_history_unavailable'), 403);
		}

		$versions = [...$revisions, $this->revisions->snapshot($post)];
		$renderer = new editedPostRenderer($this->moduleContext);
		$entries = [];

		$this->drawingHistory = true;

		for ($index = $firstShown; $index < count($versions); $index++) {
			// made by the edit before it, or by the poster when it is the first
			$madeBy = $revisions[$index - 1] ?? null;

			if ($madeBy === null) {
				$by = _T('post_revision_posted_by', _T('post_revision_by_poster'));
				$madeAt = $post->getRoot();
			} else {
				$by = _T('post_revision_by', $madeBy['edited_by'] === null ? _T('post_revision_by_poster') : _T('post_revision_by_staff'));
				$madeAt = (string)$madeBy['edited_at'];
			}

			$entries[] = $this->moduleContext->adminPageRenderer->ParseBlock('POST_HISTORY_ENTRY', [
				'{$REVISION_HEADING}' => sanitizeStr(_T('post_revision_heading', $index + 1)),
				'{$IS_CURRENT}' => $index === count($revisions),
				'{$CURRENT_LABEL}' => sanitizeStr(_T('post_revision_current')),
				'{$REVISION_TIME}' => sanitizeStr($madeAt === '' ? '' : $this->moduleContext->postDateFormatter->formatPlainFromDateString($madeAt)),
				'{$REVISION_BY}' => sanitizeStr($by),
				'{$REVISION_POST}' => $renderer->render($post->withText($this->revisions->valuesOf($versions[$index])), true),
			]);
		}

		$this->drawingHistory = false;

		$contentHtml = $this->moduleContext->adminPageRenderer->ParseBlock('POST_HISTORY', [
			'{$PAGE_TITLE}' => sanitizeStr(_T('post_revisions_title', (string)$post->getNumber())),
			'{$REVISION_LIST}' => implode('', array_reverse($entries)),
			'{$NEVER_EDITED}' => $revisions === [],
			'{$NO_REVISIONS_TEXT}' => sanitizeStr(_T('post_revisions_none')),
		]);

		echo $this->moduleContext->adminPageRenderer->ParsePage('GLOBAL_ADMIN_PAGE_CONTENT', [
			'{$PAGE_CONTENT}' => $contentHtml,
			'{$PAGER}' => '',
		], false);
	}

	/** Staff fields: no attachment window, and the window told to drop the password row. */
	private function sendStaffFields(int $postUid): void {
		$post = $this->getStaffPost($postUid);

		renderPrivateJsonPage(
			$this->buildFieldsPayload($post, $this->attachments->payload($post))
			+ ['csrfToken' => getOrCreateCsrfToken(), 'staffEdit' => true]
		);
	}

	/** The plain edit form for staff, without the password row. */
	private function drawStaffEditFormPage(int $postUid): void {
		$post = $this->getStaffPost($postUid);

		$contentHtml = $this->moduleContext->adminPageRenderer->ParseBlock('POST_EDIT_FORM', $this->buildFormValues(
			$post->getUid(),
			$post->getNumber(),
			sanitizeStr($post->getName()),
			sanitizeStr($post->getEmail()),
			sanitizeStr($post->getSubject()),
			sanitizeStr(editPostFields::commentToEditableText($post->getComment(), $post->getTextFormat())),
			buildTagSelectOptions($this->getConfig('TAGS', []), $post->getTag()),
			getCsrfHiddenInput(),
			$this->attachments->enabledFor($post),
			$this->attachments->renderList($post),
			false
		));

		echo $this->moduleContext->adminPageRenderer->ParsePage('GLOBAL_ADMIN_PAGE_CONTENT', ['{$PAGE_CONTENT}' => $contentHtml], true);
	}

	// ─── Saving an edit ───────────────────────────────────────────

	private function handleEditRequest(int $postUid): void {
		$request = $this->moduleContext->request;

		$post = $this->getEditablePost($postUid);

		$this->assertEditable($post);
		$this->assertPasswordMatches($post);

		// read, screened, limited and cleaned exactly as the post form does it
		$textFields = $this->prepareTextFields($post, [
			'name' => postTextCleaner::readText($request->getParameter('postUserName', 'POST', '')),
			'email' => postTextCleaner::readText($request->getParameter('postEmail', 'POST', '')),
			'sub' => postTextCleaner::readText($request->getParameter('subject', 'POST', '')),
			'com' => postTextCleaner::readText($request->getParameter('comment', 'POST', '')),
		], true);

		$name = $textFields['name'];
		$email = $textFields['email'];
		$subject = $textFields['sub'];
		$comment = $textFields['com'];
		$tag = postTextCleaner::readText($request->getParameter('tag', 'POST', ''));

		// worked out before anything is written: an upload this board would refuse has to be
		// refused while the post is still untouched
		$attachmentPlan = $this->planAttachments($post);

		$this->assertLeavesSomethingToRead($comment, $attachmentPlan['remaining']);

		// the name split into name and trip, with the board's default for a blank name
		$nameFields = $this->buildNameFields($name, $post, true);

		// the post as it stands after the edit, used for the response and the redirect
		$editedPost = null;

		$this->moduleContext->transactionManager->run(function() use ($post, $postUid, $nameFields, $email, $subject, $comment, $tag, $attachmentPlan, &$editedPost) {
			// what the post said before this edit, filed against nobody: the poster made it
			$this->revisions->record($post, null);

			// the comment as it is stored, markers kept from the original
			$storedComment = editPostFields::editableTextToComment($comment, $post->getTextFormat(), $post->getComment());

			$this->moduleContext->postRepository->updatePost($postUid, $nameFields + [
				'email' => $email,
				'sub' => $subject,
				'com' => $storedComment,
				'tag' => $tag,
			]);

			$this->attachments->commit($post, $attachmentPlan, null);

			// the edited comment's quotes replace the old ones
			$this->relinkQuotes($post, $storedComment);

			// read the post back so the response and the redirect describe what was actually saved
			$editedPost = $this->getEditablePost($postUid);
		});

		$this->logAction("Edited own post No.{$editedPost->getNumber()}", $editedPost->getBoardUID(), editActionType::EDIT);

		$this->finishEdit($editedPost);
	}

	/**
	 * Save a staff edit: no password, no time limits and no field limits, and the attachments
	 * open on any post the board takes files on. A field the form did not send is left alone.
	 */
	private function handleStaffEditRequest(int $postUid): void {
		$request = $this->moduleContext->request;
		$accountId = (int)$this->moduleContext->currentUserId;

		// worked out before anything is written, so a refused upload leaves the post untouched
		$attachmentPlan = $this->attachments->plan($this->getStaffPost($postUid));

		$editedPost = null;

		$this->moduleContext->transactionManager->run(function() use ($request, $postUid, $accountId, $attachmentPlan, &$editedPost) {
			$post = $this->getStaffPost($postUid);

			$fields = $this->readSentStaffFields();

			// screened and cleaned as the post form does it, without the field limits
			$fields = $this->prepareTextFields($post, $fields, false);

			// a raw-HTML comment is drawn as markup, so only raw-HTML staff may rewrite it
			if (isset($fields['com'])) {
				$this->assertMayEditRawComment($post);

				$fields['com'] = editPostFields::editableTextToComment((string)$fields['com'], $post->getTextFormat(), $post->getComment());
			}

			// a sent name is split into name and trip, as the post form splits it
			if (isset($fields['name'])) {
				$fields = $this->buildNameFields((string)$fields['name'], $post, false) + $fields;
			}

			$this->revisions->record($post, $accountId);

			if ($fields) {
				$this->moduleContext->postRepository->updatePost($postUid, $fields);
			}

			$this->attachments->commit($post, $attachmentPlan, $accountId);

			// a sent comment's quotes replace the old ones
			if (isset($fields['com'])) {
				$this->relinkQuotes($post, $fields['com']);
			}

			$editedPost = $this->getStaffPost($postUid);
		});

		$this->logAction("Edited post No.{$editedPost->getNumber()}", $editedPost->getBoardUID() ?? GLOBAL_BOARD_UID, editActionType::EDIT);

		$this->finishEdit($editedPost);
	}

	/** Answer a saved edit: the re-rendered post for the window, or a redirect back to it. */
	private function finishEdit(Post $editedPost): void {
		$postUid = $editedPost->getUid();

		if ($this->moduleContext->request->isAjax()) {
			// built first: rendering a post rewrites its comment in place with the quote links,
			// and the fields the window falls back on have to stay as they are stored
			$payload = $this->buildFieldsPayload($editedPost);

			$renderer = new editedPostRenderer($this->moduleContext);
			$payload['html'] = $renderer->render($editedPost, $this->isThreadViewRequest());

			// answer the window before rebuilding: the page it edits is already up to date from
			// this payload, and an OP edit rebuilds every static page of the board
			sendAjaxAndDetach($payload);
			rebuildBoardsFromPosts([$postUid], $this->moduleContext->postService);
			exit;
		}

		rebuildBoardsFromPosts([$postUid], $this->moduleContext->postService);

		$this->redirectToPost($editedPost);
	}

	// ─── Authorization ────────────────────────────────────────────

	/**
	 * Whether this post may be edited by a reader at all, ban and age aside from the password.
	 *
	 * Checked before the form is drawn as well as before a save, so someone too late to edit is
	 * told so rather than being handed a form that will refuse them.
	 */
	private function assertEditable(Post $post): void {
		if (!$this->isReaderEditable($post)) {
			$this->fail(_T('edit_own_notplaintext'), 403);
		}

		// Editing is posting by another name: a ban that stops one stops the other, or a banned
		// poster would simply edit the post they are banned for.
		$this->assertNotBanned(banCheckpoint::POST, $post->getBoardUID());

		if (!$this->withinHours((int)$this->getModuleConfig('USER_EDIT_TIME_LIMIT', 1), $post)) {
			$this->fail(_T('edit_own_timeexceeded'), 403);
		}
	}

	/**
	 * Check the password the reader typed against the one the post was made with.
	 *
	 * An empty field falls back to the password cookie, exactly as deleting a post does, so the
	 * usual case of editing from the browser that made the post needs nothing typed at all.
	 */
	private function assertPasswordMatches(Post $post): void {
		$password = (string)$this->moduleContext->request->getParameter('pwd', 'POST', '');

		if ($password === '') {
			$password = (string)$this->moduleContext->cookieService->get('pwdc', '');
		}

		$passwordHash = $post->getPassword();

		// A post with no password stored belongs to nobody: there is nothing to prove.
		if ($passwordHash === '' || $password === '' || !password_verify($password, $passwordHash)) {
			$this->fail(_T('edit_own_wrongpassword'), 403);
		}
	}

	/**
	 * An edit may not empty a post out.
	 *
	 * The post form refuses a submission with neither text nor a file, so an edit that would
	 * leave one behind is refused for the same reason - counting the files the edit itself adds
	 * and drops, not the ones the post happens to carry right now.
	 *
	 * @param int $remainingAttachments Files the post is left with once the edit is applied.
	 */
	private function assertLeavesSomethingToRead(string $comment, int $remainingAttachments): void {
		if (trim($comment) === '' && $remainingAttachments === 0) {
			$this->fail(_T('regist_withoutcomment'), 400);
		}
	}

	/**
	 * What the edit does to the post's files, or nothing at all once that window has closed.
	 *
	 * Attachments have their own, shorter window: the text of an old post is still the poster's
	 * to fix, but swapping the file out from under a thread people have replied to is not the
	 * same act, so it stops much sooner.
	 */
	private function planAttachments(Post $post): array {
		if (!$this->withinAttachmentWindow($post)) {
			$this->assertNoAttachmentChangeRequested();

			return ['remove' => [], 'uploads' => [], 'remaining' => count($this->attachments->current($post))];
		}

		return $this->attachments->plan($post);
	}

	/** A form submitted before the window closed, or hand-written, is told why it is refused. */
	private function assertNoAttachmentChangeRequested(): void {
		$request = $this->moduleContext->request;

		$removals = $request->getParameter(editAttachments::REMOVE_FIELD, 'POST', []);
		$upload = $request->getFile(editAttachments::UPLOAD_FIELD);
		$uploaded = isset($upload['tmp_name']) && is_array($upload['tmp_name'])
			? count(array_filter($upload['tmp_name']))
			: 0;

		if ($removals || $uploaded > 0) {
			$this->fail(_T('edit_attachment_timeexceeded'), 403);
		}
	}

	/** Whether the post is still young enough for its files to be changed by its poster. */
	private function withinAttachmentWindow(Post $post): bool {
		if (!$this->attachments->enabledFor($post)) {
			return false;
		}

		return $this->withinHours((int)$this->getModuleConfig('ATTACHMENT_EDIT_TIME_LIMIT', 1), $post);
	}

	/**
	 * Whether a post is younger than a limit in hours. 0 hours is no limit, and a timestamp that
	 * will not parse lets the edit through rather than locking the post forever.
	 */
	private function withinHours(int $hours, Post $post): bool {
		if ($hours <= 0) {
			return true;
		}

		$postTime = strtotime($post->getRoot());

		return $postTime === false || time() - $postTime <= $hours * 3600;
	}

	/**
	 * The post columns an edited name field writes, read the way the post form reads it.
	 *
	 * "name#trip", "name##secure" and "name ## Capcode" go through the tripcode module as at post
	 * time. A name typed without any '#' leaves the post's trip and capcode as they are, since the
	 * form cannot show a trip's password back; "name#" alone removes the trip.
	 *
	 * @param string $rawName The name field as typed.
	 * @param Post $post The post being edited.
	 * @param bool $applyDefaultName Whether a blank name takes the board's default (reader edits).
	 * @return array<string, string> name, plus tripcode, secure_tripcode and capcode when a trip was typed.
	 */
	private function buildNameFields(string $rawName, Post $post, bool $applyDefaultName): array {
		// name, trip and capcode as typed
		$nameField = parseNameField($rawName);

		// a blank name takes the board's default on a reader's edit
		$name = $applyDefaultName ? $this->resolveName($nameField['name']) : $nameField['name'];

		// hash the trip and apply the fraud check, through the tripcode module
		$nameInfo = $this->generateNameTrip($name, $nameField, $post);

		// without a '#' the trip and capcode stay as they are
		if (!$nameField['has_trip']) {
			return ['name' => $nameInfo['name']];
		}

		return [
			'name' => $nameInfo['name'],
			'tripcode' => (string)$nameInfo['tripcode'],
			'secure_tripcode' => (string)$nameInfo['secure_tripcode'],
			'capcode' => (string)$nameInfo['capcode'],
		];
	}

	/**
	 * Hand a parsed name to the PostEditName listeners (the tripcode module), which set the hashed
	 * tripcode and secure_tripcode. With no listener both stay empty, so a trip's password is never
	 * stored as typed.
	 *
	 * @param string $name The name part.
	 * @param array $nameField parseNameField()'s result.
	 * @param Post $post The post being edited; its capcode is kept.
	 * @return array The name info after the listeners ran.
	 */
	private function generateNameTrip(string $name, array $nameField, Post $post): array {
		// the same keys RegistBegin hands the tripcode module
		$nameInfo = [
			'name' => $name,
			'tripcode_input' => $nameField['tripcode_input'],
			'secure_tripcode_input' => $nameField['secure_tripcode_input'],
			'capcode_input' => $nameField['capcode_input'],
			'capcode' => $post->getCapcode(),
			'roleLevel' => getRoleLevelFromSession(),
			'tripcode' => '',
			'secure_tripcode' => '',
		];

		// the tripcode module hashes the trip
		$this->moduleContext->moduleEngine->dispatch('PostEditName', [&$nameInfo]);

		return $nameInfo;
	}

	/** A blank name takes the board's default, exactly as it would at post time. */
	private function resolveName(string $name): string {
		if ($name !== '' && !preg_match("/^[ |　|]*$/", $name)) {
			return $name;
		}

		if (!$this->getConfig('ALLOW_NONAME', true)) {
			$this->fail(_T('regist_withoutname'), 400);
		}

		return (string)$this->getConfig('DEFAULT_NONAME', '');
	}

	// ─── Helpers ──────────────────────────────────────────────────

	/**
	 * Screen and clean an edit's text fields with the post form's own postTextCleaner, so an
	 * edited post obeys every rule a new one does. A refusal is answered as any edit error is.
	 *
	 * @param Post                  $post          The post being edited; its board's limits apply.
	 * @param array<string, string> $fields        Text fields by post column; others pass through.
	 * @param bool                  $enforceLimits Whether the field length limits apply.
	 * @return array<string, string> The fields, cleaned.
	 */
	private function prepareTextFields(Post $post, array $fields, bool $enforceLimits): array {
		$cleaner = new postTextCleaner($this->boardOfPost($post));

		try {
			// blocked text is refused for everyone, as on the post form
			$cleaner->screen($fields);

			return $enforceLimits ? $cleaner->finalize($fields) : $cleaner->clean($fields);
		} catch (BoardException $e) {
			$this->fail($e->getMessage(), 400);
		}
	}

	/**
	 * The fields a staff edit sent, as text; a field the form left out is not in the array.
	 *
	 * @return array<string, string> Sent fields by post column.
	 */
	private function readSentStaffFields(): array {
		$request = $this->moduleContext->request;

		// form field => post column
		$fieldMap = ['postUserName' => 'name', 'postEmail' => 'email', 'subject' => 'sub', 'comment' => 'com', 'tag' => 'tag'];

		$fields = [];

		// only what the form sent
		foreach ($fieldMap as $formField => $column) {
			$value = $request->getParameter($formField, 'POST');

			if ($value !== null) {
				$fields[$column] = postTextCleaner::readText($value);
			}
		}

		return $fields;
	}

	/**
	 * Replace a post's quote-links with the ones its saved comment holds, as the post form
	 * records them for a new post.
	 *
	 * @param Post   $post          The post being edited.
	 * @param string $storedComment Its comment as saved by the edit.
	 * @return void
	 */
	private function relinkQuotes(Post $post, string $storedComment): void {
		$this->moduleContext->quoteLinkService->relinkQuotesInComment($this->boardOfPost($post), $post->getUid(), $storedComment);
	}

	/**
	 * The board a post is on, falling back to the request's board.
	 *
	 * @param Post $post Any post.
	 * @return board Its board.
	 */
	private function boardOfPost(Post $post): board {
		return searchBoardArrayForBoard($post->getBoardUID()) ?? $this->moduleContext->board;
	}

	private function userEditingEnabled(): bool {
		return (bool)$this->getModuleConfig('ALLOW_USER_EDIT', true);
	}

	private function getStaffEditRole(): userRole {
		return $this->getConfig('AuthLevels.CAN_EDIT_POST', userRole::LEV_MODERATOR);
	}

	/** Whether the viewer edits as staff rather than as a poster. */
	private function isStaffEditor(): bool {
		return getRoleLevelFromSession()->isAtLeast($this->getStaffEditRole());
	}

	/**
	 * Fetch a post for staff, deleted ones included where the viewer may see them.
	 */
	private function getStaffPost(int $postUid): Post {
		$post = $this->moduleContext->postRepository->getPostByUID(
			$postUid,
			$this->moduleContext->postRenderingPolicy->viewDeleted()
		);

		validatePostInput($post, false);

		// legacy posts hold stored HTML that an edit would save unescaped, so nobody edits them
		if ($this->isLegacyPost($post)) {
			$this->fail(_T('edit_own_notplaintext'), 403);
		}

		return $post;
	}

	/**
	 * Whether a post predates plain-text storage and so cannot be edited.
	 *
	 * @param Post $post The post to check.
	 * @return bool True for a LEGACY_HTML post.
	 */
	private function isLegacyPost(Post $post): bool {
		return $post->getTextFormat() === textFormat::LEGACY_HTML;
	}

	/**
	 * Edit URL for staff, against the current script: staff edit from pages listing every board.
	 */
	private function getStaffEditUrl(int $postUid): string {
		return $this->getModulePageURL(['postUid' => $postUid], false, true);
	}

	/**
	 * Refuse a comment edit on a RAW_HTML post to staff below CAN_RAW_HTML: the comment is drawn
	 * unescaped, so editing it is writing raw HTML, which is otherwise that role's alone.
	 *
	 * @param Post $post The post being edited.
	 * @return void
	 */
	private function assertMayEditRawComment(Post $post): void {
		// plain-text comments are escaped when drawn
		if ($post->getTextFormat() !== textFormat::RAW_HTML) {
			return;
		}

		// the role the rawHtml module posts with
		$rawHtmlRole = $this->getConfig('AuthLevels.CAN_RAW_HTML', userRole::LEV_ADMIN);

		if (!getRoleLevelFromSession()->isAtLeast($rawHtmlRole)) {
			$this->fail(_T('edit_raw_html_role'), 403);
		}
	}

	/**
	 * Whether this post's text is safe to hand a reader an editor for.
	 *
	 * A pre-refactor row holds render-ready HTML in every text column, and a raw-HTML one is
	 * staff-authored markup on purpose: in both, whatever was typed into the form reaches the
	 * page as markup. That is fine for a moderator and is exactly what must not be true of a
	 * reader, so only posts stored as what the poster typed are theirs to edit. The default
	 * edit window is days wide, so in practice this only ever excludes posts already too old.
	 */
	private function isReaderEditable(Post $post): bool {
		return $post->getTextFormat() === textFormat::PLAIN_TEXT;
	}

	/**
	 * Fetch a post a reader is allowed to edit.
	 *
	 * Deleted posts are never fetched: a reader has no business pulling one back out, and the
	 * deleted-post viewer is a staff page.
	 */
	private function getEditablePost(int $postUid): Post {
		$post = $this->moduleContext->postRepository->getPostByUid($postUid);

		validatePostInput($post, false);

		if ($post->isDeleted()) {
			throw new BoardException(_T('post_not_found'), 404);
		}

		return $post;
	}

	/**
	 * The post as the edit form wants it: the stored values, with a legacy comment's <br> turned
	 * back into newlines so the textarea shows lines rather than markup.
	 *
	 * @param array|null $attachments The attachment half, or null for the reader's.
	 * @return array<string, mixed> JSON payload.
	 */
	private function buildFieldsPayload(Post $post, ?array $attachments = null): array {
		return [
			'postUid' => $post->getUid(),
			'postNumber' => $post->getNumber(),
			'postUserName' => $post->getName(),
			'postEmail' => $post->getEmail(),
			'subject' => $post->getSubject(),
			'comment' => editPostFields::commentToEditableText($post->getComment(), $post->getTextFormat()),
			'tag' => $post->getTag(),
			'textFormat' => $post->getTextFormat()->value,
		] + ($attachments ?? $this->attachmentPayload($post));
	}

	/**
	 * The attachment half of the fields response.
	 *
	 * A post past the attachment window still edits its text, so the window is told to leave the
	 * attachment row out rather than offer one that the save would refuse.
	 */
	private function attachmentPayload(Post $post): array {
		if (!$this->withinAttachmentWindow($post)) {
			return ['attachments' => [], 'attachmentLimit' => 0, 'canEditAttachments' => false];
		}

		return $this->attachments->payload($post);
	}

	/**
	 * Template values for POST_EDIT_FORM. Filled in twice: blank for the <template> the window
	 * clones, and populated for the no-JS page. Staff get no password row.
	 */
	private function buildFormValues(
		int $postUid = 0,
		int $postNumber = 0,
		string $name = '',
		string $email = '',
		string $subject = '',
		string $comment = '',
		?string $tagSelect = null,
		?string $csrfInput = null,
		bool $showAttachments = false,
		string $attachmentList = '',
		bool $showPassword = true
	): array {
		return [
			'{$MODULE_URL}' => sanitizeStr($this->getModulePageURL([], false)),
			'{$CSRF_TOKEN}' => $csrfInput ?? '<input type="hidden" name="csrf_token" value="">',
			'{$POST_UID}' => $postUid,
			'{$POST_NUMBER}' => $postNumber,
			'{$NAME}' => $name,
			'{$EMAIL}' => $email,
			'{$SUBJECT}' => $subject,
			'{$COMMENT}' => $comment,
			'{$TAG_SELECT}' => $tagSelect ?? buildTagSelectOptions($this->getConfig('TAGS', [])),
			'{$FORM_ATTACHMENTS}' => sanitizeStr(_T('edit_attachments')),
			'{$ATTACHMENTS_DESCRIPTION}' => _T('edit_attachments_description'),
			'{$NO_ATTACHMENTS_TEXT}' => sanitizeStr(_T('edit_attachments_none')),
			'{$SHOW_ATTACHMENTS}' => $showAttachments,
			'{$SHOW_PASSWORD}' => $showPassword,
			'{$ATTACHMENT_LIST}' => $attachmentList,
			'{$FORM_TITLE}' => sanitizeStr(_T('edit_own_form_title')),
			'{$FORM_NAME}' => sanitizeStr(_T('form_name')),
			'{$FORM_EMAIL}' => sanitizeStr(_T('form_email')),
			'{$FORM_TOPIC}' => sanitizeStr(_T('form_topic')),
			'{$FORM_COMMENT}' => sanitizeStr(_T('form_comment')),
			'{$FORM_TAG}' => sanitizeStr(_T('form_tag')),
			'{$FORM_PASSWORD}' => sanitizeStr(_T('edit_own_password')),
			'{$PASSWORD_HINT}' => sanitizeStr(_T('edit_own_password_hint')),
			'{$SUBMIT_TEXT}' => sanitizeStr(_T('edit_own_submit')),
		];
	}

	/** URL of this module's edit form for a post, on the board the reader is on. */
	private function getEditFormUrl(int $postUid, bool $forHtml = false): string {
		return $this->getModulePageURL(['postUid' => $postUid], $forHtml);
	}

	/**
	 * Whether the page the edit was made from shows a single thread.
	 *
	 * The window sends its own context because this request is made against the module URL, which
	 * carries none: the same post is marked up differently in a thread than in an index listing.
	 */
	private function isThreadViewRequest(): bool {
		return $this->moduleContext->request->getParameter('threadView', 'POST', '1') !== '0';
	}

	/** Edit rejected: JSON error for the window, a board exception for the plain form. */
	private function fail(string $message, int $statusCode): never {
		if ($this->moduleContext->request->isAjax()) {
			renderJsonErrorPage($message, $statusCode);
			exit;
		}

		throw new BoardException($message, $statusCode);
	}

	/** Send the reader back to the post they just edited. */
	private function redirectToPost(Post $post): void {
		$board = $this->boardOfPost($post);
		$postNumber = $post->getNumber();

		if (!$postNumber) {
			redirect($board->getBoardURL());
			return;
		}

		// replies live under their thread, so link the thread and anchor the post within it
		$threadNumber = $post->getOpNumber() ?: $postNumber;
		$page = getPageForPostPosition($post->getObjectivePosition(), $board->getConfigValue('REPLIES_PER_PAGE', 200));

		redirect($board->getBoardThreadURL($threadNumber, $postNumber, false, $page));
	}
}
