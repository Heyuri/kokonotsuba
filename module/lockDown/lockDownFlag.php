<?php

namespace Kokonotsuba\Modules\lockDown;

use function Puchiko\writeFileAtomically;

/**
 * A board's lock-down marker: a file in its storage directory, present while locked.
 * started_at is UTC, as posts.root is, so the two compare directly.
 */
final class lockDownFlag {
	private const FILE = 'lockdown.json';

	public function __construct(private readonly string $boardStoragePath) {}

	/**
	 * ['started_at' => string, 'started_by' => ?string, 'expires_at' => ?int], or null when unlocked.
	 * A lock-down past its expires_at has ended and is cleared here.
	 */
	public function read(): ?array {
		$raw = @file_get_contents($this->path());
		if ($raw === false) {
			return null;
		}

		$data = json_decode($raw, true);
		$expiresAt = isset($data['expires_at']) ? (int) $data['expires_at'] : null;

		if ($expiresAt !== null && $expiresAt <= time()) {
			$this->end();
			return null;
		}

		// a marker that will not parse still locks, from the moment it was written
		return [
			'started_at' => (string) ($data['started_at'] ?? gmdate('Y-m-d H:i:s', (int) @filemtime($this->path()))),
			'started_by' => $data['started_by'] ?? null,
			'expires_at' => $expiresAt,
		];
	}

	/**
	 * Locks the board; an existing lock-down keeps its start.
	 *
	 * @param int|null $expiresAt Unix time it ends by itself, null for one that lasts until ended.
	 *                            Only pushes a timed lock-down later; never shortens one, and never
	 *                            puts an end on one that has none.
	 * @param int|null $startedAt Unix time to trust posts from, when that is not now.
	 */
	public function start(?string $startedBy, ?int $expiresAt = null, ?int $startedAt = null): bool {
		$current = $this->read();

		if ($current !== null) {
			if ($current['expires_at'] === null) {
				return true;
			}
			if ($expiresAt !== null && $expiresAt <= $current['expires_at']) {
				return true;
			}
		}

		return writeFileAtomically($this->path(), (string) json_encode([
			'started_at' => $current['started_at'] ?? gmdate('Y-m-d H:i:s', $startedAt ?? time()),
			'started_by' => $expiresAt === null ? $startedBy : ($current['started_by'] ?? $startedBy),
			'expires_at' => $expiresAt,
		]));
	}

	public function end(): void {
		@unlink($this->path());
	}

	private function path(): string {
		return $this->boardStoragePath . self::FILE;
	}
}
