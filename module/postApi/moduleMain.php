<?php

namespace Kokonotsuba\Modules\postApi;

use Kokonotsuba\board\board;
use Kokonotsuba\board\boardRebuilder;
use Kokonotsuba\containers\moduleEngineContext;
use Kokonotsuba\module_classes\abstractModuleMain;
use Kokonotsuba\module_classes\moduleEngine;
use Kokonotsuba\module_classes\traits\listeners\FormFuncsListenerTrait;
use Kokonotsuba\module_classes\traits\listeners\ModuleHeaderListenerTrait;
use Kokonotsuba\post\helper\postDateFormatter;
use Kokonotsuba\post\Post;
use Kokonotsuba\quote_link\textQuoteMatcher;
use Kokonotsuba\renderers\boardRendererFactory;
use Kokonotsuba\template\templateEngine;

use function Kokonotsuba\libraries\_T;
use function Kokonotsuba\libraries\isActiveStaffSession;
use function Kokonotsuba\libraries\searchBoardArrayForBoard;
use function Puchiko\json\renderCachedJsonPage;
use function Puchiko\json\renderJsonErrorPage;
use function Puchiko\json\renderPrivateJsonPage;
use function Puchiko\strings\sanitizeStr;

class moduleMain extends abstractModuleMain {
	use FormFuncsListenerTrait;
	use ModuleHeaderListenerTrait;

	/** Memoized staff-session check for this request (null until first resolved). */
	private ?bool $isStaffSession = null;

	/** Template to fall back on when the page's own template has no post block. */
	private const FALLBACK_TEMPLATE = 'kokoimg';

	/** How long a quote lookup that found nothing may be cached. */
	private const MISS_CACHE_SECONDS = 900;

	/** Fallback engine, built on first use and reused across the posts of one request. */
	private ?templateEngine $fallbackTemplateEngine = null;

	/** One renderer factory per template engine the posts may be drawn with. */
	private array $rendererFactories = [];

	/** @var array|null Quote links for the posts this request renders, fetched in one query. */
	private ?array $preloadedQuoteLinks = null;

	/**
	 * Whether the current request comes from a logged-in staff member.
	 *
	 * Resolved once per request. When true, post HTML is rendered in admin mode
	 * (poster IPs, mod controls) and the response must not be shared-cached.
	 */
	private function isStaff(): bool {
		return $this->isStaffSession ??= isActiveStaffSession();
	}

	/**
	 * Send a JSON payload, choosing cache policy by viewer.
	 *
	 * Staff responses carry admin-mode content (IPs) and are marked private/no-store so shared
	 * caches never serve them to other users, and so a moderator never reads a post from a cache
	 * that was filled before they deleted it. Everyone else gets the public, IP-free,
	 * cacheable response.
	 */
	private function renderPostDataResponse(array|string $data, int $cacheSeconds = 60, int $statusCode = 200): void {
		if ($this->isStaff()) {
			renderPrivateJsonPage($data, $statusCode);
			return;
		}

		// the public answer is the same for every reader, but a request carrying a session is
		// answered from the staff branch above, so a shared cache has to key on the cookie or
		// it would hand a staff member somebody else's public copy and back
		header('Vary: Cookie');
		renderCachedJsonPage($data, $cacheSeconds, $statusCode);
	}

	/**
	 * Let go of the session before the work of a public read starts.
	 *
	 * Every request opens a session and PHP holds its lock until the script ends, so without
	 * this a reader hovering two quotes has them answered one after the other, and their next
	 * page load waits behind both. Staff keep theirs: their posts are rendered with the
	 * controls, and those read the session.
	 */
	private function releaseSessionForReads(): void {
		if (!$this->isStaff() && session_status() === PHP_SESSION_ACTIVE) {
			session_write_close();
		}
	}

	public function getName(): string {
		return 'Post API';
	}

	public function getVersion(): string {
		return '1.0';
	}

	public function initialize(): void {
		$this->addFormFuncLink($this->getModulePageURL(['pageName' => 'info'], false), _T('post_api_link'));
		$this->listenModuleHeader('onGenerateModuleHeader');
	}

	/**
	 * Inject the API base URL meta tag into the page header.
	 *
	 * A live page drawn for staff also says so, which is how the page script knows to ask with
	 * the session cookie: staff get their own rendering of a quoted post, uncached, while every
	 * other reader sends no cookie and gets the one public answer a shared cache can hold.
	 * Static html is built once and read by everybody, so it never carries the staff mark.
	 */
	private function onGenerateModuleHeader(string &$moduleHeader): void {
		$this->includeStylesheet('postApi.css', $moduleHeader);
		$apiUrl = $this->getModulePageURL();
		$fetchingText = sanitizeStr(_T('post_api_fetching'));

		$moduleHeader .= '<meta name="postApiUrl" content="' . $apiUrl . '">';
		$moduleHeader .= '<meta name="postApiFetchingText" content="' . $fetchingText . '">';

		if ($this->isStaff() && !boardRebuilder::isRenderingStaticHtml()) {
			$moduleHeader .= '<meta name="postApiStaff" content="1">';
		}
	}

	/** Module page — routes between info page and JSON API endpoints. */
	public function ModulePage(): void {
		$pageName = $this->moduleContext->request->getParameter('pageName', 'GET', '');

		if ($pageName === 'info') {
			$this->renderInfoPage();
			return;
		}

		if ($pageName === 'thread') {
			$this->handleThreadPostsRequest();
			return;
		}

		if ($pageName === 'threads') {
			$this->handleThreadListRequest();
			return;
		}

		if ($pageName === 'quote') {
			$this->handleQuoteLookupRequest();
			return;
		}

		// Default: single post API
		$this->handleSinglePostRequest();
	}

	/** Render the API documentation info page. */
	private function renderInfoPage(): void {
		$board = $this->moduleContext->board;
		$baseApiUrl = sanitizeStr($this->getModulePageURL([], false));

		$this->moduleContext->adminPageRenderer->setTemplate('admin');
		$infoHtml = $this->moduleContext->adminPageRenderer->ParseBlock('POST_API_INFO', [
			'{$API_BASE_URL}'              => $baseApiUrl,
			'{$POST_API_TITLE}'            => _T('post_api_title'),
			'{$POST_API_DESCRIPTION}'      => _T('post_api_description'),
			'{$GET_SINGLE_POST}'           => _T('post_api_get_single_post'),
			'{$RETURNS_JSON_POST}'         => _T('post_api_returns_json_post'),
			'{$PARAMETERS}'                => _T('post_api_parameters'),
			'{$TH_PARAMETER}'              => _T('post_api_th_parameter'),
			'{$TH_TYPE}'                   => _T('post_api_th_type'),
			'{$TH_DESCRIPTION}'            => _T('post_api_th_description'),
			'{$TH_FIELD}'                  => _T('post_api_th_field'),
			'{$POST_UID_DESC}'             => _T('post_api_post_uid_desc'),
			'{$RESPONSE_FIELDS}'           => _T('post_api_response_fields'),
			'{$FIELD_POST_UID}'            => _T('post_api_field_post_uid'),
			'{$FIELD_TIMESTAMP}'           => _T('post_api_field_timestamp'),
			'{$FIELD_NAME}'                => _T('post_api_field_name'),
			'{$FIELD_TRIPCODE}'            => _T('post_api_field_tripcode'),
			'{$FIELD_SECURE_TRIPCODE}'     => _T('post_api_field_secure_tripcode'),
			'{$FIELD_CAPCODE}'             => _T('post_api_field_capcode'),
			'{$FIELD_EMAIL}'               => _T('post_api_field_email'),
			'{$FIELD_SUBJECT}'             => _T('post_api_field_subject'),
			'{$FIELD_COMMENT}'             => _T('post_api_field_comment'),
			'{$FIELD_PARENT_THREAD_UID}'   => _T('post_api_field_parent_thread_uid'),
			'{$FIELD_PARENT_POST_NUMBER}'  => _T('post_api_field_parent_post_number'),
			'{$FIELD_HTML}'                => _T('post_api_field_html'),
			'{$GET_THREAD_POSTS}'          => _T('post_api_get_thread_posts'),
			'{$RETURNS_JSON_THREAD}'       => _T('post_api_returns_json_thread'),
			'{$THREAD_UID_DESC}'           => _T('post_api_thread_uid_desc'),
			'{$PAGE_PARAM_DESC}'           => _T('post_api_page_param_desc'),
			'{$RESPONSE}'                  => _T('post_api_response'),
			'{$THREAD_RESPONSE_DESC}'      => _T('post_api_thread_response_desc'),
			'{$BOARD_UID_DESC}'            => _T('post_api_board_uid_desc'),
			'{$GET_THREAD_LIST}'           => _T('post_api_get_thread_list'),
			'{$RETURNS_JSON_THREAD_LIST}'  => _T('post_api_returns_json_thread_list'),
			'{$THREAD_LIST_RESPONSE_DESC}' => _T('post_api_thread_list_response_desc'),
			'{$THREAD_LIST_FIELD_THREAD_UID}' => _T('post_api_thread_list_field_thread_uid'),
			'{$THREAD_LIST_FIELD_SUBJECT}' => _T('post_api_thread_list_field_subject'),
			'{$THREAD_LIST_FIELD_LAST_BUMP_TIME}' => _T('post_api_thread_list_field_last_bump_time'),
			'{$THREAD_LIST_FIELD_CREATED_TIME}' => _T('post_api_thread_list_field_created_time'),
			'{$THREAD_LIST_FIELD_POST_COUNT}' => _T('post_api_thread_list_field_post_count'),
			'{$GET_QUOTE_SOURCE}'          => _T('post_api_get_quote_source'),
			'{$RETURNS_JSON_QUOTE_SOURCE}' => _T('post_api_returns_json_quote_source'),
			'{$BEFORE_UID_DESC}'           => _T('post_api_before_uid_desc'),
			'{$QUOTE_TEXT_DESC}'           => _T('post_api_quote_text_desc', textQuoteMatcher::MAX_NEEDLE_LENGTH),
			'{$QUOTE_QUOTED_DESC}'         => _T('post_api_quote_quoted_desc'),
			'{$EXAMPLE_RESPONSE}'          => _T('post_api_example_response'),
			'{$EXAMPLE_ERROR}'             => _T('post_api_example_error'),
			'{$EXAMPLE_QUOTE_MISS}'        => _T('post_api_example_quote_miss'),
		]);

		// the examples are drawn like [code] blocks, from the bbCode module's sheet
		$unusedHeader = '';
		$this->includeStylesheet('bbCode.css', $unusedHeader);

		$html = $board->getBoardHead(_T('post_api_title'));
		$html .= $infoHtml;
		$html .= $board->getBoardFooter(false);

		echo $html;
	}

	/** Handle request for posts from a thread (paginated, or incremental via after_uid). */
	private function handleThreadPostsRequest(): void {
		$threadUid = $this->moduleContext->request->getParameter('thread_uid', 'GET', '');

		if (empty($threadUid)) {
			renderJsonErrorPage('Missing thread_uid parameter', 400);
		}

		// Incremental mode: the client passes the UID of the newest post it already has,
		// and we return only newer replies. This keeps the live thread updater from
		// re-fetching the entire (ever-growing) thread on every poll.
		$afterUid = (int) $this->moduleContext->request->getParameter('after_uid', 'GET', '0');
		if ($afterUid > 0) {
			$this->handleIncrementalThreadPostsRequest($threadUid, $afterUid);
			return;
		}

		$page = max(0, (int) $this->moduleContext->request->getParameter('page', 'GET', '0'));
		$repliesPerPage = (int) $this->moduleContext->board->getConfigValue('REPLIES_PER_PAGE', 200);

		$posts = $this->moduleContext->threadRepository->getPostsFromThread($threadUid, false, $repliesPerPage, $page * $repliesPerPage);

		if (!$posts) {
			renderCachedJsonPage('Thread not found', 60, 404);
		}

		// one quote-link query for every post rather than one per post
		$this->preloadQuoteLinks($posts);

		$postsData = [];
		foreach ($posts as $post) {
			$html = $this->renderPostHtml($post);
			$postsData[] = $this->buildPostData($post, $html);
		}

		$data = [
			'thread_uid' => $threadUid,
			'page' => $page,
			'post_count' => count($postsData),
			'posts' => $postsData,
		];

		$this->renderPostDataResponse($data, 3600);
	}

	/**
	 * Incremental thread fetch: return only replies newer than $afterUid.
	 *
	 * Returns 404 when the thread no longer exists so the client can stop polling and
	 * flag it as pruned/deleted; otherwise 200 with a (possibly empty) posts array.
	 */
	private function handleIncrementalThreadPostsRequest(string $threadUid, int $afterUid): void {
		// Distinguish "no new replies" from "thread gone" — the updater shows a
		// distinct message and disables itself only in the latter case.
		if ($this->moduleContext->threadRepository->getThreadByUid($threadUid) === false) {
			renderJsonErrorPage(_T('post_not_found'), 404);
		}

		$posts = $this->moduleContext->threadRepository->getRepliesFromThreadAfterUid($threadUid, $afterUid);

		// one quote-link query for every post rather than one per post
		$this->preloadQuoteLinks($posts);

		$postsData = [];
		foreach ($posts as $post) {
			$html = $this->renderPostHtml($post);
			$postsData[] = $this->buildPostData($post, $html);
		}

		$data = [
			'thread_uid' => $threadUid,
			'after_uid' => $afterUid,
			'post_count' => count($postsData),
			'posts' => $postsData,
		];

		// New replies must surface promptly, so keep the client cache window short. The
		// URL carries after_uid, so each poll is a distinct (uncacheable-in-practice) key;
		// the short max-age just coalesces simultaneous identical requests. Staff polls
		// return admin-mode HTML (IPs) and are sent private/no-store instead.
		$this->renderPostDataResponse($data, 3);
	}

	/** Handle request for a paginated list of thread UIDs sorted by creation time. */
	private function handleThreadListRequest(): void {
		$page = max(0, (int) $this->moduleContext->request->getParameter('page', 'GET', '0'));
		$boardUid = (int) $this->moduleContext->request->getParameter('board_uid', 'GET', '0');

		if ($boardUid > 0) {
			$board = searchBoardArrayForBoard($boardUid);
			if (!$board) {
				renderJsonErrorPage(_T('board_not_found'), 404);
			}
		} else {
			$board = $this->moduleContext->board;
		}

		$threadsPerPage = (int) $board->getConfigValue('PAGE_DEF', 15);

		$threadPreviews = $this->moduleContext->threadService->getThreadPreviewsFromBoard(
			$board,
			0,
			$threadsPerPage,
			$page * $threadsPerPage,
			false,
			'thread_created_time',
			true
		);

		$threads = [];
		foreach ($threadPreviews as $preview) {
			$thread = $preview->getThread();
			$op = $preview->getOpeningPost();

			$threads[] = [
				'thread_uid' => $thread->getUid(),
				'subject' => $op ? $op->getSubject() : '',
				'last_bump_time' => $thread->getLastBumpTime(),
				'thread_created_time' => $thread->getCreatedTime(),
				'post_count' => $thread->getPostCount(),
			];
		}

		$data = [
			'page' => $page,
			'threads_per_page' => $threadsPerPage,
			'thread_count' => count($threads),
			'threads' => $threads,
		];

		renderCachedJsonPage($data, 60);
	}

	/** Handle request for a single post. */
	private function handleSinglePostRequest(): void {
		$postUid = (int) $this->moduleContext->request->getParameter('post_uid', 'GET', '');

		if ($postUid <= 0) {
			renderCachedJsonPage(_T('post_not_found'), 3600, 400);
		}

		$this->releaseSessionForReads();

		$post = $this->moduleContext->postRepository->getCorePostByUid($postUid);

		if (!$post) {
			renderCachedJsonPage(_T('post_not_found'), 60, 404);
		}

		$html = $this->renderPostHtml($post);
		$data = $this->buildPostData($post, $html);

		$this->renderPostDataResponse($data, 60);
	}

	/**
	 * Find the post a ">text", ">file.jpg" or ">No.123" quote refers to: the nearest earlier
	 * post of the same thread. The page script asks only on hover, and only when the source
	 * may be among posts its page does not hold, so misses are cached like hits.
	 */
	private function handleQuoteLookupRequest(): void {
		$request = $this->moduleContext->request;

		$threadUid = (string)$request->getParameter('thread_uid', 'GET', '');
		$beforeUid = (int)$request->getParameter('before_uid', 'GET', '0');
		$needle = textQuoteMatcher::normalizeNeedle((string)$request->getParameter('text', 'GET', ''));
		$quoted = $request->getParameter('quoted', 'GET', '') === '1';

		if ($needle === null || $beforeUid <= 0 || !preg_match('/^[A-Za-z0-9_-]{1,255}$/', $threadUid)) {
			renderCachedJsonPage(_T('post_not_found'), 3600, 400);
		}

		$this->releaseSessionForReads();

		$postUid = $this->moduleContext->getContainer()->get('textQuoteResolver')
			->resolve($threadUid, $beforeUid, $needle, $quoted);

		$post = $postUid ? $this->moduleContext->postRepository->getCorePostByUid($postUid) : false;

		if (!$post) {
			// a quote only ever points at an earlier post, so nothing posted later can turn this
			// into a hit: the miss keeps for a good while, and it is the expensive one to work out
			$this->renderPostDataResponse(_T('post_not_found'), self::MISS_CACHE_SECONDS, 404);
		}

		$this->renderPostDataResponse($this->buildPostData($post, $this->renderPostHtml($post)), 60);
	}

	/**
	 * Build the JSON-safe data array for a post.
	 *
	 * The text fields are the post as it is stored, which for anything written since the
	 * plain-text switch is what the poster typed rather than markup. 'text_format' says which,
	 * so a consumer knows whether it is holding text or HTML; 'html' is the rendered post either
	 * way and is what the board's own scripts use.
	 */
	private function buildPostData(Post $post, string $html): array {
		return [
			'timestamp' => $post->getRoot(),
			'post_uid' => $post->getUid(),
			'name' => $post->getName(),
			'tripcode' => $post->getTripcode(),
			'secure_tripcode' => $post->getSecureTripcode(),
			'capcode' => $post->getCapcode(),
			'email' => $post->getEmail(),
			'subject' => $post->getSubject(),
			'comment' => $post->getComment(),
			'text_format' => $post->getTextFormat()->value,
			'parent_thread_uid' => $post->getThreadUid(),
			'parent_post_number' => $post->getOpNumber(),
			'attachments' => $this->buildAttachmentsData($post),
			'html' => $html,
		];
	}

	/** Build the attachments array for the API response. */
	private function buildAttachmentsData(Post $post): array {
		$attachments = [];

		foreach ($post->getAttachments() as $id => $att) {
			// a deleted file's name and md5 stay hidden
			if (!empty($att['isDeleted'])) {
				continue;
			}

			$attachments[] = [
				'file_id' => $id,
				'file_name' => $att['fileName'] ?? '',
				'file_extension' => $att['fileExtension'] ?? '',
				'file_size' => (int)($att['fileSize'] ?? 0),
				'file_width' => (int)($att['fileWidth'] ?? 0),
				'file_height' => (int)($att['fileHeight'] ?? 0),
				'thumb_width' => (int)($att['thumbWidth'] ?? 0),
				'thumb_height' => (int)($att['thumbHeight'] ?? 0),
				'mime_type' => $att['mimeType'] ?? '',
				'md5' => $att['fileMd5'] ?? '',
			];
		}

		return $attachments;
	}

	/**
	 * Render a post to full HTML using the postRenderer pipeline.
	 *
	 * The page's own template goes first, but not every one can render a standalone post:
	 * kokoflash lists its index as table rows, so it has no REPLY block and an OP block of bare
	 * <td>s. Missing the reply block is what marks such a listing template, and it is skipped
	 * outright — a quoted OP would otherwise render as table cells no client can display.
	 *
	 * The post is drawn from a copy: the pipeline rewrites its comment into html in place.
	 */
	private function renderPostHtml(Post $post): string {
		// the render pipeline rewrites the post's comment into html in place, and the payload is
		// built from the same object, so it draws a copy: 'comment' is the stored text that
		// 'text_format' describes, not the markup of this request's template
		$post = clone $post;

		$pageTemplateEngine = $this->moduleContext->templateEngine;

		if (trim($pageTemplateEngine->BlockValue('REPLY')) === '') {
			return $this->renderPostWithTemplate($post, $this->getFallbackTemplateEngine());
		}

		$html = $this->renderPostWithTemplate($post, $pageTemplateEngine);

		return trim($html) !== ''
			? $html
			: $this->renderPostWithTemplate($post, $this->getFallbackTemplateEngine());
	}

	/** Cloned from the page's engine to keep the module template search paths on it. */
	private function getFallbackTemplateEngine(): templateEngine {
		if ($this->fallbackTemplateEngine === null) {
			$this->fallbackTemplateEngine = clone $this->moduleContext->templateEngine;
			$this->fallbackTemplateEngine->setTemplateFile(self::FALLBACK_TEMPLATE);
		}

		return $this->fallbackTemplateEngine;
	}

	/**
	 * Module engine for the post's own board, bound to the given template engine.
	 *
	 * A post can belong to another board, and the render hooks that decorate it come from
	 * that board's module list and config, so the engine is built against the target board.
	 * The template engine stays the requesting page's own, so the markup matches the page
	 * the HTML is being fetched into rather than the target board's template.
	 *
	 * Engines are cached per board and template engine: building one instantiates every
	 * enabled module, and a thread's posts usually share both.
	 */
	private function getModuleEngineForBoard(board $board, templateEngine $templateEngine): moduleEngine {
		$cacheKey = $board->getBoardUID() . '|' . spl_object_id($templateEngine);

		if (!isset($this->moduleEnginesByBoard[$cacheKey])) {
			$config = $board->loadBoardConfig();

			$moduleEngineContext = new moduleEngineContext(
				$config,
				$board->getConfigValue('LIVE_INDEX_FILE'),
				$board->getConfigValue('ModuleList'),
				$templateEngine,
				$board,
				new postDateFormatter($config['TIME_ZONE']),
				$this->moduleContext->getContainer()
			);

			$this->moduleEnginesByBoard[$cacheKey] = new moduleEngine($moduleEngineContext);
		}

		return $this->moduleEnginesByBoard[$cacheKey];
	}

	/**
	 * Fetch the quote links of every post about to be rendered in one query.
	 *
	 * @param Post[] $posts Posts to render.
	 * @return void
	 */
	private function preloadQuoteLinks(array $posts): void {
		// uids of the posts
		$postUids = array_map(static fn(Post $post) => $post->getUid(), $posts);

		$this->preloadedQuoteLinks = $this->moduleContext->quoteLinkService->getQuoteLinksByPostUids($postUids);
	}

	/** Run a post through the render pipeline with the given template engine. */
	private function renderPostWithTemplate(Post $post, templateEngine $templateEngine): string {
		$rendererFactory = $this->getRendererFactory($templateEngine);

		// Posts are quoted from every board, so each renders against its own
		$rendererFactory->setQuoteLinks(
			$this->preloadedQuoteLinks ?? $this->moduleContext->quoteLinkService->getQuoteLinksByPostUids([$post->getUid()])
		);

		return $rendererFactory->renderPost($post, $this->isStaff(), false);
	}

	private function getRendererFactory(templateEngine $templateEngine): boardRendererFactory {
		return $this->rendererFactories[spl_object_id($templateEngine)] ??= new boardRendererFactory(
			$templateEngine,
			$this->moduleContext->moduleEngine,
			$this->moduleContext->request,
			$this->moduleContext->board
		);
	}
}