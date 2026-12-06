<?php

namespace Kokonotsuba\database\query;

/** Collects bound values for one statement under unique numbered placeholders. */
final class sqlBinder {
	/** @var array<string, mixed> */
	private array $params = [];

	private int $next = 0;

	/**
	 * @param string $prefix Placeholder prefix, an identifier ("p" gives :p0, :p1, ...).
	 */
	public function __construct(private readonly string $prefix = 'p') {
		compileContext::assertIdentifier($prefix);
	}

	/**
	 * Bind a value and return its placeholder.
	 *
	 * @param mixed $value Scalar or null.
	 * @return string Placeholder such as ":p0".
	 */
	public function bind(mixed $value): string {
		// only scalars and null can be bound
		if (!is_null($value) && !is_scalar($value)) {
			throw new \InvalidArgumentException('Only scalars and null can be bound');
		}

		$name = ':' . $this->prefix . $this->next++;
		$this->params[$name] = $value;

		return $name;
	}

	/**
	 * All bound values, keyed by placeholder.
	 *
	 * @return array<string, mixed>
	 */
	public function params(): array {
		return $this->params;
	}
}
