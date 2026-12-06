<?php

namespace Koko\Tests\Unit\Modules;

use Koko\Tests\Framework\TestCase;
use Kokonotsuba\Modules\bbCode\bbCodeRenderer;

/**
 * Unit tests for the BBCode renderer: ordinary markup, nesting repair, and the hostile posts
 * from the audit (output growth, regex failures, typed placeholders, email, highlighting).
 */
final class BbCodeRendererTest extends TestCase {

	/** Every flag the default board config turns on, plus email. */
	private const ALL_FEATURES = [
		'supportBold', 'supportStrikeThrough', 'supportHeading', 'supportSpoiler', 'supportItalic',
		'supportUnderline', 'supportParagraph', 'supportSw', 'supportColor', 'supportColorBg',
		'supportNeon', 'supportTextShadow', 'supportEcho', 'supportFontSize', 'supportPre',
		'supportQuote', 'supportRuby', 'supportEmail', 'supportScroll', 'supportCodeBlocks', 'supportKao',
	];

	protected function setUp(): void {
		requireModuleFile('bbCode/bbCodeRenderer.php');
	}

	/**
	 * A renderer with every feature on.
	 *
	 * @return bbCodeRenderer
	 */
	private function renderer(): bbCodeRenderer {
		return new bbCodeRenderer(self::ALL_FEATURES);
	}

	/**
	 * Render and time a payload.
	 *
	 * @param string $payload Comment.
	 * @return array{0: string, 1: float} Output and milliseconds taken.
	 */
	private function timedRender(string $payload): array {
		$start = hrtime(true);

		$html = $this->renderer()->render($payload);

		return [$html, (hrtime(true) - $start) / 1e6];
	}

	public function testOrdinaryTagsRender(): void {
		$html = $this->renderer()->render('[b]bold[/b] [i]it[/i] [spoiler]s[/spoiler] [s3]big[/s3]');

		$this->assertSame('<b>bold</b> <i>it</i> <span class="spoiler">s</span> <span class="fontSize3">big</span>', $html);
	}

	public function testDisabledTagStaysAsTyped(): void {
		$html = (new bbCodeRenderer(['supportItalic']))->render('[b]x[/b]');

		$this->assertSame('[b]x[/b]', $html);
	}

	public function testColorRejectsCssInjection(): void {
		$html = $this->renderer()->render('[color=red;background:url(x)]t[/color] [color=#f00]ok[/color]');

		$this->assertStringNotContains('style="color:red', $html);
		$this->assertStringContains('<span style="color:#f00;">ok</span>', $html);
	}

	public function testStrayCloserIsTextAndKeepsOpenTags(): void {
		$html = $this->renderer()->render('[b]a[/i]b[/b]');

		$this->assertSame('<b>a&#91;/i]b</b>', $html);
	}

	public function testNestedIdenticalTagsRenderOnce(): void {
		$html = $this->renderer()->render('[b][b]x[/b][/b]');

		$this->assertSame('<b>x</b>', $html);
	}

	public function testMisnestedSpoilerKeepsTextHidden(): void {
		$html = $this->renderer()->render('[spoiler][scroll]x[/spoiler][/scroll]');

		// the x sits inside the spoiler span
		$this->assertMatchesRegex('#<span class="spoiler">(?:(?!</span>).)*x#s', $html);
	}

	public function testDeepNestingIsCappedAsText(): void {
		$html = $this->renderer()->render(str_repeat('[i]', 40) . 'x');

		// one printed, fifteen dropped as duplicates, the rest past the cap
		$this->assertSame(1, substr_count($html, '<i>'));
		$this->assertSame(24, substr_count($html, '&#91;i]'));
	}

	public function testAuditF1PayloadRendersQuickly(): void {
		$payload = '[aa][/b][/scroll]' . str_repeat('[b]', 830) . str_repeat('[pre][/pre]', 220);

		[$html, $ms] = $this->timedRender($payload);

		$this->assertLessThan(50.0, $ms);
		$this->assertLessThan(8 * strlen($payload) + 65536, strlen($html));
	}

	public function testAuditF2TypedPlaceholdersStayText(): void {
		$html = $this->renderer()->render('[code]hello[/code] [[[CODEBLOCK_0]]] [[[CODEBLOCK_0]]]');

		$this->assertSame(1, substr_count($html, '<pre class="code">'));
		$this->assertStringContains('[[[CODEBLOCK_0]]]', $html);
	}

	public function testAuditF2GrowthPayloadStaysSmall(): void {
		$payload = str_repeat('[b]', 553) . '[code][/scroll]' . str_repeat('[aa][/aa]', 184) . '[/code]' . str_repeat('[[[CODEBLOCK_0]]]', 97);

		[$html, $ms] = $this->timedRender($payload);

		$this->assertLessThan(50.0, $ms);
		$this->assertLessThan(8 * strlen($payload) + 65536, strlen($html));
	}

	public function testAuditF3GrowthPayloadStaysSmall(): void {
		$payload = str_repeat('[b]', 833) . str_repeat('[aa][/aa]', 278);

		[$html, $ms] = $this->timedRender($payload);

		$this->assertLessThan(50.0, $ms);
		$this->assertLessThan(8 * strlen($payload) + 65536, strlen($html));
	}

	public function testAuditF4PayloadIsNotEmptied(): void {
		$payload = '[p]' . str_repeat('[b]', 830) . str_repeat('[aa][/aa]', 277);

		$html = $this->renderer()->render($payload);

		// the tags past the depth cap print as text
		$this->assertStringContains('<p><b>&#91;b]', $html);
		$this->assertStringContains('&#91;aa]&#91;/aa]</b></p>', $html);
	}

	public function testAuditF5EmailCannotSwallowMarkup(): void {
		$html = $this->renderer()->render('[scroll]x[email=a@b.c[/scroll]]T[/email]');

		$this->assertStringNotContains('mailto:', $html);
		$this->assertSame(substr_count($html, '<div'), substr_count($html, '</div>'));
	}

	public function testEmailLinksValidAddress(): void {
		$html = $this->renderer()->render('[email]a@example.com[/email] [email=b@example.com]me[/email]');

		$this->assertSame('<a href="mailto:a@example.com">a@example.com</a> <a href="mailto:b@example.com">me</a>', $html);
	}

	public function testAuditF7HighlighterIgnoresLinkMarkup(): void {
		$comment = '[code=c]/* <a href="http://e/*/">http://e/*/</a> x[/code]';

		$html = $this->renderer()->render($comment);

		$this->assertStringNotContains('href', $html);
		$this->assertStringContains('<span class="codeComment">', $html);
	}

	public function testCodeBlockKeepsTagsInsideAsText(): void {
		$html = $this->renderer()->render('[code][b]x[/b][/code]');

		$this->assertSame('<pre class="code">[b]x[/b]</pre>', $html);
	}

	public function testInlineTagIsLiftedOffBlock(): void {
		$html = $this->renderer()->render('[b]a[quote]q[/quote]c[/b]');

		$this->assertSame('<b>a</b><blockquote>q</blockquote><b>c</b>', $html);
	}
}
