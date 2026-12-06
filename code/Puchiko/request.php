<?php

namespace Puchiko\request;

/**
 * Sanitize a URL by stripping CR, LF, and null bytes to prevent header injection.
 * 
 * @param string $url The URL to sanitize
 * @return string The sanitized URL
 */
function sanitizeHeaderInjection(string $url): string {
	return str_replace(["\r", "\n", "\0"], '', $url);
}

/**
 * Redirect the client to the given URL or back to the referring page.
 *
 * @param string $to Target URL, or 'back' to return to the HTTP referer.
 */
function redirect(string $to) {
	if ($to === 'back') {
		$referer = $_SERVER['HTTP_REFERER'] ?? '';

		if ($referer !== '') {
			header("Location: " . sanitizeHeaderInjection($referer));
			exit;
		}

		// No referer — fall back to JS history.back()
		echo '<!DOCTYPE html><html><head><script>history.back()</script></head><body></body></html>';
		exit;
	}

	header("Location: " . sanitizeHeaderInjection($to));
	exit;
}

/**
 * Resolve a possibly relative URL against the current request's origin.
 *
 * WEBSITE_URL and STATIC_URL are allowed to be absolute, protocol-relative or root-relative,
 * and every URL built on them inherits that form. A root-relative URL only resolves correctly
 * while the document holding it is itself served over HTTP, so anywhere a real URL is needed —
 * a Location header, an iframe document, markup baked into a static rebuild — it is resolved
 * here first. Already-absolute URLs are returned untouched.
 *
 * @param string $url URL to resolve.
 * @param string $scheme Scheme of the current request, without '://'.
 * @param string $host Host of the current request, including port when present.
 * @param string $documentPath Path of the current document, used only by document-relative URLs.
 * @return string Absolute URL, or $url unchanged when it is already absolute or the host is unknown.
 */
function absoluteUrl(string $url, string $scheme, string $host, string $documentPath = '/'): string {
	// Already carries a scheme.
	if (preg_match('~^[a-z][a-z0-9+.\-]*:~i', $url) === 1) {
		return $url;
	}

	// Nothing to resolve against.
	if ($host === '') {
		return $url;
	}

	// Protocol-relative: //host/path
	if (str_starts_with($url, '//')) {
		return $scheme . ':' . $url;
	}

	// the path from the root, behind the request's origin
	return $scheme . '://' . $host . rootRelativeUrl($url, $documentPath);
}

/**
 * Turn a document-relative URL into a root-relative one, so it resolves the same from any page
 * on the site without naming a host. Absolute, protocol-relative and root-relative URLs are
 * returned untouched. Prefer this to absoluteUrl() for markup and redirects: it never puts the
 * client's Host header into output that other visitors may be served.
 *
 * @param string $url URL to resolve.
 * @param string $documentPath Path of the current document (SCRIPT_NAME).
 * @return string
 */
function rootRelativeUrl(string $url, string $documentPath = '/'): string {
	// already carries a scheme, a host or a root
	if (preg_match('~^[a-z][a-z0-9+.\-]*:~i', $url) === 1 || str_starts_with($url, '/')) {
		return $url;
	}

	// Document-relative: resolve against the directory the current document sits in, which is
	// what the browser would have done with the same string in an href.
	$slash = strrpos($documentPath, '/');
	$directory = $slash === false ? '/' : substr($documentPath, 0, $slash + 1);
	if ($directory === '' || $directory[0] !== '/') {
		$directory = '/' . $directory;
	}

	return $directory . $url;
}

/**
 * Whether the web server ran $file itself rather than a script that required it. The path is
 * compared unresolved, so a board whose koko.php is a symlink to the backend's is not mistaken
 * for a direct request.
 *
 * @param array<string, mixed> $server $_SERVER
 */
function isDirectRequestFor(string $file, array $server): bool {
	$script = (string)($server['SCRIPT_FILENAME'] ?? '');

	return $script !== '' && $script === $file;
}

/**
 * Whether a URL is an absolute http(s) link: the only kind safe to print as an href taken from
 * user input. Refuses javascript:, data:, vbscript: and the like in any letter case.
 *
 * @param string $url URL to check.
 * @return bool
 */
function isHttpUrl(string $url): bool {
	// the URL must parse at all
	if (filter_var($url, \FILTER_VALIDATE_URL) === false) {
		return false;
	}

	// scheme, lower-cased
	$scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));

	return $scheme === 'http' || $scheme === 'https';
}
