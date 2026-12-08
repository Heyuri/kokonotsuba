<?php

namespace Puchiko\strings;

use function Puchiko\array\array_equals;

/**
 * Format a file size in bytes into a human-readable string (B, KB, MB).
 *
 * @param int $bytes The file size in bytes.
 * @return string Formatted file size string.
 */
function formatFileSize(int $bytes): string {
    // If the size is 1 MB (1024 * 1024 bytes) or more
    if ($bytes >= 1024 * 1024) {
        // Divide by 1 MB and round to 2 decimal places
        return round($bytes / (1024 * 1024), 2) . ' MB';
    } 
    // If the size is 1 KB (1024 bytes) or more, but less than 1 MB
    elseif ($bytes >= 1024) {
        // Divide by 1 KB and cast to integer
        return (int)($bytes / 1024) . ' KB';
    } 
    // If the size is less than 1 KB
    else {
        // Return the size in bytes
        return $bytes . ' B';
    }
}

// detect if a string contains html tags
function containsHtmlTags($string) {
	return $string !== strip_tags($string);
}

/**
 * Builds a URL with query parameters that differ from the defaults.
 *
 * @param string $baseUrl     The base URL without query parameters.
 * @param array $defaults     Default values for each query parameter.
 * @param array $userParams   User-specified parameters to compare with defaults.
 * @param bool $isAppending  	 Whether the base URL already contains a '?' and to use a '?' when appending vs a '&'. Routes/modes in Kokonotsuba aready have ? set so this will be set true in most cases.
 *
 * @return string             The resulting URL with only non-default parameters.
 */
function buildSmartQuery(string $baseUrl, array $defaults, array $userParams, bool $isAppending = true): string {
	$query = [];
	
	foreach ($userParams as $key => $value) {
		// Skip empty values
		if (empty($value)) {
			continue;
		}
		
		// Handle array parameters specially
		if (is_array($value)) {
			// Only include if different from defaults (order-insensitive)
			if (!isset($defaults[$key]) || !array_equals($value, $defaults[$key] ?? [])) {
				$query[$key] = implode(' ', $value);
			}
		} else {
			// Only include if different from defaults
			if (!isset($defaults[$key]) || $value !== $defaults[$key]) {
				$query[$key] = $value;
			}
		}
	}
	
	if($isAppending) {
		$urlKey = '&';
	} else {
		$urlKey = '?';
	}
	
	// Build URL using RFC1738 encoding
	$url = $baseUrl . (empty($query) ? '' : $urlKey . http_build_query($query, '', '&', PHP_QUERY_RFC1738));
	
	return $url;
}

// Currently a simple minify
function html_minify($buffer){
	$search = array(
		 
		// Remove whitespaces after tags
		'/\>[^\S ]+/s',
		 
		// Remove whitespaces before tags
		'/[^\S ]+\</s',
		 
		// Remove multiple whitespace sequences
		'/(\s)+/s',
	);
	$replace = array('>', '<', '\\1');
	$buffer = preg_replace($search, $replace, $buffer);
	return $buffer;
}

/** Compressed bytes read from a SWF to find its frame rectangle. */
const SWF_HEADER_PROBE_BYTES = 1024;

/**
 * Inflate the start of a CWS body, stopping after the first output block.
 *
 * @param string $compressed zlib stream (or its prefix).
 * @return string|false Up to a few KB of inflated bytes, or false when it is not zlib.
 */
function inflateSwfPrefix(string $compressed): string|false {
	$context = @inflate_init(ZLIB_ENCODING_DEFLATE);

	// zlib missing
	if ($context === false) {
		return false;
	}

	// a truncated stream is expected here; only a broken header fails
	$inflated = @inflate_add($context, $compressed, ZLIB_SYNC_FLUSH);

	return $inflated === false ? false : substr($inflated, 0, SWF_HEADER_PROBE_BYTES);
}

/**
 * zlib versions after 1.2.9 b0rks php_handle_swc function in php: https://bugs.php.net/bug.php?id=74910
 * so getimagesize() doesn't work with on compressed swfs
 * this is a replacement for getimagesize() to use on .swf files
 */
function getswfsize($file) {
	// the 8-byte header plus enough of the body for the frame rectangle; never the whole file
	$head = (string)@file_get_contents($file, false, null, 0, 8 + SWF_HEADER_PROBE_BYTES);

	// too short to be a SWF
	if (strlen($head) < 9) {
		return false;
	}

	$signature = substr($head, 0, 3);
	$payload = substr($head, 8);

	if ($signature == 'CWS') {
		$type = IMAGETYPE_SWC;

		// inflate only the first bytes: a zlib bomb never gets to expand
		$payload = inflateSwfPrefix($payload);

		if ($payload === false) {
			return false;
		}
	} else if ($signature == 'FWS') {
		$type = IMAGETYPE_SWF;
	} else {
		return false;
	}
	 
	// the rectangle needs at most 17 bytes
	if (strlen($payload) < 17) {
		return false;
	}

	$payload = substr($payload, 0, 17);
	$payload = array_values(unpack('C*', $payload));

	$nbits = _getbits($payload, 0, 5);
	$w = (_getbits($payload, 5 + $nbits * 1, $nbits) -
		  _getbits($payload, 5 + $nbits * 0, $nbits)) / 20;
	$h = (_getbits($payload, 5 + $nbits * 3, $nbits) -
		  _getbits($payload, 5 + $nbits * 2, $nbits)) / 20;
	return [$w, $h, $type, 'width="'.$w.'" height="'.$h.'"',
		'mime' => 'application/x-shockwave-flash'];
}

function _getbits($buffer, $pos, $count){
	$result = 0;
 
	for ($loop = $pos; $loop < $pos + $count; $loop++) {
		$result = $result +
			(((($buffer[$loop >> 3]) >> (7 - ($loop % 8))) & 0x01) << ($count - ($loop - $pos) - 1));
	}
	return $result;
}

/**
 * Random lowercase hex identifier, used for thread uids.
 *
 * @param int $length Characters to return.
 */
function generateUid(int $length = 64): string {
	$length = max(1, $length);

	return substr(bin2hex(random_bytes(intdiv($length + 1, 2))), 0, $length);
}

/**
 * Escape a string for HTML output.
 *
 * There is deliberately no way to opt out: the one path that emits unescaped post text is a
 * post flagged textFormat::RAW_HTML, handled by commentFormatter.
 *
 * @param string|int|float|bool|null $str Text to escape; scalars are cast and null is '', as htmlspecialchars() did.
 * @param bool   $convertNewLines Whether newlines become <br>.
 */
function sanitizeStr(string|int|float|bool|null $str, bool $convertNewLines = false): string {
	// Trim whitespace from both ends of the string
	$str = trim((string)$str);

	// Remove potentially problematic characters (e.g., control characters not allowed in XML 1.1)
	// Reference: http://www.w3.org/TR/2006/REC-xml11-20060816/#charsets
	$str = preg_replace(
		'/([\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x84\x86-\x9F\x{FDD0}-\x{FDDF}])/u',
		'',
		htmlspecialchars($str, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
	);

	// Convert single quote to HTML entity (htmlspecialchars doesn't convert it by default)
	$str = str_replace("'", "&#039;", $str);

	// Convert newlines to <br> tags if $convertNewLines is true
	if ($convertNewLines) {
		$str = nl2br($str);
	}

	return $str;
}

function strlenUnicode($str) {
	return mb_strlen($str, 'UTF-8');
}

/**
 * Extract GET parameters from a given URL.
 *
 * This function takes a URL as input, parses it, and returns 
 * an associative array of GET (query string) parameters.
 *
 * @param string $url The full URL containing GET parameters.
 * @return array An associative array of GET parameters, or an empty array if none are found.
 */
function extractGetParams($url) {
	// Parse the URL and extract its components
	$parsedUrl = parse_url($url);

	// Check if a query string exists in the URL
	if (!isset($parsedUrl['query'])) {
		return []; // Return an empty array if no query string is present
	}

	// Initialize an empty array to hold the GET parameters
	$getParams = [];

	// Parse the query string into an associative array
	parse_str($parsedUrl['query'], $getParams);

	// Return the associative array of GET parameters
	return $getParams;
}

/**
 * Generate a URL with the given filters (without pagination).
 *
 * This function generates a URL with the given filters (e.g., keyword, field, method) and no pagination.
 *
 * @param string $baseUrl The base URL for the page (e.g., $this->modulePageUrl).
 * @param array $filters An associative array of filter names and their values (e.g., ['keyword' => 'test', 'field' => 'com']).
 * @return string The full URL with filters (pagination is not handled by this function).
 */
function generateFilteredUrl(string $baseUrl, array $filters = []) {
    // Start with the base URL
    $url = $baseUrl . '&';

    // Append filters to the URL
    foreach ($filters as $key => $value) {
        // URL encode each filter value to ensure it is safe for URLs
        $url .= urlencode($key) . '=' . urlencode($value) . '&';
    }

    // Remove the last '&' character
    return rtrim($url, '&');
}

function autoLink(string $text, string $refUrl = ''): string {
	$pattern = '~https?://[^\s<\[]+~i';

	return preg_replace_callback($pattern, function ($m) use ($refUrl) {
		$matched = $m[0];

		// don't swallow a trailing emote-style token (e.g. ":astonish:") into the URL
		$trailing = '';
		if (preg_match('~(?:\:[A-Za-z0-9_-]+\:)+$~', $matched, $tm)) {
			$trailing = $tm[0];
			$matched = substr($matched, 0, -strlen($trailing));
		}

		// normalize any pre-escaped entities in the matched URL
		$url = html_entity_decode($matched, ENT_QUOTES | ENT_HTML5, 'UTF-8');


		// escape once for HTML attribute; also escape label to be safe in HTML text
		$href = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$label = htmlspecialchars($url, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');

		return '<a href="'. $refUrl . $href . '" rel="nofollow noreferrer" target="_blank">' . $label . '</a>' . $trailing;
	}, $text);
}

/**
 * Safely truncates a string to a maximum length without breaking multibyte characters (e.g., emojis, non-Latin chars).
 * Optionally appends an ellipsis (…) if truncation occurs.
 *
 * @param string $text The input text to truncate.
 * @param int $maxLength The maximum number of characters to keep.
 * @param string $encoding The character encoding (default is UTF-8).
 * @param bool $addEllipsis Whether to append "…" if the text was truncated.
 * @return string The safely truncated string.
 */
function truncateText(
    string $text,
    int $maxLength,
    string $encoding = 'UTF-8',
    bool $addEllipsis = true
): string {
    // If the text length is within the limit, return as is
    if (mb_strlen($text, $encoding) <= $maxLength) {
        return $text;
    }

    // Truncate to the desired length (minus 1 if we're adding an ellipsis)
    $truncatedLength = $addEllipsis ? $maxLength - 1 : $maxLength;

    // Use mb_substr to avoid breaking multibyte characters
    $truncated = mb_substr($text, 0, $truncatedLength, $encoding);

    // Append ellipsis if desired
    return $addEllipsis ? $truncated . '(' . html_entity_decode('&hellip;', ENT_QUOTES, $encoding) . ')' : $truncated;
}

/**
 * Convert newlines to <br> tags for HTML display
 *  
 * @param string $str The input string.
 * @return string The string with newlines converted to <br> tags.
 */
function newLinesToBreakLines(string $str): string {
	return nl2br($str, false);
}

/**
 * Clean up a hand-typed subdomain: trim whitespace, drop stray leading/trailing dots, lowercase.
 * Normalizing before validating means '.CGI. ' and 'cgi' are treated as the same value.
 *
 * @param string $subdomain Raw subdomain as configured.
 * @return string Normalized subdomain ('' if nothing is left).
 */
function normalizeSubdomain(string $subdomain): string {
	return strtolower(trim($subdomain, " \t\n\r\0\x0B."));
}

/**
 * Whether a normalized subdomain is a usable DNS name: one or more labels, each alphanumeric with
 * inner hyphens and at most 63 characters. An empty subdomain is not valid (callers treat "no
 * subdomain" as its own case).
 *
 * @param string $subdomain Normalized subdomain (see normalizeSubdomain()).
 * @return bool True if every label is a valid DNS label.
 */
function isValidSubdomain(string $subdomain): bool {
	if ($subdomain === '' || strlen($subdomain) > 253) {
		return false;
	}

	foreach (explode('.', $subdomain) as $label) {
		if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $label)) {
			return false;
		}
	}

	return true;
}

/**
 * Strip a leading subdomain label off a host, leaving the part a sibling subdomain hangs from:
 * 'sakaki.yuisuki.net' -> 'yuisuki.net', while 'example.net' and 'localhost' are returned as-is.
 *
 * A host of two labels or fewer is assumed to have no subdomain to strip. See applySubdomainToUrl()
 * for the limits of that assumption on three-label registrable domains like 'example.co.uk'.
 *
 * @param string $host Lowercased hostname.
 * @return string The host with any leading subdomain label removed.
 */
function registrableHost(string $host): string {
	$labels = explode('.', $host);

	return count($labels) > 2 ? implode('.', array_slice($labels, 1)) : $host;
}

/**
 * Put a URL's host on the given subdomain, leaving scheme, port, path, query and fragment intact.
 *
 *   applySubdomainToUrl('https://example.net/', 'cgi')             -> 'https://cgi.example.net/'
 *   applySubdomainToUrl('https://example.net:8080/b/', 'dis')      -> 'https://dis.example.net:8080/b/'
 *   applySubdomainToUrl('https://sakaki.yuisuki.net/b/', 'waha')   -> 'https://waha.yuisuki.net/b/'
 *
 * The subdomain REPLACES the host's existing leading label rather than stacking on top of it, so a
 * site already served from a subdomain moves the board across to a sibling host ('waha.yuisuki.net')
 * instead of burrowing under the current one ('waha.sakaki.yuisuki.net'). A host of two labels or
 * fewer is treated as having no subdomain to replace, so the value is prepended ('example.net' ->
 * 'cgi.example.net'). This is the same rule the segregator module applies to file URLs.
 *
 * That "more than two labels means the first one is a subdomain" test is a heuristic, and it is
 * wrong for a registrable domain that genuinely has three labels: on 'example.co.uk' it would
 * replace 'example' and produce 'cgi.co.uk'. Determining this properly needs the public suffix
 * list, which is more machinery than this is worth; installs on such a domain should leave board
 * subdomains unset.
 *
 * The URL is returned unchanged whenever the rewrite cannot be performed safely, so a bad value
 * degrades to the original URL instead of producing a malformed one. That covers: an empty
 * subdomain, a subdomain that isn't a valid DNS name, a relative URL (no host to attach to), a
 * scheme other than http/https, an IP-literal host, and a result that would exceed the 253-char
 * hostname limit. A host already on the subdomain is left alone, so the function is idempotent.
 *
 * @param string $url       Absolute URL to rewrite.
 * @param string $subdomain Subdomain to apply (e.g. 'cgi'). May contain multiple labels ('a.b').
 * @return string The rewritten URL, or the original URL if it cannot be rewritten safely.
 */
function applySubdomainToUrl(string $url, string $subdomain): string {
	$subdomain = normalizeSubdomain($subdomain);

	if ($url === '' || $subdomain === '' || !isValidSubdomain($subdomain)) {
		return $url;
	}

	$parts = parse_url($url);

	// A relative URL ('/' or '/boards/') has no host, so there is nothing to put the subdomain on.
	if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
		return $url;
	}

	$scheme = strtolower($parts['scheme']);
	if ($scheme !== 'http' && $scheme !== 'https') {
		return $url;
	}

	$host = strtolower($parts['host']);

	// An IP literal (v4, or v6 in brackets) cannot carry a subdomain.
	if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
		return $url;
	}

	$newHost = $host === $subdomain || str_starts_with($host, $subdomain . '.')
		// Already on this subdomain, so there is nothing to replace.
		? $host
		: $subdomain . '.' . registrableHost($host);

	if (strlen($newHost) > 253) {
		return $url;
	}

	$userInfo = '';
	if (isset($parts['user']) && $parts['user'] !== '') {
		$userInfo = $parts['user']
			. (isset($parts['pass']) && $parts['pass'] !== '' ? ':' . $parts['pass'] : '')
			. '@';
	}

	$port     = isset($parts['port']) ? ':' . (int)$parts['port'] : '';
	$path     = $parts['path'] ?? '';
	$query    = isset($parts['query']) ? '?' . $parts['query'] : '';
	$fragment = isset($parts['fragment']) ? '#' . $parts['fragment'] : '';

	return $scheme . '://' . $userInfo . $newHost . $port . $path . $query . $fragment;
}

/**
 * One well-formed UTF-8 sequence (captured), or else any single byte.
 */
const UTF8_SEQUENCE_OR_BYTE = '/([\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})|./s';

/**
 * Drop every byte that is not part of a well-formed UTF-8 sequence.
 *
 * Overlongs, encoded surrogates, code points past U+10FFFF and truncated sequences are removed;
 * valid text is returned unchanged.
 *
 * @param string $text Text of unknown encoding.
 * @return string Valid UTF-8.
 */
function stripInvalidUtf8(string $text): string {
	// valid text needs no pass
	if (mb_check_encoding($text, 'UTF-8')) {
		return $text;
	}

	// keep each captured sequence, drop the stray bytes
	return (string)preg_replace(UTF8_SEQUENCE_OR_BYTE, '$1', $text);
}
