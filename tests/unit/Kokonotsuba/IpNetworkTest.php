<?php

namespace Koko\Tests\Unit\Kokonotsuba;

use Koko\Tests\Framework\TestCase;
use Kokonotsuba\ban\ipPatternMatcher;
use Kokonotsuba\ip\ipNetwork;

/** ipNetwork: the /64 an IPv6 poster is rate limited and muted on. */
class IpNetworkTest extends TestCase {

	public function testIpv6PrefixIgnoresTheInterfaceHalfAndSpelling(): void {
		$this->assertSame('20010DB800010002', ipNetwork::ipv6Prefix64Hex('2001:db8:1:2::1'));
		$this->assertSame('20010DB800010002', ipNetwork::ipv6Prefix64Hex('2001:0DB8:0001:0002:ffff:ffff:ffff:ffff'));
	}

	public function testIpv4AndJunkHaveNoPrefix(): void {
		$this->assertNull(ipNetwork::ipv6Prefix64Hex('198.51.100.7'));
		$this->assertNull(ipNetwork::ipv6Prefix64Hex('0123456789abcdef'));
		$this->assertNull(ipNetwork::ipv6Prefix64Hex(''));
	}

	public function testBanPatternCoversTheWholeSlash64Only(): void {
		$pattern = ipNetwork::banPatternFor('2001:db8:0:2::1');

		$this->assertSame('2001:db8:0:2:*', $pattern);
		$this->assertTrue(ipPatternMatcher::matches('2001:db8::2:abcd:1:2:3', $pattern));
		$this->assertFalse(ipPatternMatcher::matches('2001:db8:0:3::1', $pattern));
	}

	public function testIpv4BanPatternIsTheAddress(): void {
		$this->assertSame('198.51.100.7', ipNetwork::banPatternFor('198.51.100.7'));
	}

	public function testRateKey(): void {
		$this->assertSame(ipNetwork::rateKey('2001:db8:1:2::1'), ipNetwork::rateKey('2001:db8:1:2::99'));
		$this->assertSame('198.51.100.7', ipNetwork::rateKey('198.51.100.7'));
	}

	public function testNetworkAddressIsTheSlash64ForIpv6(): void {
		// every address in one /64 files under the same key
		$this->assertSame('2001:db8:1:2::', ipNetwork::networkAddress('2001:db8:1:2:aaaa:bbbb:cccc:dddd'));
		$this->assertSame('2001:db8:1:2::', ipNetwork::networkAddress('2001:0db8:0001:0002::1'));

		// a neighbouring /64 does not
		$this->assertSame('2001:db8:1:3::', ipNetwork::networkAddress('2001:db8:1:3::1'));
	}

	public function testNetworkAddressLeavesEverythingElse(): void {
		$this->assertSame('198.51.100.7', ipNetwork::networkAddress('198.51.100.7'));
		$this->assertSame('not-an-ip', ipNetwork::networkAddress('not-an-ip'));
	}
}
