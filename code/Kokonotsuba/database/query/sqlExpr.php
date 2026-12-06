<?php

namespace Kokonotsuba\database\query;

/** A piece of SQL that compiles itself; values go through the binder, identifiers through the context. */
interface sqlExpr {
	/**
	 * Compile to SQL.
	 *
	 * @param compileContext $ctx Statement being compiled.
	 * @return string SQL fragment.
	 */
	public function compile(compileContext $ctx): string;
}
