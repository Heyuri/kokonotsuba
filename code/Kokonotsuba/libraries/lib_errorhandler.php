<?php

namespace Kokonotsuba\libraries;

use function Puchiko\strings\sanitizeStr;

function renderBasicBootstrapErrorPage(string $message): never {
	http_response_code(500);
	echo '<!DOCTYPE html>';
	echo '<html><head><meta charset="UTF-8"><title>Error</title></head><body>';
	echo '<h1>Error</h1>';
	echo '<p>' . sanitizeStr($message) . '</p>';
	echo '</body></html>';
	exit;
}

/**
 * Write a line to the error log safely.
 * This function must NEVER throw.
 */
function logError(string $message): void {
	$config = getGlobalConfig();
	$logFile = $config['ERROR_HANDLER_FILE'] ?? null;

	if (!$logFile) {
		return;
	}

	$line = sprintf(
		"[%s] %s\n",
		date('Y-m-d H:i:s'),
		$message
	);

	// Suppress errors — logging must never crash the app
	@file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
}

function errorHandler(int $errno, string $errstr, string $errfile, int $errline): bool {
	// Respect @-suppressed errors
	if (!(error_reporting() & $errno)) {
		return true;
	}

	logError(sprintf(
		'PHP Error #%d: %s in %s on line %d',
		$errno,
		$errstr,
		$errfile,
		$errline
	));

	return true;
}

set_error_handler('\Kokonotsuba\libraries\errorHandler');

/** The whole response when a crash gets past every error page. */
const FATAL_ERROR_TEXT = 'Fatal error (;ﾟ∀ﾟ)';

/** Error types that end the script, so no error page of ours gets to run. */
const FATAL_ERROR_TYPES = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

/**
 * Replace whatever was being drawn with the bare fatal error text: no markup, no CSS. A command
 * line run is left alone so the tool's own output still explains the crash.
 *
 * @return void
 */
function renderFatalErrorText(): void {
	// CLI tools print PHP's own message
	if (PHP_SAPI === 'cli') {
		return;
	}

	// drop the half-drawn page still held in buffers
	while (ob_get_level() > 0) {
		@ob_end_clean();
	}

	// a 500 in plain text, when the headers can still change
	if (!headers_sent()) {
		http_response_code(500);
		header('Content-Type: text/plain; charset=UTF-8');
	}

	echo FATAL_ERROR_TEXT;
}

/**
 * Last stop for an exception nothing caught, such as one thrown during boot before kernel::run()
 * can serve the error page: log it, then answer with the fatal error text.
 *
 * @param \Throwable $e The uncaught exception.
 * @return void
 */
function uncaughtExceptionHandler(\Throwable $e): void {
	// the full trace goes to the error log
	logError('Uncaught ' . $e->__toString());

	// on the command line, say it where the operator is looking
	if (PHP_SAPI === 'cli') {
		fwrite(STDERR, 'PHP Fatal error:  Uncaught ' . $e->__toString() . PHP_EOL);
		exit(255);
	}

	renderFatalErrorText();
}

set_exception_handler('\Kokonotsuba\libraries\uncaughtExceptionHandler');

/**
 * Shutdown hook: log the last error, and when it was fatal (out of memory, a type error in a
 * hook, a parse error in an include) answer with the fatal error text.
 *
 * @return void
 */
function fatalErrorHandler(): void {
	// the error that ended the script, if any
	$e = error_get_last();

	if ($e === null) {
		return;
	}

	logError(sprintf(
		'Fatal Error #%d: %s in %s on line %d',
		$e['type'],
		$e['message'],
		$e['file'],
		$e['line']
	));

	// only a fatal error left the response unfinished
	if ($e['type'] & FATAL_ERROR_TYPES) {
		renderFatalErrorText();
	}
}

register_shutdown_function('\Kokonotsuba\libraries\fatalErrorHandler');
