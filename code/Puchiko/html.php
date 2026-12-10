<?php

namespace Puchiko\html;

use DOMDocument;
use DOMNode;
use DOMXPath;

use function Puchiko\strings\sanitizeStr;

function drawAlert($message) {
	$escapedMessage = addslashes($message);
	$escapedMessage = str_replace(array("\r", "\n"), '', $escapedMessage);	
	echo "	<script type='text/javascript'> 
			alert('" . $escapedMessage . "');
		</script>";
}

/**
 * Create a DOMDocument from an HTML fragment.
 *
 * A temporary wrapper element is added around the fragment to prevent
 * DOMDocument from discarding or rearranging the user's original root
 * elements when normalizing the HTML. This wrapper is later removed
 * before returning the final truncated output.
 *
 * @param string $html The source HTML
 * @return DOMDocument The loaded DOMDocument instance
 */
function createDomFromHtml(string $html): DOMDocument {
	$dom = new DOMDocument();

	// Suppress libxml warnings during HTML parsing
	$prev = libxml_use_internal_errors(true);

	$dom->loadHTML(
		'<?xml encoding="utf-8" ?><div id="__root_wrapper__">' . $html . '</div>',
		LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
	);

	// Clear any collected errors and restore previous state
	libxml_clear_errors();
	libxml_use_internal_errors($prev);

	return $dom;
}

/**
 * Get the actual root node that contains the HTML fragment.
 *
 * In this implementation, the traversal root remains <body> because the
 * recursive truncation logic already functions correctly starting from
 * the body element. The wrapper exists only to keep the fragment stable
 * during parsing and is stripped after traversal.
 *
 * @param DOMDocument $dom
 * @return DOMNode
 */
function getDomRoot(DOMDocument $dom): DOMNode {
	$body = $dom->getElementsByTagName('body')->item(0);

	if ($body !== null) {
		return $body;
	}

	return $dom->documentElement;
}

/**
 * Truncate an HTML string to a fixed number of text characters while
 * keeping the resulting markup valid. Tags remain balanced, entities
 * remain intact, and the DOM is walked recursively from the traversal
 * root returned by getDomRoot(). The wrapper introduced in
 * createDomFromHtml() is removed before returning the final result.
 *
 * @param string $html  The source HTML to truncate
 * @param int    $limit Maximum number of text characters allowed
 * @return string       The truncated, valid HTML
 */
function truncateHtml(string $html, int $limit): string {
	$dom = createDomFromHtml($html);
	$root = getDomRoot($dom);

	$count = 0;
	$end   = false;

	$walker = function(DOMNode $node) use (&$walker, &$count, $limit, &$end) {
		if ($end) {
			return;
		}

		// Handle plain text nodes
		if ($node->nodeType === XML_TEXT_NODE) {
			$len = mb_strlen($node->nodeValue);

			// If the limit would be exceeded, truncate this text node
			if ($count + $len > $limit) {
				$keep = max(0, $limit - $count);
				$node->nodeValue = mb_substr($node->nodeValue, 0, $keep);
				$end = true;
			}

			$count += $len;
			return;
		}

		// Recursively walk element child nodes
		for ($i = 0; $i < $node->childNodes->length; $i++) {
			$child = $node->childNodes->item($i);
			$walker($child);

			// After truncation, remove any remaining siblings
			if ($end) {
                while ($node->childNodes->length > $i + 1) {
					$node->removeChild($node->lastChild);
				}
				break;
			}
		}
	};

	$walker($root);

	// Remove the wrapper and return only its child content
	$wrapper = $dom->getElementById('__root_wrapper__');

	if ($wrapper !== null) {
		// If wrapper has a single child, return only that child's HTML
		if ($wrapper->childNodes->length === 1) {
			return $dom->saveHTML($wrapper->firstChild);
		}

		// Otherwise concatenate all children
		$out = '';
		for ($i = 0; $i < $wrapper->childNodes->length; $i++) {
			$out .= $dom->saveHTML($wrapper->childNodes->item($i));
		}
		return $out;
	}

	// Fallback: return the traversal root if wrapper is missing
	return $dom->saveHTML($root);
}

/**
 * Truncate an HTML fragment by limiting the number of <br> line breaks.
 * Everything after the allowed number of breaks is removed.
 *
 * @param string $html        The source HTML fragment
 * @param int    $maxLines    Maximum number of <br>-separated lines to keep
 * @return string             The truncated HTML fragment
 */
function truncateHtmlByLineBreak(string $html, int $maxLines): string {
	// Load HTML fragment into DOMDocument
	$dom = createDomFromHtml($html);

	// Select the actual fragment root
	$root = getDomRoot($dom);

	// Find all <br> elements under the root, in document order
	$xpath = new DOMXPath($dom);
	$brNodes = $xpath->query('.//br', $root);

	// If there are not more than $maxLines <br> tags, no truncation needed
	if ($brNodes === false || $brNodes->length <= $maxLines) {
		$wrapper = $dom->getElementById('__root_wrapper__');

		if ($wrapper !== null) {
			if ($wrapper->childNodes->length === 1) {
				return $dom->saveHTML($wrapper->firstChild);
			}

			$out = '';
			for ($i = 0; $i < $wrapper->childNodes->length; $i++) {
				$out .= $dom->saveHTML($wrapper->childNodes->item($i));
			}
			return $out;
		}

		return $dom->saveHTML($root);
	}

	// This is the first <br> that should be removed (the (maxLines + 1)-th one)
	$limitNode = $brNodes->item($maxLines);

	// Recursive pruner: walks the tree and, once it finds $limitNode,
	// removes it and everything that comes after it in document order.
	$prune = function(DOMNode $node) use (&$prune, $limitNode): bool {
		for ($i = 0; $i < $node->childNodes->length; $i++) {
			$child = $node->childNodes->item($i);

			// If we've reached the limit <br>, remove it and all following siblings
			if ($child === $limitNode) {
				while ($node->childNodes->length > $i) {
					$node->removeChild($node->lastChild);
				}
				return true;
			}

			// Recurse into children
			if ($child->hasChildNodes()) {
				if ($prune($child)) {
					// Truncation happened inside this child; remove all siblings after it
					while ($node->childNodes->length > $i + 1) {
						$node->removeChild($node->lastChild);
					}
					return true;
				}
			}
		}

		// No truncation triggered in this subtree
		return false;
	};

	// Perform the pruning starting from the fragment root
	$prune($root);

	// Strip the wrapper and return only the fragment content (same pattern as truncateHtml)
	$wrapper = $dom->getElementById('__root_wrapper__');

	if ($wrapper !== null) {
		if ($wrapper->childNodes->length === 1) {
			return $dom->saveHTML($wrapper->firstChild);
		}

		$out = '';
		for ($i = 0; $i < $wrapper->childNodes->length; $i++) {
			$out .= $dom->saveHTML($wrapper->childNodes->item($i));
		}
		return $out;
	}

	return $dom->saveHTML($root);
}

/**
 * Count the number of <br> elements in an HTML fragment.
 *
 * @param string $html The source HTML
 * @return int         The number of <br> tags found
 */
function countHtmlLineBreaks(string $html): int {
	$dom = createDomFromHtml($html);
	$root = getDomRoot($dom);

	$xpath = new DOMXPath($dom);
	$brNodes = $xpath->query('.//br', $root);

	if ($brNodes === false) {
		return 0;
	}

	return $brNodes->length;
}

/**
 * Close any unclosed HTML tags in a fragment.
 *
 * Scans for opening and closing tags, tracks which are still open,
 * and appends closing tags in reverse order. This acts as a safety
 * net after truncation to prevent formatting from leaking.
 *
 * @param string $html The HTML fragment that may have unclosed tags
 * @return string      The HTML with all tags properly closed
 */
function closeUnclosedTags(string $html): string {
	$voidElements = ['br', 'hr', 'img', 'input', 'meta', 'link', 'area', 'base', 'col', 'embed', 'source', 'track', 'wbr'];

	preg_match_all('#<(/?)([a-z][a-z0-9]*)\b[^>]*/?>#i', $html, $matches, PREG_SET_ORDER);

	$openTags = [];

	foreach ($matches as $match) {
		$isClosing = $match[1] === '/';
		$tagName = strtolower($match[2]);

		if (in_array($tagName, $voidElements, true)) {
			continue;
		}

		if ($isClosing) {
			$key = array_search($tagName, array_reverse($openTags, true));
			if ($key !== false) {
				unset($openTags[$key]);
			}
		} else {
			$openTags[] = $tagName;
		}
	}

	foreach (array_reverse($openTags) as $tag) {
		$html .= "</$tag>";
	}

	return $html;
}

/**
 * Apply a replacement to the text between tags only, never to tags or their attributes.
 *
 * One split over the HTML: odd pieces are tags and pass through untouched, so a replacement
 * that inserts markup cannot land inside an attribute value.
 *
 * @param string $html The HTML to transform
 * @param callable(string): string $replace Called with each run of text, returns its replacement
 * @return string The HTML with only its text runs replaced
 */
function replaceInTextNodes(string $html, callable $replace): string {
	// tags are captured delimiters, so they sit at the odd indexes
	$pieces = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);

	// a regex engine failure leaves the HTML as it was
	if ($pieces === false) {
		return $html;
	}

	// replace the text runs, keep the tags
	foreach ($pieces as $index => $piece) {
		$pieces[$index] = ($index % 2 === 0 && $piece !== '') ? $replace($piece) : $piece;
	}

	return implode('', $pieces);
}

/** Private-use characters that stand in for the <mark> tags while the text is escaped. */
const HIGHLIGHT_OPEN = "\u{E000}";

const HIGHLIGHT_CLOSE = "\u{E001}";

/**
 * Escape a text and wrap one byte span of it in a <mark> element.
 *
 * The text is escaped in one piece, so spaces either side of the span survive sanitizeStr's
 * trim. The span is clamped to the text; an empty span gives the plain escaped text.
 *
 * @param string $text   Plain text.
 * @param int    $start  Byte offset of the span.
 * @param int    $length Byte length of the span.
 * @param string $class  Class for the <mark> element.
 * @return string HTML.
 */
function highlightSpan(string $text, int $start, int $length, string $class): string {
	// keep the span inside the text
	$start = max(0, min($start, strlen($text)));

	$length = max(0, min($length, strlen($text) - $start));

	// nothing to mark
	if ($length === 0) {
		return sanitizeStr($text);
	}

	// the three pieces, any stand-in characters of their own dropped
	$pieces = array_map(stripHighlightMarkers(...), [substr($text, 0, $start), substr($text, $start, $length), substr($text, $start + $length)]);

	// escape once with the stand-ins in place
	$html = sanitizeStr($pieces[0] . HIGHLIGHT_OPEN . $pieces[1] . HIGHLIGHT_CLOSE . $pieces[2]);

	// stand-ins become the tags
	return strtr($html, [HIGHLIGHT_OPEN => '<mark class="' . sanitizeStr($class) . '">', HIGHLIGHT_CLOSE => '</mark>']);
}

/**
 * Remove the highlight stand-in characters from a text.
 *
 * @param string $text Text.
 * @return string
 */
function stripHighlightMarkers(string $text): string {
	return str_replace([HIGHLIGHT_OPEN, HIGHLIGHT_CLOSE], '', $text);
}
