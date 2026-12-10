/* Catalog Module */
const kkcat = {
	name: "KK Catalog Functions",
	cat: null,

	/** Fetched pages by URL, so going back over a search or page is instant */
	cache: {},
	cacheKeys: [],
	cacheLimit: 30,

	/** The request in flight, aborted when a newer one starts */
	xhr: null,

	/** Pending debounced search */
	debounceTimer: null,
	debounceMs: 200,

	/** The page as served without a search, put back without a fetch when the box is cleared */
	pristine: null,

	/** The search the grid currently shows */
	shownQuery: "",
	shownCase: false,

	/**
	 * Initialize the catalog module.
	 * Hooks into the server-rendered controls (search, settings, sort).
	 */
	startup: function () {
		kkcat.cat = $id("catalog");
		if (!kkcat.cat) return true;

		// Restore saved display preferences into the settings controls
		kkcat._restoreSettings();

		// Apply display settings immediately so classes match cookie state
		kkcat.applyDisplaySettings();

		// the server already drew the search in the URL
		kkcat._rememberServedPage();

		kkcat._bindSearch();

		kkcat._bindPager();

		// Apply full-width and column settings live on change
		var fwCheckbox = $id("sett_fw");
		if (fwCheckbox) {
			fwCheckbox.addEventListener("change", function () {
				kkcat.applyDisplaySettings();
			});
		}

		var colsInput = $id("sett_cols");
		if (colsInput) {
			colsInput.addEventListener("input", function () {
				kkcat.applyDisplaySettings();
			});
			colsInput.addEventListener("change", function () {
				kkcat.applyDisplaySettings();
			});
		}

		// Re-sort through the fragment endpoint, keeping the search
		var sortSelect = $id("catalogSortSelect");
		if (sortSelect) {
			sortSelect.addEventListener("change", function () {
				kkjs.set_cookie("cat_sort_by", this.value, 365 * 24 * 60 * 60 * 1000);
				kkcat.loadPage(1);
			});
		}

		return true;
	},

	/**
	 * Restore saved display preferences from cookies into the HTML controls.
	 */
	_restoreSettings: function () {
		var fwCheckbox = $id("sett_fw");
		if (fwCheckbox) {
			fwCheckbox.checked = localStorage.getItem("cat_fw") === "true";
		}

		var colsInput = $id("sett_cols");
		if (colsInput) {
			colsInput.value = localStorage.getItem("cat_cols") || "";
		}
	},

	/**
	 * Apply display settings (full-width and column count) live and save to cookies.
	 */
	applyDisplaySettings: function () {
		var fwCheckbox = $id("sett_fw");
		var colsInput = $id("sett_cols");
		var table = $id("catalogTable");
		if (!colsInput || !fwCheckbox || !table) return;

		var cols = parseInt(colsInput.value) || 0;
		var fw = fwCheckbox.checked;

		// Save to localStorage and sync to cookies for server-side rendering
		localStorage.setItem("cat_cols", cols);
		localStorage.setItem("cat_fw", fw);
		kkjs.set_cookie("cat_cols", cols, 365 * 24 * 60 * 60 * 1000);
		kkjs.set_cookie("cat_fw", fw, 365 * 24 * 60 * 60 * 1000);

		// Toggle full-width class
		if (fw) {
			table.classList.add("full-width");
		} else {
			table.classList.remove("full-width");
		}

		// Toggle auto-cols / fixed-cols
		if (cols > 0) {
			table.classList.remove("auto-cols");
			table.classList.add("fixed-cols");
			table.style.setProperty("--cat-cols", cols);
		} else {
			table.classList.remove("fixed-cols");
			table.classList.add("auto-cols");
		}
	},

	/**
	 * Note what the server drew, and keep the unsearched page for an instant restore.
	 */
	_rememberServedPage: function () {
		var input = $id("sett_ss");
		var caseCheckbox = $id("sett_sscase");

		kkcat.shownQuery = input ? input.value.trim() : "";
		kkcat.shownCase = caseCheckbox ? !caseCheckbox.checked : false;

		// a page with a search in it has no unsearched copy to keep
		if (kkcat.shownQuery !== "") return;

		kkcat.pristine = {
			cells: kkcat._row().innerHTML,
			pager: kkcat._pager().innerHTML,
			page: kkcat._currentPageParam(),
			sort: kkcat._sort()
		};
	},

	/**
	 * Live search: filter the shown cells at once, then fetch matches from every page.
	 */
	_bindSearch: function () {
		var input = $id("sett_ss");
		var caseCheckbox = $id("sett_sscase");

		if (input) {
			input.addEventListener("input", kkcat.onSearchInput);
		}

		if (caseCheckbox) {
			caseCheckbox.addEventListener("change", kkcat.onSearchInput);
		}

		// Enter searches now instead of submitting the settings form around the box
		if (input) {
			input.addEventListener("keydown", function (event) {
				if (event.key !== "Enter") return;

				event.preventDefault();
				clearTimeout(kkcat.debounceTimer);
				kkcat.loadPage(kkcat._searchStartPage());
			});
		}
	},

	/**
	 * Pager links and buttons load their page in place.
	 */
	_bindPager: function () {
		var pager = kkcat._pager();
		if (!pager) return;

		pager.addEventListener("click", function (event) {
			var link = event.target.closest("a[href]");
			if (!link) return;

			var page = new URL(link.href, location.href).searchParams.get("page");
			if (!page) return;

			event.preventDefault();
			kkcat.loadPage(parseInt(page, 10) || 1, true);
		});

		pager.addEventListener("submit", function (event) {
			var pageInput = event.target.querySelector("input[name=page]");
			if (!pageInput) return;

			event.preventDefault();
			kkcat.loadPage(parseInt(pageInput.value, 10) || 1, true);
		});
	},

	/**
	 * Typing: hide non-matching cells right away, fetch the full result after a pause.
	 */
	onSearchInput: function () {
		kkcat.filterShown();

		clearTimeout(kkcat.debounceTimer);
		kkcat.debounceTimer = setTimeout(function () {
			kkcat.loadPage(kkcat._searchStartPage());
		}, kkcat.debounceMs);
	},

	/**
	 * A new search starts on page 1; clearing it returns to the page first served.
	 *
	 * @returns {number} One-based page.
	 */
	_searchStartPage: function () {
		var p = kkcat.pristine;
		var cleared = kkcat._searchState().q === "";

		return cleared && p && p.sort === kkcat._sort() ? p.page : 1;
	},

	/**
	 * Hide the shown cells that do not contain the typed text, until the server answers.
	 */
	filterShown: function () {
		var search = kkcat._searchState();
		var needle = search.cs ? search.q : search.q.toLowerCase();

		// the grid already shows exactly this search
		var settled = search.q === kkcat.shownQuery && search.cs === kkcat.shownCase;

		var threads = $q("#catalog .thread");
		for (var i = 0; i < threads.length; i++) {
			var text = search.cs ? threads[i].innerText : threads[i].innerText.toLowerCase();
			threads[i].style.display = settled || text.includes(needle) ? "" : "none";
		}
	},

	/**
	 * Show one page of the current search and sort, from cache or the fragment endpoint.
	 *
	 * @param {number} page One-based page.
	 * @param {boolean} scroll Scroll back to the catalog top afterwards.
	 */
	loadPage: function (page, scroll) {
		var search = kkcat._searchState();
		var sort = kkcat._sort();

		// back to the unsearched page as served
		var p = kkcat.pristine;
		if (p && search.q === "" && page === p.page && sort === p.sort) {
			kkcat._show({ html: p.cells, pager: p.pager }, search, page, scroll);
			return;
		}

		var url = kkcat._fragmentUrl(search, sort, page);
		if (!url) return;

		// already fetched
		if (kkcat.cache[url]) {
			kkcat._show(kkcat.cache[url], search, page, scroll);
			return;
		}

		kkcat._fetch(url, function (data) {
			kkcat._remember(url, data);
			kkcat._show(data, search, page, scroll);
		});
	},

	/**
	 * GET a fragment, dropping any older request still running.
	 *
	 * @param {string} url Fragment URL.
	 * @param {Function} done Called with the parsed response.
	 */
	_fetch: function (url, done) {
		if (kkcat.xhr) kkcat.xhr.abort();

		var table = $id("catalogTable");
		if (table) table.classList.add("loading");

		var xhr = new XMLHttpRequest();
		kkcat.xhr = xhr;
		xhr.open("GET", url, true);
		xhr.onreadystatechange = function () {
			if (xhr.readyState !== 4 || kkcat.xhr !== xhr) return;

			kkcat.xhr = null;
			if (table) table.classList.remove("loading");
			if (xhr.status !== 200) return;

			try {
				var data = JSON.parse(xhr.responseText);
			} catch (e) {
				return;
			}

			done(data);
		};
		xhr.send();
	},

	/**
	 * Keep a fetched fragment, forgetting the oldest past the limit.
	 *
	 * @param {string} url Fragment URL.
	 * @param {Object} data Response.
	 */
	_remember: function (url, data) {
		kkcat.cache[url] = data;
		kkcat.cacheKeys.push(url);

		if (kkcat.cacheKeys.length > kkcat.cacheLimit) {
			delete kkcat.cache[kkcat.cacheKeys.shift()];
		}
	},

	/**
	 * Put a fragment in the grid and pager, and the search in the address bar.
	 *
	 * @param {Object} data {html, pager}.
	 * @param {Object} search {q, cs} it was fetched for.
	 * @param {number} page One-based page.
	 * @param {boolean} scroll Scroll back to the catalog top.
	 */
	_show: function (data, search, page, scroll) {
		var row = kkcat._row();
		var pager = kkcat._pager();
		if (!row || !pager) return;

		row.innerHTML = data.html;
		pager.innerHTML = data.pager;

		kkcat.shownQuery = search.q;
		kkcat.shownCase = search.cs;

		// the box may have moved on while this was loading
		kkcat.filterShown();

		kkcat._updateAddress(search, page);

		if (scroll) kkcat.cat.scrollIntoView();
	},

	/**
	 * Mirror the search and page in the URL, so reload and back show the same.
	 *
	 * @param {Object} search {q, cs}.
	 * @param {number} page One-based page.
	 */
	_updateAddress: function (search, page) {
		var url = new URL(location.href);
		var params = url.searchParams;

		kkcat._setParam(params, "q", search.q);
		kkcat._setParam(params, "cs", search.q !== "" && search.cs ? "1" : "");
		kkcat._setParam(params, "page", page > 1 ? String(page) : "");

		history.replaceState(history.state, "", url.toString());
	},

	/**
	 * Set a query parameter, or drop it when empty.
	 *
	 * @param {URLSearchParams} params Parameters to change.
	 * @param {string} key Name.
	 * @param {string} value Value, "" to remove.
	 */
	_setParam: function (params, key, value) {
		if (value === "") {
			params.delete(key);
			return;
		}

		params.set(key, value);
	},

	/**
	 * The fragment endpoint URL for a search, sort and page.
	 *
	 * @returns {string|null} URL, or null when the page has no endpoint.
	 */
	_fragmentUrl: function (search, sort, page) {
		var meta = document.querySelector('meta[name="catalogFragmentUrl"]');
		if (!meta) return null;

		var url = new URL(meta.getAttribute("content"), location.href);
		var params = url.searchParams;

		params.set("sort_by", sort);
		params.set("page", String(page));
		kkcat._setParam(params, "q", search.q);
		kkcat._setParam(params, "cs", search.q !== "" && search.cs ? "1" : "");

		return url.toString();
	},

	/**
	 * The typed search, and whether case matters (the box is "Case insensitive").
	 *
	 * @returns {{q: string, cs: boolean}}
	 */
	_searchState: function () {
		var input = $id("sett_ss");
		var caseCheckbox = $id("sett_sscase");

		return {
			q: input ? input.value.trim().slice(0, 100) : "",
			cs: caseCheckbox ? !caseCheckbox.checked : false
		};
	},

	/** @returns {string} The chosen sort, 'bump' or 'time'. */
	_sort: function () {
		var sortSelect = $id("catalogSortSelect");
		return sortSelect ? sortSelect.value : "bump";
	},

	/** @returns {number} The page in the address bar. */
	_currentPageParam: function () {
		return parseInt(new URL(location.href).searchParams.get("page"), 10) || 1;
	},

	/** @returns {HTMLElement|null} The row holding the thread cells. */
	_row: function () {
		return document.querySelector("#catalogTable tbody tr");
	},

	/** @returns {HTMLElement|null} The pager box. */
	_pager: function () {
		return $id("catalogPager");
	},

	/**
	 * Clean up on module reset.
	 */
	reset: function () {
		// Nothing to remove since controls are server-rendered
	}
};

/* Register */
if (typeof KOKOJS !== "undefined") {
	kkjs.modules.push(kkcat);
} else {
	console.log("ERROR: KOKOJS not loaded!\nPlease load 'koko.js' before this script.");
}
