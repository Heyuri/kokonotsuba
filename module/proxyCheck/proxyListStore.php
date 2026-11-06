<?php

namespace Kokonotsuba\Modules\proxyCheck;

require_once __DIR__ . '/proxyConnectionType.php';

/**
 * The Tor exit and VPN/datacenter lists, downloaded and compiled to one PHP file.
 *
 * The compiled file holds the Tor exits and the VPN ranges, each merged, sorted and split per
 * address family, so a lookup is a binary search per list. A Tor exit on IPv6 counts for its
 * whole /64, since an exit may leave from any address of the block its operator was given.
 * Addresses are fixed-length hex of their packed form, so string comparison orders them.
 * A family with no ranges loaded classifies as unknown rather than bare.
 */
class proxyListStore {
	/**
	 * Names the compiled file currently in use. Each refresh writes a new file rather than
	 * rewriting one: the refresh runs in a CLI process whose opcache_invalidate() cannot reach
	 * the web server's opcache, which may never re-check a file it has cached.
	 */
	private const POINTER_FILE = 'current';
	private const COMPILED_PREFIX = 'lists-';
	private const LOCK_FILE = 'refresh.lock';
	/** A claimed refresh that has not finished by then is treated as dead. */
	private const CLAIM_SECONDS = 900;
	private const MAX_DOWNLOAD_BYTES = 20 * 1024 * 1024;
	/** Prefix a Tor exit's IPv6 address is widened to. */
	private const TOR_IPV6_PREFIX = 64;

	/** @var array{updated: int, torStarts: array<int, string[]>, torEnds: array<int, string[]>, starts: array<int, string[]>, ends: array<int, string[]>}|null|false */
	private array|null|false $compiled = false;

	public function __construct(private readonly string $directory) {}

	/** Whether the lists are missing or older than the refresh interval. */
	public function isStale(int $refreshHours): bool {
		$lists = $this->load();
		return $lists === null || $lists['updated'] < time() - max(1, $refreshHours) * 3600;
	}

	/**
	 * Claim the next refresh so only one request dispatches it.
	 *
	 * @return bool False when another refresh was claimed recently.
	 */
	public function claimRefresh(): bool {
		if (!$this->ensureDirectory()) {
			return false;
		}

		$handle = @fopen($this->directory . '/' . self::LOCK_FILE, 'c+');
		if ($handle === false) {
			return false;
		}

		try {
			if (!flock($handle, LOCK_EX | LOCK_NB)) {
				return false;
			}

			$claimedAt = (int) stream_get_contents($handle);
			if ($claimedAt > time() - self::CLAIM_SECONDS) {
				return false;
			}

			ftruncate($handle, 0);
			rewind($handle);
			fwrite($handle, (string) time());
			return true;
		} finally {
			flock($handle, LOCK_UN);
			fclose($handle);
		}
	}

	/** Give a claim back so the next request may try again at once. */
	public function releaseClaim(): void {
		@file_put_contents($this->directory . '/' . self::LOCK_FILE, '0');
	}

	/**
	 * Download every list and replace the compiled file.
	 *
	 * Keeps the old file when every Tor list or every VPN list fails, so a network outage does
	 * not turn every post into bare.
	 *
	 * @param string[] $torUrls Plain address lists or Onionoo details JSON.
	 * @param string[] $vpnUrls
	 * @return array{tor: int, ranges: int} Ranges compiled.
	 * @throws \RuntimeException When nothing usable was downloaded.
	 */
	public function refresh(array $torUrls, array $vpnUrls): array {
		$torBodies = $this->downloadAll($torUrls);
		if ($torBodies === []) {
			throw new \RuntimeException('Every Tor exit list download failed');
		}

		$vpnBodies = $this->downloadAll($vpnUrls);
		if ($vpnUrls !== [] && $vpnBodies === []) {
			throw new \RuntimeException('Every VPN list download failed');
		}

		$compiled = self::compile($torBodies, $vpnBodies, time());
		$this->write($compiled);
		$this->compiled = $compiled;

		return ['tor' => self::countRanges($compiled['torStarts']), 'ranges' => self::countRanges($compiled['starts'])];
	}

	/** Tor, VPN, bare, or unknown when the lists are missing or say nothing for this family. */
	public function classify(string $ip): proxyConnectionType {
		$lists = $this->load();
		$packed = @inet_pton($ip);
		if ($lists === null || $packed === false) {
			return proxyConnectionType::UNKNOWN;
		}

		$hex = bin2hex($packed);
		$length = strlen($packed);
		$torStarts = $lists['torStarts'][$length] ?? [];
		if ($torStarts !== [] && self::inRanges($hex, $torStarts, $lists['torEnds'][$length])) {
			return proxyConnectionType::TOR;
		}

		$starts = $lists['starts'][$length] ?? [];
		if ($starts === []) {
			return proxyConnectionType::UNKNOWN;
		}

		return self::inRanges($hex, $starts, $lists['ends'][$length])
			? proxyConnectionType::VPN
			: proxyConnectionType::BARE;
	}

	/**
	 * Build the compiled structure from raw list bodies.
	 *
	 * Lines are an address or a CIDR range; blanks, comments and anything unparseable are skipped.
	 * A Tor body may instead be Onionoo details JSON, whose relays' addresses are read.
	 *
	 * @param string[] $torBodies
	 * @param string[] $vpnBodies
	 */
	public static function compile(array $torBodies, array $vpnBodies, int $updated): array {
		$torRanges = [];
		foreach ($torBodies as $body) {
			foreach (self::torAddresses($body) as $address) {
				$packed = @inet_pton($address);
				if ($packed === false) {
					continue;
				}
				$prefix = strlen($packed) === 16 ? '/' . self::TOR_IPV6_PREFIX : '';
				$range = self::parseRange(inet_ntop($packed) . $prefix);
				if ($range !== null) {
					$torRanges[strlen($range[0])][] = $range;
				}
			}
		}

		$vpnRanges = [];
		foreach ($vpnBodies as $body) {
			foreach (self::lines($body) as $line) {
				$range = self::parseRange($line);
				if ($range !== null) {
					$vpnRanges[strlen($range[0])][] = $range;
				}
			}
		}

		[$torStarts, $torEnds] = self::mergeFamilies($torRanges);
		[$starts, $ends] = self::mergeFamilies($vpnRanges);

		return ['updated' => $updated, 'torStarts' => $torStarts, 'torEnds' => $torEnds, 'starts' => $starts, 'ends' => $ends];
	}

	/**
	 * Addresses in a Tor list: one per line, or every OR and exit address of Onionoo's relays.
	 *
	 * @return string[]
	 */
	private static function torAddresses(string $body): array {
		$trimmed = ltrim($body);
		if ($trimmed === '' || $trimmed[0] !== '{') {
			return self::lines($body);
		}

		$data = json_decode($trimmed, true);
		$addresses = [];
		foreach ((is_array($data) ? ($data['relays'] ?? []) : []) as $relay) {
			foreach (array_merge((array) ($relay['exit_addresses'] ?? []), (array) ($relay['or_addresses'] ?? [])) as $address) {
				if (!is_string($address)) {
					continue;
				}
				// "[2001:db8::1]:443" and "192.0.2.1:9001" carry a port, exit addresses do not
				if (preg_match('/^\[([0-9a-fA-F:.]+)\](?::\d+)?$/', $address, $m) || preg_match('/^([0-9.]+)(?::\d+)?$/', $address, $m)) {
					$addresses[] = $m[1];
				}
			}
		}
		return $addresses;
	}

	/**
	 * @param array<int, array<array{0: string, 1: string}>> $ranges Packed ranges by family.
	 * @return array{0: array<int, string[]>, 1: array<int, string[]>} Hex starts and ends by family.
	 */
	private static function mergeFamilies(array $ranges): array {
		$starts = [];
		$ends = [];
		foreach ($ranges as $length => $familyRanges) {
			[$starts[$length], $ends[$length]] = self::mergeRanges($familyRanges);
		}
		return [$starts, $ends];
	}

	/** @param array<int, string[]> $startsByFamily */
	private static function countRanges(array $startsByFamily): int {
		return array_sum(array_map('count', $startsByFamily));
	}

	/**
	 * Packed start and end of an address or CIDR range.
	 *
	 * @return array{0: string, 1: string}|null
	 */
	public static function parseRange(string $line): ?array {
		$address = $line;
		$prefix = null;
		if (str_contains($line, '/')) {
			[$address, $bits] = explode('/', $line, 2);
			if (!ctype_digit($bits)) {
				return null;
			}
			$prefix = (int) $bits;
		}

		$packed = @inet_pton($address);
		if ($packed === false) {
			return null;
		}

		$totalBits = strlen($packed) * 8;
		$prefix ??= $totalBits;
		if ($prefix > $totalBits) {
			return null;
		}

		$start = '';
		$end = '';
		for ($i = 0, $n = strlen($packed); $i < $n; $i++) {
			$keep = max(0, min(8, $prefix - $i * 8));
			$mask = $keep === 0 ? 0 : (0xFF << (8 - $keep)) & 0xFF;
			$byte = ord($packed[$i]);
			$start .= chr($byte & $mask);
			$end .= chr(($byte & $mask) | (~$mask & 0xFF));
		}
		return [$start, $end];
	}

	/**
	 * Sort ranges and fold overlapping or adjacent ones together.
	 *
	 * @param array<array{0: string, 1: string}> $ranges Packed, one family.
	 * @return array{0: string[], 1: string[]} Hex starts and ends, ascending.
	 */
	private static function mergeRanges(array $ranges): array {
		usort($ranges, fn(array $a, array $b): int => strcmp($a[0], $b[0]));

		$starts = [];
		$ends = [];
		$current = null;
		foreach ($ranges as [$start, $end]) {
			if ($current !== null && strcmp($start, self::increment($current[1])) <= 0) {
				if (strcmp($end, $current[1]) > 0) {
					$current[1] = $end;
				}
				continue;
			}
			if ($current !== null) {
				$starts[] = bin2hex($current[0]);
				$ends[] = bin2hex($current[1]);
			}
			$current = [$start, $end];
		}
		if ($current !== null) {
			$starts[] = bin2hex($current[0]);
			$ends[] = bin2hex($current[1]);
		}
		return [$starts, $ends];
	}

	/** The packed address after this one; the last address stays itself. */
	private static function increment(string $packed): string {
		for ($i = strlen($packed) - 1; $i >= 0; $i--) {
			$byte = ord($packed[$i]);
			if ($byte < 0xFF) {
				return substr($packed, 0, $i) . chr($byte + 1) . str_repeat("\0", strlen($packed) - $i - 1);
			}
		}
		return $packed;
	}

	/** Binary search for the last range starting at or before the address. */
	private static function inRanges(string $hex, array $starts, array $ends): bool {
		$low = 0;
		$high = count($starts) - 1;
		$found = -1;
		while ($low <= $high) {
			$mid = intdiv($low + $high, 2);
			if (strcmp($starts[$mid], $hex) <= 0) {
				$found = $mid;
				$low = $mid + 1;
			} else {
				$high = $mid - 1;
			}
		}
		return $found >= 0 && strcmp($hex, $ends[$found]) <= 0;
	}

	/** @return string[] Trimmed lines without blanks and comments. */
	private static function lines(string $body): array {
		$lines = [];
		foreach (preg_split('/\R/', $body) as $line) {
			$line = trim($line);
			if ($line !== '' && $line[0] !== '#' && $line[0] !== ';') {
				$lines[] = $line;
			}
		}
		return $lines;
	}

	private function load(): ?array {
		if ($this->compiled === false) {
			$name = trim((string) @file_get_contents($this->directory . '/' . self::POINTER_FILE));
			$file = $this->directory . '/' . $name;
			$data = preg_match('/^' . self::COMPILED_PREFIX . '[0-9a-f]+\.php$/', $name) && is_file($file) ? @include $file : null;
			// a file in an older shape reads as missing, so the next post refreshes it
			$this->compiled = is_array($data) && isset($data['updated'], $data['torStarts'], $data['torEnds'], $data['starts'], $data['ends']) ? $data : null;
		}
		return $this->compiled;
	}

	private function write(array $compiled): void {
		if (!$this->ensureDirectory()) {
			throw new \RuntimeException("Cannot create {$this->directory}");
		}

		$name = self::COMPILED_PREFIX . bin2hex(random_bytes(8)) . '.php';
		$file = $this->directory . '/' . $name;
		$code = "<?php\n// Generated by the proxyCheck module; rebuilt on every list refresh.\nreturn " . var_export($compiled, true) . ";\n";
		if (file_put_contents($file, $code) === false) {
			@unlink($file);
			throw new \RuntimeException("Cannot write {$file}");
		}

		$pointer = $this->directory . '/' . self::POINTER_FILE;
		$temp = $pointer . '.' . bin2hex(random_bytes(4)) . '.tmp';
		if (file_put_contents($temp, $name) === false || !rename($temp, $pointer)) {
			@unlink($temp);
			@unlink($file);
			throw new \RuntimeException("Cannot write {$pointer}");
		}

		// older generations, kept a minute so a request that read the old pointer can still include it
		foreach (glob($this->directory . '/' . self::COMPILED_PREFIX . '*.php') ?: [] as $old) {
			if (basename($old) !== $name && filemtime($old) < time() - 60) {
				@unlink($old);
			}
		}
		// the single file the first versions wrote
		@unlink($this->directory . '/lists.php');
	}

	/**
	 * @param string[] $urls
	 * @return string[] Bodies of the downloads that worked.
	 */
	private function downloadAll(array $urls): array {
		$bodies = [];
		foreach ($urls as $url) {
			$body = $this->download($url);
			if ($body !== null) {
				$bodies[] = $body;
			}
		}
		return $bodies;
	}

	private function download(string $url): ?string {
		if (!preg_match('#^https?://#i', $url)) {
			return null;
		}

		$context = stream_context_create(['http' => [
			'timeout' => 30,
			'user_agent' => 'kokonotsuba-proxyCheck',
			'follow_location' => 1,
		]]);
		$body = @file_get_contents($url, false, $context, 0, self::MAX_DOWNLOAD_BYTES);
		return ($body === false || $body === '') ? null : $body;
	}

	private function ensureDirectory(): bool {
		return is_dir($this->directory) || @mkdir($this->directory, 0755, true) || is_dir($this->directory);
	}
}
