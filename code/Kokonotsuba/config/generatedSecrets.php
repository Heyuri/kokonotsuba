<?php

namespace Kokonotsuba\config;

use RuntimeException;

/**
 * Secrets an install left at globalconfig's public defaults (IDSEED 'setrandom', an empty
 * TRIPSALT), replaced by random values generated once and kept in global/generatedSecrets.php.
 *
 * A public seed lets anyone turn poster IDs back into IPv4 addresses and forge visitor tokens, so
 * no request runs on one. The file is a PHP script returning an array, so it prints nothing even
 * if the web server were to run it. A value set in siteSettings.php always wins.
 */
final class generatedSecrets {
	/** Secret keys and the values that mean "never set". */
	private const PLACEHOLDERS = [
		'IDSEED' => ['', 'setrandom'],
		'TRIPSALT' => [''],
	];

	/** Random bytes per generated secret. */
	private const SECRET_BYTES = 32;

	/** @var array<string, array<string, string>> */
	private static array $cache = [];

	/**
	 * Replace every placeholder secret in the config with its generated value.
	 *
	 * @param array<string, mixed> $config Global config after siteSettings.
	 * @param string $path Where the generated secrets are kept.
	 * @return array<string, mixed> The config with real secrets.
	 * @throws RuntimeException When a secret is needed and the file cannot be written.
	 */
	public static function fill(array $config, string $path): array {
		// keys still holding a public default
		$missing = self::placeholderKeys($config);

		if ($missing === []) {
			return $config;
		}

		// the persisted values, generated on first need
		$secrets = self::secretsFor($path, $missing);

		return array_replace($config, array_intersect_key($secrets, array_flip($missing)));
	}

	/**
	 * Keys of the config whose value is a placeholder.
	 *
	 * @param array<string, mixed> $config Global config.
	 * @return string[]
	 */
	public static function placeholderKeys(array $config): array {
		$missing = [];

		foreach (self::PLACEHOLDERS as $key => $placeholders) {
			$missing = self::collectIfPlaceholder($missing, $key, (string)($config[$key] ?? ''), $placeholders);
		}

		return $missing;
	}

	/** Forget cached reads, for tests. */
	public static function forget(): void {
		self::$cache = [];
	}

	/**
	 * Append $key to $missing when its value is one of the placeholders.
	 *
	 * @param string[] $missing Keys found so far.
	 * @param string $key Config key.
	 * @param string $value Its current value.
	 * @param string[] $placeholders Values meaning "never set".
	 * @return string[]
	 */
	private static function collectIfPlaceholder(array $missing, string $key, string $value, array $placeholders): array {
		if (in_array(trim($value), $placeholders, true)) {
			$missing[] = $key;
		}

		return $missing;
	}

	/**
	 * The generated secrets holding at least the given keys, reading the file or writing it.
	 *
	 * @param string $path Secrets file.
	 * @param string[] $keys Keys that must be present.
	 * @return array<string, string>
	 */
	private static function secretsFor(string $path, array $keys): array {
		// already read this request
		$cached = self::$cache[$path] ?? [];

		if (self::hasAll($cached, $keys)) {
			return $cached;
		}

		return self::$cache[$path] = self::readOrGenerate($path, $keys);
	}

	/**
	 * Under an exclusive lock, read the file and add any key it lacks. Two first requests racing
	 * therefore agree on one value.
	 *
	 * @param string $path Secrets file.
	 * @param string[] $keys Keys that must be present.
	 * @return array<string, string>
	 * @throws RuntimeException When the file cannot be locked or written.
	 */
	private static function readOrGenerate(string $path, array $keys): array {
		// lock file beside the secrets
		$lock = @fopen($path . '.lock', 'c');

		if ($lock === false || !flock($lock, LOCK_EX)) {
			throw self::unwritable($path);
		}

		try {
			// whatever is stored, plus what is missing
			$stored = self::readFile($path);
			$secrets = self::withGenerated($stored, $keys);

			// only write when something was added
			if ($secrets !== $stored) {
				self::writeFile($path, $secrets);
			}

			return $secrets;
		} finally {
			flock($lock, LOCK_UN);
			fclose($lock);
		}
	}

	/**
	 * The secrets with a fresh random value for every key they lack.
	 *
	 * @param array<string, string> $secrets Stored secrets.
	 * @param string[] $keys Keys that must be present.
	 * @return array<string, string>
	 */
	private static function withGenerated(array $secrets, array $keys): array {
		foreach ($keys as $key) {
			$secrets[$key] ??= bin2hex(random_bytes(self::SECRET_BYTES));
		}

		return $secrets;
	}

	/**
	 * Whether every key is present.
	 *
	 * @param array<string, string> $secrets Secrets.
	 * @param string[] $keys Keys.
	 * @return bool
	 */
	private static function hasAll(array $secrets, array $keys): bool {
		return array_diff($keys, array_keys($secrets)) === [];
	}

	/**
	 * The stored secrets; empty when the file does not exist yet.
	 *
	 * @param string $path Secrets file.
	 * @return array<string, string>
	 */
	private static function readFile(string $path): array {
		// nothing generated yet
		if (!is_file($path)) {
			return [];
		}

		$values = include $path;

		// keep only string values of known keys
		return is_array($values) ? array_map('strval', array_intersect_key($values, self::PLACEHOLDERS)) : [];
	}

	/**
	 * Write the secrets atomically, readable by the owner only.
	 *
	 * @param string $path Secrets file.
	 * @param array<string, string> $secrets Secrets.
	 * @return void
	 * @throws RuntimeException When the file cannot be written.
	 */
	private static function writeFile(string $path, array $secrets): void {
		// a PHP file that returns the array and prints nothing
		$contents = "<?php\n// Generated once by Kokonotsuba: the install had no IDSEED/TRIPSALT of its own.\n"
			. "// Never change these once posts exist, or poster IDs and secure tripcodes change.\n"
			. 'return ' . var_export($secrets, true) . ";\n";

		$temporary = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';

		// write beside it, then swap in
		$written = @file_put_contents($temporary, $contents) !== false
			&& @chmod($temporary, 0600)
			&& @rename($temporary, $path);

		if (!$written) {
			@unlink($temporary);
			throw self::unwritable($path);
		}
	}

	/**
	 * The error for an install that cannot keep generated secrets.
	 *
	 * @param string $path Secrets file.
	 * @return RuntimeException
	 */
	private static function unwritable(string $path): RuntimeException {
		return new RuntimeException(
			'IDSEED or TRIPSALT is still the public default and ' . $path . ' cannot be written. '
			. 'Set both to long random values in global/siteSettings.php.'
		);
	}
}
