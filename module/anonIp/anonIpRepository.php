<?php

namespace Kokonotsuba\Modules\anonIp;

require_once __DIR__ . '/anonIpTarget.php';

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;
use Kokonotsuba\database\query\sqlExpr;
use Kokonotsuba\ip\ipAnonymizer;

/**
 * Applies anonymization to one anonIpTarget at a time.
 *
 * A row counts as already done when a hashed column holds exactly ipAnonymizer::HASH_LENGTH
 * lowercase hex characters, or when a cleared column is empty, so every operation is idempotent
 * and a re-run costs only the scan.
 *
 * The primary table is the posts table because that is the schema's main IP store, but no
 * operation here uses it: each one names its own table through the target it is given.
 */
class anonIpRepository extends baseRepository {

	public function __construct(
		databaseConnection $databaseConnection,
		string $postTable,
		private readonly ipAnonymizer $anonymizer,
	) {
		parent::__construct($databaseConnection, $postTable);
	}

	/**
	 * Rows in the target still holding an address, optionally limited to those older than
	 * the cutoff.
	 *
	 * @param anonIpTarget $target Column to inspect.
	 * @param string|null  $cutoff MySQL datetime (Y-m-d H:i:s), or null for every row.
	 * @return int
	 */
	public function countPending(anonIpTarget $target, ?string $cutoff): int {
		return $this->pendingRows($target, $cutoff)->count();
	}

	/**
	 * Anonymize the target, optionally limited to rows older than the cutoff.
	 *
	 * @param anonIpTarget $target Column to rewrite.
	 * @param string|null  $cutoff MySQL datetime (Y-m-d H:i:s), or null for every row.
	 * @return int Rows changed.
	 */
	public function anonymize(anonIpTarget $target, ?string $cutoff): int {
		// rows first, so an unageable target fails before the salt is checked
		$rows = $this->pendingRows($target, $cutoff);

		// the value written depends on the mode
		$replacement = $target->mode === anonIpTarget::MODE_CLEAR
			? sql::value($target->clearTo)
			: $this->anonymizer->hashColumnExpr($target->ipColumn);

		return $rows->update([$target->ipColumn => $replacement]);
	}

	/**
	 * The rows shared by the count and the update: not already done, within the target's own
	 * guard, and older than the cutoff when one was given.
	 *
	 * @param anonIpTarget $target Column being anonymized.
	 * @param string|null  $cutoff MySQL datetime, or null for every row.
	 * @return queryBuilder
	 */
	private function pendingRows(anonIpTarget $target, ?string $cutoff): queryBuilder {
		$query = $this->from($target->table)->whereExpr($this->pendingCondition($target));

		// the target's own restriction
		if ($target->guard !== null) {
			$query->whereExpr($target->guard);
		}

		// age limit
		if ($cutoff !== null) {
			$this->applyCutoff($query, $target, $cutoff);
		}

		return $query;
	}

	/**
	 * Limit the query to rows older than the cutoff.
	 *
	 * @param queryBuilder $query  Query on the target's table.
	 * @param anonIpTarget $target Target being run.
	 * @param string       $cutoff MySQL datetime.
	 * @return void
	 */
	private function applyCutoff(queryBuilder $query, anonIpTarget $target, string $cutoff): void {
		// a target without a date only goes in a full run
		if (!$target->canBeAged()) {
			throw new \LogicException("Target '{$target->key}' cannot be filtered by age.");
		}

		$target->age->apply($query, $cutoff);
	}

	/**
	 * Rows this target has not dealt with yet.
	 *
	 * @param anonIpTarget $target Target being run.
	 * @return sqlExpr
	 */
	private function pendingCondition(anonIpTarget $target): sqlExpr {
		$column = $target->ipColumn;

		// hashed: anything not already a hash
		if ($target->mode !== anonIpTarget::MODE_CLEAR) {
			return ipAnonymizer::notAnonymizedExpr($column);
		}

		// cleared to NULL: NULL never compares equal, so it needs its own test
		if ($target->clearTo === null) {
			return sql::op($column, 'IS NOT', sql::keyword('NULL'));
		}

		// cleared to a value: anything else, NULL included
		return sql::op(sql::op($column, 'IS', sql::keyword('NULL')), 'OR', sql::op($column, '<>', sql::value($target->clearTo)));
	}
}
