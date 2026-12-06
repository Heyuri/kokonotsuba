<?php

namespace Kokonotsuba\Modules\bbCode;

use Kokonotsuba\module_classes\abstractModuleMain;
use Kokonotsuba\module_classes\traits\listeners\PostCommentListenerTrait;
use Kokonotsuba\module_classes\traits\listeners\CommentExtrasListenerTrait;
use Kokonotsuba\module_classes\traits\listeners\IncludeScriptTrait;
use Kokonotsuba\module_classes\traits\FormattingDetailsTrait;
use Kokonotsuba\module_classes\traits\listeners\ModuleHeaderListenerTrait;
use Kokonotsuba\post\Post;

use function Puchiko\strings\sanitizeStr;

require_once __DIR__ . '/bbCodeRenderer.php';

class moduleMain extends abstractModuleMain { 
	use ModuleHeaderListenerTrait;
	use PostCommentListenerTrait;
	use CommentExtrasListenerTrait;
	use IncludeScriptTrait;
	use FormattingDetailsTrait;

	/** Turns BBCode into HTML at render time. */
	private bbCodeRenderer $renderer;

	// feature flags
	private bool $supportBold = false;
	private bool $supportStrikeThrough = false;
	private bool $supportHeading = false;
	private bool $supportSpoiler = false;
	private bool $supportCode = false;
	private bool $supportItalic = false;
	private bool $supportUnderline = false;
	private bool $supportParagraph = false;
	private bool $supportSw = false;
	private bool $supportColor = false;
	private bool $supportColorBg = false;
	private bool $supportNeon = false;
	private bool $supportTextShadow = false;
	private bool $supportEcho = false;
	private bool $supportFontSize = false;
	private bool $supportPre = false;
	private bool $supportQuote = false;
	private bool $supportRuby = false;
	private bool $supportEmail = false;
	private bool $supportScroll = false;
	private bool $supportCodeBlocks = false;
	private bool $supportKao = false;

	public function getName(): string {
		return 'Kokonotsuba BBCode module';
	}

	public function getVersion(): string {
		return '2025';
	}

	public function initialize(): void {
		// Register the listener for the PostComment hook (render-time)
		$this->listenPostComment('onRenderComment');

		// Render BBCode picker buttons in the post form
		$this->listenCommentExtras('onRenderCommentExtras');

		$this->registerScript('addbbcode.js');

		// initialize bbcode feature flags
		$this->supportBold = $this->getModuleConfig('supportBold', false);
		$this->supportStrikeThrough = $this->getModuleConfig('supportStrikeThrough', false);
		$this->supportHeading = $this->getModuleConfig('supportHeading', false);
		$this->supportSpoiler = $this->getModuleConfig('supportSpoiler', false);
		$this->supportCode = $this->getModuleConfig('supportCode', false);
		$this->supportItalic = $this->getModuleConfig('supportItalic', false);
		$this->supportUnderline = $this->getModuleConfig('supportUnderline', false);
		$this->supportParagraph = $this->getModuleConfig('supportParagraph', false);
		$this->supportSw = $this->getModuleConfig('supportSw', false);
		$this->supportColor = $this->getModuleConfig('supportColor', false);
		$this->supportColorBg = $this->getModuleConfig('supportColorBg', false);
		$this->supportNeon = $this->getModuleConfig('supportNeon', false);
		$this->supportTextShadow = $this->getModuleConfig('supportTextShadow', false);
		$this->supportEcho = $this->getModuleConfig('supportEcho', false);
		$this->supportFontSize = $this->getModuleConfig('supportFontSize', false);
		$this->supportPre = $this->getModuleConfig('supportPre', false);
		$this->supportQuote = $this->getModuleConfig('supportQuote', false);
		$this->supportRuby = $this->getModuleConfig('supportRuby', false);
		$this->supportEmail = $this->getModuleConfig('supportEmail', false);
		$this->supportScroll = $this->getModuleConfig('supportScroll', false);
		$this->supportCodeBlocks = $this->getModuleConfig('supportCodeBlocks', false);
		$this->supportKao = $this->getModuleConfig('supportKao', false);

		// hand the enabled flags to the renderer
		$this->renderer = new bbCodeRenderer($this->enabledFeatures());

		$this->listenModuleHeader('onModuleHeaderStylesheet');
	}

	/** The module's own stylesheet. */
	private function onModuleHeaderStylesheet(string &$moduleHeader): void {
		$this->includeStylesheet('bbCode.css', $moduleHeader);
	}

	private function onRenderCommentExtras(string &$html): void {
		$html .= $this->renderBBCodeButtons();
	}

	private function renderBBCodeButtons(): string {
		$buttons = '';

		// Simple wrap buttons - rendered as server HTML, JS adds click handlers
		$simpleButtons = [];
		if ($this->supportBold) {
			$simpleButtons[] = ['label' => '<b>B</b>', 'title' => 'Bold', 'code' => 'b'];
		}
		if ($this->supportItalic) {
			$simpleButtons[] = ['label' => '<i>I</i>', 'title' => 'Italics', 'code' => 'i'];
		}
		if ($this->supportUnderline) {
			$simpleButtons[] = ['label' => '<u>U</u>', 'title' => 'Underline', 'code' => 'u'];
		}
		if ($this->supportStrikeThrough) {
			$simpleButtons[] = ['label' => '<s>S</s>', 'title' => 'Strikethrough', 'code' => 's'];
		}
		if ($this->supportSpoiler) {
			$simpleButtons[] = ['label' => '<span style="background-color:black;color:white">Spoiler</span>', 'title' => 'Spoiler', 'code' => 'spoiler'];
		}
		if ($this->supportQuote) {
			$simpleButtons[] = ['label' => '<q>Quote</q>', 'title' => 'Blockquote', 'code' => 'quote'];
		}
		if ($this->supportScroll) {
			$simpleButtons[] = ['label' => 'Scroll', 'title' => 'Scrollbar for long passages of text', 'code' => 'scroll'];
		}
		if ($this->supportNeon) {
			$simpleButtons[] = ['label' => '<span style="color:#39ff14;text-shadow:0 0 6px #39ff14">Neon</span>', 'title' => 'Neon glow text', 'code' => 'neon'];
		}
		if ($this->supportEcho) {
			$simpleButtons[] = ['label' => '<span class="echoText">Echo</span>', 'title' => 'Echo shadow text', 'code' => 'echo'];
		}

		foreach ($simpleButtons as $btn) {
			$buttons .= '<button type="button" class="bbcodeButton" data-code="' . sanitizeStr($btn['code']) . '" title="' . sanitizeStr($btn['title']) . '">' . $btn['label'] . '</button>';
		}

		// Selector buttons - rendered as HTML with data-type, JS builds the dropdowns
		if ($this->supportCodeBlocks) {
			$buttons .= '<button type="button" class="bbcodeButton bbcodeSelectorButton" data-type="code" title="Code"><code class="code">Code</code></button>';
		}
		if ($this->supportColor) {
			$buttons .= '<button type="button" class="bbcodeButton bbcodeSelectorButton" data-type="color" title="Font color"><span style="font-weight:bold"><span class="bokuRed">C</span><span class="bokuGreen">o</span><span class="bokuRed">l</span><span class="bokuGreen">o</span><span class="bokuRed">r</span></span></button>';
		}
		if ($this->supportColorBg) {
			$buttons .= '<button type="button" class="bbcodeButton bbcodeSelectorButton" data-type="colorbg" title="Background color"><span style="font-weight:bold;background:#ffff00">BG</span></button>';
		}
		if ($this->supportTextShadow) {
			$buttons .= '<button type="button" class="bbcodeButton bbcodeSelectorButton" data-type="textshadow" title="Text shadow"><span style="text-shadow:2px 2px 4px #800043">Shadow</span></button>';
		}
		if ($this->supportFontSize) {
			$buttons .= '<button type="button" class="bbcodeButton bbcodeSelectorButton" data-type="size" title="Font size">Size</button>';
		}
		if ($this->supportPre || $this->supportSw) {
			$buttons .= '<button type="button" class="bbcodeButton bbcodeSelectorButton" data-type="pre" title="ASCII art">ASCII</button>';
		}

		if ($buttons === '') {
			return '';
		}

		return $this->renderFormattingDetails('bbcodeContainer', 'BBCode',
			'<div id="bbcodeButtonContainer">' . $buttons . '</div>');
	}

	/**
	 * Render a comment's BBCode. A failure leaves the comment as typed rather than
	 * failing the whole page.
	 *
	 * @param string $comment Comment HTML, rewritten in place.
	 * @param Post|null $post The post being drawn.
	 * @return void
	 */
	private function onRenderComment(string &$comment, ?Post $post): void {
		try {
			$comment = $this->renderer->render($comment);
		} catch (\Throwable $e) {
			// one bad post shows its raw text instead of breaking the thread
			error_log('bbCode render failed: ' . $e->getMessage());
		}
	}

	/**
	 * Names of the support* flags that are on.
	 *
	 * @return array<int, string>
	 */
	private function enabledFeatures(): array {
		$flags = [
			'supportBold' => $this->supportBold,
			'supportStrikeThrough' => $this->supportStrikeThrough,
			'supportHeading' => $this->supportHeading,
			'supportSpoiler' => $this->supportSpoiler,
			'supportItalic' => $this->supportItalic,
			'supportUnderline' => $this->supportUnderline,
			'supportParagraph' => $this->supportParagraph,
			'supportSw' => $this->supportSw,
			'supportColor' => $this->supportColor,
			'supportColorBg' => $this->supportColorBg,
			'supportNeon' => $this->supportNeon,
			'supportTextShadow' => $this->supportTextShadow,
			'supportEcho' => $this->supportEcho,
			'supportFontSize' => $this->supportFontSize,
			'supportPre' => $this->supportPre,
			'supportQuote' => $this->supportQuote,
			'supportRuby' => $this->supportRuby,
			'supportEmail' => $this->supportEmail,
			'supportScroll' => $this->supportScroll,
			'supportCodeBlocks' => $this->supportCodeBlocks,
			'supportKao' => $this->supportKao,
		];

		// keep the names whose flag is set
		return array_keys(array_filter($flags));
	}

	public function ModulePage(){
		$htmlOutput = '';

		$htmlOutput .= $this->moduleContext->board->getBoardHead("BBCode settings");
		
		$htmlOutput .= '
BBCODE Settings:
<ul>
	<li>[b]Hello[/b] will become <b>Hello</b></li>
	<li>[u]Hello[/u] will become <u>Hello</u></li>
	<li>[i]Hello[/i] will become <i>Hello</i></li>
	<li>[s]Hello[/s] will become <s>Hello</s></li>
	<li>[aa]Hello[/aa] will become</li>
</ul>
';
		$htmlOutput .= $this->moduleContext->board->getBoardFooter();

		echo $htmlOutput;
	}
}


