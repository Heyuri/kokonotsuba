<?php

namespace Kokonotsuba\Modules\privateMessage;

use Kokonotsuba\error\BoardException;
use Kokonotsuba\ip\ipAnonymizer;
use Kokonotsuba\request\request;

use function Kokonotsuba\libraries\_T;
use function Kokonotsuba\libraries\requirePostWithCsrf;
use function Puchiko\json\sendJsonResponse;
use function Puchiko\request\redirect;
use function Puchiko\strings\strlenUnicode;

class messageRequestHandler {
    public function __construct(
        private messageService $messageService,
        private messagePolicy $messagePolicy,
        private messageRenderer $messageRenderer,
        private messageUtility $messageUtility,
        private request $request,
        private int $inputMax = 100,
        private int $messagesPerPage = 20,
        private int $sendLimit = 10,
        private int $sendLimitWindow = 600,
    ) {}

	public function handleInboxPage(string $prefillRecipient = ''): void {
		$tripCode = $this->messageUtility->getUsertripCode();
		$modulePageUrl = $this->messageUtility->getModulePageURL();

		$page = ($this->request->hasParameter('page') && is_numeric($this->request->getParameter('page')))
			? max(1, (int) $this->request->getParameter('page'))
			: 1;

		$messages = $this->messageService->getAllMessagesForUser($tripCode, $page, $this->messagesPerPage);
		$totalEntries = $this->messageService->getAllMessagesCountForUser($tripCode);

		$this->messageRenderer->renderInboxPage(
			$messages,
			$modulePageUrl,
			$tripCode,
			$totalEntries,
			$this->messagesPerPage,
			$prefillRecipient
		);
	}

	/**
	 * Recipient tripcode requested via the post [PM] button, as a GET parameter.
	 * Returns an empty string unless it's a valid prefixed tripcode.
	 */
	private function getRequestedRecipient(): string {
		$recipient = trim($this->request->getParameter('recipient', 'GET') ?? '');

		if ($recipient === '' || !$this->messageUtility->isValidTripCode($recipient)) {
			return '';
		}

		return $recipient;
	}

	private function handleViewMessage(): void {
		$messageId = (int) $this->request->getParameter('view');
		$tripCode = $this->messageUtility->getUsertripCode();

		$message = $this->messageService->getMessageById($messageId);

		if (!$message) {
			throw new BoardException(_T('pm_message_not_found'), 404);
		}

		// only a party who has not deleted it can view
		if (!messageRepository::isVisibleTo($message, $tripCode)) {
			throw new BoardException(_T('pm_no_conversation'), 403);
		}

		// mark as read if this user is the recipient
		if ($message['recipient_tripcode'] === $tripCode && !$message['is_read']) {
			$this->messageService->markMessageAsRead($messageId);
			$message['is_read'] = 1;
		}

		$modulePageUrl = $this->messageUtility->getModulePageURL();
		$this->messageRenderer->renderViewMessage($message, $modulePageUrl, $tripCode);
	}

	public function handleWriteMessage(): void {
		$recipient = trim($this->request->getParameter('recipient', 'POST') ?? '');
		$rawName = trim($this->request->getParameter('name', 'POST') ?? '');
		$subject = trim($this->request->getParameter('subject', 'POST') ?? '');
		$body = trim($this->request->getParameter('body', 'POST') ?? '');

		if (empty($recipient) || empty($body)) {
			throw new BoardException(_T('pm_recipient_and_message_required'), 400);
		}

		if (strlenUnicode($recipient) > $this->inputMax) {
			throw new BoardException(_T('pm_input_too_long'), 400);
		}

		if (strlenUnicode($rawName) > $this->inputMax) {
			throw new BoardException(_T('pm_input_too_long'), 400);
		}

		if (strlenUnicode($subject) > $this->inputMax) {
			throw new BoardException(_T('pm_input_too_long'), 400);
		}

		if (strlenUnicode($body) > $this->inputMax) {
			throw new BoardException(_T('pm_input_too_long'), 400);
		}

		if (!$this->messageUtility->isValidTripCode($recipient)) {
			throw new BoardException(_T('pm_invalid_recipient'), 400);
		}

		$senderTripCode = $this->messageUtility->getUsertripCode();

		if (!$this->messagePolicy->canSendMessage($senderTripCode)) {
			throw new BoardException(_T('pm_login_required'), 403);
		}

		$ipAddress = (string) $this->request->userIp();

		$this->assertUnderSendLimit($senderTripCode, $ipAddress);

		$parsed = $this->messageUtility->parseName($rawName);
		$displayName = $parsed['name'];

		$this->messageService->sendMessage($senderTripCode, $recipient, $displayName, $subject, $body, $ipAddress);

		redirect($this->messageUtility->getModulePageURL());
		exit();
	}

	/**
	 * Refuse a message once the trip or the address has hit the send limit.
	 *
	 * @param string $senderTripCode Sender trip key.
	 * @param string $ipAddress Sender address.
	 * @return void
	 * @throws BoardException 429 when over the limit.
	 */
	private function assertUnderSendLimit(string $senderTripCode, string $ipAddress): void {
		// a lookup keyed on an address matches its anonymized form too
		$ipForms = ipAnonymizer::fromSettings()->storedForms($ipAddress);

		$isOver = $this->messageService->isOverSendLimit($senderTripCode, $ipForms, $this->sendLimit, $this->sendLimitWindow);
		if ($isOver) {
			throw new BoardException(_T('pm_send_limit_reached'), 429);
		}
	}

	private function handleDeleteMessages(): void {
		$ids = $this->getSelectedIds();
		if (!empty($ids)) {
			$tripCode = $this->messageUtility->getUsertripCode();
			$this->messageService->deleteMessagesForUser($ids, $tripCode);
		}

		redirect($this->messageUtility->getModulePageURL());
		exit;
	}

	private function getSelectedIds(): array {
		$selected = $this->request->getParameter('selected', 'POST', []);
		if (is_array($selected)) {
			return array_map('intval', $selected);
		}
		return [];
	}

	private function handleLogin(): void {
		$tripCodeInput = $this->request->getParameter('tripcodeLogin', 'POST') ?? '';

		if (empty($tripCodeInput) || !$this->messageUtility->isValidTripCodeInput($tripCodeInput)) {
			throw new BoardException(_T('pm_invalid_tripcode'), 400);
		}

		if (strlenUnicode($tripCodeInput) > $this->inputMax) {
			throw new BoardException(_T('pm_input_too_long'), 400);
		}

		$this->messageUtility->loginUser($tripCodeInput);

		// keep the requested PM recipient across the login redirect
		$recipient = $this->getRequestedRecipient();
		$redirectParams = $recipient !== '' ? ['recipient' => $recipient] : [];

		redirect($this->messageUtility->getModulePageURL($redirectParams));
		exit;
	}

	private function handleLogout(): void {
		$this->messageUtility->logoutUser();
		redirect($this->messageUtility->getModulePageURL());
		exit;
	}

	/**
	 * Dispatch a POST from one of the PM forms. Every action changes state, so each needs the CSRF token.
	 *
	 * @return void
	 */
	public function handlePostRequest(): void {
		// refuse a forged form before anything is read from it
		requirePostWithCsrf($this->request);

		$action = $this->request->getParameter('action', 'POST') ?? '';
		$tripAuthorized = $this->messageUtility->isLoggedIn();

		if ($action === 'tripLogin') {
			$this->handleLogin();
			return;
		}

		if (!$tripAuthorized) {
			throw new BoardException(_T('pm_login_required'), 403);
		}

		switch ($action) {
			case 'tripLogout':
				$this->handleLogout();
				return;
			case 'submitPm':
				$this->handleWriteMessage();
				return;
			case 'deletePm':
				$this->handleDeleteMessages();
				return;
			default:
				throw new BoardException(_T('page_not_found'), 404);
		}
	}

	private function handleLoginPage(string $prefillRecipient = ''): void {
		// the login form posts back to this URL, so a requested recipient
		// rides along as a GET parameter and survives the login
		$loginFormParams = $prefillRecipient !== '' ? ['recipient' => $prefillRecipient] : [];

		$this->messageRenderer->renderLoginPage($this->messageUtility->getModulePageURL($loginFormParams));
	}

	public function handleGetRequest(): void {
		if ($this->request->hasParameter('notifications')) {
			$this->handleNotificationsApi();
			return;
		}

		$tripAuthorized = $this->messageUtility->isLoggedIn();
		$recipient = $this->getRequestedRecipient();

		if (!$tripAuthorized) {
			$this->handleLoginPage($recipient);
			return;
		}

		if ($this->request->hasParameter('view')) {
			$this->handleViewMessage();
			return;
		}

		$this->handleInboxPage($recipient);
	}

	private function handleNotificationsApi(): void {
		if (!$this->messageUtility->isLoggedIn()) {
			sendJsonResponse(['unreadCount' => 0]);
			return;
		}

		$tripCode = $this->messageUtility->getUsertripCode();
		$unreadCount = $this->messageService->getUnreadMessageCount($tripCode);

		sendJsonResponse([
			'unreadCount' => $unreadCount,
			'title' => _T('pm_notification_title'),
			'body' => _T('pm_notification_body', $unreadCount),
			'url' => $this->messageUtility->getModulePageURL([], true),
		]);
	}
}