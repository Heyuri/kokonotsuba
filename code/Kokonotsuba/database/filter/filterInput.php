<?php

namespace Kokonotsuba\database\filter;

/** Shared cleaning of raw filter input. */
final class filterInput {
	/**
	 * Non-empty trimmed string, or null.
	 *
	 * @param array<string, mixed> $filters Filter values.
	 * @param string $key Key.
	 * @return string|null
	 */
	public static function text(array $filters, string $key): ?string {
		$value = $filters[$key] ?? null;

		// only strings count
		if (!is_string($value)) {
			return null;
		}

		$value = trim($value);

		return $value === '' ? null : $value;
	}

	/**
	 * List value: an array as-is (keys dropped), a string split on spaces, anything else empty.
	 *
	 * @param mixed $value Raw value.
	 * @return array<int, string>
	 */
	public static function list(mixed $value): array {
		// space separated string from a query string
		if (is_string($value)) {
			$value = explode(' ', $value);
		}

		// anything else is no selection
		if (!is_array($value)) {
			return [];
		}

		return array_values(array_filter(array_map(self::scalarString(...), $value), static fn(string $item): bool => $item !== ''));
	}

	/**
	 * Integer list: numeric entries only, as ints.
	 *
	 * @param array<string, mixed> $filters Filter values.
	 * @param string $key Key.
	 * @return int[]
	 */
	public static function intList(array $filters, string $key): array {
		$numeric = array_filter(self::list($filters[$key] ?? null), 'is_numeric');

		return array_values(array_map('intval', $numeric));
	}

	/**
	 * Trimmed string form of a list item; non-scalars become ''.
	 *
	 * @param mixed $item Item.
	 * @return string
	 */
	private static function scalarString(mixed $item): string {
		return is_scalar($item) ? trim((string)$item) : '';
	}

	/**
	 * A calendar date typed as YYYY-MM-DD (an HTML date input), or null when absent or malformed.
	 *
	 * @param array<string, mixed> $filters Cleaned filter values.
	 * @param string $key Filter key.
	 * @return string|null
	 */
	public static function date(array $filters, string $key): ?string {
		$text = self::text($filters, $key);

		// shape first: four digit year, two digit month and day
		if ($text === null || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $text, $parts)) {
			return null;
		}

		// then a day that exists
		return checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]) ? $text : null;
	}
}
