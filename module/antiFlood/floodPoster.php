<?php

namespace Kokonotsuba\Modules\antiFlood;

use Kokonotsuba\ip\ipAnonymizer;
use Kokonotsuba\ip\ipNetwork;

/**
 * Who a flood limit counts posts for: the address (both stored forms), its IPv6 /64, and the
 * browser's visitor token. A post matching any of them is the same poster, so neither rotating
 * through a /64 nor switching networks with the same browser resets the count.
 */
final class floodPoster {
	/**
	 * @param string[] $hostForms Stored forms of the address, from ipAnonymizer::storedForms().
	 * @param ?string $ipv6Prefix64Hex The /64 of an IPv6 address, null for IPv4.
	 * @param string $tokenHash Hash of the browser's visitor token, '' for a cookieless browser.
	 */
	public function __construct(
		public readonly array $hostForms,
		public readonly ?string $ipv6Prefix64Hex,
		public readonly string $tokenHash,
	) {}

	/**
	 * The poster behind an address and a token hash.
	 *
	 * @param string $ip Poster's address.
	 * @param string $tokenHash Hash of the incoming visitor token, '' for none.
	 * @return self
	 */
	public static function from(string $ip, string $tokenHash): self {
		return new self(
			array_values(ipAnonymizer::fromSettings()->storedForms($ip)),
			ipNetwork::ipv6Prefix64Hex($ip),
			$tokenHash
		);
	}
}
