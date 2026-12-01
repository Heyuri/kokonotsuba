<?php

namespace Kokonotsuba\Modules\perceptualBan;

require_once __DIR__ . '/perceptualBanRepository.php';
require_once __DIR__ . '/perceptualBanService.php';
require_once __DIR__ . '/perceptualBanLib.php';
require_once __DIR__ . '/perceptualHasher.php';
require_once __DIR__ . '/perceptualBanActionType.php';

use Kokonotsuba\error\BoardException;
use Kokonotsuba\module_classes\abstractModuleAdmin;
use Kokonotsuba\module_classes\traits\AuditableTrait;
use Kokonotsuba\module_classes\traits\listeners\PostControlHooksTrait;
use Kokonotsuba\userRole;
use Kokonotsuba\post\Post;

use function Kokonotsuba\libraries\_T;
use function Kokonotsuba\libraries\getCsrfHiddenInput;
use function Kokonotsuba\libraries\html\drawPager;
use function Kokonotsuba\libraries\requirePostWithCsrf;
use function Kokonotsuba\libraries\searchBoardArrayForBoard;
use function Puchiko\json\sendAjaxAndDetach;
use function Puchiko\request\redirect;
use function Kokonotsuba\Modules\perceptualBan\getPerceptualBanService;
use function Kokonotsuba\Modules\perceptualBan\getPerceptualHasher;
use function Puchiko\strings\sanitizeStr;

class moduleAdmin extends abstractModuleAdmin {
	use AuditableTrait;
	use PostControlHooksTrait;

	private perceptualBanService $perceptualBanService;
	private perceptualHasher $perceptualHasher;
	private string $moduleUrl;

	public function getRequiredRole(): userRole {
		return $this->getConfig('AuthLevels.CAN_BAN_FILES', userRole::LEV_MODERATOR);
	}

	public function getName(): string {
		return 'Perceptual file ban management';
	}

	public function getVersion(): string {
		return '1.0';
	}

	public function initialize(): void {
		$this->moduleUrl = $this->getModulePageURL([], false);

		$this->perceptualBanService = getPerceptualBanService($this->moduleContext->transactionManager);
		$this->perceptualHasher = getPerceptualHasher();

		$this->listenProtected('ModerateAttachmentWidget', function(array &$widgetArray, array &$fileData) {
			$this->onRenderAttachmentWidget($widgetArray, $fileData);
		});
		// makes an enforced file ban clickable in the action log
		$this->registerActionReference('perceptualban', fn(string $id): string => $this->getModulePageURL(['id' => (int) $id], false));

		$this->registerLinksAboveBarHook(_T('admin_nav_perceptual_ban_title'), $this->moduleUrl, _T('admin_nav_perceptual_ban'), 'files');

		$this->listenProtected('ModuleAdminHeader', function(string &$moduleHeader) {
			$this->includeScript('perceptualBan.js', $moduleHeader);
		});
	}

	private function onRenderAttachmentWidget(array &$widgetArray, array &$fileData): void {
		$mimeType = $fileData['mimeType'] ?? '';
		$hasAttachment = !empty($fileData) && $this->perceptualHasher->isHashableMedia($mimeType);
		$canDelete = $this->canDeleteAttachment($fileData);

		if ($hasAttachment) {
			$banUrl = $this->getModulePageURL([
				'action' => 'banOnly',
				'post_uid' => $fileData['postUid'],
				'fileId' => $fileData['fileId'],
			], false, true);
			$widgetArray[] = $this->buildWidgetEntry($banUrl, 'PBanFile', _T('perceptual_ban_btn_title'), '');
		}

		if ($canDelete) {
			$bdUrl = $this->getModulePageURL([
				'action' => 'banAndDelete',
				'post_uid' => $fileData['postUid'],
				'fileId' => $fileData['fileId'],
			], false, true);
			$widgetArray[] = $this->buildWidgetEntry($bdUrl, 'PBanDeleteFile', _T('perceptual_ban_bd_btn_title'), '');
		}
	}

	public function ModulePage(): void {
		$action = $this->moduleContext->request->getParameter('action', null, '');

		if ($action === 'banAndDelete') {
			requirePostWithCsrf($this->moduleContext->request);
			$this->handleBanAndDelete();
			return;
		}

		if ($action === 'banOnly') {
			requirePostWithCsrf($this->moduleContext->request);
			$this->handleBanOnly();
			return;
		}

		if ($this->moduleContext->request->isPost()) {
			$this->handleRequests();
		} elseif ($this->moduleContext->request->isGet()) {
			$this->drawIndex();
		}
	}

	private function handleRequests(): void {
		$action = $this->moduleContext->request->getParameter('action', 'POST', '');

		if ($action === 'addBan') {
			$this->handleAddBan();
		} elseif ($action === 'delete') {
			$this->handleDeletions();
		} else {
			throw new BoardException(_T('perceptual_ban_invalid_action'));
		}
	}

	private function handleBanAndDelete(): void {
		$postUid = $this->moduleContext->request->getParameter('post_uid', 'GET', null);
		$post = $this->fetchValidatedPost($postUid);

		$fileId = (int) ($this->moduleContext->request->getParameter('fileId', 'GET', 0));
		if (empty($fileId)) {
			throw new BoardException(_T('perceptual_ban_no_file'));
		}

		$attachment = $post->getAttachmentById($fileId);
		if (!$attachment) {
			throw new BoardException(_T('attachment_not_found'));
		}

		$hashHex = $this->computeHashFromAttachment($attachment);

		$board = searchBoardArrayForBoard($post->getBoardUID());
		$boardUID = $board->getBoardUID();

		$this->perceptualBanService->addBan($hashHex, $this->moduleContext->currentUserId);

		$this->moduleContext->deletedPostsService->deleteFilesFromPosts([$attachment], $this->moduleContext->currentUserId);

		$this->moduleContext->actionLoggerService->logAction(
			'Perceptually banned and deleted file (pHash: ' . $hashHex . ') from post No.' . $post->getNumber(),
			$boardUID,
			perceptualBanActionType::MANAGE
		);

		if ($this->moduleContext->request->isAjax()) {
			sendAjaxAndDetach(['success' => true] + $this->getFileDeletionResult($fileId));
			$this->rebuildBoardForPost($board, $post);
			exit;
		}

		$this->rebuildBoardForPost($board, $post);
		redirect('back');
	}

	private function handleBanOnly(): void {
		$postUid = $this->moduleContext->request->getParameter('post_uid', 'GET', null);
		$post = $this->fetchValidatedPost($postUid);

		$fileId = (int) ($this->moduleContext->request->getParameter('fileId', 'GET', 0));
		if (empty($fileId)) {
			throw new BoardException(_T('perceptual_ban_no_file'));
		}

		$attachment = $post->getAttachmentById($fileId);
		if (!$attachment) {
			throw new BoardException(_T('attachment_not_found'));
		}

		$hashHex = $this->computeHashFromAttachment($attachment);

		$board = searchBoardArrayForBoard($post->getBoardUID());
		$boardUID = $board->getBoardUID();

		$this->perceptualBanService->addBan($hashHex, $this->moduleContext->currentUserId);

		$this->moduleContext->actionLoggerService->logAction(
			'Perceptually banned file (pHash: ' . $hashHex . ') from post No.' . $post->getNumber(),
			$boardUID,
			perceptualBanActionType::MANAGE
		);

		if ($this->moduleContext->request->isAjax()) {
			sendAjaxAndDetach(['success' => true]);
		} else {
			redirect('back');
		}
	}

	private function computeHashFromAttachment(array $attachment): string {
		$attachmentObj = $this->moduleContext->fileService->getAttachment($attachment['fileId']);
		if (!$attachmentObj) {
			throw new BoardException(_T('attachment_not_found'));
		}

		$mimeType = $attachment['mimeType'] ?? '';
		$filePath = $attachmentObj->getPath();

		if (!file_exists($filePath)) {
			throw new BoardException(_T('perceptual_ban_file_missing'));
		}

		if ($this->perceptualHasher->needsFrameExtraction($mimeType)) {
			$hashHex = $this->perceptualHasher->computeHashFromAnimated($filePath);
		} else {
			$hashHex = $this->perceptualHasher->computeHash($filePath);
		}

		if ($hashHex === null) {
			throw new BoardException(_T('perceptual_ban_hash_failed'));
		}

		return $hashHex;
	}

	private function handleAddBan(): void {
		$hashHex = trim($this->moduleContext->request->getParameter('phash', 'POST', ''));

		if ($hashHex === '' || !preg_match('/^[a-fA-F0-9]{16}$/', $hashHex)) {
			throw new BoardException(_T('perceptual_ban_invalid_hash'));
		}

		$this->perceptualBanService->addBan(
			$hashHex,
			$this->moduleContext->currentUserId
		);

		$this->moduleContext->actionLoggerService->logAction(
			'Perceptually banned hash: ' . $hashHex,
			$this->moduleContext->board->getBoardUID(),
			perceptualBanActionType::MANAGE
		);

		redirect($this->moduleUrl);
	}

	private function handleDeletions(): void {
		$entryIDs = $this->moduleContext->request->getParameter('entryIDs', 'POST', null);

		if (empty($entryIDs)) {
			redirect($this->moduleUrl);
		}

		$this->perceptualBanService->deleteEntries($entryIDs);

		$this->moduleContext->actionLoggerService->logAction(
			'Removed ' . count($entryIDs) . ' perceptual file ban(s)',
			$this->moduleContext->board->getBoardUID(),
			perceptualBanActionType::MANAGE
		);

		redirect($this->moduleUrl);
	}

	private function drawIndex(): void {
		$entriesPerPage = $this->getConfig('ACTIONLOG_MAX_PER_PAGE', 50);
		$page = (int) ($this->moduleContext->request->getParameter('page', 'GET', 0));
		$threshold = $this->getModuleConfig('HAMMING_THRESHOLD', 10);

		$entryId = $this->moduleContext->request->hasParameter('id', 'GET') ? (int) $this->moduleContext->request->getParameter('id', 'GET') : null;

		$entries = $this->perceptualBanService->getEntries($entriesPerPage, $page, $entryId);
		$totalEntries = $this->perceptualBanService->getTotalEntries($entryId);

		$templateRows = [];
		foreach ($entries as $entry) {
			$templateRows[] = [
				'{$ID}' => sanitizeStr($entry['id']),
				'{$PHASH_HEX}' => sanitizeStr($entry['phash_hex']),
				'{$ADDED_BY}' => sanitizeStr($entry['added_by_username'] ?? ''),
				'{$CREATED_AT}' => sanitizeStr($entry['created_at'] ?? ''),
			];
		}

		$indexHtml = $this->moduleContext->adminPageRenderer->ParseBlock('PERCEPTUAL_BAN_INDEX', [
			'{$ROWS}' => $templateRows,
			'{$MODULE_URL}' => sanitizeStr($this->moduleUrl),
			'{$CSRF_TOKEN}' => getCsrfHiddenInput(),
			'{$PHASH_VALUE}' => '',
			'{$THRESHOLD}' => sanitizeStr((string) $threshold),
			'{$PERCEPTUAL_BAN_INDEX_TITLE}' => _T('perceptual_ban_index_title'),
			'{$PERCEPTUAL_BAN_HASH_LABEL}' => _T('perceptual_ban_hash_label'),
			'{$PERCEPTUAL_BAN_ADDED_BY_LABEL}' => _T('perceptual_ban_added_by_label'),
			'{$PERCEPTUAL_BAN_DATE_LABEL}' => _T('perceptual_ban_date_label'),
			'{$PERCEPTUAL_BAN_DELETE_LABEL}' => _T('perceptual_ban_delete_label'),
			'{$PERCEPTUAL_BAN_ADD_TITLE}' => _T('perceptual_ban_add_title'),
			'{$PERCEPTUAL_BAN_THRESHOLD_LABEL}' => _T('perceptual_ban_threshold_label'),
			'{$FORM_SUBMIT_BTN}' => _T('form_submit_btn'),
			'{$PERCEPTUAL_BAN_NO_ENTRIES}' => _T('perceptual_ban_no_entries'),
		]);

		$pagerHtml = drawPager($entriesPerPage, $totalEntries, $this->moduleUrl, $this->moduleContext->request);

		$this->renderPage($indexHtml, $pagerHtml);
	}

	private function renderPage(string $pageContentHtml, string $pagerHtml = ''): void {
		$pageContent = [
			'{$PAGE_CONTENT}' => $pageContentHtml,
			'{$PAGER}' => $pagerHtml,
		];

		$pageHtml = $this->moduleContext->adminPageRenderer->ParsePage('GLOBAL_ADMIN_PAGE_CONTENT', $pageContent, true);
		echo $pageHtml;
	}
}