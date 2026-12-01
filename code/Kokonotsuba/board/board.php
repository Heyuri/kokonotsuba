<?php
/**
 * Board class
 * 
 * This class represents an implementation of the IBoard interface and is responsible
 * for handling all board-related operations in the application. These include:
 * 
 * - Managing board configuration, metadata, and path caching
 * - Interacting with the database to manage post numbers
 * - Interfacing with the template engine and module system
 * - Providing utility methods for URL generation and content rendering
 * - Delegating rebuild operations to a boardRebuilder instance
 * 
 * Dependencies:
 * - boardPostNumbers: Encapsulates board post number-related operations
 * - templateEngine: For rendering board templates
 * - boardData: Encapsulates static metadata about the board
 * - boardRebuilder: Used to generate HTML output
 * - moduleEngine: Handles additional modular behavior for the board
 * 
 */

namespace Kokonotsuba\board;

use InvalidArgumentException;
use Kokonotsuba\cache\path_cache\boardPathService;
use Kokonotsuba\config\configSchema;
use Kokonotsuba\interfaces\IBoard;
use Kokonotsuba\module_classes\moduleEngine;
use Kokonotsuba\template\templateEngine;
use Kokonotsuba\thread\Thread;
use function Kokonotsuba\libraries\html\generateHeadHtml;
use function Kokonotsuba\libraries\html\generatePostFormHTML;
use function Kokonotsuba\libraries\html\generateFooterHtml;
use function Puchiko\getDirectorySize;
use function Puchiko\strings\applySubdomainToUrl;

class board implements IBoard {
	private readonly boardPostNumbers $boardPostNumbers;
	/** This board's effective config, null until something board-scoped is read. */
	private ?array $config = null;

	/** Resolves $config on first use; null once run or when the config was passed whole. */
	private ?\Closure $configResolver = null;

	/** The shared site config, which answers every key a board cannot override. */
	private array $siteConfig = [];

	/** WEBSITE_URL with this board's subdomain applied, worked out once. */
	private ?string $websiteUrl = null;

	private boardData $boardData;
	private boardPathService $boardPathService;
	private ?boardRebuilder $boardRebuilder;
	private ?moduleEngine $moduleEngine;
	private templateEngine $templateEngine;

	/** Builds the template engine, module engine and rebuilder on first use; null once run. */
	private ?\Closure $engineFactory = null;

	/**
	 * @param boardPostNumbers $boardPostNumbers Board post-number helper.
	 * @param boardData        $boardData        Hydrated board metadata.
	 * @param boardPathService $boardPathService Board path cache service.
	 * @param array|\Closure   $config           This board's effective config (globals + schema
	 *                                           defaults + DB overrides), or a closure returning it
	 *                                           on first use, as configService::getEffectiveConfig().
	 * @param array            $siteConfig       The shared site config, read for keys no board can
	 *                                           override while $config is still unresolved.
	 */
	public function __construct(boardPostNumbers $boardPostNumbers, boardData $boardData, boardPathService $boardPathService, array|\Closure $config = [], array $siteConfig = []) {
		$this->boardData = $boardData;

		// a closure defers the board's own config; an array is used as is
		if ($config instanceof \Closure) {
			$this->configResolver = $config;
			$this->siteConfig = $siteConfig;
		} else {
			$this->config = $config;
			$this->applySubdomainToConfig();
		}

		$this->boardPostNumbers = $boardPostNumbers;
		$this->boardPathService = $boardPathService;

		$this->boardRebuilder = null;
		$this->moduleEngine = null;
	}

	/**
	 * Move this board onto its own subdomain, if it has one, by rewriting the host of the
	 * WEBSITE_URL it was handed.
	 *
	 * The board's subdomain lives on its database row ('cgi', 'dis', …); a board without one keeps
	 * the site-wide WEBSITE_URL untouched. Rewriting the config value once, here, rather than at
	 * each call site means everything downstream agrees on this board's host: getBoardURL(), the
	 * local upload URL, the request's $config (kernel/providers/boardProvider.php reads it back out of the
	 * board), the template engine, and any module reading WEBSITE_URL. Because every board object
	 * carries its own config, a link one board renders to another — the board list, the overboard,
	 * a cross-board quote — is built from the target board's host, not the current one's.
	 *
	 * The rewrite needs an absolute WEBSITE_URL to attach the subdomain to. If the site is served
	 * from a relative URL (the '/' default) or the stored subdomain is not a usable DNS name,
	 * applySubdomainToUrl() returns the URL untouched and the board simply stays where it was.
	 *
	 * @return void
	 */
	private function applySubdomainToConfig(): void {
		// a config with no WEBSITE_URL stays without one
		if ($this->getConfigValue('WEBSITE_URL') === null) {
			return;
		}

		// resolve the website url from the subdomain
		$this->config['WEBSITE_URL'] = $this->websiteUrl($this->config);
	}

	/** WEBSITE_URL from the given config, moved onto this board's subdomain when it has one. */
	private function websiteUrl(array $config): string {
		// worked out once per board
		if ($this->websiteUrl !== null) {
			return $this->websiteUrl;
		}

		// the board subdomain
		$subdomain = $this->boardData->getBoardSubdomain();
		// the configured site url
		$websiteUrl = (string)($config['WEBSITE_URL'] ?? '');

		// the url with the subdomain applied when both exist
		return $this->websiteUrl = ($subdomain === '' || $websiteUrl === '')
			? $websiteUrl
			: applySubdomainToUrl($websiteUrl, $subdomain);
	}

	/** This board's effective config, resolved on first call. */
	private function config(): array {
		// resolve once, then apply the subdomain the same way an injected config gets it
		if ($this->config === null) {
			$resolver = $this->configResolver;
			$this->configResolver = null;
			$this->siteConfig = [];
			$this->config = $resolver ? $resolver() : [];
			$this->applySubdomainToConfig();
		}

		// the loaded config
		return $this->config;
	}

	// Must be set for rebuilding methods to work
	public function setBoardRebuilder(boardRebuilder $boardRebuilder): void {
		$this->boardRebuilder = $boardRebuilder;
	}

	// Must be set for rebuilding methods to work
	public function setModuleEngine(moduleEngine $moduleEngine): void {
		$this->moduleEngine = $moduleEngine;
	}

	public function getModuleEngine(): moduleEngine {
		$this->ensureEngines();
		return $this->moduleEngine;
	}

	/**
	 * Defer engine construction until something needs it. Instantiating every enabled module is
	 * the bulk of a board's cost, and most boards in the list are never rendered by a request.
	 */
	public function setEngineFactory(\Closure $factory): void {
		$this->engineFactory = $factory;
	}

	private function ensureEngines(): void {
		if ($this->engineFactory === null) {
			return;
		}

		$factory = $this->engineFactory;
		$this->engineFactory = null;
		$factory($this);
	}

	private function rebuilder(): boardRebuilder {
		$this->ensureEngines();
		return $this->boardRebuilder;
	}

	// Must be set for rebuilding and html methods to work
	public function setTemplateEngine(templateEngine $templateEngine): void {
		$this->templateEngine = $templateEngine;
	}


	public function getBoardUID(): int {
		return $this->boardData->getBoardUID();
	}

	public function getBoardTitle(): string {
		return $this->boardData->getBoardTitle();
	}

	public function getBoardSubTitle(): string {
		return $this->boardData->getBoardSubTitle();
	}

	public function getBoardStorageDirName(): string {
		return $this->boardData->getBoardStorageDirName();
	}

	public function getDateAdded(): string {
		return $this->boardData->getDateAdded();
	}

	public function getBoardIdentifier(): string {
		return $this->boardData->getBoardIdentifier();
	}

	public function getBoardSubdomain(): string {
		return $this->boardData->getBoardSubdomain();
	}

	public function getBoardListed(): bool {
		return $this->boardData->getBoardListed();
	}

	public function getBoardTemplateEngine(): templateEngine {
		$this->ensureEngines();
		return $this->templateEngine;
	}

	public function getBoardStoragePath(): string {
		return getBoardStoragesDir() . $this->getBoardStorageDirName() . '/';
	}

	public function getConfigValue(string $key, $default = null, bool $throwOnMissing = false): mixed {
		// a key no board overrides reads the site config, so the board's own stays unresolved
		$value = ($this->config === null && !configSchema::isBoardScoped($key)) ? $this->siteConfig : $this->config();

		// WEBSITE_URL carries this board's subdomain
		if ($key === 'WEBSITE_URL' && array_key_exists('WEBSITE_URL', $value)) {
			return $this->websiteUrl($value);
		}

		$keys = explode('.', $key);

		foreach ($keys as $segment) {
			if (is_array($value) && array_key_exists($segment, $value)) {
				$value = $value[$segment];
			} else {
				if ($throwOnMissing) {
					throw new InvalidArgumentException("Missing config key: $key");
				}
				return $default;
			}
		}

		return $value;
	}

	public function updateBoardPathCache(): void {
		$currentDirectory = getcwd() . '/';

		if ($this->boardPathService->getByBoardUid($this->getBoardUID())) {
			$this->boardPathService->updatePath($this->getBoardUID(), $currentDirectory);
		} else {
			$this->boardPathService->addNew($this->getBoardUID(), $currentDirectory);
		}
	}

	public function getBoardCachedPath(): string {
		$boardPathCache = $this->boardPathService->getByBoardUid($this->getBoardUID());
		return $boardPathCache ? $boardPathCache->getBoardPath() : '';
	}
	
	public function getBoardLocalUploadDir(): string {
		$boardPathCache = $this->boardPathService->getByBoardUid($this->getBoardUID());

		return $boardPathCache ? $boardPathCache->getBoardPath() : '';
	}

	public function getBoardCdnDir(): ?string {
		// no CDN directory without a board uid
		if ($this->getConfigValue('CDN_DIR') === null || !$this->boardData->getBoardUID()) {
			return null;
		}
		// the board directory on the CDN
		return $this->getConfigValue('CDN_DIR') . $this->boardData->getBoardUID() . '/';
	}

	public function getBoardCdnUrl(): ?string {
		// no CDN url without a board uid
		if ($this->getConfigValue('CDN_URL') === null || !$this->boardData->getBoardUID()) {
			return null;
		}
		// the board url on the CDN
		return $this->getConfigValue('CDN_URL') . $this->boardData->getBoardUID().'/';
	}

	public function getBoardLocalUploadURL(): ?string {
		// no website url configured
		if ($this->getConfigValue('WEBSITE_URL') === null) {
			return '';
		}
		// the board url on the website
		return $this->getConfigValue('WEBSITE_URL') . $this->getBoardIdentifier() . '/';
	}

	public function getBoardUploadedFilesDirectory(): ?string {
		// CDN path when enabled
		return !empty($this->getConfigValue('USE_CDN'))
			? $this->getBoardCdnDir()
			: $this->getBoardLocalUploadDir();
	}

	public function getBoardUploadedFilesURL(): ?string {
		// CDN url when enabled
		return !empty($this->getConfigValue('USE_CDN'))
			? $this->getBoardCdnUrl()
			: $this->getBoardLocalUploadURL();
	}

	public function getBoardURL(bool $liveFrontend = false, bool $staticView = false): ?string {
		$boardUrl = $this->getConfigValue('WEBSITE_URL') . $this->getBoardIdentifier() . '/';
		
		// For if you want to include the indez file explicitly
		// Live: koko.php
		// Static: index.html
		if($liveFrontend === true) {
			$boardUrl .= $this->getConfigValue('LIVE_INDEX_FILE');
		} else if($staticView === true) {
			$boardUrl .= $this->getConfigValue('STATIC_INDEX_FILE');
		}

		return $boardUrl;
	}

	public function getBoardRootURL(): ?string {
		// the site url or empty
		return $this->getConfigValue('WEBSITE_URL') ?? '';
	}

	/**
	 * Return this board's effective config.
	 *
	 * The config is resolved once (globals + schema defaults + DB overrides) by
	 * configService::getEffectiveConfig() and injected at construction — this is now
	 * just an accessor, kept for backward compatibility with existing callers.
	 *
	 * @return array The effective config array.
	 */
	public function loadBoardConfig(): array {
		// the loaded config
		return $this->config();
	}

	public function drawRecentReplies(int $res, int $amountOfRepliesToRender): void {
		$this->rebuilder()->drawRecentReplies($res, $amountOfRepliesToRender);
	}

	public function drawThread(int $res, int $page = 1): void {
		$this->rebuilder()->drawThread($res, $page);
	}

	public function drawPage(int $pageNumber): void {
		$this->rebuilder()->drawPage($pageNumber);
	}

	/**
	 * @param int[]|null $onlyPages Just these pages; null for all of them.
	 * @return int Thread pages drawn into the fragment cache.
	 */
	public function warmThreadFragments(Thread $thread, ?array $onlyPages = null): int {
		return $this->rebuilder()->warmThreadFragments($thread, $onlyPages);
	}

	/** @param Thread[] $threads */
	public function warmIndexFragments(array $threads): void {
		$this->rebuilder()->warmIndexFragments($threads);
	}

	public function rebuildBoard(bool $logRebuild = false): void {
		$this->rebuilder()->rebuildBoardHtml($logRebuild);
	}

	public function rebuildBoardPage(int $pageNumber, bool $logRebuild = false): void {
		$this->rebuilder()->rebuildBoardPageHtml($pageNumber, $logRebuild);
	}

	public function rebuildBoardPages(int $amountOfPagesToRebuild): void {
		$this->rebuilder()->rebuildBoardPages($amountOfPagesToRebuild);
	}

	public function getBoardThreadURL(
		int $threadNumber, 
		int $replyNumber = 0, 
		bool $isQuoteRedirect = false, 
		?int $page = null,
		?string $crossLink = null,
	): string {
		// the live index file name
		$liveIndexFile = $this->getConfigValue('LIVE_INDEX_FILE');
		$replyString = '';

		// Build query parameters
		// Always include res thread number
		$queryParams = [
			'res' => $threadNumber
		];

		// If page is given, include it
		if ($page !== null) {
			$queryParams['page'] = $page;
		}
		
		// init link
		$baseUrl = $this->getBoardURL();

		// use the target link if defined
		if(!empty($crossLink)) {
			$baseUrl = $crossLink;
		}

		// Build query string via http_build_query
		$queryString = http_build_query($queryParams);

		// Append reply hash LAST
		if ($replyNumber > 0) {
			$replyString = $isQuoteRedirect
				? '#q' . $replyNumber
				: '#p' . $this->getBoardUID() . '_' . $replyNumber;
		}

		// Final URL
		$threadUrl = $baseUrl . $liveIndexFile . '?' . $queryString . $replyString;

		return $threadUrl ?? '';
	}

	public function getBoardHead(string $pageTitle = '', int $threadNumber = 0, bool $isStaff = false): string {
		$this->ensureEngines();
		// the head markup
		$headHtml = generateHeadHtml($this->config(), $this->templateEngine, $this->moduleEngine, $pageTitle, $threadNumber, $isStaff);

		return $headHtml;
	}

	public function getBoardPostForm(int $resno = 0, string $moduleInfoHook = '', string $name = '', string $email = '', string $subject = '', string $comment = '', string $category = '', bool $isStaff = false): string {
		$this->ensureEngines();
		// the post form markup
		$postFormHtml = generatePostFormHTML($resno, $this, $this->config(), $this->templateEngine, $this->moduleEngine, $moduleInfoHook, $name, $email, $subject, $comment, $category, $isStaff);
	
		return $postFormHtml;
	}

	public function getBoardFooter(bool $isThread = false): string {
		$this->ensureEngines();
		$footerHtml = generateFooterHtml($this->templateEngine, $this->moduleEngine, $isThread);

		return $footerHtml;
	}

	public function incrementBoardPostNumber(): int {
		return $this->boardPostNumbers->incrementBoardPostNumber($this->getBoardUID());
	}

	public function incrementBoardPostNumberMultiple(int $count): int {
		return $this->boardPostNumbers->incrementBoardPostNumberMultiple($this->getBoardUID(), $count);
	}

	public function getLastPostNoFromBoard(): int {
		return $this->boardPostNumbers->getLastPostNoFromBoard($this->getBoardUID());
	}

	public function getCurrentStorageSize(): int {
		// board upload directory
		$baseUploadDirectory = $this->getBoardUploadedFilesDirectory();
		
		// get thumb directory
		$thumbDir = $baseUploadDirectory . $this->getConfigValue('THUMB_DIR');

		// get main attachment directory
		$attachmentDir = $baseUploadDirectory . $this->getConfigValue('IMG_DIR');
		
		// get thumb directory size
		$thumbDirSize = getDirectorySize($thumbDir);

		// get attachment directory size
		$attachmentDirSize = getDirectorySize($attachmentDir);

		// add together to get total storage size
		$totalSize = $attachmentDirSize + $thumbDirSize;

		// then return
		return $totalSize;
	}
}
