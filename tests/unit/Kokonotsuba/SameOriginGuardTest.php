<?php

namespace Koko\Tests\Unit\Kokonotsuba;

use Koko\Tests\Framework\TestCase;
use Kokonotsuba\request\request;
use Kokonotsuba\routers\sameOriginGuard;

/** sameOriginGuard: which browser headers count as a post from this site. */
class SameOriginGuardTest extends TestCase {

	/**
	 * A POST request carrying the given SERVER headers, sent to example.org.
	 *
	 * @param array<string, string> $headers SERVER entries.
	 * @return request
	 */
	private function post(array $headers): request {
		return new request([], [], ['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'example.org:8080'] + $headers);
	}

	public function testFetchMetadataDecides(): void {
		$this->assertTrue(sameOriginGuard::isSameOrigin($this->post(['HTTP_SEC_FETCH_SITE' => 'same-origin'])));
		$this->assertTrue(sameOriginGuard::isSameOrigin($this->post(['HTTP_SEC_FETCH_SITE' => 'none'])));
		$this->assertFalse(sameOriginGuard::isSameOrigin($this->post(['HTTP_SEC_FETCH_SITE' => 'cross-site'])));
		$this->assertFalse(sameOriginGuard::isSameOrigin($this->post(['HTTP_SEC_FETCH_SITE' => 'same-site'])));
	}

	public function testFetchMetadataWinsOverOrigin(): void {
		$request = $this->post(['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_ORIGIN' => 'https://example.org']);

		$this->assertFalse(sameOriginGuard::isSameOrigin($request));
	}

	public function testOriginMustMatchHost(): void {
		$this->assertTrue(sameOriginGuard::isSameOrigin($this->post(['HTTP_ORIGIN' => 'https://EXAMPLE.org'])));
		$this->assertFalse(sameOriginGuard::isSameOrigin($this->post(['HTTP_ORIGIN' => 'https://evil.example'])));
		$this->assertFalse(sameOriginGuard::isSameOrigin($this->post(['HTTP_ORIGIN' => 'https://example.org.evil.example'])));
		$this->assertFalse(sameOriginGuard::isSameOrigin($this->post(['HTTP_ORIGIN' => 'null'])));
	}

	public function testNoBrowserHeadersPasses(): void {
		$this->assertTrue(sameOriginGuard::isSameOrigin($this->post([])));
	}

	public function testCrossSitePostThrows403(): void {
		try {
			sameOriginGuard::assertSameOriginPost($this->post(['HTTP_SEC_FETCH_SITE' => 'cross-site']));
			$this->fail('cross-site post was accepted');
		} catch (\Kokonotsuba\error\BoardException $e) {
			$this->assertSame(403, $e->getCode());
		}
	}

	public function testGetIsNotChecked(): void {
		$request = new request([], [], ['REQUEST_METHOD' => 'GET', 'HTTP_SEC_FETCH_SITE' => 'cross-site']);

		sameOriginGuard::assertSameOriginPost($request);

		$this->assertTrue(true);
	}
}
