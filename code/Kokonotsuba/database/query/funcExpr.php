<?php

namespace Kokonotsuba\database\query;

/** A call to an allowlisted SQL function. */
final class funcExpr implements sqlExpr {
	/** Functions that may be called. */
	private const ALLOWED = [
		'COUNT', 'MAX', 'MIN', 'SUM', 'AVG', 'COALESCE', 'IFNULL', 'NULLIF', 'IF', 'GREATEST', 'LEAST',
		'CONCAT', 'LOWER', 'UPPER', 'LENGTH', 'CHAR_LENGTH', 'SUBSTRING', 'SUBSTRING_INDEX', 'TRIM', 'LEFT',
		'SHA2', 'HEX', 'INET6_ATON',
		'NOW', 'UTC_TIMESTAMP', 'CURRENT_TIMESTAMP', 'CURDATE', 'CURTIME', 'DATE', 'TIME_TO_SEC',
		'TIMESTAMPDIFF', 'DATE_SUB', 'DATE_ADD', 'FROM_UNIXTIME', 'UNIX_TIMESTAMP',
		'CEIL', 'FLOOR', 'ROUND', 'ABS', 'RAND', 'BIT_COUNT', 'FIND_IN_SET',
		'GET_LOCK', 'RELEASE_LOCK', 'LAST_INSERT_ID', 'VALUES',
		'ROW_NUMBER', 'RANK', 'DENSE_RANK',
	];

	private readonly string $name;

	/**
	 * @param string $name Function name, any case.
	 * @param sqlExpr[] $args Arguments.
	 * @param bool $distinct Prefix the arguments with DISTINCT (aggregates).
	 */
	public function __construct(string $name, private readonly array $args = [], private readonly bool $distinct = false) {
		$name = strtoupper($name);

		// only allowlisted functions
		if (!in_array($name, self::ALLOWED, true)) {
			throw new \InvalidArgumentException('SQL function not allowed');
		}

		$this->name = $name;
	}

	/**
	 * @param compileContext $ctx Statement being compiled.
	 * @return string Function call.
	 */
	public function compile(compileContext $ctx): string {
		$args = sql::compileList($this->args, $ctx);

		return $this->name . '(' . ($this->distinct ? 'DISTINCT ' : '') . $args . ')';
	}
}
