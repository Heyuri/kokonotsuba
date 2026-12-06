<?php

namespace Kokonotsuba\Modules\soudane;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\sql;
use Kokonotsuba\ip\ipAnonymizer;

/** Repository for soudane (yeah/nope) vote records. */
class soudaneRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $soudaneTable
	) {
		parent::__construct($databaseConnection, $soudaneTable);
	}

	/**
	 * Insert a vote record for the given post and IP address.
	 *
	 * @param int    $postUid   UID of the post being voted on.
	 * @param string $ipAddress IP address of the voter.
	 * @param bool   $isYeah    True for a yeah vote, false for a nope vote.
	 * @return void
	 */
	public function insertVote(int $postUid, string $ipAddress, bool $isYeah): void {
		$this->insert([
			'post_uid' => $postUid,
			'ip_address' => $ipAddress,
			'yeah' => (int)$isYeah,
		]);
	}

	/**
	 * Fetch all vote records for a post of the given type.
	 *
	 * @param int  $postUid UID of the post.
	 * @param bool $isYeah  True to fetch yeah votes, false for nope votes.
	 * @return array|false Array of vote rows, or false if none.
	 */
	public function fetchVotes(int $postUid, bool $isYeah): false|array {
		// every vote of this type on the post
		return $this->from()
			->select('post_uid', 'ip_address', 'yeah')
			->where('post_uid', $postUid)
			->where('yeah', (int)$isYeah)
			->get();
	}
	
	/**
	 * Delete a vote record for the given post, IP address, and type.
	 *
	 * @param int    $postUid   UID of the post.
	 * @param string $ipAddress IP address of the voter.
	 * @param bool   $isYeah    True for a yeah vote, false for a nope vote.
	 * @return void
	 */
	public function deleteVote(int $postUid, string $ipAddress, bool $isYeah): void {
		// the address as cast, or its anonymized form
		$ipForms = [$ipAddress, $this->anonymizedForm($ipAddress)];

		// drop one matching vote
		$this->from()
			->where('post_uid', $postUid)
			->whereIn('ip_address', $ipForms)
			->where('yeah', (int)$isYeah)
			->limit(1)
			->delete();
	}

	/**
	 * Delete all but the oldest of one voter's votes of a type on a post, so a race between two
	 * requests that both saw no vote still leaves one.
	 *
	 * @param int    $postUid   UID of the post.
	 * @param string $ipAddress IP address of the voter.
	 * @param bool   $isYeah    True for a yeah vote, false for a nope vote.
	 * @return void
	 */
	public function deleteDuplicateVotes(int $postUid, string $ipAddress, bool $isYeah): void {
		// this voter's rows, oldest first
		$ids = $this->from()
			->select('id')
			->where('post_uid', $postUid)
			->whereIn('ip_address', [$ipAddress, $this->anonymizedForm($ipAddress)])
			->where('yeah', (int)$isYeah)
			->orderBy('id')
			->get() ?: [];

		// every row after the first
		$extraIds = array_slice(array_map('intval', array_column($ids, 'id')), 1);

		// nothing duplicated
		if ($extraIds === []) {
			return;
		}

		$this->from()->whereIn('id', $extraIds)->delete();
	}

	/**
	 * Fetch paginated votes for a specific post.
	 *
	 * @param int $postUid UID of the post.
	 * @param int $limit   Number of rows per page.
	 * @param int $offset  Row offset.
	 * @return array Array of vote rows.
	 */
	public function fetchVotesPaginated(int $postUid, int $limit, int $offset): array {
		// one page of the post's votes, newest first
		return $this->from()
			->select('id', 'post_uid', 'ip_address', 'yeah', 'date_added')
			->where('post_uid', $postUid)
			->orderBy('date_added', 'DESC')
			->limit($limit, $offset)
			->get();
	}

	/**
	 * Count total votes for a specific post.
	 *
	 * @param int $postUid UID of the post.
	 * @return int Total number of votes.
	 */
	public function countVotesForPost(int $postUid): int {
		return $this->from()->where('post_uid', $postUid)->count();
	}

	/**
	 * Delete votes by their IDs.
	 *
	 * @param array $ids Array of vote IDs to delete.
	 * @return void
	 */
	public function deleteByIds(array $ids): void {
		$this->deleteWhereIn('id', $ids);
	}

	/**
	 * Get the vote count for each of the given post UIDs.
	 *
	 * @param array $postUids Array of post UIDs to aggregate.
	 * @param bool  $isYeah   True to count yeah votes, false for nope votes.
	 * @return array|false Rows with post_uid and vote_count columns, or false if none.
	 */
	public function getVoteCountsByPostUids(array $postUids, bool $isYeah): false|array {
		// votes of this type per post
		return $this->from()
			->select('post_uid')
			->selectAs(sql::count(), 'vote_count')
			->whereIn('post_uid', $postUids)
			->where('yeah', (int)$isYeah)
			->groupBy('post_uid')
			->get();
	}

	/**
	 * The form this address takes once anonymized, so a lookup matches a vote whether it was
	 * cast before or after the anonymizer ran. Falls back to the address itself when no salt is
	 * configured, since nothing has been anonymized in that case.
	 */
	private function anonymizedForm(string $ipAddress): string {
		$forms = ipAnonymizer::fromSettings()->storedForms($ipAddress);

		return end($forms);
	}
}
