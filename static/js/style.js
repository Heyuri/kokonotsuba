/* LOL HEYURI */

/** kokoimg and kokotxt have different styles, so each set keeps its own keys in the storage hub. */
var KKSTYLE_SET = (function() {
	var l = document.querySelector('link.linkstyle[data-style-set]');
	return l ? l.getAttribute('data-style-set') : 'kokoimg';
})();
var KKSTYLE_KEY = 'stylestyle_' + KKSTYLE_SET;
var KKUSERCSS_KEY = 'usercss_' + KKSTYLE_SET;

/** Migrate the old per-subdomain keys into the local mirror; the hub snapshot adopts or uploads them. */
(function() {
	try {
		if (localStorage.getItem(KKSTYLE_KEY) === null) {
			var old = localStorage.getItem('stylestyle');
			if (old && document.querySelector('link.linkstyle[title="' + CSS.escape(old) + '"]')) {
				localStorage.setItem(KKSTYLE_KEY, old);
				localStorage.removeItem('stylestyle');
			}
		}
		if (localStorage.getItem(KKUSERCSS_KEY) === null) {
			var oldCss = localStorage.getItem('usercss');
			if (oldCss) localStorage.setItem(KKUSERCSS_KEY, oldCss);
		}
	} catch (e) {}
})();
kkStore.registerShared([KKSTYLE_KEY, KKUSERCSS_KEY]);

/** The pick is also a parent-domain cookie, readable on every subdomain before first paint. */
var KKSTYLE_COOKIE = 'kkstyle_' + KKSTYLE_SET;
function kkStyleCookieGet() {
	var m = document.cookie.match(new RegExp('(?:^|; )' + KKSTYLE_COOKIE + '=([^;]*)'));
	if (!m) return null;
	try { return decodeURIComponent(m[1]); } catch (e) { return null; }
}
function kkStyleCookieSet(title) {
	var host = location.hostname;
	var parts = host.split('.');
	var domain = (parts.length > 2 && !/^[\d.]+$/.test(host)) ? '; domain=.' + parts.slice(1).join('.') : '';
	document.cookie = KKSTYLE_COOKIE + '=' + encodeURIComponent(title) + '; path=/; max-age=31536000; SameSite=Lax'
		+ domain + (location.protocol === 'https:' ? '; Secure' : '');
}
/** Remember a pick everywhere: hub (and its local mirror) plus the cookie. */
function kkStyleSave(title) {
	if (kkStore.get(KKSTYLE_KEY) !== title) kkStore.set(KKSTYLE_KEY, title);
	if (kkStyleCookieGet() !== title) kkStyleCookieSet(title);
}

/** Remove the load-time copy of the saved style once a different one is active. */
function kkDropBootStyle(title) {
	var boot = document.getElementById("kkstyleboot");
	if (boot && boot.getAttribute("data-title") !== title) boot.remove();
}

/** Whether this set has a style titled `title`. */
function kkStyleExists(title) {
	var link = document.getElementsByClassName("linkstyle");
	for (var i = 0; i < link.length; i++) {
		if (link[i].title === title) return true;
	}
	return false;
}

/** Enable the link titled `title`; false when this set has no such style. */
function kkApplyStyle(title) {
	var link = document.getElementsByClassName("linkstyle");
	if (!kkStyleExists(title)) return false;
	kkDropBootStyle(title);
	for (var i = 0; i < link.length; i++) {
		link[i].disabled = link[i].title !== title;
	}
	return true;
}

/** Whether user CSS is safe to inject: a sibling subdomain can plant it through the hub,
 * so anything that can load remote resources or read input values is refused. */
function kkUserCssSafe(css) {
	// @import and url() fetch remote resources, [value selectors leak typed input
	return !/@import|url\(|\[value/i.test(css);
}

/** The stored user CSS, or '' when it fails kkUserCssSafe. */
function kkStoredUserCss() {
	// Missing or refused CSS both inject nothing
	var css = kkStore.get(KKUSERCSS_KEY) || '';
	return kkUserCssSafe(css) ? css : '';
}

// Immediately apply the selected style
(function() {
	// Every pick writes the cookie, so it is the newest copy; push it to the hub if the mirror lags
	var savedStyle = kkStyleCookieGet() || kkStore.get(KKSTYLE_KEY);
	if (!savedStyle || !kkApplyStyle(savedStyle)) return;
	kkStyleSave(savedStyle);
	// A sheet enabled from script does not block rendering; a written one does, so no unstyled paint
	var link = document.getElementsByClassName("linkstyle");
	for (var i = 0; i < link.length; i++) {
		if (link[i].title !== savedStyle || link[i].rel.indexOf("alt") === -1) continue;
		var esc = function(v) { return v.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;'); };
		document.write('<link id="kkstyleboot" rel="stylesheet" href="' + esc(link[i].href) + '" data-title="' + esc(savedStyle) + '">');
		break;
	}
})();

document.write('<style id="usercss"></style>');
document.getElementById("usercss").textContent = kkStoredUserCss();

/* Module */
const kkstyle = {
	name: "KK Styles Switcher",
	startup: function() {
		kkstyle.stylessel = document.getElementById("styleSwitcherSelect");
		if (!kkstyle.stylessel) return false;

		// Options are pre-populated by inline script in FOOTER.tpl
		// Just populate if empty (fallback)
		if (!kkstyle.stylessel.options.length) {
			var link = document.getElementsByClassName("linkstyle");

			var opt = document.createElement("option");
			opt.value = opt.innerText = "Random";
			kkstyle.stylessel.appendChild(opt);

			for (var i = 0; i < link.length; i++) {
				opt = document.createElement("option");
				opt.value = opt.innerText = link[i].title;
				kkstyle.stylessel.appendChild(opt);
			}
		}

		kkstyle.stylessel.onchange = function(event) {
			kkstyle.set_stylesheet(this.value);
		};

		// Set the initial stylesheet
		kkstyle.set_stylesheet(kkStyleCookieGet() || kkStore.get(KKSTYLE_KEY), false);

		// Picks made on other subdomains arrive through the hub
		kkStore.onReady(kkstyle.sync_from_store);
		kkStore.onChange(function(key) {
			if (key === KKSTYLE_KEY || key === KKUSERCSS_KEY) kkstyle.sync_from_store();
		});
		return true;
	},
	/** Re-apply the stored style and user CSS without writing them back. */
	sync_from_store: function() {
		var saved = kkStore.get(KKSTYLE_KEY);
		if (saved && saved !== kkstyle.get_active_stylesheet() && kkStyleExists(saved)) {
			// through set_stylesheet so the old style stays on until the new one loads
			kkstyle.set_stylesheet(saved, false);
		} else if (saved && kkStyleExists(saved) && kkStyleCookieGet() !== saved) {
			kkStyleCookieSet(saved);
		}
		var css = kkStoredUserCss();
		var el = document.getElementById("usercss");
		if (el && el.textContent !== css) el.textContent = css;
		var textarea = document.getElementById("settusercss");
		if (textarea && document.activeElement !== textarea) textarea.value = css;
	},
	reset: function() {
		if (kkstyle.stylessel) kkstyle.stylessel.innerHTML = '';
	},
	sett_tab: function(id) {
		var tabElement = document.getElementById(id);
		if (tabElement) {
			tabElement.innerHTML += ' | <a href="javascript:kkjs.sett_tab(\'style\');" id="settab_style">Style</a>';
		}
	},
	sett: function(tab, div) {
		if (tab != "style") return;
	
		var latestUserCSS = kkStore.get(KKUSERCSS_KEY) || '';
	
		// Create and insert textarea
		div.innerHTML += '<textarea id="settusercss" class="inputtext" oninput="kkstyle.update_usercss(this.value);" placeholder="Enter your own CSS here"></textarea>';
		
		var textarea = document.getElementById("settusercss");
		if (textarea) {
			textarea.value = latestUserCSS;
		}
	
		// Clone and insert style selector
		var stylesel = kkstyle.stylessel.cloneNode(true);
		stylesel.onchange = function(event) {
			kkstyle.set_stylesheet(this.value, false);
		};
		stylesel.value = kkstyle.get_active_stylesheet();
		kkstyle.track_select(stylesel);
		div.appendChild(stylesel);
	},
	update_usercss: function(value) {
		var usercssElement = document.getElementById("usercss");
		if (usercssElement) {
			// Refused CSS is still saved so the textarea keeps it, but not injected
			usercssElement.textContent = kkUserCssSafe(value) ? value : '';
			// Save once typing pauses, so keystrokes never trip kkStore's flood guard
			kkstyle._usercssPending = value;
			clearTimeout(kkstyle._usercssTimer);
			kkstyle._usercssTimer = setTimeout(kkstyle.flush_usercss, 500);
		}
	},
	flush_usercss: function() {
		clearTimeout(kkstyle._usercssTimer);
		if (kkstyle._usercssPending === null) return;
		kkStore.set(KKUSERCSS_KEY, kkstyle._usercssPending);
		kkstyle._usercssPending = null;
	},
	_usercssPending: null,
	_usercssTimer: null,
	set_stylesheet: function(styletitle, _scroll = true, _save = true) {
		// no title only syncs the picker to the style that is on
		if (!styletitle) {
			kkstyle.show_active(_scroll);
			return;
		}

		// the links the pick names, one at random for "Random"
		var targets = kkstyle.find_style_links(styletitle);
		if (targets.length === 0) {
			console.error("ERROR: Invalid style.");
			kkstyle.set_preferred_stylesheet();
			return;
		}

		// the old style stays on until the new one has loaded, so the page never paints unstyled
		var request = ++kkstyle._switchRequest;
		kkWhenStylesLoaded(targets, function() {
			// a newer pick made while this one loaded wins
			if (request !== kkstyle._switchRequest) return;

			// only the picked style stays on
			kkstyle.enable_only(targets);

			// the boot copy of a different style goes
			var active = kkstyle.get_active_stylesheet();
			kkDropBootStyle(active);

			// a fallback must not replace a pick this board just does not have
			if (_save) kkStyleSave(active);

			kkstyle.show_active(_scroll);
		});
	},
	_switchRequest: 0,
	/** The style links titled `styletitle`, or one random link for "Random". */
	find_style_links: function(styletitle) {
		var link = Array.prototype.slice.call(document.getElementsByClassName("linkstyle"));

		// a random pick is any one link
		if (styletitle === "Random") {
			return link.length ? [link[Math.floor(Math.random() * link.length)]] : [];
		}

		return link.filter(function(l) { return l.title == styletitle; });
	},
	/** Turn on the given links and every other style link off. */
	enable_only: function(targets) {
		var link = document.getElementsByClassName("linkstyle");
		for (var i = 0; i < link.length; i++) {
			// the picked links on, through the flag an alternate needs
			if (targets.indexOf(link[i]) === -1) {
				link[i].disabled = true;
			} else if (link[i].disabled) {
				kkEnableStyleLink(link[i]);
			}
		}
	},
	/** Show the active style in the footer picker and every tracked one. */
	show_active: function(_scroll) {
		var active = kkstyle.get_active_stylesheet();

		// pickers no longer on the page are dropped
		kkstyle._selects = kkstyle._selects.filter(function(sel) { return sel.isConnected; });

		kkstyle.stylessel.value = active;
		kkstyle._selects.forEach(function(sel) { sel.value = active; });
		if (_scroll) kkstyle.stylessel.scrollIntoView({ behavior: "smooth", block: "center" });
	},
	_selects: [],
	/** Keep another style picker in step with the active style once each switch lands. */
	track_select: function(sel) {
		if (kkstyle._selects.indexOf(sel) === -1) kkstyle._selects.push(sel);
	},
	get_active_stylesheet: function() {
		var link = document.getElementsByClassName("linkstyle");
		for (var i = 0; i < link.length; i++) {
			if (!link[i].disabled) return link[i].title;
		}
		return "";
	},
	get_preferred_stylesheet: function() {
		var link = document.getElementsByClassName("linkstyle");
		for (var i = 0; i < link.length; i++) {
			if (link[i].rel.indexOf("alt") == -1) {
				return link[i].title;
			}
		}
		return "";
	},
	set_preferred_stylesheet: function() {
		kkstyle.set_stylesheet(kkstyle.get_preferred_stylesheet(), false, false);
	},
};

/**
 * Load and parse every inactive style up front as a sheet that never applies (media "not all"),
 * so switching to one is served from the browser's cache instead of the network.
 */
function kkWarmStyles() {
	var link = document.getElementsByClassName("linkstyle");
	var boot = document.getElementById("kkstyleboot");
	var seen = {};

	// the boot sheet and the default one are already loaded, unless script turned the default off
	if (boot) seen[boot.href] = true;
	for (var i = 0; i < link.length; i++) {
		if (!kkStyleIsInactive(link[i])) seen[link[i].href] = true;
	}

	// one warm copy per inactive file
	for (var i = 0; i < link.length; i++) {
		if (seen[link[i].href]) continue;
		seen[link[i].href] = true;

		var warm = document.createElement('link');
		warm.rel = 'stylesheet';
		warm.media = 'not all';
		warm.className = 'kkstylewarm';
		warm.href = link[i].href;
		document.head.appendChild(warm);
	}
}

/**
 * Switch a style link on. An alternate sheet only draws once its disabled flag is cleared, so it
 * is set first: assigning false to a link that never had it does nothing.
 */
function kkEnableStyleLink(l) {
	l.disabled = true;
	l.disabled = false;
}

/** Whether a style link is not drawing at load: switched off from script, or an alternate. */
function kkStyleIsInactive(l) {
	return l.disabled || l.rel.indexOf("alternate") !== -1;
}

/**
 * Turn the links on next to the current style and call `done` once each has loaded; a link the
 * browser had already loaded counts at once. A stalled file swaps after 3 seconds anyway.
 */
function kkWhenStylesLoaded(targets, done) {
	var pending = 0;
	var finished = false;

	// runs `done` once, whichever comes first
	var finish = function() {
		if (finished) return;
		finished = true;
		done();
	};

	// each sheet that still has to load is waited on
	targets.forEach(function(l) {
		var loaded = !!l.sheet;
		kkEnableStyleLink(l);
		if (loaded || l.sheet) return;

		pending++;
		var settle = function() { if (--pending === 0) finish(); };
		l.addEventListener('load', settle, { once: true });
		l.addEventListener('error', settle, { once: true });
	});

	if (pending === 0) {
		finish();
		return;
	}
	setTimeout(finish, 3000);
}

// the other styles warm up once the page itself has what it needs
if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', kkWarmStyles);
} else {
	kkWarmStyles();
}

// Leaving the page mid-pause still saves the last edit
window.addEventListener('pagehide', function() { kkstyle.flush_usercss(); });

/* Register */
if (typeof(KOKOJS) != "undefined") {
	kkjs.modules.push(kkstyle);
} else {
	console.error("ERROR: KOKOJS not loaded!\nPlease load 'koko.js' before this script.");
}
