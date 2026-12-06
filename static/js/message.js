/**
 * Whether a url resolves to http: or https:, so javascript: and data: links are refused.
 * @param {string} value
 * @returns {boolean}
 */
function isHttpUrl(value) {
    // Resolve against the page and check the scheme
    try {
        const protocol = new URL(value, location.href).protocol;
        return protocol === 'http:' || protocol === 'https:';
    } catch (e) {
        return false;
    }
}

function parseMessageWithLinks(text) {
    const container = document.createElement('span');

    // Regex: [url=URL]TEXT[/url]
    const urlRegex = /\[url=(.+?)\](.+?)\[\/url\]/g;

    let lastIndex = 0;
    let match;

    while ((match = urlRegex.exec(text)) !== null) {
        // Add text before the link
        if (match.index > lastIndex) {
            container.appendChild(document.createTextNode(text.substring(lastIndex, match.index)));
        }

        // A link that is not http(s) is shown as plain text
        if (!isHttpUrl(match[1])) {
            container.appendChild(document.createTextNode(match[2]));
            lastIndex = urlRegex.lastIndex;
            continue;
        }

        // Create the link element
        const a = document.createElement('a');
        a.href = match[1];
        a.textContent = match[2];
        a.target = '_blank';
        a.rel = 'noopener noreferrer';

        container.appendChild(a);
        lastIndex = urlRegex.lastIndex;
    }

    // Add remaining text
    if (lastIndex < text.length) {
        container.appendChild(document.createTextNode(text.substring(lastIndex)));
    }

    return container;
}

function dismissMessage(el) {
	if (!el || !el.parentNode) return;
	el.classList.remove('show');
	el.classList.add('hide');
	setTimeout(function () { el.remove(); }, 400);
}

// Most messages shown at once; the oldest is dismissed to make room
const MAX_VISIBLE_MESSAGES = 4;

/**
 * Dismiss the oldest messages so a new one fits under MAX_VISIBLE_MESSAGES.
 * Messages already fading out and persistent (duration 0) ones are not counted or dismissed.
 *
 * @param {HTMLElement} stackContainer The message stack element.
 * @returns {void}
 */
function trimMessageStack(stackContainer) {
	// Messages still on screen, oldest first
	const visible = stackContainer.querySelectorAll('.messageContainer:not(.hide):not(.messagePersistent)');

	// How many must go to leave room for one more
	const excess = visible.length - MAX_VISIBLE_MESSAGES + 1;

	// Fade out the oldest ones with the normal dismiss animation
	for (let i = 0; i < excess; i++) {
		dismissMessage(visible[i]);
	}
}

function showMessage(text, isSuccess, duration, spinning) {
	if (duration === undefined) duration = 5000;

	let stackContainer = document.getElementById('messageStackContainer');
	if (!stackContainer) {
		stackContainer = document.createElement('div');
		stackContainer.id = 'messageStackContainer';
		stackContainer.classList.add('messageStackContainer');
		document.body.prepend(stackContainer);
	}

	const messageContainer = document.createElement('div');
	let styleClass;
	if (isSuccess === null) {
		styleClass = 'messagePending';
	} else if (isSuccess) {
		styleClass = 'messageSuccess';
	} else {
		styleClass = 'messageFailure';
	}
	messageContainer.classList.add('messageContainer', styleClass);

	// persistent messages stay until their caller dismisses them
	if (duration <= 0) messageContainer.classList.add('messagePersistent');

	const messageText = document.createElement('span');
	messageText.classList.add('messageText');
	messageText.appendChild(parseMessageWithLinks(text));

	if (spinning) {
		const spinStar = document.createElement('span');
		spinStar.className = 'messageSpin';
		spinStar.textContent = ' ★';
		messageText.appendChild(spinStar);
	}

	const closeBtn = document.createElement('span');
	closeBtn.classList.add('messageClose');
	closeBtn.textContent = '✖';
	closeBtn.addEventListener('click', function () {
		messageContainer.classList.remove('show');
		messageContainer.classList.add('hide');
		setTimeout(() => messageContainer.remove(), 400);
	});

	messageContainer.appendChild(messageText);
	messageContainer.appendChild(closeBtn);

	// make room before adding, so at most MAX_VISIBLE_MESSAGES stay up
	trimMessageStack(stackContainer);
	stackContainer.appendChild(messageContainer);

	// trigger fade-in
	requestAnimationFrame(() => messageContainer.classList.add('show'));

	// auto fade-out after duration ms (0 = persistent)
	if (duration > 0) {
		setTimeout(function () {
			if (messageContainer.parentNode) {
				dismissMessage(messageContainer);
			}
		}, duration);
	}

	return messageContainer;
}
