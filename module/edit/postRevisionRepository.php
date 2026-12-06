<?php

namespace Kokonotsuba\Modules\edit;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;

/**
 * A post's edit history: what it said before each edit.
 *
 * Table structure
 * id INT AUTO_INCREMENT PRIMARY KEY,
 * post_uid INT NOT NULL,
 * boardUID INT NOT NULL,
 * edited_by INT NULL,          -- NULL when the poster edited it themselves
 * edited_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP NOT NULL,
 * name, tripcode, secure_tripcode, email, sub, tag VARCHAR NULL,
 * com TEXT NULL
 */
class postRevisionRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $revisionTable,
		private readonly string $accountTable
	) {
		parent::__construct($databaseConnection, $revisionTable);
		self::validateTableName($this->accountTable);
	}

	/**
	 * Record what a post said before an edit.
	 *
	 * @param array<string, mixed> $values The post's name, email, sub, com and tag as stored.
	 * @return int The new revision's id.
	 */
	public function insertRevision(int $postUid, int $boardUid, ?int $editedBy, array $values): int {
		$this->insert([
			'post_uid' => $postUid,
			'boardUID' => $boardUid,
			'edited_by' => $editedBy,
			'name' => $values['name'] ?? null,
			'tripcode' => $values['tripcode'] ?? null,
			'secure_tripcode' => $values['secure_tripcode'] ?? null,
			'email' => $values['email'] ?? null,
			'sub' => $values['sub'] ?? null,
			'com' => $values['com'] ?? null,
			'tag' => $values['tag'] ?? null,
		]);

		return (int)$this->lastInsertId();
	}

	/**
	 * Every revision of a post, newest first, carrying the editor's name.
	 *
	 * @return array[] Revision rows.
	 */
	public function getRevisionsForPost(int $postUid): array {
		// every revision of the post, newest first
		return $this->revisionsWithEditor()
			->where('r.post_uid', $postUid)
			->orderBy('r.edited_at', 'DESC')
			->orderBy('r.id', 'DESC')
			->get();
	}

	/**
	 * One revision by its primary key.
	 *
	 * @return array|false The row, or false when there is no such revision.
	 */
	public function getRevisionById(int $revisionId): array|false {
		// one revision by id
		return $this->revisionsWithEditor()
			->where('r.id', $revisionId)
			->first();
	}

	/**
	 * Builder over revisions (alias r) with the editing account's username.
	 *
	 * @return queryBuilder
	 */
	private function revisionsWithEditor(): queryBuilder {
		return $this->from(null, 'r')
			->select('r.*')
			->selectAs('a.username', 'edited_by_username')
			->leftJoin($this->accountTable, 'a', 'a.id', '=', 'r.edited_by');
	}

	/**
	 * The newest edit of each post, for marking edited posts on a page.
	 *
	 * @param int[] $postUids
	 * @return array<int, array{edited_at: string, edited_by: ?int}> Keyed by post uid; posts never edited are absent.
	 */
	public function getLatestEditsForPosts(array $postUids): array {
		if ($postUids === []) {
			return [];
		}

		$postUids = array_values(array_map('intval', $postUids));

		// revisions table, aliased for the outer query
		$query = $this->from(null, 'r');

		// newest revision id of each post
		$latestIds = $query->sub($this->table)
			->select(sql::max('id'))
			->whereIn('post_uid', $postUids)
			->groupBy('post_uid');

		// the newest revision rows
		$rows = $query
			->select('r.post_uid', 'r.edited_at', 'r.edited_by')
			->whereIn('r.id', $latestIds)
			->get();

		$edits = [];
		foreach ($rows as $row) {
			$edits[(int)$row['post_uid']] = [
				'edited_at' => (string)$row['edited_at'],
				'edited_by' => $row['edited_by'] === null ? null : (int)$row['edited_by'],
			];
		}

		return $edits;
	}

	/** How many revisions a post has, for deciding whether to offer the history at all. */
	public function countRevisionsForPost(int $postUid): int {
		return $this->countBy('post_uid', $postUid);
	}
}
