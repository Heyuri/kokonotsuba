<?php

namespace Kokonotsuba\thumb;

use Kokonotsuba\install\systemRequirements;

/**
 * How much an upload may ask a decoder to do, read from headers only. Every check here runs
 * before GD, ffmpeg or the perceptual hasher touches the file, so a crafted image is refused
 * at the cost of a few kilobytes of reading.
 */
final class decodeBudget {
	/** Bytes GD needs per truecolor pixel, with room for a second working copy. */
	private const BYTES_PER_PIXEL = 5;

	/** Share of memory_limit one decoded frame may use; the rest is the request itself. */
	private const MEMORY_SHARE = 0.5;

	/**
	 * Largest width x height any decoder is handed
	 */
	public const MAX_PIXELS = 100000000;

	/** Progressive JPEGs use around ten scans; each extra one is a full pass over the image. */
	public const MAX_JPEG_SCANS = 32;

	/** Bytes read at a time while counting JPEG markers. */
	private const READ_CHUNK = 65536;

	/**
	 * Largest width x height a decoder may be handed under MAX_PIXELS
	 *
	 * @return int
	 */
	public static function maxPixels(): int {
		// system libgd allocates outside PHP's heap, so memory_limit says nothing about it
		if (!self::gdCountsAgainstMemoryLimit()) {
			return self::MAX_PIXELS;
		}

		// the configured limit in bytes, 0 when unlimited or unreadable
		$limitBytes = systemRequirements::parseByteSize((string)ini_get('memory_limit'));

		return self::pixelsForMemory($limitBytes);
	}

	/**
	 * Pixel cap for a memory_limit in bytes: half the limit at a few bytes a pixel, never
	 * above MAX_PIXELS. A limit of 0 or less means unlimited.
	 *
	 * @param int $limitBytes memory_limit in bytes.
	 * @return int
	 */
	public static function pixelsForMemory(int $limitBytes): int {
		// nothing to derive from
		if ($limitBytes <= 0) {
			return self::MAX_PIXELS;
		}

		// half the limit, a few bytes a pixel
		$pixels = (int)(($limitBytes * self::MEMORY_SHARE) / self::BYTES_PER_PIXEL);

		return min($pixels, self::MAX_PIXELS);
	}

	/**
	 * Whether decoded frames count against memory_limit. Only PHP's bundled libgd allocates
	 * through the engine; a system libgd uses malloc and is bounded by MAX_PIXELS alone.
	 *
	 * @return bool
	 */
	public static function gdCountsAgainstMemoryLimit(): bool {
		// no GD, nothing of its allocations to account for
		if (!function_exists('gd_info')) {
			return false;
		}

		// the bundled build reports itself as such
		$version = (string)(gd_info()['GD Version'] ?? '');

		return stripos($version, 'bundled') !== false;
	}

	/**
	 * Whether an image's header dimensions fit the pixel budget. Unreadable headers do not fit.
	 *
	 * @param string $file Image path.
	 * @return bool
	 */
	public static function imageFits(string $file): bool {
		// dimensions from the header, no decode
		$size = @getimagesize($file);

		// a header getimagesize cannot read is nothing a decoder should try
		if ($size === false || $size[0] < 1 || $size[1] < 1) {
			return false;
		}

		return self::pixelsFit((int)$size[0], (int)$size[1]);
	}

	/**
	 * Whether a width and height fit the pixel budget.
	 *
	 * @param int $width Width in pixels.
	 * @param int $height Height in pixels.
	 * @return bool
	 */
	public static function pixelsFit(int $width, int $height): bool {
		return $width * $height <= self::maxPixels();
	}

	/**
	 * Whether a JPEG has no more scans than a real encoder writes. Other files pass.
	 *
	 * @param string $file Image path.
	 * @return bool
	 */
	public static function jpegScansFit(string $file): bool {
		// only JPEGs have scans
		if (imageProbe::detectType($file) !== imageProbe::JPEG) {
			return true;
		}

		return self::countJpegScans($file, self::MAX_JPEG_SCANS + 1) <= self::MAX_JPEG_SCANS;
	}

	/**
	 * Count start-of-scan markers (FF DA), stopping at $stopAt. Entropy-coded data stuffs every
	 * FF with 00, so FF DA in the stream is always a marker.
	 *
	 * @param string $file JPEG path.
	 * @param int $stopAt Count at which to stop reading.
	 * @return int
	 */
	private static function countJpegScans(string $file, int $stopAt): int {
		$handle = @fopen($file, 'rb');

		// unreadable counts as nothing
		if ($handle === false) {
			return 0;
		}

		$count = 0;

		// last byte of the previous chunk, so a marker split across chunks still counts
		$carry = '';

		// read until the end or the cap
		while ($count < $stopAt && !feof($handle)) {
			$chunk = $carry . (string)fread($handle, self::READ_CHUNK);

			$count += substr_count($chunk, "\xFF\xDA");

			$carry = substr($chunk, -1);
		}

		fclose($handle);

		return $count;
	}
}
