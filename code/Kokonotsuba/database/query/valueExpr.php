<?php

namespace Kokonotsuba\database\query;

/** A bound value. */
final class valueExpr implements sqlExpr {
	/**
	 * @param mixed $value Scalar or null.
	 */
	public function __construct(private readonly mixed $value) {}

	/**
	 * @param compileContext $ctx Statement being compiled.
	 * @return string Placeholder.
	 */
	public function compile(compileContext $ctx): string {
		return $ctx->binder->bind($this->value);
	}
}
