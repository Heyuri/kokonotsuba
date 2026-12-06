<?php

namespace Kokonotsuba\Modules\hostNotes;

use Kokonotsuba\ban\ipPatternMatcher;
use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\conditionGroup;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\ip\ipAnonymizer;

/**
 * Repository for staff notes attached to a host rather than a post.
 *
 * Table structure
 * id INT AUTO_INCREMENT PRIMARY KEY,
 * ip_pattern VARCHAR(255) NULL,
 * visitor_token_hash VARCHAR(32) NULL,
 * is_wildcard TINYINT(1) NOT NULL DEFAULT 0,
 * note_submitted TIMESTAMP DEFAULT CURRENT_TIMESTAMP NOT NULL,
 * added_by INT NULL,
 * note_text TEXT NOT NULL,
 *
 * A note names exactly one target: a host in ip_pattern, or a browser in visitor_token_hash.
 * Exact patterns are looked up by index; the wildcard rows are pulled whole and matched in PHP,
 * the same split the ban system makes, because a range is not an equality lookup. A token hash
 * is always an equality, so no range ever covers one.
 */
class hostNoteRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $hostNoteTable,
		private readonly string $accountTable
	) {
		parent::__construct($databaseConnection, $hostNoteTable);
		self::validateTableName($this->accountTable);
	}

	/**
	 * Note rows ("n") carrying the author's name, shared by every read.
	 *
	 * @return queryBuilder
	 */
	private function notesWithAuthor(): queryBuilder {
		// note columns plus the author's username
		return $this->from($this->table, 'n')
			->select('n.*')
			->selectAs('a.username', 'note_added_by_username')
			->leftJoin($this->accountTable, 'a', 'a.id', '=', 'n.added_by');
	}

	/**
	 * Run a note read oldest first.
	 *
	 * @param queryBuilder $query Filtered notesWithAuthor() builder.
	 * @return array[] Note rows.
	 */
	private function oldestFirst(queryBuilder $query): array {
		// submission time, then id
		return $query->orderBy('n.note_submitted', 'ASC')->orderBy('n.id', 'ASC')->get();
	}

	/**
	 * Every stored form (raw and anonymized) of a list of patterns, without duplicates.
	 *
	 * @param array $ipPatterns Patterns or addresses.
	 * @return string[] Stored forms.
	 */
	private function storedFormsOf(array $ipPatterns): array {
		$anonymizer = ipAnonymizer::fromSettings();
		$forms = [];

		// collect each pattern's forms keyed by value
		foreach ($ipPatterns as $pattern) {
			$forms += array_fill_keys($anonymizer->storedForms((string) $pattern), true);
		}

		return array_map('strval', array_keys($forms));
	}

	/**
	 * Condition: a wildcard note with a pattern.
	 *
	 * @param conditionGroup $group Group to fill.
	 * @return void
	 */
	private function isWildcardNote(conditionGroup $group): void {
		// is_wildcard = 1 AND ip_pattern IS NOT NULL
		$group->where('n.is_wildcard', 1)->whereNotNull('n.ip_pattern');
	}

	/**
	 * Insert a note against a host pattern.
	 *
	 * @param string $ipPattern Exact address or wildcard range.
	 * @param string $noteText  Note content.
	 * @param int    $accountId Staff account filing it.
	 * @return void
	 */
	public function insertNote(string $ipPattern, string $noteText, int $accountId): void {
		$this->insert([
			'ip_pattern' => $ipPattern,
			'is_wildcard' => ipPatternMatcher::isWildcard($ipPattern) ? 1 : 0,
			'note_text' => $noteText,
			'added_by' => $accountId,
		]);
	}

	/**
	 * Insert a note against a browser token hash.
	 *
	 * @param string $tokenHash Visitor token hash as stored on the post.
	 * @param string $noteText  Note content.
	 * @param int    $accountId Staff account filing it.
	 * @return void
	 */
	public function insertTokenNote(string $tokenHash, string $noteText, int $accountId): void {
		$this->insert([
			'ip_pattern' => null,
			'visitor_token_hash' => $tokenHash,
			'is_wildcard' => 0,
			'note_text' => $noteText,
			'added_by' => $accountId,
		]);
	}

	/**
	 * Every note filed against a browser token hash.
	 *
	 * @param string $tokenHash Token hash to look up.
	 * @return array[] Note rows, oldest first.
	 */
	public function getNotesForVisitorToken(string $tokenHash): array {
		// notes on this browser
		return $this->oldestFirst($this->notesWithAuthor()->where('n.visitor_token_hash', $tokenHash));
	}

	/**
	 * Every note filed on exactly this pattern.
	 *
	 * @param string $ipPattern Pattern as it was written.
	 * @return array[] Note rows, oldest first.
	 */
	/**
	 * Notes whose pattern is one of the stored forms of any of the given addresses.
	 *
	 * @param string[] $ipPatterns
	 * @return array[] Note rows, oldest first.
	 */
	public function getNotesForPatterns(array $ipPatterns): array {
		$forms = $this->storedFormsOf($ipPatterns);

		// nothing to look up
		if ($forms === []) {
			return [];
		}

		// exact pattern matches
		return $this->oldestFirst($this->notesWithAuthor()->whereIn('n.ip_pattern', $forms));
	}

	/**
	 * The notes for the given addresses and every wildcard note, in one read: a page of posts
	 * needs both, and the service splits them on is_wildcard.
	 *
	 * @param string[] $ipPatterns
	 * @return array[] Note rows, oldest first.
	 */
	public function getNotesForPatternsWithWildcards(array $ipPatterns): array {
		// every wildcard, or an exact match (an empty IN matches nothing)
		$query = $this->notesWithAuthor()
			->whereGroup($this->isWildcardNote(...))
			->orWhereIn('n.ip_pattern', $this->storedFormsOf($ipPatterns));

		return $this->oldestFirst($query);
	}

	public function getNotesForPattern(string $ipPattern): array {
		// both stored forms of the pattern
		$forms = ipAnonymizer::fromSettings()->storedForms($ipPattern);

		return $this->oldestFirst($this->notesWithAuthor()->whereIn('n.ip_pattern', $forms));
	}

	/**
	 * Every wildcard note, for PHP-side matching against an address.
	 *
	 * @return array[] Note rows, oldest first.
	 */
	public function getWildcardNotes(): array {
		// wildcard rows only
		return $this->oldestFirst($this->notesWithAuthor()->whereGroup($this->isWildcardNote(...)));
	}

	/**
	 * Fetch a note by its primary key.
	 *
	 * @param int $noteId Note primary key.
	 * @return array|false Associative row array, or false if not found.
	 */
	public function getNoteById(int $noteId): false|array {
		// one note by id
		return $this->notesWithAuthor()->where('n.id', $noteId)->first();
	}

	/**
	 * Check whether the given note belongs to the given account.
	 *
	 * @param int $accountId Account ID to check ownership for.
	 * @param int $noteId    Note ID to verify.
	 * @return bool True if the note is owned by the account.
	 */
	public function noteOwnedByAccount(int $accountId, int $noteId): bool {
		// the note exists and this account wrote it
		return $this->from()->where('id', $noteId)->where('added_by', $accountId)->exists();
	}

	/**
	 * Update the text of an existing note.
	 *
	 * @param int    $noteId  Note primary key.
	 * @param string $newText Replacement text.
	 * @return void
	 */
	public function editNote(int $noteId, string $newText): void {
		$this->updateWhere(['note_text' => $newText], 'id', $noteId);
	}

	/**
	 * Delete a note by its primary key.
	 *
	 * @param int $noteId Note primary key.
	 * @return void
	 */
	public function deleteNote(int $noteId): void {
		$this->deleteWhere('id', $noteId);
	}

	/**
	 * Return the ID generated by the most recent INSERT.
	 *
	 * @return int|false Last insert ID, or false if unavailable.
	 */
	public function getLastInsertId(): false|int {
		return $this->lastInsertId();
	}
}
