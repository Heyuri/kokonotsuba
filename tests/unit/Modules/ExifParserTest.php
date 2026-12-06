<?php

namespace Koko\Tests\Unit\Modules;

use Koko\Tests\Framework\TestCase;
use Kokonotsuba\Modules\imageMeta\exif;

/**
 * The built-in EXIF reader on crafted JPEGs: it must parse a normal file and survive loops,
 * fan-out and corrupt section lengths without recursing forever or throwing.
 */
final class ExifParserTest extends TestCase {

	/** @var string[] Temp files to remove after each test */
	private array $files = [];

	protected function setUp(): void {
		requireModuleFile('imageMeta/exif.php');
	}

	protected function tearDown(): void {
		// remove the crafted files
		foreach ($this->files as $file) {
			@unlink($file);
		}
	}

	public function testConstructorParsesTagsAndSubIfd(): void {
		// IFD0 at 8: Make (string at 38) and an EXIF IFD pointer to 44
		$ifd0 = $this->ifd([
			[0x010f, 2, 6, 38],
			[0x8769, 4, 1, 44],
		]);

		// EXIF IFD at 44: ColorSpace = 1 (sRGB), stored inline
		$subIfd = $this->ifd([[0xa001, 3, 1, 1 << 16]]);

		$exif = new exif($this->jpeg($ifd0 . "Canon\0" . $subIfd));

		$this->assertContains('Canon', $exif->exif_data);
		$this->assertContains('sRGB', $exif->exif_data);
	}

	public function testSelfReferencingSubIfdTerminates(): void {
		// IFD0 at 8 points its EXIF IFD back at itself
		$exif = new exif($this->jpeg($this->ifd([[0x8769, 4, 1, 8]])));

		$this->assertSame([], $exif->exif_data);
	}

	public function testFanOutIsBoundedByEntryBudget(): void {
		// thousands of sub-IFD pointers, each to an IFD that points on again
		$entries = array_fill(0, 5000, [0x8769, 4, 1, 8]);

		$start = microtime(true);
		new exif($this->jpeg($this->ifd($entries)));

		$this->assertTrue(microtime(true) - $start < 1.0);
	}

	public function testCorruptSectionLengthsReturnCleanly(): void {
		// zero length, then an empty section followed by end of file
		$zero = new exif($this->file("\xFF\xD8\xFF\xE1\x00\x00"));
		$empty = new exif($this->file("\xFF\xD8\xFF\xE1\x00\x02"));

		$this->assertSame([], $zero->exif_data);
		$this->assertSame([], $empty->exif_data);
	}

	public function testMissingFileReturnsCleanly(): void {
		$exif = new exif(sys_get_temp_dir() . '/koko-exif-missing-' . getmypid());

		$this->assertSame([], $exif->exif_data);
	}

	/**
	 * Big-endian IFD: entry count, 12-byte entries, then a zero next-IFD offset.
	 *
	 * @param array $entries Each [tag, format, count, value]
	 * @return string The IFD bytes
	 */
	private function ifd(array $entries): string {
		$bytes = pack('n', count($entries));

		// one 12-byte record per entry
		foreach ($entries as $entry) {
			$bytes .= pack('nnNN', ...$entry);
		}

		return $bytes . pack('N', 0);
	}

	/**
	 * Wrap TIFF data (starting at TIFF offset 8) in a JPEG with one APP1 Exif section.
	 *
	 * @param string $ifdData Bytes from TIFF offset 8 on
	 * @return string Path to the written file
	 */
	private function jpeg(string $ifdData): string {
		// "Exif\0\0", big-endian TIFF header, first IFD at offset 8
		$payload = "Exif\0\0MM" . pack('nN', 0x2a, 8) . $ifdData;

		// APP1 length counts its own two bytes
		return $this->file("\xFF\xD8\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . "\xFF\xD9");
	}

	/**
	 * Write bytes to a temp file that tearDown removes.
	 *
	 * @param string $bytes File contents
	 * @return string Path to the file
	 */
	private function file(string $bytes): string {
		$path = tempnam(sys_get_temp_dir(), 'kokoexif');
		file_put_contents($path, $bytes);
		$this->files[] = $path;
		return $path;
	}
}
