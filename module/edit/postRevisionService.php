<?php

namespace Kokonotsuba\Modules\edit;

require_once __DIR__ . '/postRevisionRepository.php';

use Kokonotsuba\post\Post;

/**
 * The post edit history, and putting a piece of it back.
 *
 * A revision is what the post said the moment before an edit, so the newest one is the state the
 * last edit replaced, not the state the post is in now. Restoring a revision is itself an edit
 * and records one of its own, which is what makes a restore undoable rather than a one-way door.
 *
 * Only the text a post carries is versioned. Attachments are not: dropping one already goes
 * through the deleted-posts machinery, which owns purgatory and its own restore.
 */
final class postRevisionService {
	/** The post columns a revision holds. */
	public const VERSIONED_FIELDS = ['name', 'email', 'sub', 'com', 'tag'];

	/** Trip columns a revision holds; NULL in a revision recorded before trips were kept. */
	public const VERSIONED_TRIP_FIELDS = ['tripcode', 'secure_tripcode'];

	public function __construct(private readonly postRevisionRepository $repository) {}

	/**
	 * Snapshot a post before an edit changes it.
	 *
	 * @param int|null $editedBy Staff account making the edit, null when the poster made it.
	 * @return int The new revision's id.
	 */
	public function record(Post $post, ?int $editedBy): int {
		return $this->repository->insertRevision(
			$post->getUid(),
			$post->getBoardUID(),
			$editedBy,
			$this->snapshot($post)
		);
	}

	/**
	 * The values a post would be reverted to, as stored.
	 *
	 * @return array<string, mixed>
	 */
	public function snapshot(Post $post): array {
		return [
			'name' => $post->getName(),
			'tripcode' => $post->getTripcode(),
			'secure_tripcode' => $post->getSecureTripcode(),
			'email' => $post->getEmail(),
			'sub' => $post->getSubject(),
			'com' => $post->getComment(),
			'tag' => $post->getTag(),
		];
	}

	/**
	 * The values held by a revision, as an update for the post table.
	 *
	 * @return array<string, mixed>
	 */
	public function valuesOf(array $revision): array {
		$values = [];

		foreach (self::VERSIONED_FIELDS as $field) {
			$values[$field] = $revision[$field] ?? '';
		}

		return $values + $this->tripValuesOf($revision);
	}

	/**
	 * A revision's trips, left out when it predates them so a restore keeps the current trip.
	 *
	 * @param array $revision The revision row.
	 * @return array<string, string>
	 */
	private function tripValuesOf(array $revision): array {
		// only the trip columns the revision holds a value for
		$tripFields = array_flip(self::VERSIONED_TRIP_FIELDS);

		return array_filter(array_intersect_key($revision, $tripFields), 'is_string');
	}

	/** @return array[] Every revision of a post, newest first. */
	public function getRevisionsForPost(int $postUid): array {
		return $this->repository->getRevisionsForPost($postUid);
	}

	public function getRevisionById(int $revisionId): array|false {
		return $this->repository->getRevisionById($revisionId);
	}

	/**
	 * @param int[] $postUids
	 * @return array<int, array{edited_at: string, edited_by: ?int}> Each edited post's newest edit, by uid.
	 */
	public function getLatestEditsForPosts(array $postUids): array {
		return $this->repository->getLatestEditsForPosts($postUids);
	}

	public function countRevisionsForPost(int $postUid): int {
		return $this->repository->countRevisionsForPost($postUid);
	}
}
