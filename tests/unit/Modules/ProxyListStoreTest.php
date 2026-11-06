<?php

namespace Koko\Tests\Unit\Modules;

use Koko\Tests\Framework\TestCase;
use Kokonotsuba\Modules\proxyCheck\proxyConnectionType;
use Kokonotsuba\Modules\proxyCheck\proxyListStore;

/**
 * Unit tests for the proxyCheck module's list compiler and classifier.
 */
final class ProxyListStoreTest extends TestCase {
	private string $directory;

	protected function setUp(): void {
		requireModuleFile('proxyCheck/proxyListStore.php');
		$this->directory = sys_get_temp_dir() . '/koko-proxy-test-' . bin2hex(random_bytes(4));
		mkdir($this->directory);
	}

	protected function tearDown(): void {
		foreach (glob($this->directory . '/*') ?: [] as $file) {
			unlink($file);
		}
		@rmdir($this->directory);
	}

	/** Write compiled lists the way refresh() does, without the network. */
	private function storeWith(string $tor, array $vpnBodies, int $updated = 0): proxyListStore {
		$this->writeCompiled(proxyListStore::compile([$tor], $vpnBodies, $updated ?: time()));
		return new proxyListStore($this->directory);
	}

	/** A compiled file under a fresh name, and the pointer naming it. */
	private function writeCompiled(array $compiled): void {
		$name = 'lists-' . bin2hex(random_bytes(4)) . '.php';
		file_put_contents($this->directory . '/' . $name, '<?php return ' . var_export($compiled, true) . ';');
		file_put_contents($this->directory . '/current', $name);
	}

	public function testParseRangeMasksHostBits(): void {
		[$start, $end] = proxyListStore::parseRange('10.1.2.3/20');
		$this->assertSame('0a010000', bin2hex($start));
		$this->assertSame('0a010fff', bin2hex($end));
	}

	public function testParseRangeBareAddressIsSingleHost(): void {
		[$start, $end] = proxyListStore::parseRange('192.0.2.7');
		$this->assertSame($start, $end);
	}

	public function testParseRangeIpv6(): void {
		[$start, $end] = proxyListStore::parseRange('2001:db8::/33');
		$this->assertSame('20010db8000000000000000000000000', bin2hex($start));
		$this->assertSame('20010db87fffffffffffffffffffffff', bin2hex($end));
	}

	public function testParseRangeRejectsJunk(): void {
		$this->assertNull(proxyListStore::parseRange('not an ip'));
		$this->assertNull(proxyListStore::parseRange('10.0.0.0/33'));
		$this->assertNull(proxyListStore::parseRange('10.0.0.0/x'));
	}

	public function testCompileMergesOverlappingAndAdjacentRanges(): void {
		$compiled = proxyListStore::compile([], ["10.0.0.0/24\n10.0.1.0/24\n# comment\n10.0.0.128/25", "10.0.3.0/24"], 1);
		$this->assertSame(['0a000000', '0a000300'], $compiled['starts'][4]);
		$this->assertSame(['0a0001ff', '0a0003ff'], $compiled['ends'][4]);
	}

	public function testClassifiesTorVpnAndBare(): void {
		$store = $this->storeWith("198.51.100.9\n", ["203.0.113.0/24\n"]);
		$this->assertSame(proxyConnectionType::TOR, $store->classify('198.51.100.9'));
		$this->assertSame(proxyConnectionType::VPN, $store->classify('203.0.113.200'));
		$this->assertSame(proxyConnectionType::BARE, $store->classify('203.0.114.1'));
		$this->assertSame(proxyConnectionType::BARE, $store->classify('203.0.112.255'));
	}

	public function testTorWinsOverVpnRange(): void {
		$store = $this->storeWith("203.0.113.5\n", ["203.0.113.0/24\n"]);
		$this->assertSame(proxyConnectionType::TOR, $store->classify('203.0.113.5'));
	}

	public function testUnknownWithoutListsOrForUnlistedFamily(): void {
		$empty = new proxyListStore($this->directory);
		$this->assertSame(proxyConnectionType::UNKNOWN, $empty->classify('203.0.113.1'));

		$store = $this->storeWith('', ["203.0.113.0/24\n"]);
		$this->assertSame(proxyConnectionType::UNKNOWN, $store->classify('2001:db8::1'));
		$this->assertSame(proxyConnectionType::UNKNOWN, $store->classify('garbage'));
	}

	public function testIpv6TorExitCoversItsSlash64(): void {
		$store = $this->storeWith("2001:db8:1:2::5\n", ["203.0.113.0/24\n"]);
		$this->assertSame(proxyConnectionType::TOR, $store->classify('2001:db8:1:2::5'));
		$this->assertSame(proxyConnectionType::TOR, $store->classify('2001:db8:1:2:ffff::1'));
		// no IPv6 VPN ranges, so an address outside the exit's block stays unknown
		$this->assertSame(proxyConnectionType::UNKNOWN, $store->classify('2001:db8:1:3::5'));
	}

	public function testReadsOnionooRelayAddresses(): void {
		$onionoo = json_encode(['relays' => [
			['or_addresses' => ['192.0.2.10:9001', '[2001:db8:aa::1]:443'], 'exit_addresses' => ['192.0.2.11']],
		]]);
		$store = $this->storeWith($onionoo, ["203.0.113.0/24\n"]);
		$this->assertSame(proxyConnectionType::TOR, $store->classify('192.0.2.10'));
		$this->assertSame(proxyConnectionType::TOR, $store->classify('192.0.2.11'));
		$this->assertSame(proxyConnectionType::TOR, $store->classify('2001:db8:aa::77'));
		$this->assertSame(proxyConnectionType::BARE, $store->classify('192.0.2.12'));
	}

	public function testOldCompiledShapeReadsAsMissing(): void {
		$this->writeCompiled(['updated' => time(), 'tor' => [], 'starts' => [], 'ends' => []]);
		$store = new proxyListStore($this->directory);
		$this->assertTrue($store->isStale(6));
		$this->assertSame(proxyConnectionType::UNKNOWN, $store->classify('203.0.113.1'));
	}

	public function testPointerOutsideTheDirectoryIsIgnored(): void {
		file_put_contents($this->directory . '/current', '../../etc/passwd');
		$this->assertSame(proxyConnectionType::UNKNOWN, (new proxyListStore($this->directory))->classify('203.0.113.1'));
	}

	public function testStaleness(): void {
		$this->assertTrue((new proxyListStore($this->directory))->isStale(6));
		$this->assertFalse($this->storeWith('', [], time())->isStale(6));
		$this->assertTrue($this->storeWith('', [], time() - 7 * 3600)->isStale(6));
	}

	public function testClaimIsExclusiveUntilReleased(): void {
		$store = new proxyListStore($this->directory);
		$this->assertTrue($store->claimRefresh());
		$this->assertFalse($store->claimRefresh());
		$store->releaseClaim();
		$this->assertTrue($store->claimRefresh());
	}
}
