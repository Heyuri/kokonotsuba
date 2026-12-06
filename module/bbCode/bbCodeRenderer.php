<?php

namespace Kokonotsuba\Modules\bbCode;

use function Puchiko\regex\replaceCallbackOrKeep;
use function Puchiko\regex\replaceOrKeep;
use function Puchiko\strings\sanitizeStr;

require_once __DIR__ . '/bbCodeBalancer.php';
require_once __DIR__ . '/codeHighlighter.php';

/**
 * Turns a comment's BBCode into HTML at render time.
 *
 * The balancer first makes every supported tag well nested and bounds how much it may add,
 * then each tag is one lazy regex over a string that cannot have grown past a fixed size.
 * Every regex keeps its input when the engine gives up, so a hostile post renders as text
 * instead of emptying or crashing the page. Code blocks are swapped for placeholders keyed on
 * a per-render nonce, which a poster cannot type.
 */
final class bbCodeRenderer {
	/** Tags that become a fixed pair of HTML tags: feature flag, tag, open, close. */
	private const SIMPLE_TAGS = [
		['supportBold', 'b', '<b>', '</b>'],
		['supportStrikeThrough', 's', '<s>', '</s>'],
		['supportHeading', 'h', '<span class="heading">', '</span>'],
		['supportSpoiler', 'spoiler', '<span class="spoiler">', '</span>'],
		['supportItalic', 'i', '<i>', '</i>'],
		['supportUnderline', 'u', '<u>', '</u>'],
		['supportParagraph', 'p', '<p>', '</p>'],
		['supportSw', 'sw', '<pre class="sw">', '</pre>'],
		['supportKao', 'kao', '<span class="ascii">', '</span>'],
		['supportNeon', 'neon', '<span class="neon">', '</span>'],
		['supportEcho', 'echo', '<span class="echoText">', '</span>'],
		['supportPre', 'pre', '<pre>', '</pre>'],
		['supportQuote', 'quote', '<blockquote>', '</blockquote>'],
		['supportScroll', 'scroll', '<div class="scrollText">', '</div>'],
		['supportRuby', 'ruby', '<ruby>', '</ruby>'],
		['supportRuby', 'rt', '<rt>', '</rt>'],
		['supportRuby', 'rp', '<rp>', '</rp>'],
		['supportCodeBlocks', 'aa', '<pre class="ascii">', '</pre>'],
	];

	/** Tags taking a colour attribute: feature flag, tag, style template. */
	private const STYLED_TAGS = [
		['supportColor', 'color', 'color:%s;'],
		['supportColorBg', 'colorbg', 'background-color:%s;'],
		['supportTextShadow', 'textshadow', 'text-shadow:2px 2px 4px %s;'],
	];

	/** A hex colour or a CSS colour name; nothing that can end the declaration. */
	private const COLOR_VALUE = '/^(#[0-9a-fA-F]{3,6}|[a-zA-Z]{1,20})$/';

	/** Characters an email address may hold here: no markup, quotes, brackets or entities. */
	private const EMAIL_CHARS = '[^\s<>"\'\[\]&]+';

	/** @var array<string, bool> Enabled feature flags. */
	private array $features;

	/** @var array<string, string> Code block placeholders of the current render. */
	private array $codeBlocks = [];

	/** Nonce of the current render's placeholders. */
	private string $nonce = '';

	private bbCodeBalancer $balancer;

	private codeHighlighter $highlighter;

	/**
	 * @param array<int, string> $enabledFeatures Names of the enabled support* flags.
	 */
	public function __construct(array $enabledFeatures) {
		$this->features = array_fill_keys($enabledFeatures, true);

		$this->balancer = new bbCodeBalancer();

		$this->highlighter = new codeHighlighter();
	}

	/**
	 * Render a comment's BBCode.
	 *
	 * @param string $comment Comment HTML containing BBCode.
	 * @return string Comment HTML.
	 */
	public function render(string $comment): string {
		// fresh placeholders for this comment
		$this->codeBlocks = [];
		$this->nonce = bin2hex(random_bytes(8));

		// make the tags well nested and keep inline tags off blocks
		$text = $this->balancer->balance($comment);
		$text = $this->balancer->unwrapBlocks($text);

		// code first, so nothing inside it is converted
		$text = $this->extractCodeBlocks($text);

		// email before other tags, so its address is still plain text
		$text = $this->convertEmail($text);

		$text = $this->convertSimpleTags($text);

		$text = $this->convertStyledTags($text);

		$text = $this->convertFontSizes($text);

		// put the code blocks back
		return strtr($text, $this->codeBlocks);
	}

	/**
	 * Whether a support* flag is on.
	 *
	 * @param string $feature Flag name.
	 * @return bool
	 */
	private function isEnabled(string $feature): bool {
		return isset($this->features[$feature]);
	}

	/**
	 * Swap [code] and [code=lang] blocks for placeholders holding their HTML.
	 *
	 * @param string $text Balanced comment.
	 * @return string Comment with placeholders.
	 */
	private function extractCodeBlocks(string $text): string {
		// off: [code] stays as typed
		if (!$this->isEnabled('supportCodeBlocks')) {
			return $text;
		}

		return replaceCallbackOrKeep('#\[code(?:=([a-zA-Z0-9_+\-]+))?\](.*?)\[/code\]#si', $this->storeCodeBlock(...), $text);
	}

	/**
	 * Render one code block and return its placeholder.
	 *
	 * @param array<int, string> $match Regex match: language, body.
	 * @return string Placeholder.
	 */
	private function storeCodeBlock(array $match): string {
		// keyed on the nonce so a poster cannot type one
		$key = "\x01CODEBLOCK_{$this->nonce}_" . count($this->codeBlocks) . "\x01";

		// line breaks back to newlines inside <pre>
		$body = replaceOrKeep('#<br\s*/?>#i', "\n", $match[2]);

		$this->codeBlocks[$key] = '<pre class="code">' . $this->renderCodeBody($body, $match[1]) . '</pre>';

		return $key;
	}

	/**
	 * Highlight a code block body when a language was given.
	 *
	 * @param string $body Escaped body.
	 * @param string $lang Language, or ''.
	 * @return string Body HTML.
	 */
	private function renderCodeBody(string $body, string $lang): string {
		// plain [code] keeps its body
		if ($lang === '') {
			return $body;
		}

		// highlight the source text, never the links drawn into it
		return $this->highlighter->highlight(strip_tags($body), $lang);
	}

	/**
	 * Convert [email] and [email=address] when the address is a real one.
	 *
	 * @param string $text Comment.
	 * @return string Comment with mailto links.
	 */
	private function convertEmail(string $text): string {
		// off: leave the tags as typed
		if (!$this->isEnabled('supportEmail')) {
			return $text;
		}

		// [email]address[/email]
		$text = replaceCallbackOrKeep('#\[email\](' . self::EMAIL_CHARS . ')\[/email\]#i', $this->emailLink(...), $text);

		// [email=address]label[/email]
		return replaceCallbackOrKeep('#\[email=(' . self::EMAIL_CHARS . ')\](.*?)\[/email\]#si', $this->emailLink(...), $text);
	}

	/**
	 * Build a mailto link, or keep the tag when the address is not valid.
	 *
	 * @param array<int, string> $match Regex match: address, optional label.
	 * @return string Link HTML or the original text.
	 */
	private function emailLink(array $match): string {
		// a malformed address stays text
		if (filter_var($match[1], FILTER_VALIDATE_EMAIL) === false) {
			return $match[0];
		}

		$address = sanitizeStr($match[1]);

		$label = $match[2] ?? $address;

		return '<a href="mailto:' . $address . '">' . $label . '</a>';
	}

	/**
	 * Convert the tags that map to a fixed pair of HTML tags.
	 *
	 * @param string $text Comment.
	 * @return string Converted comment.
	 */
	private function convertSimpleTags(string $text): string {
		$tags = self::SIMPLE_TAGS;

		// one regex per enabled tag
		foreach ($tags as [$feature, $tag, $open, $close]) {
			$text = $this->convertSimpleTag($text, $feature, $tag, $open . '$1' . $close);
		}

		return $text;
	}

	/**
	 * Convert one fixed-pair tag if its feature is on.
	 *
	 * @param string $text Comment.
	 * @param string $feature Flag name.
	 * @param string $tag BBCode tag name.
	 * @param string $replacement Replacement template with $1 for the body.
	 * @return string Converted comment.
	 */
	private function convertSimpleTag(string $text, string $feature, string $tag, string $replacement): string {
		// off: the tag stays as typed
		if (!$this->isEnabled($feature)) {
			return $text;
		}

		return replaceOrKeep('#\[' . $tag . '\](.*?)\[/' . $tag . '\]#si', $replacement, $text);
	}

	/**
	 * Convert the colour tags, keeping any whose value is not a plain colour.
	 *
	 * @param string $text Comment.
	 * @return string Converted comment.
	 */
	private function convertStyledTags(string $text): string {
		$tags = self::STYLED_TAGS;

		// one regex per enabled tag
		foreach ($tags as [$feature, $tag, $style]) {
			$text = $this->convertStyledTag($text, $feature, $tag, $style);
		}

		return $text;
	}

	/**
	 * Convert one colour tag if its feature is on.
	 *
	 * @param string $text Comment.
	 * @param string $feature Flag name.
	 * @param string $tag BBCode tag name.
	 * @param string $style Style template with %s for the colour.
	 * @return string Converted comment.
	 */
	private function convertStyledTag(string $text, string $feature, string $tag, string $style): string {
		// off: the tag stays as typed
		if (!$this->isEnabled($feature)) {
			return $text;
		}

		$pattern = '#\[' . $tag . '=([^\]\s]+)\](.*?)\[/' . $tag . '\]#si';

		return replaceCallbackOrKeep($pattern, fn(array $m): string => $this->styledSpan($m, $style), $text);
	}

	/**
	 * Build a styled span, or keep the tag when the colour is not allowed.
	 *
	 * @param array<int, string> $match Regex match: colour, body.
	 * @param string $style Style template with %s for the colour.
	 * @return string Span HTML or the original text.
	 */
	private function styledSpan(array $match, string $style): string {
		// anything but a hex value or a colour name is left as typed
		if (preg_match(self::COLOR_VALUE, $match[1]) !== 1) {
			return $match[0];
		}

		return '<span style="' . sprintf($style, $match[1]) . '">' . $match[2] . '</span>';
	}

	/**
	 * Convert [s1] to [s7].
	 *
	 * @param string $text Comment.
	 * @return string Converted comment.
	 */
	private function convertFontSizes(string $text): string {
		// off: the tags stay as typed
		if (!$this->isEnabled('supportFontSize')) {
			return $text;
		}

		return replaceOrKeep('#\[s([1-7])\](.*?)\[/s\1\]#si', '<span class="fontSize$1">$2</span>', $text);
	}
}
