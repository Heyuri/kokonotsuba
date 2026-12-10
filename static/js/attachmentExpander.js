/* 
 * LOL HEYURI
 */

(function() {
	'use strict';

	window.attachmentExpander = window.attachmentExpander || {};
	var attachmentExpander = window.attachmentExpander;

	// Lock Ruffle down before ruffle.js runs
	attachmentExpander.ruffleSafeOptions = {
		allowScriptAccess: false,
		allowNetworking: "internal",
		openUrlMode: "deny",
	};
	window.RufflePlayer = window.RufflePlayer || {};
	window.RufflePlayer.config = Object.assign({}, window.RufflePlayer.config,
		attachmentExpander.ruffleSafeOptions, { polyfills: false });

	attachmentExpander.imageExtensions = Array("png","jpg","jpeg","gif","giff","bmp","jfif", 'webp');
	attachmentExpander.videoExtensions = Array("webm","mp4");
	attachmentExpander.audioExtensions = Array("mp3","ogg","wav", "flac", "m4a");
	attachmentExpander.flashExtensions = Array("swf");
	attachmentExpander.archiveExtensions = Array("zip","rar","7z","tar","gz","bz2","xz");

	// some koko js settings
	// Register settings under the Media section
	kkSetting.add({ key: "imgexpand", label: "Inline image expansion", onChange: function () {
		attachmentExpander.resetAttachmentExpansion();
		attachmentExpander.startUpimageExpanding();
	} }, "Media");
	kkSetting.add({ key: "imghover", label: "Image hover", onChange: function () {
		var h = document.getElementById("hoverimg");
		if (h) h.src = "";
	} }, "Media");

	// ruffle is only shipped in the page on flash boards - everywhere else it's
	// pulled in the first time someone actually expands a .swf, since it drags a
	// multi-megabyte wasm blob along with it
	attachmentExpander._rufflePromise = null;

	// full-bleed "Loading Ruffle..." cover for a flash host, matching the overlay
	// the standalone flash window uses. Returns the element with setStatus()/done()
	// bolted on
	/**
	 * Three-character dot frame: "   ", ".  ", ".. ", "...", " ..", "  ." for frames 0-5.
	 */
	attachmentExpander.loadingDots = function (frame) {
		// filling: dots grow from the left
		if (frame <= 3) return ".".repeat(frame) + " ".repeat(3 - frame);

		// clearing: dots drop off from the left
		return " ".repeat(frame - 3) + ".".repeat(6 - frame);
	};

	attachmentExpander.createRuffleOverlay = function (label) {
		var overlay = document.createElement("div"),
			dots    = 0,
			timer   = null;

		overlay.className             = "ruffleLoadingOverlay";
		overlay.style.position        = "absolute";
		overlay.style.inset           = "0";
		overlay.style.display         = "flex";
		overlay.style.alignItems      = "center";
		overlay.style.justifyContent  = "center";
		overlay.style.background      = "#fff";
		overlay.style.color           = "#000";
		overlay.style.fontFamily      = "monospace";
		overlay.style.fontSize        = "12px";
		overlay.style.zIndex          = "10";
		overlay.style.pointerEvents   = "none";
		// keep the dot padding spaces so the text doesn't shift as they change
		overlay.style.whiteSpace      = "pre";

		overlay.setStatus = function (msg, animate) {
			if (timer) clearInterval(timer);
			timer = null;

			if (animate === false) {
				overlay.textContent = msg;
				return;
			}

			// trailing dots so a slow fetch doesn't look like a frozen board
			dots = 0;
			overlay.textContent = msg + "   ";
			timer = setInterval(function () {
				// six frames: dots fill left to right, then clear left to right
				dots = (dots + 1) % 6;
				overlay.textContent = msg + attachmentExpander.loadingDots(dots);
			}, 400);
		};

		overlay.done = function () {
			if (timer) clearInterval(timer);
			timer = null;
			overlay.remove();
		};

		overlay.setStatus(label);

		return overlay;
	};

	attachmentExpander.loadRuffle = function () {
		// the config stub above also sets RufflePlayer, so check for the real API
		if (window.RufflePlayer && window.RufflePlayer.newest) return Promise.resolve(window.RufflePlayer);
		if (attachmentExpander._rufflePromise) return attachmentExpander._rufflePromise;

		attachmentExpander._rufflePromise = new Promise(function (resolve, reject) {
			var src    = STATIC_URL + "js/ruffle/ruffle.js",
				script = document.querySelector('script[src="' + src + '"]');

			// reuse the page's own tag if it's there but hasn't run yet
			if (!script) {
				script = document.createElement("script");
				script.src = src;
				document.head.appendChild(script);
			}

			script.addEventListener("load", function () {
				if (window.RufflePlayer) resolve(window.RufflePlayer);
				else reject(new Error("Ruffle did not initialise"));
			});
			script.addEventListener("error", function () {
				attachmentExpander._rufflePromise = null;
				reject(new Error("Could not load Ruffle"));
			});
		});

		return attachmentExpander._rufflePromise;
	};

	attachmentExpander.startUpimageExpanding = function () {

		// fetch all post images
		let postAttachmentAnchors = document.getElementsByClassName("attachmentAnchor");
		
		// loop through anchors so we can add listeners for all of them
		Array.from(postAttachmentAnchors).forEach(anchor => {
			// Remove existing listeners to prevent duplicates
			if (anchor._expandHandler) anchor.removeEventListener("click", anchor._expandHandler);
			if (anchor._hoverOnHandler) anchor.removeEventListener("mouseover", anchor._hoverOnHandler);
			if (anchor._hoverOffHandler) anchor.removeEventListener("mouseout", anchor._hoverOffHandler);

			// Store the click handler so it can be removed later
			anchor._expandHandler = function(event) {
				// Call the expander logic for this anchor
				attachmentExpander.expandAttachment(anchor, event);
			};

			// Store the mouseover handler
			anchor._hoverOnHandler = function() {
				// Show hover preview for this anchor
				attachmentExpander.hoverMouseOn(anchor);
			};

			// Store the mouseout handler
			anchor._hoverOffHandler = function() {
				// Hide hover preview
				attachmentExpander.hoverMouseOut();
			};

			// Add listeners
			anchor.addEventListener("click", anchor._expandHandler);
			anchor.addEventListener("mouseover", anchor._hoverOnHandler);
			anchor.addEventListener("mouseout", anchor._hoverOffHandler);
		});

		// append image hover element — but only once. startUpimageExpanding() is re-run on
		// every auto-update that brings new posts (via initNewPosts) and on every settings
		// toggle; appending unconditionally leaked one detached-but-attached <img> per call,
		// growing the DOM without bound on a long-lived thread tab.
		if (!document.getElementById("hoverimg")) {
			document.body.insertAdjacentHTML("beforeend",
				'<img id="hoverimg" src="" alt="Full Image" '
				+ 'onerror="this.style.display=\'\';" '
				+ 'onload="this.style.display=\'inline-block\';" border="1">'
			);
		}
	};

	attachmentExpander.expandAttachmentError = function(anchor) {
		// create error container
		let errorElement = document.createElement("span");
		errorElement.className = "attachmentError";
		errorElement.title = "There was an error while expanding this attachment!";
		errorElement.classList.add('error');
		errorElement.textContent = "Error loading attachment ";

		attachmentExpander.addCloseButton(errorElement, errorElement, anchor);

		// insert it where the expanded element would go
		anchor.insertAdjacentElement("afterend", errorElement);
	};

	attachmentExpander.addCloseButton = function(appendElement, targetElement, anchor) {
		let closeButton = document.createElement("a");
		closeButton.href = "#";
		closeButton.textContent = "Close";
		closeButton.className = "attachmentCloseButton";

		// now append it
		appendElement.appendChild(document.createTextNode("["));
		appendElement.appendChild(closeButton);
		appendElement.appendChild(document.createTextNode("]"));

		// make the close button contract like normal
		closeButton.addEventListener("click", function(event) {
			event.preventDefault();
			targetElement.remove();
			anchor.style.display = ""; // show the thumbnail again
		});
	};

	attachmentExpander.hoverMouseOn = function (anchor) {
		// exit if hover previews are disabled in user settings
		if (!_kkSetting("imghover")) return;

		// fetch the hover image
		let hoverImage = document.getElementById("hoverimg");

		// set preview image source to the hovered link's URL
		// this triggers the image's onload handler to display it
		hoverImage.src = anchor.href;
	};

	attachmentExpander.hoverMouseOut = function () {
		// get the shared hover preview image
		let hoverImage = document.getElementById("hoverimg");

		// hide the preview image
		hoverImage.style.display = "";

		// clear the image source to stop displaying the preview
		hoverImage.src = "";
	};

	attachmentExpander.resetAttachmentExpansion = function () {
		// get all attachment anchors
		let postAttachmentAnchors = document.getElementsByClassName("attachmentAnchor");

		Array.from(postAttachmentAnchors).forEach(anchor => {
			// get post element so we can get the post uid
			let post = anchor.closest('.post[id^="p"]');
			if (post) {
				// get index data-* attribute
				let index = anchor.dataset.attachmentIndex;
				
				// then contract the attachment
				attachmentExpander.contractAttachment(post, index);
			}

			// remove listener attributes
			anchor.removeEventListener("click", anchor._expandHandler);
			anchor.removeEventListener("mouseover", anchor._hoverOnHandler);
			anchor.removeEventListener("mouseout", anchor._hoverOffHandler);
		});

		// get hover img element
		let hoverImage = document.getElementById("hoverimg");

		// delete it
		hoverImage.remove();
	};

	attachmentExpander.expandAttachment = function (anchor, event) {
		let post = anchor.closest('.post[id^="p"]');

		if (!post) return;
		let no = post.id.substr(1);
		if (!_kkSetting("imgexpand")) return;

		if (_kkSetting("galmode")) {
			kkgal.expand(no);
			event.preventDefault();
			return;
		}

		let index = anchor.dataset.attachmentIndex;

		if (attachmentExpander.handleExpansion(post, no, anchor, index)) {
			event.preventDefault();
		}
	};

	attachmentExpander.handleExpansion = function (post, no, anchor, index) {
		// no anchor - return
		if (!anchor) return;

		// get extension from the href link
		let extension = anchor.dataset.extension;

		// hide anchor
		anchor.style.display = "none";

		// scroll the post into view
		if (post.getBoundingClientRect().top < 0) post.scrollIntoView();

		// add expanded image html
		if (attachmentExpander.imageExtensions.includes(extension)) {
			return attachmentExpander.createExpandable(anchor, post, index, true, function() {
				var img = document.createElement("img");
				img.className = "expandimg";
				img.src = anchor.href;
				img.alt = "Full image";
				img.title = "Click to contract";
				return img;
			});
		}
		else if (attachmentExpander.videoExtensions.includes(extension)) {
			return attachmentExpander.createExpandable(anchor, post, index, false, function() {
				var video = document.createElement("video");
				video.className = "expandimg";
				video.controls = true;
				video.loop = true;
				video.autoplay = true;
				video.src = anchor.href;
				return video;
			});
		}
		else if(attachmentExpander.audioExtensions.includes(extension)) {
			return attachmentExpander.createExpandable(anchor, post, index, false, function() {
				var audio = document.createElement("audio");
				audio.className = "expandAudio";
				audio.controls = true;
				audio.autoplay = true;
				audio.src = anchor.href;
				return audio;
			});
		}
 		else if (attachmentExpander.flashExtensions.includes(extension)) {
			return attachmentExpander.handleFlashExpansion(anchor, no, index);
		}
		else if (attachmentExpander.archiveExtensions.includes(extension)) {
			// for archives, just show the archive image thumb again
			anchor.style.display = "";
			return true;
		}

		return false;
	};

	attachmentExpander.handleFlashExpansion = function (anchor, no, index) {
		// pull native dims from the existing filesize text (leave it visible)
		var fsNode = anchor.parentNode.querySelector(".filesize");
		if (!fsNode) return false;
			var re     = /(\d+)\s*x\s*(\d+)/ig,
				m      = null, tmp;

		// grab the *last* NxM in the text so filenames like " 0x40 Hues of Halloween.swf" don't confuse us
		while ((tmp = re.exec(fsNode.textContent)) !== null) m = tmp;
		var	realW  = m ? parseInt(m[1],10) : 550,
			realH  = m ? parseInt(m[2],10) : 400;
		
		// cap at 95%
		var vw    = document.documentElement.clientWidth,
			vh    = document.documentElement.clientHeight,
			maxW  = vw * 0.95,
			maxH  = vh * 0.95,
			ratio = realW / realH,
			dispW = Math.min(realW, maxW),
			dispH = dispW / ratio;

		if (dispH > maxH) {
			dispH = maxH;
			dispW = dispH * ratio;
		}

		// build container
		var hdr       = 20,
			container = document.createElement("div"),
			header    = document.createElement("div");

		// add close button
		attachmentExpander.addCloseButton(header, container, anchor);

		container.className      = "expand swf-expand";
		container.setAttribute('data-attachment-index', index);
		container.style.width    = dispW + "px";
		container.style.height   = (dispH + hdr) + "px";
		container.style.resize   = "both";
		container.style.overflow = "hidden";
		// ensure children absolute‐fill works
		container.style.position = "relative";

		// close header
		header.className    = "swf-expand-header";
		header.style.height = hdr + "px";
		container.appendChild(header);

		// insert & hide original link
		anchor.insertAdjacentElement("afterend", container);

		// build a host that fills the container and holds either native Flash or Ruffle
		// using CSS absolute fill ensures resizing always works
		var host      = document.createElement("div"),
			useNative = !!(navigator.mimeTypes['application/x-shockwave-flash'] ||
						   navigator.plugins['Shockwave Flash']);

		host.className      = "ruffleContainer";
		host.style.position = "absolute";
		host.style.top      = hdr + "px";
		host.style.left     = "0";
		host.style.right    = "0";
		host.style.bottom   = "0";
	
		container.appendChild(host);

		if (useNative) {
			// native Flash via <object>, fill host
			var obj = document.createElement("object");
			obj.data   = anchor.href;
			obj.type   = "application/x-shockwave-flash";
			obj.style.width  = "100%";
			obj.style.height = "100%";
			// same restrictions for a real Flash plugin (e.g. Pale Moon / Basilisk)
			[["allowScriptAccess", "never"], ["allowNetworking", "internal"]].forEach(function (p) {
				var param = document.createElement("param");
				param.name  = p[0];
				param.value = p[1];
				obj.appendChild(param);
			});
			host.appendChild(obj);
		} else {
			// ruffle emulator, fetched on demand - cover the host with a progress overlay until it's up
			var overlay = attachmentExpander.createRuffleOverlay("Loading Ruffle");
			host.appendChild(overlay);

			attachmentExpander.loadRuffle().then(async function (RufflePlayer) {
				// stream the swf ourselves so the overlay can count the bytes
				var resp = await fetch(anchor.href);
				if (!resp.ok) throw new Error("HTTP " + resp.status);

				// no Content-Length (e.g. compressed) means only a KB count can be shown
				var total  = +resp.headers.get("Content-Length") || 0,
					reader = resp.body.getReader(),
					chunks = [],
					loaded = 0;

				// read chunk by chunk, updating the overlay after each one
				while (true) {
					var chunk = await reader.read();
					if (chunk.done) break;
					chunks.push(chunk.value);
					loaded += chunk.value.byteLength;
					overlay.setStatus(total
						? "Loading " + Math.min(100, Math.floor(loaded / total * 100)) + "%"
						: "Loading " + Math.floor(loaded / 1024) + " KB", false);
				}

				// the multi-megabyte wasm core downloads during load(), so say so
				overlay.setStatus("Starting Ruffle");

				// player fills the host, hidden under the overlay until it's running
				var player = RufflePlayer.newest().createPlayer();
				player.style.width      = "100%";
				player.style.height     = "100%";
				player.style.visibility = "hidden";
				host.appendChild(player);

				// hand over the bytes; base keeps the swf's relative loads next to the original file
				await player.load(Object.assign({
					data:        await new Blob(chunks).arrayBuffer(),
					swfFileName: anchor.href.split("/").pop(),
					base:        anchor.href,
				}, attachmentExpander.ruffleSafeOptions));

				// running: lift the overlay
				overlay.done();
				player.style.visibility = "visible";
			}).catch(function () {
				overlay.setStatus("Failed to load Flash", false);
			});
		}

		return true;
	};

	attachmentExpander.createExpandable = function(anchor, post, index, isImage, contentBuilder) {
		// main container
		var expandDiv = document.createElement("div");
		expandDiv.className = "expandedImageContainer";
		expandDiv.setAttribute("data-attachment-index", index);

		// custom content (img / video / etc.)
		let content = contentBuilder();

		if(!isImage) {
			// header with close link
			let header = document.createElement("div");

			attachmentExpander.addCloseButton(header, expandDiv, anchor);

			expandDiv.appendChild(header);
		}
		// if media fails to load, remove expansion and show error instead
		content.addEventListener("error", function() {
			expandDiv.remove();
			attachmentExpander.expandAttachmentError(anchor);
		});

		// images sit in a real link so middle/modifier clicks still open the file
		if (isImage) {
			content = attachmentExpander.wrapExpandedImage(content, anchor, expandDiv, post);
		}

		expandDiv.appendChild(content);

		// insert into DOM
		anchor.insertAdjacentElement("afterend", expandDiv);


		return true;
	};

	/**
	 * Wrap an expanded image in a link to the file. A plain left click contracts it,
	 * anything else (middle click, ctrl/shift/meta click) is left to the browser.
	 * @param {HTMLImageElement} img The expanded image
	 * @param {HTMLAnchorElement} anchor The original thumbnail link
	 * @param {HTMLElement} expandDiv The expansion container
	 * @param {HTMLElement} post The post element
	 * @returns {HTMLAnchorElement} The wrapping link
	 */
	attachmentExpander.wrapExpandedImage = function (img, anchor, expandDiv, post) {
		// link to the same file as the thumbnail
		var link = document.createElement("a");
		link.href = anchor.href;
		link.target = "_blank";
		link.appendChild(img);

		// contract only on an unmodified left click
		link.addEventListener("click", function(event) {
			// let the browser open new tabs/windows
			if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey) return;

			event.preventDefault();
			event.stopPropagation();
			attachmentExpander.contractAttachment(expandDiv, post);
		});

		return link;
	};

	attachmentExpander.contractAttachment = function (expandedAnchor, post) {
		if (!expandedAnchor) return;

		// Restore the original <a>
		var a = expandedAnchor.previousElementSibling;
		if (expandedAnchor) a.style.display = "";

		// Remove the expanded anchor
		expandedAnchor.remove();

		// Scroll into view if needed
		if (post.getBoundingClientRect().top < 0) post.scrollIntoView();
	}
	document.addEventListener("DOMContentLoaded", () => {
		attachmentExpander.startUpimageExpanding();
	});
})();