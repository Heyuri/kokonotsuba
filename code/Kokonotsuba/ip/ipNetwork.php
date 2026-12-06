<?php

namespace Kokonotsuba\ip;

use Kokonotsuba\database\query\sql;
use Kokonotsuba\database\query\sqlExpr;

/**
 * The network an address belongs to for rate limits: the address itself for IPv4, its /64 for
 * IPv6, since one IPv6 subscriber is handed a whole /64 and can rotate through it at will.
 */
final class ipNetwork {
	/** Bytes of an IPv6 address that make up its /64. */
	private const PREFIX_BYTES = 8;

	/**
	 * The /64 of an IPv6 address as 16 upper-case hex digits (what SQL HEX() returns), or null
	 * for IPv4 and anything that is not an address.
	 *
	 * @param string $ip Address.
	 * @return ?string
	 */
	public static function ipv6Prefix64Hex(string $ip): ?string {
		// packed form, or null when this is not IPv6
		$packed = self::packedIpv6($ip);

		if ($packed === null) {
			return null;
		}

		return strtoupper(bin2hex(substr($packed, 0, self::PREFIX_BYTES)));
	}

	/**
	 * The ban pattern covering an address's network: '2001:db8:1:2:*' for IPv6, the address
	 * itself for IPv4. Hextets are written without leading zeros, as ipPatternMatcher compares them.
	 *
	 * @param string $ip Address.
	 * @return string
	 */
	public static function banPatternFor(string $ip): string {
		// packed form, or null when this is not IPv6
		$packed = self::packedIpv6($ip);

		if ($packed === null) {
			return $ip;
		}

		// the first four hextets, as hex without padding
		$hextets = array_map('dechex', array_values(unpack('n4', $packed)));

		return implode(':', $hextets) . ':*';
	}

	/**
	 * The key a per-network lock or counter is filed under: the /64 for IPv6, else the address.
	 *
	 * @param string $ip Address.
	 * @return string
	 */
	public static function rateKey(string $ip): string {
		return self::ipv6Prefix64Hex($ip) ?? $ip;
	}

	/**
	 * The address one voter is filed under: the /64 network address ('2001:db8:1:2::') for IPv6,
	 * the address itself otherwise. Still a valid IP, so it can be anonymized and shown to staff.
	 *
	 * @param string $ip Address.
	 * @return string
	 */
	public static function networkAddress(string $ip): string {
		// packed form, or the input unchanged when this is not IPv6
		$packed = self::packedIpv6($ip);
		if ($packed === null) {
			return $ip;
		}

		// keep the /64, zero the interface id
		$network = inet_ntop(substr($packed, 0, self::PREFIX_BYTES) . str_repeat("\0", 16 - self::PREFIX_BYTES));

		return $network === false ? $ip : $network;
	}

	/**
	 * HEX(LEFT(INET6_ATON(column), 8)): the /64 of an IPv6 column in the form ipv6Prefix64Hex()
	 * returns. IPv4 rows give 8 digits and hashed rows NULL, so neither can equal an IPv6 prefix.
	 *
	 * @param string $column IP column.
	 * @return sqlExpr
	 */
	public static function prefix64ColumnExpr(string $column): sqlExpr {
		// packed address, first eight bytes, as hex
		$packed = sql::fn('INET6_ATON', $column);

		return sql::fn('HEX', sql::fn('LEFT', $packed, sql::literalInt(self::PREFIX_BYTES)));
	}

	/**
	 * The 16 packed bytes of an IPv6 address, or null for anything else.
	 *
	 * @param string $ip Address.
	 * @return ?string
	 */
	private static function packedIpv6(string $ip): ?string {
		// only real IPv6 addresses
		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
			return null;
		}

		$packed = inet_pton($ip);

		return $packed === false ? null : $packed;
	}
}
