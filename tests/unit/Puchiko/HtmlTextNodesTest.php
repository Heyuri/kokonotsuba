<?php

namespace Koko\Tests\Unit\Puchiko;

use Koko\Tests\Framework\TestCase;

use function Puchiko\html\replaceInTextNodes;

/**
 * replaceInTextNodes() touches the text between tags and never a tag or its attributes.
 */
final class HtmlTextNodesTest extends TestCase {

	public function testOnlyTextRunsAreReplaced(): void {
		$html = '<a href="https://cat.example/cat" title="cat">cat</a> cat<br>cat';

		$out = replaceInTextNodes($html, 'strtoupper');

		$this->assertSame('<a href="https://cat.example/cat" title="cat">CAT</a> CAT<br>CAT', $out);
	}

	public function testInsertedMarkupStaysOutOfAttributes(): void {
		$html = '<a href="https://x.example/?q=heyuri">heyuri</a>';

		$out = replaceInTextNodes($html, fn(string $t): string => str_replace('heyuri', '<b class="h">H</b>', $t));

		$this->assertSame('<a href="https://x.example/?q=heyuri"><b class="h">H</b></a>', $out);
	}

	public function testPlainTextAndEmptyInput(): void {
		$this->assertSame('AB', replaceInTextNodes('ab', 'strtoupper'));
		$this->assertSame('', replaceInTextNodes('', 'strtoupper'));
		$this->assertSame('<br>', replaceInTextNodes('<br>', 'strtoupper'));
	}
}
