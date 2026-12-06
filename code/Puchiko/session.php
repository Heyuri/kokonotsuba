<?php

namespace Puchiko\session;

/**
 * Resume the session only when the browser already holds a session cookie.
 *
 * Without one, $_SESSION is set to an empty array so reads work, and no session file or lock is
 * taken. Code that writes to the session calls ensureSession() first.
 *
 * @param bool $hasSessionCookie Whether the request carried the session cookie
 * @return void
 */
function resumeSession(bool $hasSessionCookie): void {
	// a returning browser gets its session back
	if ($hasSessionCookie) {
		ensureSession();
		return;
	}

	// a fresh visitor reads from an empty, unsaved array
	$_SESSION = [];
}

/**
 * Start the session if it is not running yet, keeping anything already put in $_SESSION.
 *
 * @return void
 */
function ensureSession(): void {
	// already running, nothing to do
	if (session_status() !== PHP_SESSION_NONE) {
		return;
	}

	// too late to send the cookie (CLI, output already flushed): values last this request only
	if (headers_sent()) {
		return;
	}

	// session_start() replaces $_SESSION, so keep what was set before it
	$pending = $_SESSION ?? [];

	// start and merge the pending values over the stored ones
	session_start();
	$_SESSION = array_merge($_SESSION, $pending);
}
