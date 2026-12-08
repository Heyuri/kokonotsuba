<?php

namespace Kokonotsuba\libraries\html;

use Kokonotsuba\error\BoardException;
use Kokonotsuba\request\request;
use function Puchiko\strings\sanitizeStr;

/**
 * Read a 1-based page number from the request, defaulting to 1.
 */
function getPageFromRequest(request $request, string $pageParam = 'page'): int {
	return ($request->hasParameter($pageParam) && is_numeric($request->getParameter($pageParam)))
		? max(1, (int)$request->getParameter($pageParam))
		: 1;
}

/**
 * Convert a 1-based page number to a 0-based database offset.
 */
function pageToOffset(int $page, int $entriesPerPage): int {
	return max(0, $page - 1) * $entriesPerPage;
}

function validateAndClampPagination(int $entriesPerPage, int $totalEntries, int $currentPage): array {
	if ((filter_var($totalEntries, FILTER_VALIDATE_INT) === false || $totalEntries < 0) ||
		(filter_var($entriesPerPage, FILTER_VALIDATE_INT) === false || $entriesPerPage < 0)) {
		throw new BoardException("Total entries must be a valid non-negative integer.");
	}

	// a page holds at least one entry, so a size of 0 cannot divide
	$totalPages = (int) ceil($totalEntries / max(1, $entriesPerPage));

	if (filter_var($currentPage, FILTER_VALIDATE_INT) === false) {
		throw new BoardException("Invalid page number");
	}

	$currentPage = max(1, min($totalPages, $currentPage));

	return [$totalPages, $currentPage];
}

function getBoardPageLink(int $page, bool $isStaticAll, string $liveFrontEnd, bool $isLiveFrontend, int $staticPagesToRebuild): string {
	if ($isLiveFrontend) {
		return $liveFrontEnd . '?page=' . $page;
	}

	if ($isStaticAll || $page <= $staticPagesToRebuild) {
		return ($page === 1) ? 'index.html' : $page . '.html';
	}

	return $liveFrontEnd . '?page=' . $page;
}

/**
 * A Previous/Next button for renderPager() that keeps the link's query string: a GET form drops
 * the one in its action, so it is carried as hidden inputs.
 */
function pagerLinkForm(string $link, string $label): string {
	$action = strtok($link, '?');
	parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

	$inputs = '';
	foreach ($query as $key => $value) {
		$inputs .= '<input type="hidden" name="' . sanitizeStr((string) $key) . '" value="' . sanitizeStr((string) $value) . '">';
	}

	return '<form action="' . sanitizeStr($action) . '" method="get">' . $inputs . '<button type="submit">' . sanitizeStr($label) . '</button></form>';
}

/** Pages linked on each side of the current one; the rest collapse into an ellipsis. */
const PAGER_WINDOW = 200;

/**
 * Page numbers the pager links: the first, the last and a window around the current page,
 * with null where a run of pages is left out. Bounded however many pages there are.
 *
 * @param int $currentPage Current page.
 * @param int $totalPages Number of pages.
 * @return array<int|null>
 */
function pagerPageNumbers(int $currentPage, int $totalPages): array {
	// nothing to link
	if ($totalPages < 1) {
		return [];
	}

	// the window, inside 1..total
	$from = max(1, $currentPage - PAGER_WINDOW);
	$to = min($totalPages, $currentPage + PAGER_WINDOW);

	$pages = range($from, max($from, $to));

	// the first page, with a gap marker when it is not adjacent
	if ($from > 1) {
		array_unshift($pages, 1, ...($from > 2 ? [null] : []));
	}

	// the last page, likewise
	if ($to < $totalPages) {
		array_push($pages, ...($to < $totalPages - 1 ? [null, $totalPages] : [$totalPages]));
	}

	return $pages;
}

/**
 * The numbered links between Previous and Next.
 *
 * @param int $currentPage Current page.
 * @param int $totalPages Number of pages.
 * @param callable $getLink Page number to href.
 * @return string
 */
function renderPagerPageLinks(int $currentPage, int $totalPages, callable $getLink): string {
	$html = '';

	foreach (pagerPageNumbers($currentPage, $totalPages) as $page) {
		$html .= renderPagerPageLink($page, $currentPage, $getLink);
	}

	return $html;
}

/**
 * One numbered link, the current page as plain text, or an ellipsis for null.
 *
 * @param ?int $page Page number, or null for a gap.
 * @param int $currentPage Current page.
 * @param callable $getLink Page number to href.
 * @return string
 */
function renderPagerPageLink(?int $page, int $currentPage, callable $getLink): string {
	// a run of pages left out
	if ($page === null) {
		return '<span class="pagerPageGap">&hellip;</span> ';
	}

	// the page being shown
	if ($page === $currentPage) {
		return "<span class=\"pagerPageLink\" id=\"pagerSelectedPage\">[$page]</span> ";
	}

	return '<span class="pagerPageLink">[<a href="' . $getLink($page) . '">' . $page . '</a>]</span> ';
}

function renderPager(int $currentPage, int $totalPages, callable $getLink, ?callable $getForm = null): string {
	$pageHTML = '<table id="pager"><tbody><tr>';

	if ($currentPage <= 1) {
		$pageHTML .= '<td id="pagerPreviousCell">First</td>';
	} else {
		$pageHTML .= '<td id="pagerPreviousCell">' . ($getForm ? $getForm($currentPage - 1, 'Previous') : '<form action="' . $getLink($currentPage - 1) . '" method="get"><button type="submit">Previous</button></form>') . '</td>';
	}

	$pageHTML .= '<td id="pagerPagesCell"><div id="pagerPagesContainer">';
	$pageHTML .= renderPagerPageLinks($currentPage, $totalPages, $getLink);
	$pageHTML .= '</div></td>';

	if ($currentPage >= $totalPages) {
		$pageHTML .= '<td id="pagerNextCell">Last</td>';
	} else {
		$pageHTML .= '<td id="pagerNextCell">' . ($getForm ? $getForm($currentPage + 1, 'Next') : '<form action="' . $getLink($currentPage + 1) . '" method="get"><button type="submit">Next</button></form>') . '</td>';
	}

	$pageHTML .= '</tr></tbody></table>';
	return $pageHTML;
}

function drawBoardPager(int $entriesPerPage, int $totalEntries, string $url, int $currentPage, int $staticPagesToRebuild, string $liveIndexFile, string $staticIndexFile): string {
	[$totalPages, $currentPage] = validateAndClampPagination($entriesPerPage, $totalEntries, $currentPage);

	$staticUntil = $staticPagesToRebuild;
	$isStaticAll = ($staticUntil === -1);

	$getLink = function($page) use ($url, $staticUntil, $isStaticAll, $liveIndexFile, $staticIndexFile) {
		if ($page === 1) {
			return sanitizeStr($url . $staticIndexFile);
		}
		if (!$isStaticAll && $page > $staticUntil) {
			return sanitizeStr($url . $liveIndexFile) . '?page=' . $page;
		}
		return $page . '.html';
	};

	$getForm = function($page, $label) use ($url, $staticUntil, $isStaticAll, $liveIndexFile, $staticIndexFile) {
		if ($page === 1) {
			return '<form action="' . sanitizeStr($url . $staticIndexFile) . '" method="get"><button type="submit">' . sanitizeStr($label) . '</button></form>';
		}
		if (!$isStaticAll && $page > $staticUntil) {
			return '<form action="' . sanitizeStr($url . $liveIndexFile) . '" method="get">
				<input type="hidden" name="page" value="' . intval($page) . '">
				<button type="submit">' . sanitizeStr($label) . '</button>
			</form>';
		}

		return '<form action="' . sanitizeStr($page . '.html') . '" method="get"><button type="submit">' . sanitizeStr($label) . '</button></form>';
	};

	return renderPager($currentPage, $totalPages, $getLink, $getForm);
}

function drawLiveBoardPager(int $entriesPerPage, int $totalEntries, string $url, int $staticPagesToRebuild, string $liveIndexFile, request $request): string {
	$currentPage = getPageFromRequest($request);

	[$totalPages, $currentPage] = validateAndClampPagination($entriesPerPage, $totalEntries, $currentPage);

	$actionUrl = $url . $liveIndexFile;
	$isStaticAll = ($staticPagesToRebuild == -1);

	$getLink = fn($page) => getBoardPageLink($page, $isStaticAll, $actionUrl, true, $staticPagesToRebuild);

	$getForm = fn($page, $label) => '<form action="' . $actionUrl . '" method="get">
		<input type="hidden" name="page" value="' . $page . '">
		<button type="submit">' . $label . '</button>
	</form>';

	return renderPager($currentPage, $totalPages, $getLink, $getForm);
}

function drawPager(int $entriesPerPage, int $totalEntries, string $url, request $request, string $pageParam = 'page'): string {
	$currentPage = getPageFromRequest($request, $pageParam);

	[$totalPages, $currentPage] = validateAndClampPagination($entriesPerPage, $totalEntries, $currentPage);

	$getLink = fn($page) => $url . '&' . $pageParam . '=' . $page;

	$getForm = function($page, $label) use ($url, $request, $pageParam) {
		$params = $request->allGet();
		unset($params[$pageParam]);
		$params[$pageParam] = $page;

		$inputs = '';
		foreach ($params as $key => $val) {
			if (is_array($val)) {
				foreach ($val as $subVal) {
					$inputs .= '<input type="hidden" name="' . sanitizeStr($key) . '[]" value="' . sanitizeStr($subVal) . '">' . "\n";
				}
			} else {
				$inputs .= '<input type="hidden" name="' . sanitizeStr($key) . '" value="' . sanitizeStr($val) . '">' . "\n";
			}
		}

		return '<form action="' . sanitizeStr($url) . '" method="get">' . $inputs . '
			<button type="submit">' . sanitizeStr($label) . '</button>
		</form>';
	};

	return renderPager($currentPage, $totalPages, $getLink, $getForm);
}
