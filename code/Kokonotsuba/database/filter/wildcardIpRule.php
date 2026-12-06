<?php

namespace Kokonotsuba\database\filter;

use Kokonotsuba\database\query\conditionGroup;

/** IP address with * wildcards, matched by LIKE (indexed) or REGEXP. Malformed input is ignored. */
final class wildcardIpRule implements filterRule {
	/** Longest accepted pattern: a full IPv6 address with an IPv4 tail is 45 characters. */
	private const MAX_LENGTH = 45;

	/**
	 * @param string $key Request key.
	 * @param string $column Column.
	 * @param bool $regexp Match with REGEXP instead of LIKE.
	 */
	public function __construct(private readonly string $key, private readonly string $column, private readonly bool $regexp = false) {}

	/** @return array<string, bool> */
	public function keys(): array {
		return [$this->key => false];
	}

	/**
	 * @param conditionGroup $where Where to add the condition.
	 * @param array<string, mixed> $filters Cleaned filter values.
	 * @param string $alias Column alias.
	 * @return void
	 */
	public function apply(conditionGroup $where, array $filters, string $alias): void {
		$ip = filterInput::text($filters, $this->key);

		// only digits, dots, colons, hex letters and *, no longer than an address
		if ($ip === null || strlen($ip) > self::MAX_LENGTH || !preg_match('/^[\d.*:a-fA-F]+$/D', $ip)) {
			return;
		}

		// runs of * are one wildcard: stacked .* only adds backtracking
		$ip = preg_replace('/\*+/', '*', $ip);

		$column = filterSet::qualify($alias, $this->column);

		// REGEXP: anchored, everything literal but *
		if ($this->regexp) {
			$where->where($column, 'REGEXP', '^' . str_replace('\*', '.*', preg_quote($ip, '/')) . '$');
			return;
		}

		$where->where($column, 'LIKE', likePattern::escape($ip));
	}
}
