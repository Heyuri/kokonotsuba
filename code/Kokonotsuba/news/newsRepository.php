<?php

namespace Kokonotsuba\news;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;

/** Front page news entries, newest first. */
class newsRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $newsTable,
		private string $accountTable,
	) {
		parent::__construct($databaseConnection, $newsTable);
		self::validateTableNames($accountTable);
	}

	/**
	 * @param bool $includeDrafts Also list unpublished entries.
	 * @return newsEntry[]
	 */
	public function listEntries(bool $includeDrafts, int $limit, int $offset): array {
		// every entry with its author
		$query = $this->entriesWithAuthor();

		// hide drafts
		if (!$includeDrafts) {
			$query->where('n.is_published', 1);
		}

		// one page, newest first
		$rows = $query
			->orderBy('n.created_at', 'DESC')
			->orderBy('n.id', 'DESC')
			->limit($limit, $offset)
			->get();

		return array_map(newsEntry::fromRow(...), $rows);
	}

	/**
	 * Number of entries, drafts included only when asked.
	 *
	 * @param bool $includeDrafts Count unpublished entries too.
	 * @return int
	 */
	public function countEntries(bool $includeDrafts): int {
		$query = $this->from();

		// drafts only when asked for
		if (!$includeDrafts) {
			$query->where('is_published', 1);
		}

		return $query->count();
	}

	/** Whether an entry with this subject was posted at this time, so an import can skip it. */
	public function hasEntry(string $subject, string $createdAt): bool {
		return $this->from()
			->where('subject', $subject)
			->where('created_at', $createdAt)
			->exists();
	}

	public function findEntry(int $id): ?newsEntry {
		// one entry by id
		$row = $this->entriesWithAuthor()->where('n.id', $id)->first();

		return $row ? newsEntry::fromRow($row) : null;
	}

	/**
	 * @param ?string $createdAt 'Y-m-d H:i:s', or null for now
	 * @return int the new entry's id
	 */
	public function insertEntry(string $subject, string $body, string $byline, string $email, ?int $authorId, bool $isPublished, ?string $createdAt = null): int {
		$this->insert([
			'subject' => $subject,
			'body' => $body,
			'byline' => $byline,
			'email' => $email,
			'author_id' => $authorId,
			'is_published' => (int)$isPublished,
		] + ($createdAt !== null ? ['created_at' => $createdAt] : []));

		return (int)$this->lastInsertId();
	}

	public function updateEntry(int $id, string $subject, string $body, string $byline, string $email, bool $isPublished): void {
		$this->updateWhere([
			'subject' => $subject,
			'body' => $body,
			'byline' => $byline,
			'email' => $email,
			'is_published' => (int)$isPublished,
			'updated_at' => sql::now(),
		], 'id', $id);
	}

	public function deleteEntry(int $id): void {
		$this->deleteWhere('id', $id);
	}

	/**
	 * Builder over news entries (alias n) with the author's username as author_name.
	 *
	 * @return queryBuilder
	 */
	private function entriesWithAuthor(): queryBuilder {
		return $this->from(null, 'n')
			->select('n.*')
			->selectAs('a.username', 'author_name')
			->leftJoin($this->accountTable, 'a', 'a.id', '=', 'n.author_id');
	}
}
