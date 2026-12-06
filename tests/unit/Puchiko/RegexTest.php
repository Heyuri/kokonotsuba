<?php

namespace Koko\Tests\Unit\Puchiko;

use Koko\Tests\Framework\TestCase;

use function Puchiko\regex\isValidRegex;
use function Puchiko\regex\regexMatchesOrFails;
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

	public function testEngineErrorsCountAsAMatch(): void {
		$limit = ini_get('pcre.backtrack_limit');
		$jit = ini_get('pcre.jit');
		ini_set('pcre.backtrack_limit', '10');
		ini_set('pcre.jit', '0');

		try {
			$this->assertTrue(regexMatchesOrFails('/(a|aa)+$/', str_repeat('a', 30) . '!'));
		} finally {
			ini_set('pcre.backtrack_limit', $limit);
			ini_set('pcre.jit', $jit);
		}

		$this->assertTrue(regexMatchesOrFails('/x/u', "\xff\xfe"), 'invalid UTF-8 fails closed');
		$this->assertFalse(regexMatchesOrFails('/x/u', 'abc'));
	}
}
