<?php

namespace Koko\Tests\Unit\Kokonotsuba;

use Koko\Tests\Framework\TestCase;
use Kokonotsuba\error\BoardException;
use Kokonotsuba\file\uploadPrecheck;

require_once KOKO_TEST_ROOT . '/code/Kokonotsuba/libraries/lib_post.php';

/** uploadPrecheck: what is refused before any parser reads the upload. */
class UploadPrecheckTest extends TestCase {

	private const CONFIG = [
		'MAX_KB' => 1,
		'ALLOW_UPLOAD_EXT' => ['png' => 'image/png', 'jpg' => 'image/jpeg'],
	];

	/**
	 * A temp file holding $bytes.
	 *
	 * @param string $bytes File content.
	 * @return string Path.
	 */
	private function tempFile(string $bytes): string {
		$path = tempnam(sys_get_temp_dir(), 'koko_precheck_');
		file_put_contents($path, $bytes);

		return $path;
	}

	/** A 1x1 PNG. */
	private function png(): string {
		return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
	}

	/**
	 * Whether the precheck refuses the file under the given name.
	 *
	 * @param string $bytes File content.
	 * @param string $name Client file name.
	 * @return bool
	 */
	private function refuses(string $bytes, string $name): bool {
		$path = $this->tempFile($bytes);

		try {
			(new uploadPrecheck(self::CONFIG))->assertRawUploadAcceptable($path, $name);
			return false;
		} catch (BoardException) {
			return true;
		} finally {
			unlink($path);
		}
	}

	public function testAnAllowedImagePasses(): void {
		$this->assertFalse($this->refuses($this->png(), 'a.png'));
	}

	public function testATooLargeFileIsRefused(): void {
		$this->assertTrue($this->refuses($this->png() . str_repeat("\0", 2048), 'a.png'));
	}

	public function testAnUnlistedExtensionIsRefused(): void {
		$this->assertTrue($this->refuses($this->png(), 'a.webm'));
	}

	public function testANonJpegNamedJpgIsRefusedBeforeExiftool(): void {
		$this->assertTrue($this->refuses("#EXTM3U\nfile:///etc/passwd\n", 'a.jpg'));
		$this->assertTrue($this->refuses($this->png(), 'a.jpg'));
	}
}
