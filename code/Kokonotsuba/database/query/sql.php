<?php

namespace Kokonotsuba\database\query;

/**
 * Factory for expressions.
 *
 * In these helpers a plain string is always a column reference; values must be wrapped with
 * sql::value() and are then bound. Nothing here accepts SQL text.
 */
final class sql {
	/**
	 * Column reference or expression as an expression.
	 *
	 * @param sqlExpr|string $expression Expression, or a column reference.
	 * @return sqlExpr
	 */
	public static function expr(sqlExpr|string $expression): sqlExpr {
		return $expression instanceof sqlExpr ? $expression : new columnExpr($expression);
	}

	/**
	 * Column reference.
	 *
	 * @param string $reference "col", "alias.col", "alias.*" or "*".
	 * @return columnExpr
	 */
	public static function col(string $reference): columnExpr {
		return new columnExpr($reference);
	}

	/**
	 * Bound value; an sqlExpr passes through.
	 *
	 * @param mixed $value Scalar, null or sqlExpr.
	 * @return sqlExpr
	 */
	public static function value(mixed $value): sqlExpr {
		return $value instanceof sqlExpr ? $value : new valueExpr($value);
	}

	/**
	 * Allowlisted keyword (NULL, time unit, cast type).
	 *
	 * @param string $keyword Keyword.
	 * @return keywordExpr
	 */
	public static function keyword(string $keyword): keywordExpr {
		return new keywordExpr($keyword);
	}

	/**
	 * Integer written into the SQL, for arguments MariaDB will not bind (CURRENT_TIMESTAMP(3)).
	 *
	 * @param int $value Integer.
	 * @return literalIntExpr
	 */
	public static function literalInt(int $value): literalIntExpr {
		return new literalIntExpr($value);
	}

	/**
	 * Allowlisted function call; string arguments are column references.
	 *
	 * @param string $name Function name.
	 * @param sqlExpr|string ...$args Arguments.
	 * @return funcExpr
	 */
	public static function fn(string $name, sqlExpr|string ...$args): funcExpr {
		return new funcExpr($name, self::exprs($args));
	}

	/**
	 * COUNT(*) or COUNT(expr).
	 *
	 * @param sqlExpr|string $expression Column reference, expression or "*".
	 * @return funcExpr
	 */
	public static function count(sqlExpr|string $expression = '*'): funcExpr {
		return new funcExpr('COUNT', [self::expr($expression)]);
	}

	/**
	 * COUNT(DISTINCT expr).
	 *
	 * @param sqlExpr|string $expression Column reference or expression.
	 * @return funcExpr
	 */
	public static function countDistinct(sqlExpr|string $expression): funcExpr {
		return new funcExpr('COUNT', [self::expr($expression)], true);
	}

	/**
	 * MAX(expr).
	 *
	 * @param sqlExpr|string $expression Column reference or expression.
	 * @return funcExpr
	 */
	public static function max(sqlExpr|string $expression): funcExpr {
		return new funcExpr('MAX', [self::expr($expression)]);
	}

	/**
	 * MIN(expr).
	 *
	 * @param sqlExpr|string $expression Column reference or expression.
	 * @return funcExpr
	 */
	public static function min(sqlExpr|string $expression): funcExpr {
		return new funcExpr('MIN', [self::expr($expression)]);
	}

	/**
	 * SUM(expr).
	 *
	 * @param sqlExpr|string $expression Column reference or expression.
	 * @return funcExpr
	 */
	public static function sum(sqlExpr|string $expression): funcExpr {
		return new funcExpr('SUM', [self::expr($expression)]);
	}

	/**
	 * COALESCE(...); string arguments are column references.
	 *
	 * @param sqlExpr|string ...$args Arguments.
	 * @return funcExpr
	 */
	public static function coalesce(sqlExpr|string ...$args): funcExpr {
		return new funcExpr('COALESCE', self::exprs($args));
	}

	/**
	 * NOW().
	 *
	 * @return funcExpr
	 */
	public static function now(): funcExpr {
		return new funcExpr('NOW');
	}

	/**
	 * VALUES(col) inside ON DUPLICATE KEY UPDATE: the value the insert tried to write.
	 *
	 * @param string $column Column name.
	 * @return funcExpr
	 */
	public static function inserted(string $column): funcExpr {
		return new funcExpr('VALUES', [new columnExpr($column)]);
	}

	/**
	 * Binary operation; string operands are column references.
	 *
	 * @param sqlExpr|string $left Left side.
	 * @param string $operator Allowlisted operator.
	 * @param sqlExpr|string $right Right side.
	 * @return binaryExpr
	 */
	public static function op(sqlExpr|string $left, string $operator, sqlExpr|string $right): binaryExpr {
		return new binaryExpr(self::expr($left), $operator, self::expr($right));
	}

	/**
	 * column + amount (counters).
	 *
	 * @param string $column Column reference.
	 * @param int $amount Amount, may be negative.
	 * @return binaryExpr
	 */
	public static function increment(string $column, int $amount = 1): binaryExpr {
		return new binaryExpr(new columnExpr($column), '+', new valueExpr($amount));
	}

	/**
	 * NOT expr.
	 *
	 * @param sqlExpr $expression Expression.
	 * @return unaryExpr
	 */
	public static function not(sqlExpr $expression): unaryExpr {
		return new unaryExpr('NOT', $expression);
	}

	/**
	 * Empty CASE to add branches to.
	 *
	 * @return caseExpr
	 */
	public static function case(): caseExpr {
		return new caseExpr();
	}

	/**
	 * CAST(expr AS type).
	 *
	 * @param sqlExpr|string $expression Column reference or expression.
	 * @param string $type Allowlisted type keyword.
	 * @return castExpr
	 */
	public static function cast(sqlExpr|string $expression, string $type): castExpr {
		return new castExpr(self::expr($expression), new keywordExpr($type));
	}

	/**
	 * INTERVAL n UNIT with a bound amount.
	 *
	 * @param int|sqlExpr $amount Amount.
	 * @param string $unit Time unit.
	 * @return intervalExpr
	 */
	public static function interval(int|sqlExpr $amount, string $unit): intervalExpr {
		return new intervalExpr(self::value($amount), new keywordExpr($unit));
	}

	/**
	 * MATCH (cols) AGAINST (search IN BOOLEAN MODE).
	 *
	 * @param string[] $columns Column references.
	 * @param string $search Boolean-mode search string (bound).
	 * @return matchExpr
	 */
	public static function match(array $columns, string $search): matchExpr {
		$columnExprs = array_map(static fn(string $column): columnExpr => new columnExpr($column), array_values($columns));

		return new matchExpr($columnExprs, new valueExpr($search));
	}

	/**
	 * Window function: fn() OVER (...).
	 *
	 * @param funcExpr $function Function.
	 * @return windowExpr
	 */
	public static function over(funcExpr $function): windowExpr {
		return new windowExpr($function);
	}

	/**
	 * UNION ALL of select builders, usable as a derived table (from()/join()).
	 *
	 * @param queryBuilder ...$selects Selects with matching column lists.
	 * @return unionExpr
	 */
	public static function unionAll(queryBuilder ...$selects): unionExpr {
		return new unionExpr($selects, true);
	}

	/**
	 * UNION (distinct) of select builders.
	 *
	 * @param queryBuilder ...$selects Selects with matching column lists.
	 * @return unionExpr
	 */
	public static function union(queryBuilder ...$selects): unionExpr {
		return new unionExpr($selects, false);
	}

	/**
	 * Compile a comma separated list.
	 *
	 * @param sqlExpr[] $expressions Expressions.
	 * @param compileContext $ctx Statement being compiled.
	 * @return string
	 */
	public static function compileList(array $expressions, compileContext $ctx): string {
		$compiled = [];

		// in order, so placeholders follow the text
		foreach ($expressions as $expression) {
			$compiled[] = $expression->compile($ctx);
		}

		return implode(', ', $compiled);
	}

	/**
	 * Compile ORDER BY terms.
	 *
	 * @param array<int, array{0: sqlExpr, 1: string}> $orders Expression and direction pairs.
	 * @param compileContext $ctx Statement being compiled.
	 * @return string
	 */
	public static function compileOrders(array $orders, compileContext $ctx): string {
		$compiled = [];

		// expression then direction
		foreach ($orders as [$expression, $direction]) {
			$compiled[] = $expression->compile($ctx) . ' ' . $direction;
		}

		return implode(', ', $compiled);
	}

	/**
	 * Fold a sort direction to ASC or DESC.
	 *
	 * @param string $direction Direction, any case.
	 * @return string
	 */
	public static function direction(string $direction): string {
		return strtoupper($direction) === 'DESC' ? 'DESC' : 'ASC';
	}

	/**
	 * Map arguments to expressions.
	 *
	 * @param array<int, sqlExpr|string> $args Arguments.
	 * @return sqlExpr[]
	 */
	private static function exprs(array $args): array {
		return array_map([self::class, 'expr'], array_values($args));
	}
}
