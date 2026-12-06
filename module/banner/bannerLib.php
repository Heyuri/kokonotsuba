<?php

namespace Kokonotsuba\Modules\banner;

use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\transactionManager;

use Kokonotsuba\error\BoardException;
use Kokonotsuba\request\request;

use function Kokonotsuba\libraries\_T;
use function Puchiko\request\isHttpUrl;
use function Puchiko\strings\sanitizeStr;

/** Where uploaded banners of every preset are kept, outside the web root. */
function getBannerStorageDir(): string {
	return getBackendGlobalDir() . 'banners/';
}

/**
 * The destination link a banner form submitted, for presets that take one.
 *
 * @param request $request Current request.
 * @param bannerPreset $preset Preset the banner is for.
 * @return ?string The link, or null when the preset takes none or it was left empty.
 * @throws BoardException When the link is not an http(s) URL.
 */
function readSubmittedBannerLink(request $request, bannerPreset $preset): ?string {
	// presets without links ignore the field
	if (!$preset->usesLink) {
		return null;
	}

	// the submitted link, trimmed
	$link = trim((string)$request->getParameter('banner_link', 'POST', ''));

	// an empty field means no link
	if ($link === '') {
		return null;
	}

	// only web links, so a click can never run script
	if (!isHttpUrl($link)) {
		throw new BoardException(_T('banner_invalid_link'));
	}

	return $link;
}

/**
 * A stored banner link escaped for an href; '#' when there is none or it is not http(s), so a row
 * stored before the scheme check never renders as a script link.
 *
 * @param ?string $link Stored link.
 * @return string
 */
function bannerLinkHref(?string $link): string {
	// nothing safe to link to
	if ($link === null || !isHttpUrl($link)) {
		return '#';
	}

	return sanitizeStr($link);
}

function getBannerRepository(): bannerRepository {
	return new bannerRepository(
		databaseConnection::getInstance(),
		getTableName('BANNER_AD_TABLE')
	);
}

function getBannerService(transactionManager $transactionManager): bannerService {
	return new bannerService(
		getBannerRepository(),
		$transactionManager,
		getBannerStorageDir()
	);
}

/**
 * The preset switcher shown above the public and admin banner tables.
 *
 * @param ?string $currentKey the selected preset, or null for the "all presets" view
 * @param bool $withAll whether an "all presets" entry belongs in the list (admin only)
 */
function renderPresetNav(bannerPresetRegistry $presets, string $baseUrl, ?string $currentKey, bool $withAll = false): string {
	$entries = [];

	if ($withAll) {
		$entries[] = [_T('banner_preset_all'), $baseUrl . '&preset=all', $currentKey === null];
	}

	foreach ($presets->all() as $key => $preset) {
		$entries[] = [$preset->label(), $baseUrl . '&preset=' . urlencode($key), $key === $currentKey];
	}

	$links = [];
	foreach ($entries as [$label, $url, $isCurrent]) {
		$links[] = $isCurrent
			? '<b class="bannerPresetCurrent">' . sanitizeStr($label) . '</b>'
			: '<a href="' . sanitizeStr($url) . '">' . sanitizeStr($label) . '</a>';
	}

	return '<div class="bannerPresetNav">' . implode(' | ', $links) . '</div>';
}
