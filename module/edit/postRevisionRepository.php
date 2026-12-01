<?php

namespace Kokonotsuba\Modules\edit;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;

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
		return $this->queryAll(
			"SELECT r.*, a.username AS edited_by_username
				FROM {$this->table} r
				LEFT JOIN {$this->accountTable} a ON a.id = r.edited_by
				WHERE r.post_uid = :post_uid
				ORDER BY r.edited_at DESC, r.id DESC",
			[':post_uid' => $postUid]
		);
	}

	/**
	 * One revision by its primary key.
	 *
	 * @return array|false The row, or false when there is no such revision.
	 */
	public function getRevisionById(int $revisionId): array|false {
		return $this->queryOne(
			"SELECT r.*, a.username AS edited_by_username
				FROM {$this->table} r
				LEFT JOIN {$this->accountTable} a ON a.id = r.edited_by
				WHERE r.id = :id",
			[':id' => $revisionId]
		);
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
		$in = $this->buildInClause($postUids);

		$rows = $this->queryAll(
			"SELECT r.post_uid, r.edited_at, r.edited_by
				FROM {$this->table} r
				WHERE r.id IN (SELECT MAX(id) FROM {$this->table} WHERE post_uid IN {$in} GROUP BY post_uid)",
			$postUids
		);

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
