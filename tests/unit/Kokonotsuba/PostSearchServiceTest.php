<?php

namespace Koko\Tests\Unit\Kokonotsuba;

use Koko\Tests\Framework\TestCase;
use Kokonotsuba\post\postSearchService;
use Kokonotsuba\post\postSearchTerms;
use ReflectionClass;
use ReflectionMethod;

/**
 * Unit tests for postSearchService's pure input-processing helpers:
 * FULLTEXT sanitization, boolean-query compilation, tripcode extraction and
 * field whitelisting.
 *
 * These methods are private and dependency-free (they never touch the
 * repository), so the service is built with newInstanceWithoutConstructor() and
 * the methods are invoked via reflection — no database or DI container needed.
 */
final class PostSearchServiceTest extends TestCase {

	private postSearchService $service;
	private ReflectionClass $ref;

	protected function setUp(): void {
		$this->ref = new ReflectionClass(postSearchService::class);
		$this->service = $this->ref->newInstanceWithoutConstructor();
	}

	/** Invoke a private/protected method on the service under test. */
	private function call(string $method, ...$args) {
		$m = $this->ref->getMethod($method);
		$m->setAccessible(true);
		return $m->invoke($this->service, ...$args);
	}

	// ---- sanitizeFulltextInput ---------------------------------------------

	public function testSanitizeStripsBooleanOperators(): void {
		$out = $this->call('sanitizeFulltextInput', '+foo -bar >baz <qux (a) ~b *c "d" @e');
		// None of the MySQL boolean operators may survive.
		foreach (['+', '-', '>', '<', '(', ')', '~', '*', '"', '@'] as $op) {
			$this->assertStringNotContains($op, $out);
		}
		$this->assertSame('foo bar baz qux a b c d e', $out);
	}

	public function testSanitizeCollapsesWhitespaceAndTrims(): void {
		$out = $this->call('sanitizeFulltextInput', "  hello\t\n   world  ");
		$this->assertSame('hello world', $out);
	}

	public function testSanitizeKeepsUnicodeLettersAndNumbers(): void {
		$out = $this->call('sanitizeFulltextInput', '日本語 café 123 Привет');
		$this->assertSame('日本語 café 123 Привет', $out);
	}

	public function testSanitizeEmptyInput(): void {
		$this->assertSame('', $this->call('sanitizeFulltextInput', ''));
		$this->assertSame('', $this->call('sanitizeFulltextInput', '   '));
		$this->assertSame('', $this->call('sanitizeFulltextInput', '+++---***'));
	}

	// ---- parseSearchTerms --------------------------------------------------

	/** Compile input with no stop words, as the field parser does. */
	private function parse(string $input, bool $whole = false, array $stopWords = [], string $mode = 'and'): postSearchTerms {
		return $this->call('parseSearchTerms', $input, $whole, $stopWords, 3, $mode);
	}

	public function testParsePrefixWildcardByDefault(): void {
		$this->assertSame('+hello* +world*', $this->parse('hello world')->wantedFulltext());
	}

	public function testParseWholeWordDropsWildcard(): void {
		$this->assertSame('+hello +world', $this->parse('hello world', true)->wantedFulltext());
	}

	public function testParseDropsShortWords(): void {
		// Default minimum length is 3, so "a" and "to" are dropped.
		$this->assertSame('+the* +cat*', $this->parse('a to the cat')->wantedFulltext());
	}

	public function testParseDropsStopwordsCaseInsensitive(): void {
		// Sequential (list) stopwords are lowercased into a lookup internally.
		$this->assertSame('+Quick*', $this->parse('The Quick Fox', false, ['the', 'fox'])->wantedFulltext());
	}

	public function testParseAcceptsStopwordLookupMap(): void {
		// An associative lookup map (word => anything) is used as-is.
		$this->assertSame('+quick*', $this->parse('the quick fox', false, ['the' => true, 'fox' => true])->wantedFulltext());
	}

	public function testParseEmptyYieldsNoTerms(): void {
		$this->assertTrue($this->parse('')->isEmpty());
		$this->assertTrue($this->parse('!!! -- :3 ok')->isEmpty());
	}

	public function testParseOrModeDropsRequiredPrefix(): void {
		// OR mode leaves terms optional, so any of them may match.
		$terms = $this->parse('hello world', false, [], 'or');
		$this->assertSame('hello* world*', $terms->wantedFulltext());
		$this->assertTrue($terms->matchesAny());
	}

	public function testParseExcludesLeadingMinusInAndMode(): void {
		// Excluded words are kept apart, unprefixed, for a NOT MATCH.
		$terms = $this->parse('cat -dog');
		$this->assertSame('+cat*', $terms->wantedFulltext());
		$this->assertSame('dog*', $terms->excludedFulltext());
	}

	public function testParseExcludesLeadingMinusInOrMode(): void {
		$terms = $this->parse('cat -dog', false, [], 'or');
		$this->assertSame('cat*', $terms->wantedFulltext());
		$this->assertSame('dog*', $terms->excludedFulltext());
	}

	public function testParseExcludeHonoursWholeWord(): void {
		$this->assertSame('dog', $this->parse('cat -dog', true)->excludedFulltext());
	}

	public function testParseLeadingPlusIsIgnored(): void {
		$this->assertSame('+please*', $this->parse('+please')->wantedFulltext());
	}

	public function testParseBracketTermIsLiteral(): void {
		// "OC" is too short for the index, so the literal alone matches
		$terms = $this->parse('[OC]');
		$this->assertSame(['[OC]'], $terms->wantedLiterals());
		$this->assertSame('', $terms->wantedFulltext());
	}

	public function testParseLiteralNarrowsByItsWordsInAndMode(): void {
		// the inner word is a prefix even in whole-word mode: the literal decides
		$terms = $this->parse('[spoiler]', true);
		$this->assertSame(['[spoiler]'], $terms->wantedLiterals());
		$this->assertSame('+spoiler*', $terms->wantedFulltext());
	}

	public function testParseLiteralDoesNotNarrowInOrMode(): void {
		// an optional inner word would widen an OR search
		$terms = $this->parse('[spoiler] cat', false, [], 'or');
		$this->assertSame('cat*', $terms->wantedFulltext());
		$this->assertSame(['[spoiler]'], $terms->wantedLiterals());
	}

	public function testParseExcludedLiteral(): void {
		$terms = $this->parse('cat -[OC]');
		$this->assertSame(['[OC]'], $terms->excludedLiterals());
		$this->assertSame('', $terms->excludedFulltext());
	}

	public function testParseShortLiteralIsDropped(): void {
		// symbols count toward the minimum length, but two characters stay too short
		$this->assertTrue($this->parse(':3 [a')->isEmpty());
		$this->assertSame(['C++'], $this->parse('C++')->wantedLiterals());
	}

	public function testParseTrimsSentencePunctuation(): void {
		// a trailing comma does not turn a word into a literal
		$terms = $this->parse('cats, dogs.');
		$this->assertSame('+cats* +dogs*', $terms->wantedFulltext());
		$this->assertSame([], $terms->wantedLiterals());
	}

	public function testParseCapsTermCount(): void {
		$this->assertSame(8, $this->parse('aaa bbb ccc ddd eee fff ggg hhh iii jjj')->count());
	}

	// ---- extractTripcodeCandidate ------------------------------------------

	public function testExtractTripcodeAfterName(): void {
		$this->assertSame('ViBjFlRv5.', $this->call('extractTripcodeCandidate', 'test◆ViBjFlRv5.'));
	}

	public function testExtractTripcodeBareMarker(): void {
		$this->assertSame('ViBjFlRv5.', $this->call('extractTripcodeCandidate', '◆ViBjFlRv5.'));
	}

	public function testExtractSecureTripcodeMarker(): void {
		$this->assertSame('abcDEF123', $this->call('extractTripcodeCandidate', 'name★abcDEF123'));
	}

	public function testExtractNoMarkerReturnsEmpty(): void {
		$this->assertSame('', $this->call('extractTripcodeCandidate', 'Anonymous'));
		// The legacy '!' posting marker is intentionally NOT treated as a trip marker.
		$this->assertSame('', $this->call('extractTripcodeCandidate', 'user!secret'));
	}

	public function testExtractTripcodeTrimsSurroundingSpace(): void {
		$this->assertSame('ViBjFlRv5.', $this->call('extractTripcodeCandidate', '  test ◆ ViBjFlRv5. '));
	}

	// ---- sanitizeFields -----------------------------------------------------

	public function testSanitizeFieldsDropsUnknownKeys(): void {
		$out = $this->call('sanitizeFields', [
			'com'     => 'hello',
			'name'    => 'bob',
			'evil'    => 'DROP TABLE',
			'boardUID' => 5,
		]);
		$this->assertSame(['com' => 'hello', 'name' => 'bob'], $out);
	}

	public function testSanitizeFieldsDropsEmptyValues(): void {
		$out = $this->call('sanitizeFields', [
			'com'  => '',
			'name' => 'bob',
			'sub'  => '0', // '0' is empty() in PHP and is intentionally dropped
		]);
		$this->assertSame(['name' => 'bob'], $out);
	}

	public function testSanitizeFieldsKeepsAllAllowedKeys(): void {
		$input = [
			'general'   => 'g', 'com' => 'c', 'name' => 'n', 'email' => 'e',
			'sub'       => 's', 'no' => '1', 'file_name' => 'f',
			'tag'       => 't',
		];
		$out = $this->call('sanitizeFields', $input);
		$this->assertSame($input, $out);
	}

	/** The timestamp is range-compared via the date arguments, never passed as a field. */
	public function testSanitizeFieldsDropsRoot(): void {
		$out = $this->call('sanitizeFields', ['name' => 'n', 'root' => '2026-07-01 00:00:00']);
		$this->assertSame(['name' => 'n'], $out);
	}

	// ---- normalizeSqlDateTime ----------------------------------------------

	public function testNormalizeSqlDateTimeAcceptsExactFormat(): void {
		$this->assertSame('2026-07-01 00:00:00', $this->call('normalizeSqlDateTime', '2026-07-01 00:00:00'));
		$this->assertSame('2026-07-01 13:45:09', $this->call('normalizeSqlDateTime', '  2026-07-01 13:45:09  '));
	}

	public function testNormalizeSqlDateTimeRejectsEmptyAndNull(): void {
		$this->assertSame(null, $this->call('normalizeSqlDateTime', null));
		$this->assertSame(null, $this->call('normalizeSqlDateTime', ''));
		$this->assertSame(null, $this->call('normalizeSqlDateTime', '   '));
	}

	public function testNormalizeSqlDateTimeRejectsMalformedValues(): void {
		// date only, impossible day, wrong separator, and injected trailing text
		$this->assertSame(null, $this->call('normalizeSqlDateTime', '2026-07-01'));
		$this->assertSame(null, $this->call('normalizeSqlDateTime', '2026-02-31 00:00:00'));
		$this->assertSame(null, $this->call('normalizeSqlDateTime', '2026/07/01 00:00:00'));
		$this->assertSame(null, $this->call('normalizeSqlDateTime', "2026-07-01 00:00:00' OR 1=1"));
	}

	// ---- buildDateRangeFields ----------------------------------------------

	public function testBuildDateRangeFieldsMapsBothBounds(): void {
		$out = $this->call('buildDateRangeFields', '2026-07-01 00:00:00', '2026-08-01 00:00:00');
		$this->assertSame([
			'root_after'  => '2026-07-01 00:00:00',
			'root_before' => '2026-08-01 00:00:00',
		], $out);
	}

	public function testBuildDateRangeFieldsAllowsOpenEndedRange(): void {
		$this->assertSame(
			['root_after' => '2026-07-01 00:00:00'],
			$this->call('buildDateRangeFields', '2026-07-01 00:00:00', null)
		);
		$this->assertSame(
			['root_before' => '2026-08-01 00:00:00'],
			$this->call('buildDateRangeFields', null, '2026-08-01 00:00:00')
		);
		$this->assertSame([], $this->call('buildDateRangeFields', null, null));
	}

	/** A backwards range would match nothing, so the bounds are swapped instead. */
	public function testBuildDateRangeFieldsSwapsReversedBounds(): void {
		$out = $this->call('buildDateRangeFields', '2026-08-01 00:00:00', '2026-07-01 00:00:00');
		$this->assertSame([
			'root_after'  => '2026-07-01 00:00:00',
			'root_before' => '2026-08-01 00:00:00',
		], $out);
	}

	public function testBuildDateRangeFieldsDropsMalformedBound(): void {
		$out = $this->call('buildDateRangeFields', 'tomorrow', '2026-08-01 00:00:00');
		$this->assertSame(['root_before' => '2026-08-01 00:00:00'], $out);
	}
}
