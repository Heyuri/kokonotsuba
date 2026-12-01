<?php

namespace Kokonotsuba\Modules\proxyCheck;

require_once __DIR__ . '/proxyListStore.php';

use Puchiko\background\BackgroundTaskInterface;

/**
 * Background task that downloads the Tor exit and VPN lists and recompiles them.
 *
 * Dispatched by moduleMain when the lists are stale; the URLs ride along as arguments so the
 * task needs no config of its own. The claim taken before dispatch is cleared either way, so a
 * failed refresh is retried by the next post rather than after the claim times out.
 */
class proxyCheckTask implements BackgroundTaskInterface {
	public const TASK_NAME = 'proxy_check_refresh';

	public function handle(array $args): void {
		$store = getProxyListStore();
		try {
			$counts = $store->refresh(array_map('strval', (array) ($args['torUrls'] ?? [])), array_map('strval', (array) ($args['vpnUrls'] ?? [])));
			echo "Compiled {$counts['tor']} Tor exit ranges and {$counts['ranges']} VPN ranges\n";
		} finally {
			$store->releaseClaim();
		}
	}
}

/** The site-wide list store; the lists are shared by every board. */
function getProxyListStore(): proxyListStore {
	return new proxyListStore(getBackendGlobalDir() . 'proxy-lists');
}
