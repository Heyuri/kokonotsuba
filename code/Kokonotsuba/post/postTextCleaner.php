<?php

namespace Kokonotsuba\post;

use Kokonotsuba\board\board;
use Kokonotsuba\error\BoardException;

use function Kokonotsuba\libraries\_T;
use function Kokonotsuba\libraries\anti_sakura;
use function Puchiko\strings\stripInvalidUtf8;
use function Puchiko\strings\strlenUnicode;

/**
 * The checks and cleanup a post's text fields get before they are stored, shared by the post
 * form and the editor so an edited post is held to the same rules as a new one. A fix here
 * reaches both; neither should clean text on its own.
 *
 * Fields are passed as an array keyed by post column: 'name', 'email', 'sub', 'com'. A key that
 * is missing is left alone, so the staff editor can send only the fields it changes.
 */
final class postTextCleaner {
	/** Each field's length error, by post column. */
	private const TOO_LONG_MESSAGES = [
		'name' => 'regist_nametoolong',
		'email' => 'regist_emailtoolong',
		'sub' => 'regist_topictoolong',
		'com' => 'regist_commenttoolong',
	];

	/** Fields kept to one line. */
	private const SINGLE_LINE_FIELDS = ['email', 'sub'];

	public function __construct(private readonly board $board) {}

	/**
	 * Turn a raw request value into text: an array is not text, and bytes that are not UTF-8
	 * are dropped rather than refusing the post.
	 *
	 * @param mixed $value Request value.
	 * @return string Valid UTF-8 text, '' when the value is not a string.
	 */
	public static function readText(mixed $value): string {
		// an array (field[]=x) is not text
		if (!is_string($value)) {
			return '';
		}

		return stripInvalidUtf8($value);
	}

	/**
	 * Refuse text the board never accepts, before any module sees it.
	 *
	 * @param array<string, string> $fields Text fields by post column.
	 * @return void
	 * @throws BoardException When a field carries a blocked script.
	 */
	public function screen(array $fields): void {
		// any field written in sakura kana is refused
		foreach ($fields as $text) {
			$this->assertNotSakura((string)$text);
		}
	}

	/**
	 * Enforce the length limits, then clean the fields for storage.
	 *
	 * @param array<string, string> $fields       Text fields by post column.
	 * @param bool                  $limitComment Whether COMM_MAX applies (admins are exempt).
	 * @return array<string, string> The fields, cleaned.
	 * @throws BoardException When a field is too long.
	 */
	public function finalize(array $fields, bool $limitComment = true): array {
		$this->assertLengths($fields, $limitComment);

		return $this->clean($fields);
	}

	/**
	 * Refuse a field longer than the board allows.
	 *
	 * @param array<string, string> $fields       Text fields by post column.
	 * @param bool                  $limitComment Whether COMM_MAX applies.
	 * @return void
	 * @throws BoardException When a field is too long.
	 */
	public function assertLengths(array $fields, bool $limitComment = true): void {
		// check each limited field that was sent
		foreach (self::TOO_LONG_MESSAGES as $column => $messageKey) {
			$this->assertFieldLength($fields, $column, $messageKey, $limitComment);
		}
	}

	/**
	 * Clean every field that was sent, without checking limits.
	 *
	 * @param array<string, string> $fields Text fields by post column.
	 * @return array<string, string> The fields, cleaned.
	 */
	public function clean(array $fields): array {
		// one-line fields lose their line breaks
		foreach (self::SINGLE_LINE_FIELDS as $column) {
			$fields = $this->cleanSingleLineField($fields, $column);
		}

		// the comment gets its own cleanup
		if (isset($fields['com'])) {
			$fields['com'] = $this->cleanComment((string)$fields['com']);
		}

		return $fields;
	}

	/**
	 * Normalize a comment's whitespace as typed text: unix line endings, no trailing blanks,
	 * no long runs of empty lines, and no line breaks at all past BR_CHECK.
	 *
	 * @param string $comment Comment as typed.
	 * @return string Comment ready to store.
	 */
	public function cleanComment(string $comment): string {
		// normalize windows/mac line endings to unix ones
		$comment = str_replace(["\r\n", "\r"], "\n", $comment);

		// trim trailing new lines and spaces
		$comment = rtrim($comment, " \t\n");

		// three or more empty lines (spaces and full-width spaces count as empty) become one break
		$comment = (string)preg_replace("/\n((　| )*\n){3,}/", "\n", $comment);

		return $this->applyBreakLimit($comment);
	}

	/**
	 * Over the break limit a comment loses its line structure entirely; the renderer turns
	 * whatever survives into <br>.
	 *
	 * @param string $comment Comment with unix line endings.
	 * @return string The comment, flattened when it has too many breaks.
	 */
	private function applyBreakLimit(string $comment): string {
		$breakLimit = (int)$this->board->getConfigValue('BR_CHECK', 0);

		// no limit, or under it
		if (!$breakLimit || substr_count($comment, "\n") < $breakLimit) {
			return $comment;
		}

		return str_replace("\n", '', $comment);
	}

	/**
	 * Strip line breaks from one field when it was sent.
	 *
	 * @param array<string, string> $fields Text fields by post column.
	 * @param string                $column Post column to clean.
	 * @return array<string, string> The fields with that one cleaned.
	 */
	private function cleanSingleLineField(array $fields, string $column): array {
		// a field that was not sent stays unsent
		if (isset($fields[$column])) {
			$fields[$column] = str_replace("\r\n", '', (string)$fields[$column]);
		}

		return $fields;
	}

	/**
	 * Refuse one field when it was sent and is over its limit.
	 *
	 * @param array<string, string> $fields       Text fields by post column.
	 * @param string                $column       Post column to check.
	 * @param string                $messageKey   Language key of the error.
	 * @param bool                  $limitComment Whether COMM_MAX applies.
	 * @return void
	 * @throws BoardException When the field is too long.
	 */
	private function assertFieldLength(array $fields, string $column, string $messageKey, bool $limitComment): void {
		// a field that was not sent, or an exempt comment
		if (!isset($fields[$column]) || ($column === 'com' && !$limitComment)) {
			return;
		}

		if (strlenUnicode((string)$fields[$column]) > $this->maxLength($column)) {
			throw new BoardException(_T($messageKey));
		}
	}

	/**
	 * The longest a field may be, in characters.
	 *
	 * @param string $column Post column.
	 * @return int COMM_MAX for the comment, INPUT_MAX for the rest.
	 */
	private function maxLength(string $column): int {
		// the comment has its own limit
		if ($column === 'com') {
			return (int)$this->board->getConfigValue('COMM_MAX', 5000);
		}

		return (int)$this->board->getConfigValue('INPUT_MAX', 100);
	}

	/**
	 * Refuse text written in sakura kana.
	 *
	 * @param string $text Field text.
	 * @return void
	 * @throws BoardException When the text is sakura kana.
	 */
	private function assertNotSakura(string $text): void {
		if (anti_sakura($text)) {
			throw new BoardException(_T('regist_sakuradetected'));
		}
	}
}
