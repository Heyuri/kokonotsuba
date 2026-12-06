<?php

namespace Kokonotsuba\database\query;

/** CASE WHEN ... THEN ... ELSE ... END. */
final class caseExpr implements sqlExpr {
	/** @var array<int, array{0: sqlExpr, 1: sqlExpr}> */
	private array $whens = [];

	private ?sqlExpr $else = null;

	/**
	 * Add a branch.
	 *
	 * @param sqlExpr $condition Condition.
	 * @param sqlExpr $result Result when it holds.
	 * @return static
	 */
	public function when(sqlExpr $condition, sqlExpr $result): static {
		$this->whens[] = [$condition, $result];

		return $this;
	}

	/**
	 * Set the fallback.
	 *
	 * @param sqlExpr $result Result when no branch holds.
	 * @return static
	 */
	public function else(sqlExpr $result): static {
		$this->else = $result;

		return $this;
	}

	/**
	 * @param compileContext $ctx Statement being compiled.
	 * @return string CASE expression.
	 */
	public function compile(compileContext $ctx): string {
		// a CASE needs at least one branch
		if ($this->whens === []) {
			throw new \LogicException('CASE without WHEN');
		}

		$sql = 'CASE';

		// branches
		foreach ($this->whens as [$condition, $result]) {
			$sql .= ' WHEN ' . $condition->compile($ctx) . ' THEN ' . $result->compile($ctx);
		}

		// fallback
		if ($this->else !== null) {
			$sql .= ' ELSE ' . $this->else->compile($ctx);
		}

		return $sql . ' END';
	}
}
