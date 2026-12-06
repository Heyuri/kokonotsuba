<?php

namespace Koko\Tests\Unit\Puchiko;

use Koko\Tests\Framework\TestCase;

use function Puchiko\request\absoluteUrl;
use function Puchiko\request\isDirectRequestFor;
use function Puchiko\request\isHttpUrl;
use function Puchiko\request\rootRelativeUrl;

/**
 * Unit tests for the Puchiko\request helpers.
 */
final class RequestHelpersTest extends TestCase {

	public function testLeavesAbsoluteUrlsUntouched(): void {
		$this->assertSame(
			'https://example.net/boards/test/koko.php',
			absoluteUrl('https://example.net/boards/test/koko.php', 'http', 'localhost', '/koko.php')
		);
		$this->assertSame(
			'http://other.example/x',
			absoluteUrl('http://other.example/x', 'https', 'localhost', '/koko.php')
		);
	}

	public function testResolvesRootRelativeUrls(): void {
		$this->assertSame(
			'http://localhost/kokonotsuba/boards/test/koko.php?mode=module',
			absoluteUrl('/kokonotsuba/boards/test/koko.php?mode=module', 'http', 'localhost', '/kokonotsuba/boards/test/koko.php')
		);
	}

	public function testKeepsSchemeAndPortOfCurrentRequest(): void {
		$this->assertSame(
			'https://example.net:8443/boards/test/',
			absoluteUrl('/boards/test/', 'https', 'example.net:8443', '/boards/test/koko.php')
		);
	}

	public function testResolvesProtocolRelativeUrls(): void {
		$this->assertSame(
			'https://cdn.example/image/banner.png',
			absoluteUrl('//cdn.example/image/banner.png', 'https', 'localhost', '/koko.php')
		);
	}

	public function testResolvesDocumentRelativeUrlsAgainstCurrentDirectory(): void {
		$this->assertSame(
			'http://localhost/boards/test/koko.php?load=banner',
			absoluteUrl('koko.php?load=banner', 'http', 'localhost', '/boards/test/koko.php')
		);
		// A directory-shaped document path keeps its trailing slash.
		$this->assertSame(
			'http://localhost/boards/test/koko.php',
			absoluteUrl('koko.php', 'http', 'localhost', '/boards/test/')
		);
	}

	public function testDocumentPathWithoutSlashResolvesFromRoot(): void {
		$this->assertSame(
			'http://localhost/koko.php',
			absoluteUrl('koko.php', 'http', 'localhost', 'koko.php')
		);
	}

	public function testReturnsInputWhenHostIsUnknown(): void {
		// CLI and rebuild contexts have no Host header; a relative URL is better than a broken one.
		$this->assertSame('/boards/test/', absoluteUrl('/boards/test/', 'http', '', '/koko.php'));
	}

	public function testQueryStringColonIsNotMistakenForAScheme(): void {
		$this->assertSame(
			'http://localhost/b/koko.php?t=12:30',
			absoluteUrl('koko.php?t=12:30', 'http', 'localhost', '/b/koko.php')
		);
	}

	public function testTheBackendEntryPointKnowsWhenItIsRequestedDirectly(): void {
		$backend = '/var/www/html/kokonotsuba/koko.php';

		$this->assertTrue(isDirectRequestFor($backend, ['SCRIPT_FILENAME' => $backend]));
		$this->assertFalse(isDirectRequestFor($backend, ['SCRIPT_FILENAME' => '/var/www/html/kokonotsuba/boards/b/koko.php']));
		$this->assertFalse(isDirectRequestFor($backend, ['SCRIPT_FILENAME' => '']));
		$this->assertFalse(isDirectRequestFor($backend, []));
	}

	public function testIsHttpUrlAcceptsWebLinks(): void {
		$this->assertTrue(isHttpUrl('https://example.com'));
		$this->assertTrue(isHttpUrl('HTTP://example.com/a?b=c'));
	}

	public function testIsHttpUrlRefusesScriptSchemes(): void {
		$this->assertFalse(isHttpUrl('javascript://x/%0Aalert(document.domain)'));
		$this->assertFalse(isHttpUrl('JaVaScRiPt://x/%0Aalert(1)'));
		$this->assertFalse(isHttpUrl('data://text/html,<script>alert(1)</script>'));
		$this->assertFalse(isHttpUrl('vbscript://x/msgbox'));
		$this->assertFalse(isHttpUrl('ftp://example.com/file'));
		$this->assertFalse(isHttpUrl('not a url'));
	}

	public function testRootRelativeUrlNeverAddsAHost(): void {
		$this->assertSame('/boards/test/koko.php?load=banner', rootRelativeUrl('koko.php?load=banner', '/boards/test/koko.php'));
		$this->assertSame('/boards/test/', rootRelativeUrl('/boards/test/', '/koko.php'));
		$this->assertSame('//cdn.example/x.png', rootRelativeUrl('//cdn.example/x.png', '/koko.php'));
		$this->assertSame('https://example.net/x', rootRelativeUrl('https://example.net/x', '/koko.php'));
		$this->assertSame('/koko.php', rootRelativeUrl('koko.php', 'koko.php'));
	}
}
