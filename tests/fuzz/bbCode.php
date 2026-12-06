<?php

/**
 * Fuzz target for the BBCode renderer.
 *
 * Included by tests/fuzz.php with $fuzzer in scope.
 *
 * Comments are built from a soup of real tags, stray closers, typed placeholders and plain
 * text, up to the 5000-character post limit. The renderer must never throw, must keep its
 * output within a fixed bound of the input, and must not leave an HTML element unclosed.
 */

use Koko\Tests\Framework\Fuzzer;
use Kokonotsuba\Modules\bbCode\bbCodeRenderer;

requireModuleFile('bbCode/bbCodeRenderer.php');

$bbRenderer = new bbCodeRenderer([
	'supportBold', 'supportStrikeThrough', 'supportHeading', 'supportSpoiler', 'supportItalic',
	'supportUnderline', 'supportParagraph', 'supportSw', 'supportColor', 'supportColorBg',
	'supportNeon', 'supportTextShadow', 'supportEcho', 'supportFontSize', 'supportPre',
	'supportQuote', 'supportRuby', 'supportEmail', 'supportScroll', 'supportCodeBlocks', 'supportKao',
]);

/** One random piece of a hostile comment. */
$bbPiece = static function (): string {
	$tag = Fuzzer::pick(['b', 'i', 'u', 's', 'spoiler', 'code', 'code=c', 'aa', 'pre', 'quote', 'scroll', 'p', 'sw', 'color=red', 'color=#0f0', 's3', 'email', 'email=a@b.c', 'ruby', 'rt', 'kao']);

	return Fuzzer::pick([
		'[' . $tag . ']',
		'[/' . explode('=', $tag)[0] . ']',
		'[[[CODEBLOCK_0]]]',
		'<br>',
		'&quot;',
		Fuzzer::nastyString(6),
		'x',
	]);
};

/** A comment of up to 5000 characters made of those pieces. */
$bbComment = static function () use ($bbPiece): string {
	$comment = '';

	// keep adding until the post limit or a random stop
	$target = Fuzzer::int(1, 5000);
	while (strlen($comment) < $target) {
		$comment .= str_repeat($bbPiece(), Fuzzer::int(1, 40));
	}

	return substr($comment, 0, 5000);
};

$fuzzer->target(
	'bbCode:render',
	fn(string $comment) => $bbRenderer->render($comment),
	fn() => [$bbComment()],
	[
		['a string', fn($r) => is_string($r)],
		['bounded growth', fn($r, $a) => strlen($r) <= 12 * strlen($a[0]) + 65536],
		['no placeholder left', fn($r, $a) => substr_count($r, "\x01") === substr_count($a[0], "\x01")],
		['divs balanced', fn($r, $a) => substr_count($r, '<div') - substr_count($r, '</div>') === substr_count($a[0], '<div') - substr_count($a[0], '</div>')],
	]
);
