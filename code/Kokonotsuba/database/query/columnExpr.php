<?php

namespace Kokonotsuba\database\query;

/** Column reference written in code: "col", "alias.col", "alias.*" or "*". */
final class columnExpr implements sqlExpr {
	/**
	 * @param string $reference Column reference.
	 */
	public function __construct(private readonly string $reference) {}

	/**
	 * @param compileContext $ctx Statement being compiled.
	 * @return string Quoted column.
	 */
	public function compile(compileContext $ctx): string {
		return $ctx->column($this->reference);
	}
}
