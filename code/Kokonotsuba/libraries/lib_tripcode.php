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
