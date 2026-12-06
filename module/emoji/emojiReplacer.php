<?php

namespace Kokonotsuba\Modules\emoji;

use function Puchiko\html\replaceInTextNodes;
use function Puchiko\strings\sanitizeStr;

/** Swaps emoji characters for their images in one pass over the comment. */
final class emojiReplacer {
	/** @var array<string, string> character => img tag */
	private array $map = [];

	/** @param array<string, string> $emojis character => image name */
	public function __construct(array $emojis, string $staticUrl) {
		$baseUrl = sanitizeStr($staticUrl) . 'image/emoji/';
		foreach ($emojis as $char => $name) {
			$char = (string)$char;
			if ($char === '') {
				continue;
			}
			$this->map[$char] = '<img class="emoji" src="' . $baseUrl . sanitizeStr($name) . '.gif" title="' . sanitizeStr($name) . '" alt="' . sanitizeStr($char) . '">';
		}
	}

	/**
	 * Swap emoji in the comment's text, never inside a tag's attributes.
	 *
	 * @param string $html Comment HTML
	 * @return string The HTML with emoji images
	 */
	public function replace(string $html): string {
		// nothing configured
		if ($this->map === []) {
			return $html;
		}

		// an attribute holding an emoji would otherwise get an <img> spliced into it
		return replaceInTextNodes($html, [$this, 'replaceText']);
	}

	/**
	 * Swap emoji in one run of text.
	 *
	 * @param string $text Text between tags
	 * @return string The text with emoji images
	 */
	public function replaceText(string $text): string {
		// strtr walks the text once, taking the longest key at each position, so a joined
		// sequence wins over its base character and a replacement is never scanned again
		return strtr($text, $this->map);
	}
}
