<?php

namespace Kokonotsuba\Modules\proxyCheck;

require_once __DIR__ . '/proxyConnectionType.php';
require_once __DIR__ . '/proxyCheckRepository.php';
require_once __DIR__ . '/proxyListStore.php';
require_once __DIR__ . '/proxyCheckTask.php';

use Kokonotsuba\board\board;
use Kokonotsuba\module_classes\abstractModuleMain;
use Kokonotsuba\module_classes\traits\listeners\ModuleHeaderListenerTrait;
use Kokonotsuba\module_classes\traits\listeners\PostListenerTrait;
use Kokonotsuba\module_classes\traits\listeners\PostsPrefetchListenerTrait;
use Kokonotsuba\module_classes\traits\listeners\RegistPostInsertedListenerTrait;
use Kokonotsuba\post\Post;
use Kokonotsuba\userRole;
use Puchiko\background\BackgroundTaskDispatcher;
use Puchiko\background\BackgroundTaskRegistry;

use function Kokonotsuba\libraries\_T;
use function Kokonotsuba\libraries\getRoleLevelFromSession;
use function Puchiko\strings\sanitizeStr;

/**
 * Marks each post as Tor, VPN/datacenter, bare or unknown, for moderators only.
 *
 * The verdict is taken once when the post is inserted and kept in its own table. The icon sits
 * beside the name like a country flag, but only on a live admin-mode render by a moderator or
 * above; staff renders never reach the thread fragment cache or the static pages.
 */
class moduleMain extends abstractModuleMain {
	use ModuleHeaderListenerTrait;
	use PostListenerTrait;
	use PostsPrefetchListenerTrait;
	use RegistPostInsertedListenerTrait;

	private readonly proxyCheckRepository $proxyCheckRepository;
	private readonly bool $viewerMaySee;
	private readonly string $staticUrl;

	/**
	 * Verdicts of the posts looked up so far, by post uid; null for a post with no row, so
	 * it is not asked for twice.
	 *
	 * @var array<int, ?proxyConnectionType>
	 */
	private array $verdicts = [];

	public function getName(): string {
		return 'Proxy check';
	}

	public function getVersion(): string {
		return 'Koko 2026';
	}

	public function initialize(): void {
		$this->proxyCheckRepository = new proxyCheckRepository(
			$this->moduleContext->databaseConnection,
			$this->moduleContext->getTableName('PROXY_CHECK_TABLE')
		);
		$this->viewerMaySee = getRoleLevelFromSession()->isAtLeast(userRole::LEV_MODERATOR);
		$this->staticUrl = (string) $this->getConfig('STATIC_URL');

		BackgroundTaskRegistry::register(proxyCheckTask::TASK_NAME, proxyCheckTask::class, __DIR__ . '/proxyCheckTask.php');

		$this->listenRegistPostInserted('onPostInserted');

		if ($this->viewerMaySee) {
			$this->listenModuleHeader('onModuleHeaderStylesheet');
			$this->listenPostsPrefetch('onPostsPrefetch');
			// after the country flag, which is drawn at priority 0
			$this->listenPost('onRenderPost', -10);
		}
	}

	private function onModuleHeaderStylesheet(string &$moduleHeader): void {
		$this->includeStylesheet('proxyCheck.css', $moduleHeader);
	}

	/**
	 * Classify with the lists as they are now, then refresh them in the background if stale.
	 *
	 * A post is Tor whatever the lists say when it came in on the board's onion address (it
	 * arrives from the local Tor daemon) or when Cloudflare flagged it as Tor: behind Cloudflare
	 * a Tor visitor can reach the board from a Cloudflare address, since the exit connected to
	 * Cloudflare and not to us.
	 */
	public function onPostInserted(int $postUid, string $ip): void {
		$store = getProxyListStore();
		$type = $this->isOnionRequest() || $this->isCloudflareTor() ? proxyConnectionType::TOR : $store->classify($ip);
		$this->proxyCheckRepository->insertVerdict($postUid, $type, date('Y-m-d H:i:s'));
		$this->refreshListsIfStale($store);
	}

	/** @param Post[] $posts */
	private function onPostsPrefetch(array $posts): void {
		$uids = [];
		foreach ($posts as $post) {
			if ($post instanceof Post) {
				$uids[] = $post->getUid();
			}
		}
		$this->loadVerdicts($uids);
	}

	/** @param int[] $uids */
	private function loadVerdicts(array $uids): void {
		$missing = array_values(array_filter(array_unique($uids), fn(int $uid): bool => !array_key_exists($uid, $this->verdicts)));
		if ($missing === []) {
			return;
		}

		$found = $this->proxyCheckRepository->getVerdicts($missing);
		foreach ($missing as $uid) {
			$this->verdicts[$uid] = $found[$uid] ?? null;
		}
	}

	private function onRenderPost(array &$templateValues, Post $post, array $threadPosts, board $board, bool $adminMode): void {
		if (!$adminMode) {
			return;
		}

		// renders that skip PostsPrefetch (the post API behind the thread updater and quote
		// previews) look their post up here instead
		$this->loadVerdicts([$post->getUid()]);

		// posts made before the module was on have no row, and get no icon
		$type = $this->verdicts[$post->getUid()];
		if ($type === null) {
			return;
		}

		$label = sanitizeStr(_T($type->labelKey()));
		$icon = match ($type) {
			proxyConnectionType::TOR => '<img src="' . sanitizeStr($this->staticUrl . 'image/proxyCheck/tor.png') . '" width="16" height="16" alt="">',
			proxyConnectionType::UNKNOWN => '<b>?</b>',
			default => '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false">' . $type->iconShapes() . '</svg>',
		};
		$templateValues['{$NAME}'] .= ' <span class="proxyCheckIcon proxyCheck-' . $type->cssName() . '" role="img" title="' . $label . '" aria-label="' . $label . '">'
			. $icon . '</span>';
	}

	/** Dispatch a list refresh when the lists are stale and no other request has claimed one. */
	private function refreshListsIfStale(proxyListStore $store): void {
		if (!$store->isStale((int) $this->getModuleConfig('REFRESH_HOURS', 6)) || !$store->claimRefresh()) {
			return;
		}

		try {
			BackgroundTaskDispatcher::dispatch(proxyCheckTask::TASK_NAME, [
				'torUrls' => $this->listUrls('TOR_LIST_URLS'),
				'vpnUrls' => $this->listUrls('VPN_LIST_URLS'),
			]);
		} catch (\Throwable $e) {
			// the post is already in; a failed dispatch only delays the refresh
			$store->releaseClaim();
			error_log('[proxyCheck] list refresh dispatch failed: ' . $e->getMessage());
		}
	}

	/** Whether the post came in on a .onion host. */
	private function isOnionRequest(): bool {
		$host = strtolower((string) preg_replace('/:\d+$/', '', $this->moduleContext->request->getHttpHost()));
		return str_ends_with($host, '.onion');
	}

	/**
	 * Whether Cloudflare marked the visitor as Tor, with the pseudo country T1.
	 *
	 * Only trusted in one direction: a client forging it on a board reachable without
	 * Cloudflare only gets itself marked as Tor.
	 */
	private function isCloudflareTor(): bool {
		return strtoupper((string) $this->moduleContext->request->getServer('HTTP_CF_IPCOUNTRY', '')) === 'T1';
	}

	/** @return string[] One URL per line of the setting. */
	private function listUrls(string $key): array {
		$lines = preg_split('/\R/', (string) $this->getModuleConfig($key, ''));
		return array_values(array_filter(array_map('trim', $lines), fn(string $line): bool => $line !== ''));
	}
}
