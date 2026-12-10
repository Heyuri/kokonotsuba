<?php

namespace Kokonotsuba\Modules\antiSpam;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\query\queryBuilder;

/** Records of posts the spam rules refused. */
class spamHitRepository extends baseRepository {
	/**
	 * Store a hit.
	 *
	 * @param array<string, mixed> $row Column => value.
	 * @return int New hit id.
	 */
	public function insertHit(array $row): int {
		// insert returns the new id
		return (int)$this->from()->insert($row);
	}

	/**
	 * Delete hits recorded before a time.
	 *
	 * @param string $cutoff 'Y-m-d H:i:s' on PHP's clock.
	 * @return void
	 */
	public function deleteHitsBefore(string $cutoff): void {
		// everything older than the cutoff
		$this->from()->where('hit_at', '<', $cutoff)->delete();
	}

	/**
	 * One page of hits, newest first.
	 *
	 * @param int      $limit  Hits per page.
	 * @param int      $offset Rows to skip.
	 * @param int|null $ruleId Only this rule's hits, or null for all.
	 * @return array<int, array<string, mixed>>
	 */
	public function getHits(int $limit, int $offset, ?int $ruleId = null): array {
		// newest first, one page
		return $this->hitsQuery($ruleId)->orderBy('id', 'DESC')->limit($limit, $offset)->get();
	}

	/**
	 * Count hits.
	 *
	 * @param int|null $ruleId Only this rule's hits, or null for all.
	 * @return int
	 */
	public function countHits(?int $ruleId = null): int {
		return $this->hitsQuery($ruleId)->count();
	}

	/**
	 * One hit by id.
	 *
	 * @param int $id Hit id.
	 * @return array<string, mixed>|false
	 */
	public function getHit(int $id): array|false {
		return $this->from()->where('id', $id)->first();
	}

	/**
	 * Hits, narrowed to one rule when given.
	 *
	 * @param int|null $ruleId Rule id or null.
	 * @return queryBuilder
	 */
	private function hitsQuery(?int $ruleId): queryBuilder {
		$query = $this->from();

		// one rule's hits only
		if ($ruleId !== null) {
			$query->where('rule_id', $ruleId);
		}

		return $query;
	}
}
