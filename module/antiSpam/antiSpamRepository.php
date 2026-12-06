<?php

namespace Kokonotsuba\Modules\antiSpam;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\conditionGroup;
use Kokonotsuba\database\query\queryBuilder;

/** Repository for spam string filter rules. */
class antiSpamRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $spamStringRulesTable,
		private string $accountTable
	) {
		parent::__construct($databaseConnection, $spamStringRulesTable);
		self::validateTableNames($accountTable);
	}

	/**
	 * Fetch all active spam rules applicable to the provided post fields.
	 *
	 * @param string|null $subject Post subject to test, or null.
	 * @param string|null $comment Post comment to test, or null.
	 * @param string|null $name    Poster name to test, or null.
	 * @param string|null $email   Poster email to test, or null.
	 * @return array|false Array of matching rule rows, or false if none.
	 */
	public function getActiveSpamStringRules(
		?string $subject,
		?string $comment,
		?string $name,
		?string $email,
		bool $hasFilenames = false,
		bool $isOp = false
	): false|array {
		// apply_* flags of the fields this post actually has
		$flags = $this->presentFieldFlags($subject, $comment, $name, $email, $hasFilenames);

		// no field to test: no rule can apply
		if ($flags === []) {
			return [];
		}

		$query = $this->from()->where('is_active', 1);

		// op-only rules are skipped for replies
		if (!$isOp) {
			$query->where('apply_op_only', 0);
		}

		// a rule applies when it covers any present field
		return $query->whereGroup(fn(conditionGroup $group) => $this->anyFlagSet($group, $flags))->get();
	}

	/**
	 * apply_* columns of the post fields that are present.
	 *
	 * @param string|null $subject      Subject or null.
	 * @param string|null $comment      Comment or null.
	 * @param string|null $name         Name or null.
	 * @param string|null $email        Email or null.
	 * @param bool        $hasFilenames Whether the post has files.
	 * @return string[] Flag column names.
	 */
	private function presentFieldFlags(?string $subject, ?string $comment, ?string $name, ?string $email, bool $hasFilenames): array {
		// flag column => whether its field is present
		$present = [
			'apply_subject' => $subject !== null,
			'apply_comment' => $comment !== null,
			'apply_name' => $name !== null,
			'apply_email' => $email !== null,
			'apply_filename' => $hasFilenames,
		];

		return array_keys(array_filter($present));
	}

	/**
	 * OR together "flag = 1" for each column.
	 *
	 * @param conditionGroup $group Group to fill.
	 * @param string[]       $flags Flag column names.
	 * @return void
	 */
	private function anyFlagSet(conditionGroup $group, array $flags): void {
		// flag1 = 1 OR flag2 = 1 ...
		foreach ($flags as $flag) {
			$group->orWhere($flag, 1);
		}
	}

	/**
	 * Rule rows ("s") carrying the creating account's username.
	 *
	 * @return queryBuilder
	 */
	private function rulesWithCreator(): queryBuilder {
		// rule columns plus the creator's name
		return $this->from($this->table, 's')
			->select('s.*')
			->selectAs('a.username', 'created_by_username')
			->leftJoin($this->accountTable, 'a', 'a.id', '=', 's.created_by');
	}

	/**
	 * Insert a new spam rule.
	 *
	 * @param string      $pattern        Pattern to match against.
	 * @param string      $matchType      Match strategy: 'contains', 'exact', 'regex', etc.
	 * @param int         $applySubject   Whether to test the subject field (1/0).
	 * @param int         $applyComment   Whether to test the comment field (1/0).
	 * @param int         $applyName      Whether to test the name field (1/0).
	 * @param int         $applyEmail     Whether to test the email field (1/0).
	 * @param int         $caseSensitive  Whether the match is case-sensitive (1/0).
	 * @param string|null $userMessage    Custom message shown to the blocked user, or null.
	 * @param string|null $description    Internal description for admins, or null.
	 * @param string      $action         Action to take on match ('reject', etc.).
	 * @param int|null    $maxDistance    Max edit distance for fuzzy matching, or null.
	 * @param int|null    $createdBy      Account ID of the creating staff member, or null.
	 * @return bool True on success.
	 */
	public function insertRow(
		string $pattern,
		string $matchType = 'contains',
		int $applySubject = 1,
		int $applyComment = 1,
		int $applyName = 1,
		int $applyEmail = 1,
		int $applyFilename = 0,
		int $applyOpOnly = 0,
		int $silentReject = 0,
		int $caseSensitive = 0,
		?string $userMessage = null,
		?string $description = null,
		string $action = 'reject',
		?int $maxDistance = null,
		?int $createdBy = null
	): bool {
		$this->insert([
			'pattern' => $pattern,
			'match_type' => $matchType,
			'apply_subject' => $applySubject,
			'apply_comment' => $applyComment,
			'apply_name' => $applyName,
			'apply_email' => $applyEmail,
			'apply_filename' => $applyFilename,
			'apply_op_only' => $applyOpOnly,
			'silent_reject' => $silentReject,
			'case_sensitive' => $caseSensitive,
			'user_message' => $userMessage,
			'description' => $description,
			'action' => $action,
			'max_distance' => $maxDistance,
			'created_by' => $createdBy,
		]);
		return true;
	}

	/**
	 * Fetch a paginated list of spam rule entries, including the creating account's username.
	 *
	 * @param int $limit  Maximum entries to return.
	 * @param int $offset Pagination offset.
	 * @return array|false Array of rows, or false if none.
	 */
	public function getEntries(int $limit, int $offset): false|array {
		// newest rules first, one page
		return $this->rulesWithCreator()->orderBy('s.id', 'DESC')->limit($limit, $offset)->get();
	}

	/**
	 * Count the total number of spam rule entries.
	 *
	 * @return int Entry count.
	 */
	public function getTotalEntries(): int {
		return $this->count();
	}

	/**
	 * Delete a set of spam rule entries by their primary keys.
	 *
	 * @param array $entryIDs Array of integer primary keys to delete.
	 * @return void
	 */
	public function deleteEntries(array $entryIDs): void {
		$this->deleteWhereIn('id', $entryIDs);
	}

	/**
	 * Fetch a single spam rule entry by its primary key, including the creating account's username.
	 *
	 * @param int $id Entry primary key.
	 * @return array|false Associative row, or false if not found.
	 */
	public function getEntryById(int $id): false|array {
		// one rule by id
		return $this->rulesWithCreator()->where('s.id', $id)->first();
	}

	/**
	 * Update whitelisted columns on an existing spam rule entry.
	 *
	 * @param int   $entryId Entry primary key.
	 * @param array $fields  Map of column names to new values.
	 * @return bool True on success, false if no fields provided.
	 */
	public function updateRow(int $entryId, array $fields): bool {
		if (empty($fields)) {
			return false;
		}
		$this->updateWhere($fields, 'id', $entryId);
		return true;
	}

}