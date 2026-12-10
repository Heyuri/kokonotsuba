<?php

namespace Koko\Tests\Unit\Puchiko;

use Koko\Tests\Framework\TestCase;

use function Puchiko\regex\isValidRegex;
use function Puchiko\regex\regexMatchOrNull;
use function Puchiko\regex\regexFindOrNull;
use function Puchiko\regex\regexStaysWithinLimits;
use function Puchiko\regex\regexStressSamples;
use function Puchiko\regex\wrapRegexBody;

/** Regex helpers for staff-typed filter patterns. */
class RegexTest extends TestCase {

	public function testSlashesAreEscapedOnce(): void {
		$this->assertSame('/a\/b/u', wrapRegexBody('a/b'));
		$this->assertSame('/a\/b/u', wrapRegexBody('a\/b'));
		$this->assertSame('/a\\\\\/b/iu', wrapRegexBody('a\\\\/b', 'iu'));
		$this->assertSame(1, preg_match(wrapRegexBody('https?://spam'), 'see http://spam.example'));
	}

	public function testInvalidPatternsAreDetected(): void {
		$this->assertTrue(isValidRegex(wrapRegexBody('ab+c')));
		$this->assertFalse(isValidRegex(wrapRegexBody('ab(c')));
	}

	public function testEngineErrorsGiveNoAnswer(): void {
		$limit = ini_get('pcre.backtrack_limit');
		$jit = ini_get('pcre.jit');
		ini_set('pcre.backtrack_limit', '10');
		ini_set('pcre.jit', '0');

		try {
			$this->assertNull(regexMatchOrNull('/(a|aa)+$/', str_repeat('a', 30) . '!'));
		} finally {
			ini_set('pcre.backtrack_limit', $limit);
			ini_set('pcre.jit', $jit);
		}

		$this->assertNull(regexMatchOrNull('/x/u', "\xff\xfe"), 'invalid UTF-8 is no answer');
		$this->assertFalse(regexMatchOrNull('/x/u', 'abc'));
		$this->assertTrue(regexMatchOrNull('/b/u', 'abc'));
	}

	public function testStressSamplesCatchNestedRepeats(): void {
		$bad = ['(\\w+\\s?)+buy now', '^(\\w+\\s?)+$', '(a|aa)+$'];

		foreach ($bad as $body) {
			$this->assertFalse(regexStaysWithinLimits(wrapRegexBody($body, 'iu'), regexStressSamples($body)), $body);
		}
	}

	public function testStressSamplesPassOrdinaryRules(): void {
		$good = ['buy\\s+now', 'viagra|cialis', '\\b(free|cheap)\\s+(pills|meds)\\b'];

		foreach ($good as $body) {
			$this->assertTrue(regexStaysWithinLimits(wrapRegexBody($body, 'iu'), regexStressSamples($body)), $body);
		}
	}

	public function testFindGivesTheByteSpanOfTheFirstMatch(): void {
		$this->assertSame(['start' => 1, 'length' => 2], regexFindOrNull('/b+/u', 'abbcbb'));
		$this->assertSame(['start' => 3, 'length' => 3], regexFindOrNull('/\x{3044}/u', "\u{3042}\u{3044}"), 'byte offsets, not characters');
		$this->assertFalse(regexFindOrNull('/x/u', 'abc'));
		$this->assertNull(regexFindOrNull('/x/u', "\xff\xfe"), 'invalid UTF-8 is no answer');
	}
}
