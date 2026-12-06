<?php

namespace Kokonotsuba\libraries;

function generateTripcode(string &$tripcode, string &$secure_tripcode, string $tripSalt = ''): void {
	if ($tripcode) {
		$tripcode = mb_convert_encoding($tripcode, 'Shift_JIS', 'UTF-8');
		$salt = strtr(preg_replace('/[^\.-z]/', '.', substr($tripcode . 'H.', 1, 2)), ':;<=>?@[\\]^_`', 'ABCDEFGabcdef');
		$tripcode = substr(crypt($tripcode, $salt), -10);
	}

	if ($secure_tripcode) {
		$sha = str_rot13(base64_encode(pack("H*", sha1($secure_tripcode . $tripSalt))));
		$secure_tripcode = substr($sha, 0, 10);
	}
}

/**
 * Split what was typed in a name field into its parts, as the post form reads it.
 *
 * A trailing " ## Capcode" is taken off first so "name#trip ## Mod" works, then the rest splits
 * on '#' into name, tripcode and secure tripcode. A capcode asked for this way travels as the
 * secure tripcode unless a ##securetrip was also typed.
 *
 * @param string $rawName The name field as typed.
 * @return array{name: string, tripcode_input: string, secure_tripcode_input: string, capcode_input: string, has_trip: bool}
 */
function parseNameField(string $rawName): array {
	// staff capcode, " ## Capcode" at the end
	$capcodeInput = '';

	if (preg_match('/\s##\s+(.+)$/', $rawName, $capcodeMatch)) {
		$capcodeInput = trim($capcodeMatch[1]);
		$rawName = substr($rawName, 0, -strlen($capcodeMatch[0]));
	}

	// name, tripcode and secure tripcode
	[$name, $tripcode, $secureTripcode] = array_map('trim', explode('#', $rawName . '##'));

	// the capcode rides on the secure tripcode when none was typed
	if ($capcodeInput !== '' && $secureTripcode === '') {
		$secureTripcode = $capcodeInput;
	}

	return [
		'name' => $name,
		'tripcode_input' => $tripcode,
		'secure_tripcode_input' => $secureTripcode,
		'capcode_input' => $capcodeInput,
		'has_trip' => str_contains($rawName, '#') || $capcodeInput !== '',
	];
}


/** Trip markers and the shapes and stars that pass for them, checked on the NFKC form of a name. */
const FAKE_TRIP_SYMBOLS = '/[\x{25A0}-\x{25FF}\x{2600}-\x{2606}\x{2662}\x{2666}\x{2726}-\x{2742}\x{2751}\x{27E1}\x{29EB}\x{2B00}-\x{2BFF}\x{1F536}-\x{1F539}]/u';

/** Bidi controls and zero-width characters; the joiner U+200D is kept for emoji sequences. */
const NAME_CONTROL_CHARACTERS = '/[\x{061C}\x{200B}\x{200C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}]/u';

/**
 * Remove the bidi controls and zero-width characters a name could use to reorder or hide text.
 *
 * @param string $name Display name.
 * @return string The name without them.
 */
function stripNameControls(string $name): string {
	// invalid UTF-8 makes preg_replace return null: keep the name
	return preg_replace(NAME_CONTROL_CHARACTERS, '', $name) ?? $name;
}

/**
 * Whether a name shows something that passes for a tripcode or capcode: a trip symbol or a
 * lookalike, or a compatibility character (full-width '＃') that normalises to '#'.
 *
 * @param string $name Display name, already split from its trip.
 * @return bool
 */
function containsFakeTripSymbol(string $name): bool {
	// compare the compatibility form, so styled variants count as what they look like
	$normalized = normalizeNameForCheck(stripNameControls($name));

	// a '#' that only appears after normalising was typed as a lookalike
	$hasLookalikeHash = substr_count($normalized, '#') > substr_count($name, '#');

	return $hasLookalikeHash || preg_match(FAKE_TRIP_SYMBOLS, $normalized) === 1;
}

/**
 * NFKC form of a name, or the name itself without the intl extension.
 *
 * @param string $name Display name.
 * @return string
 */
function normalizeNameForCheck(string $name): string {
	// intl missing: check the name as typed
	if (!class_exists('Normalizer', false)) {
		return $name;
	}

	return \Normalizer::normalize($name, \Normalizer::NFKC) ?: $name;
}

/**
 * Mark a name that fakes a trip: solid symbols become hollow and " (fraudster)" is appended.
 *
 * @param string $name Display name.
 * @return string Marked name.
 */
function markFraudsterName(string $name): string {
	// solid symbols to their hollow forms
	$hollow = strtr($name, ['★' => '☆', '♦' => '♢', '◆' => '◇']);

	return $hollow . ' (fraudster)';
}
