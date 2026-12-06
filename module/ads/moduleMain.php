<?php

namespace Kokonotsuba\Modules\ads;

use Kokonotsuba\post\textFormat;

require_once __DIR__ . '/adEntry.php';
require_once __DIR__ . '/adRepository.php';
require_once __DIR__ . '/adsActionType.php';

use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\module_classes\abstractModuleMain;
use Kokonotsuba\module_classes\traits\listeners\AboveThreadsGlobalListenerTrait;
use Kokonotsuba\module_classes\traits\listeners\BelowThreadsGlobalListenerTrait;
use Kokonotsuba\module_classes\traits\listeners\FootListenerTrait;
use Kokonotsuba\module_classes\traits\listeners\IncludeHtmlTrait;
use Kokonotsuba\module_classes\traits\listeners\IncludeScriptTrait;
use Kokonotsuba\module_classes\traits\listeners\PageTopListenerTrait;
use Kokonotsuba\module_classes\traits\listeners\PostSeparateListenerTrait;
use Kokonotsuba\module_classes\traits\listeners\ThreadSeparateListenerTrait;
use Kokonotsuba\module_classes\traits\listeners\ModuleHeaderListenerTrait;

use function Kokonotsuba\libraries\html\generatePostNameHtml;
use function Puchiko\json\renderJsonPage;
use function Puchiko\strings\sanitizeStr;

class moduleMain extends abstractModuleMain {
	use ModuleHeaderListenerTrait;
	use IncludeScriptTrait;
	use IncludeHtmlTrait;

	private int $adPostCounter = 0;
	use PageTopListenerTrait;
	use FootListenerTrait;
	use AboveThreadsGlobalListenerTrait;
	use BelowThreadsGlobalListenerTrait;
	use ThreadSeparateListenerTrait;
	use PostSeparateListenerTrait;

	private string $modulePageUrl;
	private ?adRepository $adRepo = null;

	/** @var array<string, adEntry[]>|null Every enabled ad, by slot, read once on first use. */
	private ?array $adsBySlot = null;

	public function getName(): string {
		return 'Ads Module';
	}

	public function getVersion(): string {
		return '1.0';
	}

	public function initialize(): void {
		$this->moduleContext->actionLoggerService->registerTypes(adsActionType::class);

		$this->modulePageUrl = $this->getModulePageURL([], false, false);

		$this->registerScript('pageMedia.js');

		$stickyAds = $this->getAdsForSlot('sticky');
		if (!empty($stickyAds)) {
			$adsHtml = array_map(fn($ad) => $this->buildAdHtml($ad), $stickyAds);
			$adsJson = json_encode(array_values($adsHtml), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
			$this->registerHeaderHtml($this->generateTemplate(
				'pmStickyTpl',
				'<div class="pmStickyWrap" data-ads="' . $adsJson . '"><button type="button" class="pmStickyClose" aria-label="Close">&times;</button><div class="pmStickyContent centerText">' . $adsHtml[0] . '</div></div>'
			));
		}

		$this->listenPageTop('onRenderPageTop');
		$this->listenFoot('onRenderFoot');
		$this->listenAboveThreadsGlobal('onRenderAboveThreads');
		$this->listenBelowThreadsGlobal('onRenderBelowThreads');
		$this->listenThreadSeparate('onRenderThreadSeparate');
		$this->listenPostSeparate('onRenderPostSeparate');
		$this->listenModuleHeader('onModuleHeaderStylesheet');
	}

	/** The module's own stylesheet. */
	private function onModuleHeaderStylesheet(string &$moduleHeader): void {
		$this->includeStylesheet('ads.css', $moduleHeader);
	}

	private function onRenderAboveThreads(string &$html): void {
		$ad = $this->getNextAdForSlot('above');
		if ($ad !== null) {
			$html .= $this->moduleContext->adminPageRenderer->ParseBlock('ADS_INLINE_SLOT', [
				'{$AD_HTML}' => $this->buildAdHtml($ad, 'above'),
			]);
		}

		$mobileAd = $this->getNextAdForSlot('mobile');
		if ($mobileAd !== null) {
			$html .= $this->moduleContext->adminPageRenderer->ParseBlock('ADS_MOBILE_INLINE_SLOT', [
				'{$AD_HTML}' => $this->buildAdHtml($mobileAd, 'mobile'),
			]);
		}
	}

	private function onRenderBelowThreads(string &$html): void {
		$ad = $this->getNextAdForSlot('below');
		if ($ad === null) {
			return;
		}
		$html .= $this->moduleContext->adminPageRenderer->ParseBlock('ADS_INLINE_SLOT', [
			'{$AD_HTML}' => $this->buildAdHtml($ad, 'below'),
		]);
	}

	private function onRenderThreadSeparate(string &$html, int $threadIterator): void {
		$inlineEvery = max(1, (int)$this->getModuleConfig('ADS_INLINE_EVERY_N_THREADS', 4));
		if (($threadIterator + 1) % $inlineEvery !== 0) {
			return;
		}
		$ad = $this->getNextAdForSlot('inline');
		if ($ad === null) {
			return;
		}
		$count = min(5, max(1, (int)$this->getModuleConfig('ADS_INLINE_COUNT', 3)));
		$adHtml = $this->buildAdHtml($ad, 'inline');
		$slots = '';
		for ($i = 0; $i < $count; $i++) {
			$slots .= $this->moduleContext->adminPageRenderer->ParseBlock('ADS_INLINE_SLOT_ITEM', [
				'{$AD_HTML}' => $adHtml,
			]);
		}
		$html .= $this->moduleContext->adminPageRenderer->ParseBlock('ADS_INLINE_ROW', [
			'{$SLOTS}' => $slots,
		]);

		$mobileAd = $this->getNextAdForSlot('mobile');
		if ($mobileAd !== null) {
			$html .= $this->moduleContext->adminPageRenderer->ParseBlock('ADS_MOBILE_INLINE_SLOT', [
				'{$AD_HTML}' => $this->buildAdHtml($mobileAd, 'mobile'),
			]);
		}
	}

	private function onRenderPostSeparate(string &$html, int $replyIterator): void {
		$everyN = max(1, (int)$this->getModuleConfig('ADS_POST_AD_EVERY_N_POSTS', 5));
		if (($replyIterator + 1) % $everyN !== 0) {
			return;
		}
		$ad = $this->getNextAdForSlot('post_ad');
		if ($ad === null) {
			return;
		}

		$names = $this->getConfig('modules.nameRandomizer.NAME_RANDOMIZER_NAMES', []);
		$name  = (!empty($names) && is_array($names))
			? sanitizeStr($names[array_rand($names)])
			: 'Anonymous';

		$now = $this->moduleContext->postDateFormatter->formatFromTimestamp(time());

		$no = (++$this->adPostCounter) . 'xxx';

		$html .= $this->moduleContext->templateEngine->ParseBlock('REPLY', [
			'{$BOARD_UID}'                  => 'ad',
			'{$NO}'                         => $no,
			'{$POST_UID}'                   => '',
			'{$MODULE_POST_CSS_CLASSES}'    => 'pmPostAd',
			'{$DATA_ATTRIBUTES}'            => '',
			'{$POST_POSITION_ENABLED}'      => '1',
			'{$POST_POSITION}'              => 'AD',
			'{$SUB}'                        => '',
			'{$NAME_TEXT}'                  => '',
			'{$NAME}'                       => generatePostNameHtml($this->moduleContext->moduleEngine, $name, '', '', '', '', false, textFormat::LEGACY_HTML),
			'{$NOW}'                        => $now,
			'{$POSTER_HASH}'                => '',
			'{$POSTER_HASH_COUNT}'          => '',
			'{$QUOTEBTN}'                   => '',
			'{$POST_URL}'                   => '#',
			'{$POSTINFO_EXTRA}'             => '',
			'{$POST_MENU}'                  => '',
			'{$MODULE_ATTACHMENT_CSS_CLASSES}' => '',
			'{$POST_ATTACHMENTS}'           => $this->buildAdHtml($ad, 'post_ad'),
			'{$COM}'                        => '',
			'{$BELOW_COMMENT}'              => '',
			'{$CATEGORY}'                   => '',
			'{$CATEGORY_TEXT}'              => '',
			'{$WARN_BEKILL}'                => '',
		]);
	}

	private function onRenderPageTop(string &$html): void {
		$topAds    = $this->getAdsForSlot('top');
		$mobileAds = $this->getAdsForSlot('mobile');

		if (empty($topAds) && empty($mobileAds)) {
			return;
		}

		$topAd    = !empty($topAds)    ? $topAds[array_rand($topAds)]       : null;
		$mobileAd = !empty($mobileAds) ? $mobileAds[array_rand($mobileAds)] : null;

		$html .= $this->moduleContext->adminPageRenderer->ParseBlock('ADS_TOP_CONTAINER', [
			'{$HAS_TOP}'     => $topAd !== null,
			'{$HAS_MOBILE}'  => $mobileAd !== null,
			'{$TOP_HTML}'    => $topAd    !== null ? $this->buildAdHtml($topAd, 'top')       : '',
			'{$MOBILE_HTML}' => $mobileAd !== null ? $this->buildAdHtml($mobileAd, 'mobile') : '',
		]);
	}

	private function onRenderFoot(string &$footer): void {
		$footer .= $this->moduleContext->adminPageRenderer->ParseBlock('ADS_FOOTER_INJECT', [
			'{$STICKY_ROTATE_SECONDS}' => max(0, (int)$this->getModuleConfig('ADS_STICKY_ROTATE_SECONDS', 45)),
		]);

		$mobileAd = $this->getNextAdForSlot('mobile');
		if ($mobileAd !== null) {
			$footer .= $this->moduleContext->adminPageRenderer->ParseBlock('ADS_MOBILE_INLINE_SLOT', [
				'{$AD_HTML}' => $this->buildAdHtml($mobileAd, 'mobile'),
			]);
		}
	}

	public function ModulePage(): void {
		$pageName = strtolower((string)$this->moduleContext->request->getParameter('pageName', 'GET', 'frame'));
		$slot = strtolower((string)$this->moduleContext->request->getParameter('type', 'GET', 'top'));

		if (!in_array($slot, ['top', 'mobile', 'sticky', 'above', 'below', 'inline', 'post_ad'], true)) {
			renderJsonPage(['success' => false, 'error' => 'Invalid ad slot'], 400);
			return;
		}

		if ($pageName === 'json') {
			$this->renderJsonForSlot($slot);
			return;
		}

		renderJsonPage(['success' => false, 'error' => 'Invalid page'], 400);
	}

	private function renderJsonForSlot(string $slot): void {
		$ad = $this->getNextAdForSlot($slot);
		if ($ad === null) {
			renderJsonPage(['success' => true, 'slot' => $slot, 'ad' => null]);
			return;
		}

		$dims = $this->getSlotDimensions($slot);
		$payload = [
			'success' => true,
			'slot' => $slot,
			'ad' => [
				'html' => $this->buildAdHtml($ad),
				'href' => $ad->href,
				'width' => (int)$dims['width'],
				'height' => (int)$dims['height'],
			],
		];

		renderJsonPage($payload);
	}

	private function getSlotDimensions(string $slot): array {
		$dimensions = $this->getModuleConfig('ADS_SLOT_DIMENSIONS', []);

		$defaults = [
			'top'     => '728x90',
			'mobile'  => '300x250',
			'sticky'  => '728x90',
			'above'   => '728x90',
			'below'   => '728x90',
			'inline'  => '728x90',
			'post_ad' => '300x250',
		];

		$configured = is_array($dimensions) ? ($dimensions[$slot] ?? null) : null;

		return $this->parseSlotDimensions($configured)
			?? $this->parseSlotDimensions($defaults[$slot] ?? null)
			?? ['width' => 728, 'height' => 90];
	}

	/**
	 * Read a slot size, which is configured as a "WIDTHxHEIGHT" string. A board configured before
	 * the setting became a flat list may still hold the old ['width' => .., 'height' => ..] shape.
	 *
	 * @return array{width: int, height: int}|null Null if the value isn't a usable size.
	 */
	private function parseSlotDimensions(mixed $value): ?array {
		if (is_array($value) && isset($value['width'], $value['height'])) {
			return ['width' => max(1, (int)$value['width']), 'height' => max(1, (int)$value['height'])];
		}

		if (is_string($value) && preg_match('/^\s*(\d+)\s*x\s*(\d+)\s*$/i', $value, $matches)) {
			return ['width' => max(1, (int)$matches[1]), 'height' => max(1, (int)$matches[2])];
		}

		return null;
	}

	private function getAdsRepo(): adRepository {
		if ($this->adRepo === null) {
			$this->adRepo = new adRepository(
				databaseConnection::getInstance(),
				$this->moduleContext->getTableName('ADS_TABLE')
			);
		}
		return $this->adRepo;
	}

	private function getAdsForSlot(string $slot): array {
		// a page asks for five slots, so the table is read once and split
		$this->adsBySlot ??= $this->getAdsRepo()->getAllEnabledBySlot();

		return $this->adsBySlot[$slot] ?? [];
	}

	private function getNextAdForSlot(string $slot): ?adEntry {
		$ads = $this->getAdsForSlot($slot);
		if (empty($ads)) {
			return null;
		}

		return $ads[array_rand($ads)];
	}

	private function buildAdHtml(adEntry $ad, ?string $slot = null): string {
		if ($ad->type === 'script') {
			return (string)$ad->html;
		}

		if ($slot !== null) {
			$dims = $this->getSlotDimensions($slot);
			$imgStyle = 'max-width:' . (int)$dims['width'] . 'px;max-height:' . (int)$dims['height'] . 'px;';
		} else {
			$imgStyle = '';
		}

		return $this->moduleContext->adminPageRenderer->ParseBlock('ADS_AD_IMAGE', [
			'{$SRC}'       => sanitizeStr((string)($ad->src ?? '')),
			'{$HREF}'      => sanitizeStr((string)($ad->href ?? '')),
			'{$ALT}'       => sanitizeStr((string)($ad->alt !== null && $ad->alt !== '' ? $ad->alt : 'Advertisement')),
			'{$HAS_HREF}'  => $ad->href !== null && $ad->href !== '',
			'{$IMG_STYLE}' => $imgStyle,
		]);
	}

}
