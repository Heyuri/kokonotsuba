<?php

namespace Koko\Tests\Unit\Kokonotsuba;

use Koko\Tests\Framework\TestCase;
use Kokonotsuba\thumb\decodeBudget;

use function Kokonotsuba\libraries\html\pagerPageNumbers;
use const Kokonotsuba\libraries\html\PAGER_WINDOW;
use function Puchiko\strings\getswfsize;

require_once __DIR__ . '/../../../code/Kokonotsuba/libraries/html/pagers.php';

/** Header-only limits that keep crafted uploads away from the decoders. */
final class DecodeBudgetTest extends TestCase {
	/** @var string[] Files written by a test, removed afterwards. */
	private array $files = [];

	/**
	 * Remove the files a test wrote.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		// every temporary file
		foreach ($this->files as $file) {
			@unlink($file);
		}
	}

	/**
	 * A temporary file holding $bytes.
	 *
	 * @param string $bytes File contents.
	 * @return string Path.
	 */
	private function tempFile(string $bytes): string {
		$path = tempnam(sys_get_temp_dir(), 'koko_budget_');
		file_put_contents($path, $bytes);

		$this->files[] = $path;

		return $path;
	}

	/**
	 * A small progressive JPEG with the last scan repeated $extraScans times.
	 *
	 * @param int $extraScans Copies of the last scan to add.
	 * @return string Path.
	 */
	private function jpegWithExtraScans(int $extraScans): string {
		// a real progressive JPEG
		$image = imagecreatetruecolor(32, 32);
		imageinterlace($image, true);
		ob_start();
		imagejpeg($image);
		$jpeg = (string)ob_get_clean();

		// the last scan, up to EOI
		$lastScan = strrpos($jpeg, "\xFF\xDA");
		$scan = substr($jpeg, $lastScan, strlen($jpeg) - 2 - $lastScan);

		return $this->tempFile(substr($jpeg, 0, -2) . str_repeat($scan, $extraScans) . "\xFF\xD9");
	}

	public function testOrdinaryProgressiveJpegFits(): void {
		$this->assertTrue(decodeBudget::jpegScansFit($this->jpegWithExtraScans(0)));
	}

	public function testRepeatedScanJpegIsRefused(): void {
		$this->assertFalse(decodeBudget::jpegScansFit($this->jpegWithExtraScans(400)));
	}

	public function testPixelCapForMemoryLimit(): void {
		// half of 128M at five bytes a pixel
		$this->assertSame((int)(128 * 1024 * 1024 * 0.5 / 5), decodeBudget::pixelsForMemory(128 * 1024 * 1024));

		// unlimited and very large limits stop at the fixed cap
		$this->assertSame(decodeBudget::MAX_PIXELS, decodeBudget::pixelsForMemory(0));
		$this->assertSame(decodeBudget::MAX_PIXELS, decodeBudget::pixelsForMemory(4 * 1024 * 1024 * 1024));
	}

	public function testPixelCapNeverExceedsFixedMaximum(): void {
		$previous = ini_get('memory_limit');
		ini_set('memory_limit', '-1');

		// unlimited memory still stops at MAX_PIXELS
		$this->assertSame(decodeBudget::MAX_PIXELS, decodeBudget::maxPixels());
		$this->assertFalse(decodeBudget::pixelsFit(10000, 10000));
		$this->assertTrue(decodeBudget::pixelsFit(3000, 3000));

		ini_set('memory_limit', $previous);
	}

	public function testHeaderClaimingHugeCanvasDoesNotFit(): void {
		// a 1x1 PNG whose IHDR claims 10000x10000
		$image = imagecreatetruecolor(1, 1);
		ob_start();
		imagepng($image);
		$png = substr_replace((string)ob_get_clean(), pack('N', 10000) . pack('N', 10000), 16, 8);

		$previous = ini_get('memory_limit');
		ini_set('memory_limit', '128M');

		$this->assertFalse(decodeBudget::imageFits($this->tempFile($png)));

		ini_set('memory_limit', $previous);
	}

	public function testCompressedSwfBombIsNotInflated(): void {
		// 64 MB of zeros, about 64 KB compressed
		$bomb = 'CWS' . chr(10) . pack('V', 100008) . gzcompress(str_repeat("\0", 64 * 1024 * 1024), 9);
		$path = $this->tempFile($bomb);

		$before = memory_get_usage();
		getswfsize($path);

		$this->assertTrue(memory_get_usage() - $before < 2 * 1024 * 1024);
	}

	public function testPagerLinksAreWindowed(): void {
		// first, a window around the current page, last
		$pages = pagerPageNumbers(500000, 1000000);

		$this->assertSame(1, $pages[0]);
		$this->assertSame(1000000, end($pages));

		// the window on each side, plus first, last and two gaps
		$this->assertSame(2 * PAGER_WINDOW + 5, count($pages));
		$this->assertSame([], pagerPageNumbers(1, 0));
	}
}
