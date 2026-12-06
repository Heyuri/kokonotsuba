<?php

namespace Koko\Tests\Framework;

use Kokonotsuba\database\filter\filterSet;
use Kokonotsuba\database\query\compileContext;
use Kokonotsuba\database\query\conditionGroup;
use Kokonotsuba\database\query\sqlBinder;

/**
 * Compiles a filterSet's conditions on their own, so unit tests can read the SQL and parameters
 * apply() adds to a builder without a schema or a database.
 */
final class FilterCompiler {
	/**
	 * Apply the rules to an empty group and compile it shape-only.
	 *
	 * @param filterSet $set Rules.
	 * @param array<string, mixed> $filters Filter values.
	 * @param string $alias Table alias ('' for none).
	 * @param string $prefix Placeholder prefix.
	 * @return array{0: string, 1: array<string, mixed>} "(...)" or "1=1", and its parameters.
	 */
	public static function compile(filterSet $set, array $filters, string $alias = '', string $prefix = 'f'): array {
		// the conditions apply() would add to a builder
		$where = new conditionGroup();
		$set->apply($where, $filters, $alias);

		// any alias, columns checked for form only
		$ctx = compileContext::shapeOnly(new sqlBinder($prefix));

		return [$where->compile($ctx), $ctx->binder->params()];
	}
}
