/* LOL HEYURI
 */

/* Storage that cannot throw.
 *
 * A browser told to block cookies/site data does not hand back an empty localStorage - it
 * throws SecurityError on the property itself, so the first unguarded read kills the script
 * that touched it where it stands. Nothing looks broken until something only JS can finish
 * stops halfway: a noko reply is inserted client-side rather than by a page load, so the
 * post is saved and the page never says so.
 *
 * If a store is unreachable (blocked, or Safari's private mode, which reads fine and throws
 * on write) it is shadowed with an in-memory one for the life of the page. Nothing persists,
 * which is what the visitor asked for, and every getItem/setItem in the codebase - modules
 * included - keeps working untouched.
 *
 * This runs before anything else in koko.js because koko.js is the first script on the page.
 */
(function () {
	function memoryStorage() {
		var data = Object.create(null);

		return {
			getItem: function (key) {
				key = String(key);
				return key in data ? data[key] : null;
			},
			setItem: function (key, value) { data[String(key)] = String(value); },
			removeItem: function (key) { delete data[String(key)]; },
			clear: function () { data = Object.create(null); },
			key: function (i) {
				var keys = Object.keys(data);
				return i < keys.length ? keys[i] : null;
			},
			get length() { return Object.keys(data).length; }
		};
	}

	// Reads and writes are probed together: a store that reads but cannot be written to is no
	// more usable than one that throws outright.
	function usable(name) {
		try {
			var store = window[name];
			store.setItem('__kkprobe', '1');
			store.removeItem('__kkprobe');
			return true;
		} catch (e) {
			return false;
		}
	}

	['localStorage', 'sessionStorage'].forEach(function (name) {
		if (usable(name)) return;

		try {
			Object.defineProperty(window, name, { value: memoryStorage(), configurable: true });
		} catch (e) {}
	});
})();

const KOKOJS = true;
const STATIC_URL = document.currentScript.src.split('?')[0].replace(/js\/[^/]+\.js$/, ''); // Get the script URL, and remove 'js/{filename}.js'

/* Cross-subdomain shared storage.
 *
 * localStorage is hard-scoped to its origin, so a value written on one board's
 * subdomain is invisible to another. kkStore mirrors a fixed allowlist of keys
 * through a hidden iframe hosted on STATIC_URL (static/html/storageHub.html):
 * because that iframe always runs on the single STATIC_URL origin, its storage
 * is shared by every board no matter which subdomain serves it.
 *
 * The local localStorage is kept as a synchronous mirror of the shared keys, so
 * existing `localStorage.getItem(...)` reads keep working unchanged — callers
 * only need to write through kkStore.set()/remove() instead of localStorage so
 * the change is forwarded to the hub (and from there to other tabs/subdomains).
 *
 * If the hub can't be reached (different parent domain, file not deployed,
 * blocked iframe), kkStore degrades to plain local-only localStorage, so the
 * common same-subdomain case keeps working with no regression.
 */
const kkStore = (function () {
	// Keys shared across subdomains are declared at runtime by whichever feature
	// owns them, via kkStore.registerShared([...]). koko.js stays agnostic about
	// which keys those are — modules opt their own keys in. Any key NOT registered
	// is written to the local subdomain's localStorage only (e.g. style/theme prefs).
	var registered = Object.create(null);
	function registeredKeys() { return Object.keys(registered); }

	var HUB_URL = STATIC_URL + 'html/storageHub.html?v=2';
	var hubOrigin;
	try { hubOrigin = new URL(HUB_URL, location.href).origin; } catch (e) { hubOrigin = null; }

	var hubWindow = null;
	var ready = false;       // hub answered (or we gave up) — mirror is usable
	var settled = false;     // ready callbacks have fired
	var readyCbs = [];
	var changeCbs = [];

	function isShared(key) { return !!registered[key]; }

	// Registration hook: a feature declares the localStorage keys it wants mirrored
	// across subdomains. Safe to call before or after the hub connects — keys
	// registered late are sent to the hub immediately and pull a fresh snapshot.
	function registerShared(keys) {
		if (typeof keys === 'string') keys = [keys];
		if (!Array.isArray(keys)) return [];
		var added = [];
		keys.forEach(function (k) {
			if (typeof k === 'string' && !registered[k]) { registered[k] = true; added.push(k); }
		});
		if (added.length && hubWindow) {
			// Hub already connected: register the new keys and get their values back.
			post({ __kkstore: 1, type: 'init', keys: added });
		}
		return added;
	}

	function lsGet(key) { try { return localStorage.getItem(key); } catch (e) { return null; } }
	function lsSet(key, val) { try { localStorage.setItem(key, val); } catch (e) {} }
	function lsRemove(key) { try { localStorage.removeItem(key); } catch (e) {} }

	// A hub value as a string, or null; any sibling subdomain can write the hub,
	// so non-string values are dropped instead of being coerced into the mirror.
	function hubString(val) { return typeof val === 'string' ? val : null; }

	/* Echo suppression.
	 *
	 * When STATIC_URL shares the board's origin, our own hub iframe sees a native
	 * `storage` event for every write WE make (same-origin sibling document) and relays
	 * it straight back to us as a `change`. Blindly re-applying that echo via lsSet
	 * re-fires the storage event; and when two different values are written to the same
	 * key in quick succession (e.g. a poll's saveWatchedThreads followed by a
	 * mark-as-read save), the two stale echoes arrive out of order and each "corrects"
	 * the value back to the other — ping-ponging A<->B forever. That pegs the main thread
	 * and flickers everything that re-renders on change (the watcher's unread title, etc).
	 *
	 * We remember each value we write and drop the matching echo when it returns. Entries
	 * self-expire so a cross-origin hub (which never echoes) can't leak them. */
	var selfWrites = [];        // { key, value (null = removal), expires }
	var SELF_WRITE_TTL = 4000;  // ample for a hub round-trip; short enough to self-heal

	/* Shared keys written locally this page-load before the hub snapshot merged in.
	 * Their local value is newer than the hub's copy, so the snapshot must NOT clobber
	 * them - we keep ours and push it up instead. Without this, a value written during
	 * startup - before the hub iframe has even connected, so its `set` postMessage is a
	 * no-op - is silently overwritten by the hub's stale snapshot moments later (e.g.
	 * auto-watching the thread you just made vanishes right after it's added). */
	var pendingLocalWrites = Object.create(null);

	function noteSelfWrite(key, value) {
		var now = Date.now();
		selfWrites = selfWrites.filter(function (w) { return w.expires > now; });
		selfWrites.push({ key: key, value: value, expires: now + SELF_WRITE_TTL });
	}

	/* Rapid-fire circuit breaker.
	 *
	 * Nothing in this protocol legitimately changes a key more than a few times a second.
	 * If a key starts changing at a sustained rapid rate — a relay loop between tabs/hubs,
	 * a stuck writer, an echo-suppression miss — the cascade of storage/message events can
	 * peg the CPU and allocate without bound (each application re-fires events elsewhere).
	 * Rather than trusting every other guard to be airtight, count changes per key and trip
	 * a cooldown when the rate is absurd: during the cooldown that key's changes are
	 * dropped. The mirror may briefly go stale; the next genuine change re-syncs it.
	 * Incoming (applied) and outgoing (broadcast) directions are counted separately so a
	 * flood arriving from outside can't silence this tab's own legitimate writes. */
	var FLOOD_WINDOW_MS = 2000;
	var FLOOD_LIMIT = 25;          // changes per key per window before tripping
	var FLOOD_COOLDOWN_MS = 10000;
	var floodCounts = Object.create(null);   // "dir:key" -> { count, windowStart, blockedUntil, warned }

	function floodGuard(dirKey) {
		var now = Date.now();
		var f = floodCounts[dirKey];
		if (!f) { f = floodCounts[dirKey] = { count: 0, windowStart: now, blockedUntil: 0, warned: false }; }
		if (now < f.blockedUntil) return true;
		if (now - f.windowStart > FLOOD_WINDOW_MS) { f.windowStart = now; f.count = 0; f.warned = false; }
		if (++f.count > FLOOD_LIMIT) {
			f.blockedUntil = now + FLOOD_COOLDOWN_MS;
			if (!f.warned) {
				f.warned = true;
				try { console.warn('kkStore: rapid-fire changes for "' + dirKey + '" — dropping for ' + (FLOOD_COOLDOWN_MS / 1000) + 's'); } catch (e) {}
			}
			return true;
		}
		return false;
	}

	function isOwnEcho(key, value) {
		var now = Date.now();
		for (var i = 0; i < selfWrites.length; i++) {
			var w = selfWrites[i];
			if (w.expires > now && w.key === key && w.value === value) {
				selfWrites.splice(i, 1); // consume; a later genuine change still applies
				return true;
			}
		}
		return false;
	}

	// Whether we wrote this key recently (an unexpired note exists), without consuming it.
	function hasPendingSelfWrite(key) {
		var now = Date.now();
		for (var i = 0; i < selfWrites.length; i++) {
			if (selfWrites[i].key === key && selfWrites[i].expires > now) return true;
		}
		return false;
	}

	/* Writer self-verification.
	 *
	 * When several tabs write the same key near-simultaneously (e.g. every tab's poll
	 * firing at once after the network comes back), message ordering between the direct
	 * hub echo and the storage-event relays is not guaranteed: the writer can end up with
	 * its mirror pinned on another tab's older value while every other tab converged on
	 * the hub's final one. A permanently diverged kktwch_lastPoll mirror then defeats the
	 * cross-tab poll lock — every tab polls and collides again on every cycle, forever.
	 *
	 * So after each write, ask the hub (debounced) what it actually holds and adopt that.
	 * The same verify is re-armed when a conflicting change lands while our own write is
	 * still pending, so late stale relays get repaired too. Bounded: one message per key
	 * per SYNC_DELAY window, and only ever in the wake of our own writes. */
	var SYNC_DELAY_MS = 400;
	var syncTimers = Object.create(null);

	function scheduleSync(key) {
		if (syncTimers[key]) clearTimeout(syncTimers[key]);
		syncTimers[key] = setTimeout(function () {
			delete syncTimers[key];
			post({ __kkstore: 1, type: 'sync', key: key });
		}, SYNC_DELAY_MS);
	}

	function settle() {
		if (settled) return;
		settled = true;
		ready = true;
		var cbs = readyCbs; readyCbs = [];
		cbs.forEach(function (cb) { try { cb(); } catch (e) {} });
	}

	function fireChange(key) {
		changeCbs.forEach(function (cb) { try { cb(key); } catch (e) {} });
	}

	function post(msg) {
		if (hubWindow && hubOrigin) {
			try { hubWindow.postMessage(msg, hubOrigin); } catch (e) {}
		}
	}

	// Same-origin cross-tab changes still arrive via the native storage event.
	window.addEventListener('storage', function (e) {
		if (e.key === null) return;
		if (!isShared(e.key)) return;
		if (floodGuard('in:' + e.key)) return;
		fireChange(e.key);
	});

	// Messages from the hub iframe.
	window.addEventListener('message', function (e) {
		if (!hubOrigin || e.origin !== hubOrigin) return;
		var d = e.data;
		if (!d || d.__kkstore !== 1) return;

		if (d.type === 'snapshot') {
			var data = d.data || {};
			var keys = registeredKeys();
			keys.forEach(function (k) {
				// A value we wrote locally before this snapshot arrived is newer than the
				// hub's copy: keep ours and push it up, rather than letting the stale
				// snapshot overwrite it.
				if (pendingLocalWrites[k]) {
					var mine = lsGet(k);
					if (mine !== null) post({ __kkstore: 1, type: 'set', key: k, value: mine });
					else post({ __kkstore: 1, type: 'remove', key: k });
					return;
				}
				if (Object.prototype.hasOwnProperty.call(data, k) && hubString(data[k]) !== null) {
					// Adopt the hub's value into the local mirror.
					lsSet(k, data[k]);
				} else {
					// Hub doesn't have it yet: migrate any pre-existing local value up
					// so data created before the hub existed isn't lost on first run.
					var local = lsGet(k);
					if (local !== null) post({ __kkstore: 1, type: 'set', key: k, value: local });
				}
			});
			settle();
			keys.forEach(fireChange);
		} else if (d.type === 'change' && isShared(d.key)) {
			// A removal is null; any other non-string value is malformed and ignored
			var isRemoval = d.value === null || d.value === undefined;
			if (!isRemoval && hubString(d.value) === null) return;
			var incoming = isRemoval ? null : d.value;
			// Recognize (and consume) the echo of our own write. The hub confirms every
			// accepted write back to its writer, so this echo marks where our write landed
			// in the hub's ordered change stream.
			var ownEcho = isOwnEcho(d.key, incoming);
			// A change matching what the mirror already holds carries no information —
			// applying it again can only re-fire events, never tell anyone anything new.
			// The common own-echo case (nothing raced us) ends here.
			if (incoming === lsGet(d.key)) return;
			// From here the value differs from the mirror. If it's our own echo, racing
			// writes from other tabs were applied over our value between the write and its
			// confirmation — adopt it back. For everything else, the circuit breaker is the
			// last line of defense: a key changing at an absurd sustained rate is a loop,
			// whatever its cause.
			if (!ownEcho && floodGuard('in:' + d.key)) return;
			if (incoming === null) lsRemove(d.key);
			else lsSet(d.key, incoming);
			fireChange(d.key);
			// A conflicting change landed while our own write is still pending: message
			// ordering between the echo and relays is not guaranteed, so re-verify against
			// the hub once things settle rather than trusting whichever arrived last.
			if (!ownEcho && hasPendingSelfWrite(d.key)) scheduleSync(d.key);
		}
	});

	function init() {
		if (!hubOrigin) { settle(); return; }
		try {
			var iframe = document.createElement('iframe');
			iframe.setAttribute('aria-hidden', 'true');
			iframe.setAttribute('tabindex', '-1');
			iframe.title = 'storage';
			iframe.style.cssText = 'position:absolute;width:0;height:0;border:0;visibility:hidden;';
			iframe.addEventListener('load', function () {
				hubWindow = iframe.contentWindow;
				post({ __kkstore: 1, type: 'init', keys: registeredKeys() });
			});
			iframe.addEventListener('error', settle);
			iframe.src = HUB_URL;
			(document.body || document.documentElement).appendChild(iframe);
			// Fall back to local-only if the hub never answers.
			setTimeout(function () { if (!settled) settle(); }, 4000);
		} catch (e) {
			settle();
		}
	}

	if (document.readyState === 'loading') {
		window.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}

	return {
		// Declare keys to mirror across subdomains (the registration hook).
		registerShared: registerShared,
		isReady: function () { return ready; },
		// Run cb once the hub snapshot has been applied (or we've given up).
		onReady: function (cb) { if (settled) cb(); else readyCbs.push(cb); },
		// Subscribe to shared-key changes from other tabs/subdomains.
		onChange: function (cb) { changeCbs.push(cb); },
		get: function (key) { return lsGet(key); },
		set: function (key, value) {
			value = String(value);
			lsSet(key, value);
			if (isShared(key)) {
				noteSelfWrite(key, value);
				// Written before the hub snapshot merged: mark it so the snapshot keeps
				// our newer value (the post below is a no-op until the hub connects, so
				// the snapshot handler is what actually carries this write up).
				if (!settled) pendingLocalWrites[key] = true;
				// A runaway writer keeps its local value but stops broadcasting, so one
				// misbehaving tab can't flood every other tab with change events.
				if (floodGuard('out:' + key)) return;
				post({ __kkstore: 1, type: 'set', key: key, value: value });
				scheduleSync(key);
			}
		},
		remove: function (key) {
			lsRemove(key);
			if (isShared(key)) {
				noteSelfWrite(key, null);
				if (!settled) pendingLocalWrites[key] = true;
				if (floodGuard('out:' + key)) return;
				post({ __kkstore: 1, type: 'remove', key: key });
				scheduleSync(key);
			}
		}
	};
})();

/* Shared document.title controller.
 *
 * Several features want to prefix the page title with a "(N) " counter (the
 * thread watcher's unread count, the thread updater's new-post count, ...). If
 * each writes document.title directly they overwrite each other's prefix and it
 * flickers on/off. Instead every source registers its count here under a unique
 * id; this composes a single title from the clean base captured at load. */
const kkTitle = {
	// Clean base title, with any pre-existing "(N) " prefix stripped defensively
	// (e.g. a bfcache restore that kept a counted title).
	base: (document.title || '').replace(/^\(\d+\)\s+/, ''),
	_counts: {},
	// Register/replace a source's count and re-render. count <= 0 clears it.
	set: function (id, count) {
		count = parseInt(count, 10) || 0;
		if (count > 0) this._counts[id] = count;
		else delete this._counts[id];
		this.render();
	},
	render: function () {
		var total = 0;
		for (var k in this._counts) total += this._counts[k];
		var next = total > 0 ? '(' + total + ') ' + this.base : this.base;
		// Skip redundant writes. Re-assigning the same document.title is a <title>
		// mutation that other tabs/observers can react to; guarding it means a stable
		// count never produces a visible flicker even when render() is called in a burst.
		if (next === document.title) return;
		document.title = next;
	}
};

/* - */
if (typeof(FONTSIZE) === "undefined") { var FONTSIZE = 12; }

const $doc = document;
const $win = window;

const $id = id => $doc.getElementById(id);
const $class = c => $doc.getElementsByClassName(c);
const $tag = tag => $doc.getElementsByTagName(tag);
const $q = q => $doc.querySelectorAll(q);

const $del = del => del.remove();

const $mkcheck = b => (b?' checked="checked"':'');
const $bool = str => str=="true";
const $int = str => parseInt(str);
const $float = str => parseFloat(str);

const $p_class = function (el, c) {
	var p = el.parentNode;
	while (p = p.parentNode){
		if (p==document.body) break;
		if (!p.classList.length) continue;
		if (p.classList.contains(c)) return p;
	}
	return false;
}

window.settingsHooks = window.settingsHooks || [];

/* Window Manager */
const kkwm = {
	windows: Array(),
	w_index: 1,
	w_spawnoffx: 0,
	w_spawnoffy: 0,
	w_spawnoffbouncex: false,
	w_spawnoffbouncey: false,
	_focused: true,
	startup: function () {
		$doc.addEventListener("mouseup", kkwm._evdrag_end);
		$doc.addEventListener("mousemove", kkwm._evmove);
		$doc.addEventListener("mousedown", function (e) {
			if (!e.target.closest(".window")) {
				var wintop = $id("wintop");
				if (wintop) wintop.id = "";
			}
		});
		window.addEventListener("resize", function () {
			kkwm.windows.forEach(function (win) { win.fit(); });
		});
		//kkwm.demo();
	},
	reset: function () {
		kkwm.drag_end();
		$doc.removeEventListener("mouseup", kkwm._evdrag_end);
		$doc.removeEventListener("mousemove", kkwm._evmove);
	},
	/* Function */
	get_win_by_name: function (name) {
		for (var i=0; i<kkwm.windows.length; i++) {
			if (kkwm.windows[i].name == name)
				return kkwm.windows[i];
		}
		return null;
	},
	top: function (name) {
		var win = $kkwm_name(name);
		if (!win) return;

		var wintop = $id("wintop");
		if (wintop) wintop.id = "";

		win.div.id = "wintop";
		win.div.style.zIndex = 100 + kkwm.w_index++;
	},
	demo_index: 1,
	demo: function () {
		if (localStorage.getItem('wm_nodemo')) return;
		var demowin = new kkwmWindow("KKJS Window Manager Demo", {x: 20, y: 20, w: 400, h: 200});
		demowin.div.insertAdjacentHTML("beforeend", `
Demonstrating the new KKJS Window Manager!<br>
Feature list:
<ul>
	<li>Window snapping (can be adjusted in the settings)</li>
	<li>Window clamping</li>
	<li>Window dragging</li>
	<li>Minimize windows</li>
	<li>Pretty CSS animations</li>
</ul>
<button onclick="new kkwmWindow('Test Window '+(kkwm.demo_index++));">Create new window</button>
<button onclick="localStorage.setItem('wm_nodemo', true);$kkwm_name('KKJS Window Manager Demo').remove();">Stop showing this</button>
`);
	},
	/* Dragging */
	wm_drag: null,
	dx: 0, dy: 0,
	drag_start: function (name, cx, cy) {
 		event.preventDefault();
		kkwm.wm_drag = $kkwm_name(name);
		if (!kkwm.wm_drag) return;
		offs = kkwm.wm_drag.div.getBoundingClientRect();
		kkwm.dx = cx - offs.left;
		kkwm.dy = cy - offs.top;
		$doc.body.style.cursor = "move";
	},
	drag_end: function () {
		if (!kkwm.wm_drag) return;
		let xPct = kkwm.wm_drag.rect.x / window.innerWidth;
		let yPct = kkwm.wm_drag.rect.y / window.innerHeight;
		localStorage.setItem("kkwm_pos_" + kkwm.wm_drag.name, JSON.stringify({
			xPct: xPct,
			yPct: yPct
		}));
		kkwm.wm_drag = null;
		kkwm.dx = 0; kkwm.dy = 0;
		$doc.body.style.cursor = "";
	},
	drag_move: function (x, y) {
		if (!kkwm.wm_drag) return;
		x-= kkwm.dx; y-= kkwm.dy;
		kkwm.wm_drag.move(x, y);
	},
	/* Event */
	_evdrag_end: function (event) {
		kkwm.drag_end();
	},
	_evmove: function (event) {
		kkwm.drag_move(event.clientX, event.clientY);
	},
};
const $kkwm_name = name => kkwm.get_win_by_name(name);

class kkwmWindow {
	constructor (name='', rect={w: 300, h: 400}) {
		var exist = $kkwm_name(name);
		if (exist) {
			exist.flash();
			kkwm.top(name);
			delete this;
			return;
		}

		this.name = name;
		this.minimized = false;
		this.div = $doc.createElement("div");
		this.div.classList.add("window");
		this.rect = rect;
		var d = $doc.documentElement;
		// this.div.style.width = rect.w+"px"; // commented out to fix windows not fitting to contents on resize
		// this.div.style.height = rect.h+"px";
		var fontpointfive = FONTSIZE*3.5;
		var storedPos = null;
		try { storedPos = JSON.parse(localStorage.getItem("kkwm_pos_" + name)); } catch (e) {}
		if (storedPos && typeof storedPos.xPct === 'number' && typeof storedPos.yPct === 'number') {
			rect.x = storedPos.xPct * d.clientWidth;
			rect.y = storedPos.yPct * d.clientHeight;
		}
		// an axis with no position of its own is centred on the window's real size by fit(), which
		// only exists once the caller has filled it, and stays centred until the window is moved
		var autoX = !rect.x, autoY = !rect.y;
		// the cascade only steps aside from windows that are still open
		if (!kkwm.windows.length) {
			kkwm.w_spawnoffx = kkwm.w_spawnoffy = 0;
			kkwm.w_spawnoffbouncex = kkwm.w_spawnoffbouncey = false;
		}
		this.spawnOffX = 0;
		this.spawnOffY = 0;
		if (autoX) {
			this.spawnOffX = kkwm.w_spawnoffx;
			rect.x = Math.floor(d.clientWidth/2-rect.w/2)+kkwm.w_spawnoffx;
			if (rect.x+rect.w+fontpointfive>d.clientWidth) kkwm.w_spawnoffbouncex = true;
			else if (rect.x<fontpointfive) kkwm.w_spawnoffbouncex = false;
			if (kkwm.w_spawnoffbouncex) kkwm.w_spawnoffx-= 40;
			else kkwm.w_spawnoffx+= 40;
		}
		if (autoY) {
			this.spawnOffY = kkwm.w_spawnoffy;
			rect.y = Math.floor(d.clientHeight/2-rect.h/2)+kkwm.w_spawnoffy;
			if (rect.y+rect.h+fontpointfive>d.clientHeight) kkwm.w_spawnoffbouncey = true;
			else if (rect.y<fontpointfive) kkwm.w_spawnoffbouncey = false;
			if (kkwm.w_spawnoffbouncey) kkwm.w_spawnoffy-= 40;
			else kkwm.w_spawnoffy+= 40;
		}
		this.move(rect.x, rect.y);
		this.autoX = autoX;
		this.autoY = autoY;
		this.div.onmousedown = function () { kkwm.top(name); };
		this.div.innerHTML = '<div class="winbar" data-name="'+name+'" onmousedown="if (!(event.target.closest(\'.winctrl\'))) kkwm.drag_start(\''+name+'\',event.clientX,event.clientY);">'+
		'<div class="winname">'+name+'</div><div class="winctrl">'+
			'<button onclick="$kkwm_name(\''+name+'\').minimize();" class="winmin" title="Minimize/maximize"><img alt="-" width="16" height="16" src="'+STATIC_URL+'image/btn-min.svg"></button>'+
			'<button onclick="$kkwm_name(\''+name+'\').remove();" class="winclose" title="Close"><img alt="X" width="16" height="16" src="'+STATIC_URL+'image/btn-close.svg"></button>'+
		'</div></div>';
		$doc.body.appendChild(this.div);
		kkwm.windows.push(this);
		kkwm.top(name);

		// content usually arrives after construction, often from a request, so refit on every change
		if (typeof ResizeObserver === 'function') {
			var _this = this;
			this._observer = new ResizeObserver(function () { _this.fit(); });
			this._observer.observe(this.div);
		}
	}
	/**
	 * Keep the window whole and on screen. Its width is measured at left: 0, since a window placed
	 * near the right edge would otherwise wrap its content into whatever room is left there.
	 */
	fit() {
		if (!this.div || !this.div.isConnected || this.minimized) return;

		var d = $doc.documentElement;
		var style = this.div.style;
		var left = style.left;
		style.left = "0px";
		var w = this.div.offsetWidth, h = this.div.offsetHeight;
		style.left = left;

		var x = this.autoX ? Math.floor((d.clientWidth - w) / 2) + this.spawnOffX : this.rect.x;
		var y = this.autoY ? Math.floor((d.clientHeight - h) / 2) + this.spawnOffY : this.rect.y;
		x = Math.max(0, Math.min(x, d.clientWidth - w));
		y = Math.max(0, Math.min(y, d.clientHeight - h));

		this.rect.x = Math.floor(x);
		this.rect.y = Math.floor(y);
		style.left = (this.rect.x/d.clientWidth*100)+"%";
		style.top = (this.rect.y/d.clientHeight*100)+"%";
	}
	minimize() {
		this.minimized = !this.minimized;
		if (typeof(this.onminimize)=='function') this.onminimize(this.minimized);
		var winmin = this.div.getElementsByClassName("winmin")[0];
		if (this.minimized) {
			this.div.classList.add("minimized");
		} else {
			this.div.classList.remove("minimized");
		}
	}
	remove() {
		// kkwm.windows.pop(this);
		for (var i=0; i<kkwm.windows.length; i++) {
			if (kkwm.windows[i].name == this.name) {
				kkwm.windows.splice(i, 1);
				break;
			}
		}
		if (this._observer) this._observer.disconnect();
		this.div.classList.add("wclosing");
		var that = this;
		setTimeout( function () {
			if (typeof(that.onclose)=='function') that.onclose();
			$del(that.div);
		}, 99);
	}
	move(x, y) {
		// a window that was moved keeps its place instead of following its size
		this.autoX = false;
		this.autoY = false;
		var offs = this.div.getBoundingClientRect();
		// clamp to other windows
		var wm_innerclamp = localStorage.getItem("wm_innerclamp"); if (!wm_innerclamp) wm_innerclamp=10;
		var wm_outerclamp = localStorage.getItem("wm_outerclamp"); if (!wm_outerclamp) wm_outerclamp=20;
		for (var i=0; i<kkwm.windows.length; i++) {
			var win = kkwm.windows[i];
			if (win==this) continue;
			var winoffs = win.div.getBoundingClientRect();
			// inside (left,top)
			if (!Math.round((win.rect.x-x)/wm_innerclamp))
				x = win.rect.x;
			if (!Math.round((win.rect.y-y)/wm_innerclamp))
				y = win.rect.y;
			// inside (right,bottom)
			if (!Math.round(((win.rect.x+winoffs.width)-(x+offs.width))/wm_innerclamp))
				x = win.rect.x+winoffs.width-offs.width;
			if (!Math.round(((win.rect.y+winoffs.height)-(y+offs.height))/wm_innerclamp))
				y = win.rect.y+winoffs.height-offs.height;
			// outside (left,top)
			if (!Math.round((win.rect.x-(x+offs.width))/wm_outerclamp))
				x = win.rect.x-offs.width;
			if (!Math.round((win.rect.y-(y+offs.height))/wm_outerclamp))
				y = win.rect.y-offs.height;
			// outside (right,bottom)
			if (!Math.round(((win.rect.x+winoffs.width)-x)/wm_outerclamp))
				x = win.rect.x+winoffs.width;
			if (!Math.round(((win.rect.y+winoffs.height)-y)/wm_outerclamp))
				y = win.rect.y+winoffs.height;
		}
		// clamp to screen boundries
		var d = $doc.documentElement;
		if (x+offs.width>d.clientWidth) x = d.clientWidth-offs.width;
		if (y+offs.height>d.clientHeight) y = d.clientHeight-offs.height;
		if (x<0) x = 0;
		if (y<0) y = 0;
		this.rect.x = Math.floor(x);
		this.rect.y = Math.floor(y);
		var style = this.div.style;
		style.left = (this.rect.x/d.clientWidth*100)+"%";
		style.top = (this.rect.y/d.clientHeight*100)+"%";
	}
	flash(time=2) {
		var _this = this;
		for (var i=0; i<time; i++) {
			setTimeout(function () { _this.div.style.filter = "invert(1)"; }, i*100);
			setTimeout(function () { _this.div.style.filter = "invert(0)"; }, i*100+50);
		}
	}
};

/* Koko JS */
const _kkDefaults = (!Array.isArray(window.KOKO_DEFAULT_SETTINGS) && window.KOKO_DEFAULT_SETTINGS) || {};
const _kkSetting = function (key) {
	var stored = localStorage.getItem(key);
	if (stored !== null) return stored === "true";
	return !!_kkDefaults[key];
};

/*
 * kkSetting — registry for the General tab of the Settings window.
 *
 * Register a setting under a named section header. kkSetting.order decides where it
 * renders: sections and items most noticeable first, inner arrays are soft groups
 * (checkboxes for one feature kept together). A key missing from the table renders
 * at the end of the section it was registered under.
 *
 *   kkSetting.add({ key: "centerthreads", label: "Center threads",
 *                   bodyClass: "centerthreads" }, "Interface");
 *
 * def fields:
 *   key       storage key (required)
 *   label     visible label text (required)
 *   type      "checkbox" (default) | "number"
 *   bodyClass body class toggled to match the value (checkbox only)
 *   onChange  callback(value) run after the value is stored
 *   id        optional id set on the input element
 *   checked   optional fn() -> bool overriding the read of the current value
 *             (use when state lives somewhere other than localStorage, e.g. a cookie)
 *   store     optional fn(key, value) overriding how the value is persisted
 *             (default: localStorage.setItem; thread watcher uses kkStore.set)
 *   min/max/step  bounds for "number" inputs
 */
const kkSetting = {
	get: _kkSetting,
	_sections: [],
	_sectionMap: {},
	add: function (def, header) {
		header = header || "General";
		var section = this._sectionMap[header];
		if (!section) {
			section = { header: header, items: [] };
			this._sectionMap[header] = section;
			this._sections.push(section);
		}
		section.items.push(def);
		return this;
	},
	_apply: function (def, value) {
		if (def.bodyClass) document.body.classList.toggle(def.bodyClass, value);
		if (typeof def.onChange == "function") def.onChange(value);
	},
	/*
	 * Re-assert every bodyClass from its stored value. The inline script at the top of
	 * the body (generateEarlySettingsScript) has already done this before the first
	 * paint; this catches values that only arrived afterwards, e.g. through kkStore's
	 * cross-subdomain mirror.
	 */
	applyBodyClasses: function () {
		for (var i=0; i<this._sections.length; i++) {
			var items = this._sections[i].items;
			for (var j=0; j<items.length; j++) {
				var def = items[j];
				if (def.bodyClass) document.body.classList.toggle(def.bodyClass, _kkSetting(def.key));
			}
		}
	},
	_store: function (def, value) {
		if (typeof def.store == "function") def.store(def.key, value);
		else localStorage.setItem(def.key, value);
	},
	_buildItem: function (def) {
		var self = this;
		var label = document.createElement("label");
		var input = document.createElement("input");
		if (def.id) input.id = def.id;
		if (def.type == "number") {
			input.type = "number";
			var stored = localStorage.getItem(def.key);
			if (stored !== null) input.value = stored;
			else if (typeof _kkDefaults[def.key] != "undefined") input.value = _kkDefaults[def.key];
			if (typeof def.min != "undefined") input.min = def.min;
			if (typeof def.max != "undefined") input.max = def.max;
			if (typeof def.step != "undefined") input.step = def.step;
			input.addEventListener("change", function () {
				self._store(def, this.value);
				if (typeof def.onChange == "function") def.onChange(this.value);
			});
			label.appendChild(document.createTextNode(def.label + " "));
			label.appendChild(input);
		} else {
			input.type = "checkbox";
			input.checked = (typeof def.checked == "function") ? def.checked() : _kkSetting(def.key);
			input.addEventListener("change", function () {
				self._store(def, this.checked);
				self._apply(def, this.checked);
			});
			label.appendChild(input);
			label.appendChild(document.createTextNode(def.label));
		}
		return label;
	},
	/** Display order: [section, [key | [key, ...] soft group, ...]], most impactful first. */
	order: [
		["Navigation", [["sidenav"], ["neomenu", "persistnav"], "persistpager"]],
		["Media", [["imgexpand", "imghover"], "galmode"]],
		["Quotes & Replies", [["quotetooltip", "quoteinline"], "addbacklinks", "markopqu"]],
		["Posting", [["useqr", "alwaysqr"], "tripkeys"]],
		["Browsing", ["update", "segregatorContent"]],
		["Interface", ["centerthreads", "enablesoudane"]],
		["Thread Watcher", [
			["threadWatcherAutoWatch", "threadWatcherAutoWatchOwnThreads"],
			["threadWatcherNotifs", "threadWatcherQuotePush", "threadWatcherNewThreads", "threadWatcherSound"]
		]],
		["Moderation", [["staffNav", "staffAlerts"], "reportNotifs", "showuserip"]]
	],
	/** Registered settings laid out by kkSetting.order: [{header, groups: [[def, ...], ...]}]. */
	_layout: function () {
		var byKey = {}, placed = {}, layout = [], at = {};
		for (var i=0; i<this._sections.length; i++) {
			var items = this._sections[i].items;
			for (var j=0; j<items.length; j++) byKey[items[j].key] = items[j];
		}
		var section = function (header) {
			if (!at[header]) { at[header] = { header: header, groups: [] }; layout.push(at[header]); }
			return at[header];
		};
		for (var i=0; i<this.order.length; i++) {
			var sec = section(this.order[i][0]);
			var entries = this.order[i][1];
			for (var j=0; j<entries.length; j++) {
				var keys = Array.isArray(entries[j]) ? entries[j] : [entries[j]], group = [];
				for (var k=0; k<keys.length; k++) {
					if (byKey[keys[k]]) { group.push(byKey[keys[k]]); placed[keys[k]] = true; }
				}
				if (group.length) sec.groups.push(group);
			}
		}
		for (var i=0; i<this._sections.length; i++) {
			var items = this._sections[i].items;
			for (var j=0; j<items.length; j++) {
				if (!placed[items[j].key]) section(this._sections[i].header).groups.push([items[j]]);
			}
		}
		return layout.filter(function (s) { return s.groups.length; });
	},
	render: function (container) {
		var layout = this._layout();
		for (var i=0; i<layout.length; i++) {
			var secEl = document.createElement("div");
			secEl.className = "settsection";
			var head = document.createElement("h4");
			head.className = "settsectionheader";
			head.textContent = layout[i].header;
			secEl.appendChild(head);
			for (var j=0; j<layout[i].groups.length; j++) {
				var group = layout[i].groups[j];
				var groupEl = document.createElement("div");
				groupEl.className = "settgroup";
				for (var k=0; k<group.length; k++) groupEl.appendChild(this._buildItem(group[k]));
				secEl.appendChild(groupEl);
			}
			container.appendChild(secEl);
		}
	}
};

// General-tab settings, grouped into sections.
kkSetting.add({ key: "neomenu", label: "Use neomenu", bodyClass: "neomenuEnabled",
	onChange: function (v) { kkjs.toggleNeomenu(v); } }, "Navigation");
kkSetting.add({ key: "persistnav", label: "Persistent navigation", bodyClass: "persistnav" }, "Navigation");
kkSetting.add({ key: "persistpager", label: "Persistent pager", bodyClass: "persistpager" }, "Navigation");
kkSetting.add({ key: "centerthreads", label: "Center threads", bodyClass: "centerthreads" }, "Interface");
kkSetting.add({ key: "tripkeys", label: "Futallaby style tripkeys" }, "Posting");

const kkjs = {
	modules: Array(),
	posts: null,
	startup: function () {
		kkjs.posts = $class("post");
		// Load stored name, email, and password
    kkjs.l();

		// Initialize email behavior and file upload reset
    kkjs.ee();

		// Layout settings (centerthreads, persistpager, persistnav, neomenu) are already
		// on the body from the inline script; this only re-asserts them.
		kkSetting.applyBodyClasses();

		if (_kkSetting("tripkeys")) {
			kkjs.applyTripKeys();
		}

		kkjs.modules.forEach(function (mod, index) {
			try {
				// If startup fails, log the error, and remove module at current index
				if (!mod.startup()) {
					console.error(`Fatal error in module startup "${mod.name}"`);

					// remove the module from the array using splice
					kkjs.modules.splice(index, 1);
				}
			} catch (error) {
				console.error(`Fatal error in module "${mod.name}"`, error);

				// remove the module from the array using splice
				kkjs.modules.splice(index, 1);
			}
		});
		
		kkjs.setInitialMenuState();

		kkwm.startup();
		kkjs.sett_init();

		// Initialize tooltips if necessary
		 //kkjs.wztt();

		// Make selected pager page visible on load
		var _selPage = $id("pagerSelectedPage");
		if (_selPage) {
			var _cont = $id("pagerPagesContainer");
			if (_cont) {
				var selRect = _selPage.getBoundingClientRect();
				var contRect = _cont.getBoundingClientRect();
				var selTop = selRect.top - contRect.top + _cont.scrollTop;
				var selCenter = selTop + (selRect.height / 2);
				var targetScrollTop = selCenter - (_cont.clientHeight / 2);
				if (targetScrollTop < 0) targetScrollTop = 0;
				var maxScrollTop = _cont.scrollHeight - _cont.clientHeight;
				if (targetScrollTop > maxScrollTop) targetScrollTop = maxScrollTop;
				_cont.scrollTop = targetScrollTop;
			}
		}

	},
	reset: function () {
		kkjs.modules.forEach( function(mod) {
			mod.reset();
		} );
		$del($id("formfuncs"));
		kkjs.wztt($doc.body, true);
		kkjs.make_quote_index();
	},
	/* Function */
	get_cookie: function (key) {
		var m=$doc.cookie.match("(^|;\\s+)"+key+"=(.*?)(;|$)");
		if (m&&m.length>2) return unescape(m[2]);
		else return '';
	},
	set_cookie: function (key, value, time=0) {
		var expires = "";
		if(time) {
			var date = new Date();
			date.setTime(date.getTime() + time);
			var expires="; expires="+date.toGMTString();
		}
		$doc.cookie = key+"="+value+expires+"; path=/";
	},
	l: function () {
		var P=kkjs.get_cookie("pwdc"), N=kkjs.get_cookie("namec"), E=kkjs.get_cookie("emailc"), i;
		for (i=0; i<$doc.forms.length; i++) {
			var form = $doc.forms[i];
			if (typeof(form.pwd)!='undefined') { form.pwd.value=P; }
			if (typeof(form.name)!='undefined') { form.name.value=decodeURIComponent(escape(N)); }
			if (typeof(form.email)!='undefined') { form.email.value=E; }
		}
	},
	com_insert: function (str, opts) {
		var com = $id("com"), qrcom =  $id("qrcom");
		var qrOpen = typeof kkqr !== 'undefined' && kkqr && kkqr.win;
		var noScroll = opts && opts.noScroll;
		if (!com) return false;
		if (qrOpen && qrcom) com = qrcom;

		// Check if kkgal exists and has the necessary properties
		if (typeof kkgal !== 'undefined' && kkgal.gframe) {
			kkgal.contract();
		}

		com.value+= str;
		if (!qrOpen && !noScroll) // Don't scroll to the main form when QR is open
			com.scrollIntoView({behavior:"smooth",block:"center"});
		com.focus({ preventScroll: qrOpen || noScroll });

		var event = $doc.createEvent("HTMLEvents");
		event.initEvent("input", true, true);
		com.dispatchEvent(event);
		return true;
	},

	//futallaby tripkeys
	applyTripKeys: function() {
		let trips = document.getElementsByClassName("postertrip");
		for(let i=0;i<trips.length;i++){
			trips[i].innerHTML=trips[i].innerHTML.replace(RegExp("^"+"★"),"!!");
			trips[i].innerHTML=trips[i].innerHTML.replace(RegExp("^"+"◆"),"!");
		}
	},

	// email
	ee: function () {
		var email = $id("email");
		if (!email) return;

		// Checkboxes are now rendered server-side in NOKO_SAGE_DUMP.tpl
		// Sync checked state from current email value
		if (email.value.includes("sage") && $id('sage')) {
			$id('sage').checked = true;
		}

		if (email.value.includes("noko") && $id('noko')) {
			$id('noko').checked = true;
		}

		if (email.value.includes("dump") && $id('dump')) {
			$id('dump').checked = true;
		}

		// Add input listener to the email field
		email.addEventListener("input", kkjs.ee3);
	},
	
	ee2: function (value, mode) {
		// When a checkbox is toggled, add/remove the corresponding value ('sage', 'noko', 'dump') to/from the email field
		if (mode) {
			email.value += value;
			// Uncheck the other checkbox if 'noko' or 'dump' is checked
			if (value === "noko") {
				$id("dump").checked = false;
				email.value = email.value.replace("dump", ""); // Remove 'dump' from email field
			} else if (value === "dump") {
				$id("noko").checked = false;
				email.value = email.value.replace("noko", ""); // Remove 'noko' from email field
			}
		} else {
			email.value = email.value.replace(value, "");
		}
		$id(value).checked = mode;
	},
	
	ee3: function (event) {
	
		$id("dump").checked = this.value.match("dump");
		$id("noko").checked = this.value.match("noko");
		if ($id("dump").checked) {
			$id("noko").checked = false;
		}		
		$id("sage").checked = this.value.match("sage");
	},
	
	// form switch: 0 = top (#postarea), 1 = bottom (#postarea2), remembered under "formbottom"
	form_index: 0,
	form_home: null,
	/*
	 * Called inline just above the form. When the form is going to the bottom, hide it
	 * before it is parsed so the page never paints it at the top and shifts.
	 */
	form_position_early: function () {
		var v = null;
		try { v = localStorage.getItem("formbottom"); } catch (e) {}
		if (v === "true") document.body.classList.add("formAtBottom");
	},
	/* Called inline right after #postarea2: moves the form there if that is the stored position. */
	form_position_apply: function () {
		if (document.body.classList.contains("formAtBottom")) kkjs.form_place(1, false);
		document.body.classList.remove("formAtBottom");
	},
	form_place: function (index, scroll) {
		const pform = document.getElementById("postform");
		const bottom = document.getElementById("postarea2");
		if (!pform || !bottom || index === kkjs.form_index) return false;

		if (index) {
			kkjs.form_home = { parent: pform.parentNode, next: pform.nextSibling };
			bottom.appendChild(pform);
		} else {
			kkjs.form_home.parent.insertBefore(pform, kkjs.form_home.next);
		}
		kkjs.form_index = index;

		if (scroll) pform.scrollIntoView({ behavior: "smooth", block: "center" });
		return true;
	},
	form_switch: function () {
		if (!kkjs.form_place(kkjs.form_index ? 0 : 1, true)) return;
		try { localStorage.setItem("formbottom", kkjs.form_index ? "true" : "false"); } catch (e) {}
	},

	
	// wz_tooltip
	wztt: function (el=$doc.body, reset=false) {
		var tips = el.querySelectorAll("[title],[data-tip]");
		if (reset) {
			for (var i=0;i<tips.length;i++){
				var t = tips[i].getAttribute("data-tip");
				if (!t) continue;
				tips[i].removeEventListener("mouseover", kkjs.wztt_evmover);
				tips[i].removeEventListener("mouseout", kkjs.wztt_evout);
				tips[i].title = t;
			}
		} else {
			if (!$id("wz_tooltip")) return;
			for (var i=0;i<tips.length;i++){
				if (!tips[i].title) continue;
				if (tips[i].parentNode==$doc.head) continue;
				tips[i].setAttribute("data-tip", tips[i].title);
				tips[i].title = "";
				tips[i].addEventListener("mouseover", kkjs.wztt_evmover);
				tips[i].addEventListener("mouseout", kkjs.wztt_evmout);
			}
		}
	},
	wztt_evmover: function (event) { Tip(this.getAttribute("data-tip")); },
	wztt_evmout: function (event) { UnTip(); },
	// Settings
	sett_init: function () {
		// Settings link is now rendered server-side in TOPLINKS.tpl
	},
	sett_open: function (el) {
		var win;
		if (win = $kkwm_name("Settings")) {
			win.remove();
			return;
		}
		var offs = el.getBoundingClientRect();
		var d = $doc.documentElement;
		win = new kkwmWindow("Settings", {
			x: offs.right - 125,
			y: offs.bottom + 10,
			w: 300,
			h: 400,
		});
		win.div.innerHTML+= '<div id="settcontents"><div id="settabs"><a href="javascript:kkjs.sett_tab(\'general\');" id="settab_general">General</a></div>'+
			'<hr class="hrThin">'+
			'<div id="settarea"></div></div>';
		for (var i=0; i<kkjs.modules.length; i++) {
			var mod = kkjs.modules[i];
			if (typeof(mod.sett_tab)=='function')
				mod.sett_tab("settabs");
		}
		kkjs.sett_tab("general");
	},
	sett_tab: function (tab) {
		var tabar = $id("settabs");
		for (var i=0; i<tabar.childNodes.length; i++) {
			var _ta = tabar.childNodes[i];
			if (_ta.nodeName!="A") continue;
			// Remove the 'settab_selected' class from all tabs
			_ta.classList.remove('settab_selected');
	
			// Add the 'settab_selected' class to the selected tab
			if (_ta.id == "settab_" + tab) {
				_ta.classList.add('settab_selected');
			}
		}

		var div = $id("settarea");
		div.innerHTML = '';
		div.classList.toggle("settarea_general", tab == "general");

		if (tab == "general") {
			kkSetting.render(div);
		}
		// loop through modules and add their settings
		for (var i=0; i<kkjs.modules.length; i++) {
			var mod = kkjs.modules[i];
			if (typeof(mod.sett)=="function")
				mod.sett(tab, div);
		}

		// loop through hooks and call them
		for (var i=0; i<window.settingsHooks.length; i++) {
			window.settingsHooks[i](tab, div);
		}
	}
};

const kkjs_copycode = {
	name: "copycode",
	startup: function () {
		const copyToClipboard = (text, button) => {
			navigator.clipboard.writeText(text).then(() => {
				button.textContent = 'Copied!';
				setTimeout(() => {
					button.textContent = '';
					button.appendChild(getSVGIcon());
				}, 2000);
			}, (err) => {
				console.error('Failed to copy code: ', err);
			});
		};

		const getSVGIcon = () => {
			const svgIcon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
			svgIcon.setAttribute('width', '24');
			svgIcon.setAttribute('height', '24');
			svgIcon.setAttribute('fill', 'none');
			svgIcon.setAttribute('viewBox', '0 0 24 24');
			const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
			path.setAttribute('fill', 'currentColor');
			path.setAttribute('fill-rule', 'evenodd');
			path.setAttribute('d', 'M7 5a3 3 0 0 1 3-3h9a3 3 0 0 1 3 3v9a3 3 0 0 1-3 3h-2v2a3 3 0 0 1-3 3H5a3 3 0 0 1-3-3v-9a3 3 0 0 1 3-3h2zm2 2h5a3 3 0 0 1 3 3v5h2a1 1 0 0 0 1-1V5a1 1 0 0 0-1-1h-9a1 1 0 0 0-1 1zM5 9a1 1 0 0 0-1 1v9a1 1 0 0 0 1 1h9a1 1 0 0 0 1-1v-9a1 1 0 0 0-1-1z');
			path.setAttribute('clip-rule', 'evenodd');
			svgIcon.appendChild(path);
			return svgIcon;
		};

		const addButton = (elem) => {
			if (elem.querySelector('.copyButton')) return;

			const button = document.createElement('button');
			button.type = 'button';
			button.className = 'copyButton';
			button.title = 'Copy text';
			button.appendChild(getSVGIcon());

			button.addEventListener('click', (e) => {
				e.stopPropagation();
				const codeElem = elem.querySelector('code');
				const text = codeElem ? codeElem.innerText : elem.innerText;
				copyToClipboard(text, button);
			});

			elem.style.position = 'relative';
			elem.appendChild(button);
		};

		const processCodeBlocks = () => {
			const codeBlocks = document.querySelectorAll('pre.code');
			codeBlocks.forEach(addButton);
		};

		const observer = new MutationObserver((mutations) => {
			mutations.forEach((mutation) => {
				mutation.addedNodes.forEach((node) => {
					if (node.nodeType === 1) {
						if (node.matches('pre.code')) {
							addButton(node);
						} else {
							node.querySelectorAll('pre.code').forEach(addButton);
						}
					}
				});
			});
		});

		processCodeBlocks();
		observer.observe(document.body, { childList: true, subtree: true });

		return true;
	},
	reset: function () {
		// No-op
	}
};

kkjs.modules.push(kkjs_copycode);


window.addEventListener("DOMContentLoaded", kkjs.startup);

// Function to set initial menu state based on localStorage or server defaults
kkjs.setInitialMenuState = function() {
  // Check if 'neomenu' exists in localStorage or server defaults
  let hasExplicitSetting = localStorage.getItem("neomenu") !== null || _kkDefaults.hasOwnProperty("neomenu");

  // Only proceed if 'neomenu' is explicitly set
  if (hasExplicitSetting) {
    let neoMenuEnabled = _kkSetting("neomenu");
    
    // Ensure the classic and neo menus exist before toggling
    const classicMenu = document.querySelector('.classicmenu');
    const neoMenu = document.querySelector('.neomenu');
    
    if (classicMenu && neoMenu) {
      // Toggle visibility based on 'neomenu' setting
      classicMenu.hidden = neoMenuEnabled;
			neoMenu.hidden = !neoMenuEnabled;
			classicMenu.classList.toggle('hidden', neoMenuEnabled);
			neoMenu.classList.toggle('hidden', !neoMenuEnabled);
    } else {
      console.warn('Menu elements not found. Skipping menu state initialization.');
    }
	}
};

// Function to toggle the Neo menu on demand
kkjs.toggleNeomenu = function(enabled) {
  // Update the 'neomenu' setting in localStorage
  localStorage.setItem('neomenu', enabled);
  // Re-run to update menu display based on new setting
  kkjs.setInitialMenuState();
};


