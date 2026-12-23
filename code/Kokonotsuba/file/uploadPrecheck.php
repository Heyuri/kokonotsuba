<?php

namespace Kokonotsuba\file;

use Kokonotsuba\error\BoardException;
use Kokonotsuba\thumb\decodeBudget;
use Kokonotsuba\thumb\imageProbe;

use function Kokonotsuba\libraries\_T;
use function Kokonotsuba\libraries\detectMimeType;
use function Kokonotsuba\libraries\normalizeExtension;
use function Puchiko\strings\sanitizeStr;

/**
 * The cheap upload checks: size, extension and MIME type against the board's allow-list. They
 * read only the file's length and magic bytes, so they run before exiftool, ffmpeg or any
 * image decoder ever sees the bytes.
 */
final class uploadPrecheck {
	/**
	 * @param array $config Board config (MAX_KB, ALLOW_UPLOAD_EXT).
	 */
	public function __construct(private readonly array $config) {}

	/**
	 * Refuse a raw upload that is too large or not an allowed type, before it is parsed.
	 *
	 * @param string $temporaryFile PHP's temporary upload path.
	 * @param string $originalName Name the client gave the file.
	 * @return void
	 * @throws BoardException When the upload is refused.
	 */
	public function assertRawUploadAcceptable(string $temporaryFile, string $originalName): void {
		// size off the filesystem, not the client's claim
		$this->assertSizeAllowed((int)filesize($temporaryFile));

		// type from the name and the magic bytes
		$this->assertTypeAllowed(normalizeExtension($originalName), detectMimeType($temporaryFile));

		// header dimensions and scan count before any decoder runs
		$this->assertDecodable($temporaryFile);
	}

	/**
	 * Refuse an image a decoder could not open within the request's memory and time: too many
	 * pixels for the decode budget, or a JPEG with more scans than any real encoder writes.
	 *
	 * @param string $file File path.
	 * @return void
	 * @throws BoardException When the image is refused.
	 */
	public function assertDecodable(string $file): void {
		// only the formats GD and the perceptual hasher decode
		if (imageProbe::detectType($file) === imageProbe::UNKNOWN) {
			return;
		}

		// width x height off the header
		if (!decodeBudget::imageFits($file)) {
			throw new BoardException(_T('regist_upload_too_many_pixels', decodeBudget::maxPixels()), 413);
		}

		// one full pass over the image per scan
		if (!decodeBudget::jpegScansFit($file)) {
			throw new BoardException(_T('regist_upload_bad_image'));
		}
	}

	/**
	 * Refuse a file larger than MAX_KB.
	 *
	 * @param int $fileSize Size in bytes.
	 * @return void
	 * @throws BoardException When the file is too large.
	 */
	public function assertSizeAllowed(int $fileSize): void {
		if ($fileSize > $this->config['MAX_KB'] * 1024) {
			throw new BoardException(_T('regist_upload_exceedcustom'));
		}
	}

	/**
	 * Refuse an extension the board does not take, or a MIME type not configured for it.
	 *
	 * @param string $fileExtention File extension.
	 * @param string $mimeType Detected MIME type.
	 * @return void
	 * @throws BoardException When the type is not allowed.
	 */
	public function assertTypeAllowed(string $fileExtention, string $mimeType): void {
		$ext = strtolower(ltrim($fileExtention, '.'));

		// Check if the extension is allowed
		if (!array_key_exists($ext, $this->config['ALLOW_UPLOAD_EXT'])) {
			throw new BoardException(_T('regist_upload_notsupport', ...$this->describeFileType($ext, $mimeType)));
		}

		// Check if the MIME type matches one of those configured for the extension
		if (!in_array(strtolower(trim($mimeType)), $this->allowedMimeTypesFor($ext), true)) {
			throw new BoardException(_T('regist_upload_notsupport', ...$this->describeFileType($ext, $mimeType)));
		}
	}

	/**
	 * Mime types accepted for an extension; comma separated if it has more than one.
	 *
	 * @param string $ext Allowed extension.
	 * @return string[]
	 */
	private function allowedMimeTypesFor(string $ext): array {
		$allowed = $this->config['ALLOW_UPLOAD_EXT'][$ext];
		$allowed = is_array($allowed) ? $allowed : explode(',', (string)$allowed);

		// lower-cased and trimmed
		$allowed = array_map(static fn($mimeType) => strtolower(trim((string)$mimeType)), $allowed);

		return array_filter($allowed, static fn($mimeType) => $mimeType !== '');
	}

	/**
	 * Extension and mime type shown in the rejection error, escaped: they come from the upload.
	 *
	 * @param string $fileExtention File extension.
	 * @param string $mimeType Detected MIME type.
	 * @return string[] [extension, mime type]
	 */
	private function describeFileType(string $fileExtention, string $mimeType): array {
		return [$this->describeValue($fileExtention), $this->describeValue($mimeType)];
	}

	/**
	 * One value for the rejection error: '?' when empty, else escaped and cut to 32 characters.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private function describeValue(string $value): string {
		$value = trim($value);

		// nothing to show
		if ($value === '') {
			return '?';
		}

		return sanitizeStr(mb_substr($value, 0, 32));
	}
}
