<?php

namespace Kokonotsuba\routers;

use Kokonotsuba\error\BoardException;
use Kokonotsuba\request\request;

use function Kokonotsuba\libraries\_T;

/**
 * Refuses a POST that a browser sent from another site, for routes whose forms are cached and so
 * cannot carry a per-session token (posting, user deletion).
 *
 * Sec-Fetch-Site is trusted first; without it the Origin host must equal the Host header. A request
 * carrying neither header did not come from a modern browser and cannot be forged cross-site by one.
 */
final class sameOriginGuard {
	/** Sec-Fetch-Site values that mean the request came from this origin or the user typed it. */
	private const ALLOWED_FETCH_SITES = ['same-origin', 'none'];

	/**
	 * Throw a 403 when a POST request came from another site.
	 *
	 * @param request $request Current request.
	 * @return void
	 * @throws BoardException When the request is cross-site.
	 */
	public static function assertSameOriginPost(request $request): void {
		// only state-changing requests are checked
		if (!$request->isPost()) {
			return;
		}

		// refuse anything a browser marks as cross-site
		if (!self::isSameOrigin($request)) {
			throw new BoardException(_T('cross_site_request_refused'), 403);
		}
	}

	/**
	 * Whether the browser's fetch metadata or Origin header place the request on this site.
	 *
	 * @param request $request Current request.
	 * @return bool
	 */
	public static function isSameOrigin(request $request): bool {
		// fetch metadata, sent by every current browser
		$fetchSite = strtolower((string)$request->getServer('HTTP_SEC_FETCH_SITE', ''));

		if ($fetchSite !== '') {
			return in_array($fetchSite, self::ALLOWED_FETCH_SITES, true);
		}

		// older browsers: the Origin header
		$origin = (string)$request->getServer('HTTP_ORIGIN', '');

		// no browser header at all: not a browser-forged request
		if ($origin === '') {
			return true;
		}

		return self::originMatchesHost($origin, $request->getHttpHost());
	}

	/**
	 * Whether an Origin header names the host the request was sent to. Scheme is ignored, since a
	 * TLS-terminating proxy may hand PHP a plain-http request.
	 *
	 * @param string $origin Origin header value ('null' for opaque origins).
	 * @param string $httpHost Host header, with port when present.
	 * @return bool
	 */
	private static function originMatchesHost(string $origin, string $httpHost): bool {
		// host of the origin, lower-cased
		$originHost = strtolower((string)parse_url($origin, PHP_URL_HOST));

		// an opaque or unparsable origin is never ours
		if ($originHost === '' || $httpHost === '') {
			return false;
		}

		// the Host header without its port
		$requestHost = strtolower((string)parse_url('//' . $httpHost, PHP_URL_HOST));

		return $originHost === $requestHost;
	}
}
