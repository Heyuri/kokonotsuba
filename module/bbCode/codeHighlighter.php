<?php

namespace Kokonotsuba\Modules\bbCode;

use function Puchiko\regex\replaceCallbackOrKeep;
use function Puchiko\regex\replaceOrKeep;

/**
 * Keyword and comment highlighting for [code=lang] blocks.
 *
 * It is handed the block's text with every HTML tag already stripped (links, quote links,
 * greentext), so a comment pattern can never land inside an attribute. Comments are swapped
 * for placeholders keyed on a per-call nonce, which a poster cannot type.
 */
final class codeHighlighter {
	/** Keywords and comment patterns per language alias. */
	private const LANGUAGES = [
		'c' => 'c', 'cpp' => 'c', 'c++' => 'c',
		'php' => 'php',
		'js' => 'js', 'javascript' => 'js',
		'py' => 'python', 'python' => 'python',
		'pl' => 'perl', 'perl' => 'perl',
		'f' => 'fortran', 'fortran' => 'fortran',
		'html' => 'html',
		'css' => 'css',
	];

	/** Keyword lists per language. */
	private const KEYWORDS = [
		'c' => ['int','char','float','double','if','else','for','while','return','struct','class','include'],
		'php' => ['function','echo','print','if','else','foreach','while','return','class','public','private','protected','static'],
		'js' => ['function','var','let','const','if','else','for','while','return'],
		'python' => ['def','return','if','elif','else','for','while','import','from','as','class','try','except','with','lambda','pass','break','continue'],
		'perl' => ['sub','my','if','else','foreach','while','return','print','use','package'],
		'fortran' => ['program','end','integer','real','double','do','if','then','else','print','call','subroutine','function','return'],
		'html' => [],
		'css' => [],
	];

	/** Comment patterns per language, run against escaped text. */
	private const COMMENTS = [
		'c' => ['#//.*?$#m', '#/\*.*?\*/#s'],
		'php' => ['#//.*?$#m', '#/\*.*?\*/#s', '#\#.*?$#m'],
		'js' => ['#//.*?$#m', '#/\*.*?\*/#s'],
		'python' => ['#\#.*?$#m', '#(&quot;&quot;&quot;|&apos;&apos;&apos;)(.*?)\1#s'],
		'perl' => ['#\#.*?$#m', '#=begin(.*?)=end#s'],
		'fortran' => ['#^!.*?$#m'],
		'html' => ['#&lt;!--.*?--&gt;#s'],
		'css' => ['#/\*.*?\*/#s'],
	];

	/** Extra keyword-like patterns per language. */
	private const EXTRA = [
		'html' => ['/(&lt;\/?)([a-zA-Z0-9\-]+)(?=[\s&>])/', '$1<span class="codeKeyword">$2</span>'],
		'css' => ['/([{\s;])([a-zA-Z0-9\-]+)(?=\s*:)/', '$1<span class="codeKeyword">$2</span>'],
	];

	/** @var array<string, string> Comment placeholders of the current call. */
	private array $commentTokens = [];

	/** Nonce of the current call's placeholders. */
	private string $nonce = '';

	/**
	 * Highlight escaped, tag-free source text.
	 *
	 * @param string $code Escaped source with no HTML tags.
	 * @param string $lang Language alias as typed in [code=...].
	 * @return string Highlighted HTML.
	 */
	public function highlight(string $code, string $lang): string {
		// an unknown language is shown as is
		$language = self::LANGUAGES[strtolower($lang)] ?? null;
		if ($language === null) {
			return $code;
		}

		// fresh placeholders for this block
		$this->commentTokens = [];
		$this->nonce = bin2hex(random_bytes(8));

		// comments first, so keywords inside them stay plain
		$code = $this->extractComments($code, self::COMMENTS[$language]);

		$code = $this->highlightKeywords($code, self::KEYWORDS[$language]);

		$code = $this->applyExtraPattern($code, self::EXTRA[$language] ?? null);

		// put the highlighted comments back
		return strtr($code, $this->commentTokens);
	}

	/**
	 * Swap every comment for a placeholder holding its highlighted form.
	 *
	 * @param string $code Escaped source.
	 * @param array<int, string> $patterns Comment patterns.
	 * @return string Source with placeholders.
	 */
	private function extractComments(string $code, array $patterns): string {
		// each pattern runs over what the previous left
		foreach ($patterns as $pattern) {
			$code = replaceCallbackOrKeep($pattern, $this->storeComment(...), $code);
		}

		return $code;
	}

	/**
	 * Store one matched comment and return its placeholder.
	 *
	 * @param array<int, string> $match Regex match.
	 * @return string Placeholder.
	 */
	private function storeComment(array $match): string {
		// keyed on the nonce so a poster cannot type one
		$key = "\x01COMMENT_{$this->nonce}_" . count($this->commentTokens) . "\x01";

		$this->commentTokens[$key] = '<span class="codeComment">' . $match[0] . '</span>';

		return $key;
	}

	/**
	 * Wrap whole-word keywords.
	 *
	 * @param string $code Escaped source.
	 * @param array<int, string> $keywords Keywords of the language.
	 * @return string Highlighted source.
	 */
	private function highlightKeywords(string $code, array $keywords): string {
		// nothing to do for markup languages
		if ($keywords === []) {
			return $code;
		}

		// one alternation for all keywords
		$pattern = '/\b(' . implode('|', array_map('preg_quote', $keywords)) . ')\b/';

		return replaceOrKeep($pattern, '<span class="codeKeyword">$1</span>', $code);
	}

	/**
	 * Run a language's extra pattern, if it has one.
	 *
	 * @param string $code Escaped source.
	 * @param array{0: string, 1: string}|null $rule Pattern and replacement.
	 * @return string Highlighted source.
	 */
	private function applyExtraPattern(string $code, ?array $rule): string {
		// most languages have none
		if ($rule === null) {
			return $code;
		}

		return replaceOrKeep($rule[0], $rule[1], $code);
	}
}
