<?php

namespace Koko\Tests\Unit\Puchiko;

use Koko\Tests\Framework\TestCase;

use function Puchiko\html\highlightSpan;

/** highlightSpan escapes a text and marks one byte span of it. */
final class HighlightSpanTest extends TestCase {

	public function testMarksTheSpanAndEscapesEverything(): void {
		$this->assertSame(
			'buy <mark class="hit">&lt;b&gt;cheap&lt;/b&gt;</mark> now',
			highlightSpan('buy <b>cheap</b> now', 4, 12, 'hit')
		);
	}

	public function testSpacesNextToTheSpanSurvive(): void {
		$this->assertSame('a <mark class="hit">b</mark> c', highlightSpan('a b c', 2, 1, 'hit'));
	}

	public function testSpanIsClampedToTheText(): void {
		$this->assertSame('ab<mark class="hit">c</mark>', highlightSpan('abc', 2, 50, 'hit'));
		$this->assertSame('abc', highlightSpan('abc', 9, 2, 'hit'));
	}

	public function testStandInCharactersInTheTextAreNotTurnedIntoTags(): void {
		$this->assertSame('a<mark class="hit">b</mark>c', highlightSpan("a\u{E000}b\u{E001}c", 4, 1, 'hit'));
	}
}
