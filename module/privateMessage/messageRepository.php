<?php

namespace Kokonotsuba\Modules\privateMessage;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;
use Kokonotsuba\database\query\sqlExpr;

class messageRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $privateMessageTable,
	) {
		parent::__construct($databaseConnection, $privateMessageTable);
	}

	// '◆'/'★' are the canonical regular/secure trip key prefixes; '!'/'!!'
	// are legacy equivalents accepted on input. Normalize to canonical so
	// the stored keys stay single-form and lookups match by exact equality.
	private function normalizeTripCode(string $tripCode): string {
		if (str_starts_with($tripCode, '!!')) {
			return '★' . substr($tripCode, 2);
		}
		if (str_starts_with($tripCode, '!')) {
			return '◆' . substr($tripCode, 1);
		}
		return $tripCode;
	}

	public function sendMessage(
		string $senderTripCode,
		string $recipientTripCode,
		string $senderName,
		string $messageSubject,
		string $messageBody,
		string $ipAddress
	): void {
		$this->insert([
			'sender_tripcode' => $this->normalizeTripCode($senderTripCode),
			'sender_name' => $senderName,
			'recipient_tripcode' => $this->normalizeTripCode($recipientTripCode),
			'message_subject' => $messageSubject,
			'message_body' => $messageBody,
			'ip_address' => $ipAddress,
			'date_sent' => date('Y-m-d H:i:s'),
			'is_read' => 0,
		]);
	}

	public function deleteMessage(int $messageId): void {
		$this->deleteWhere('id', $messageId);
	}

	public function getMessagesForTripCode(string $tripCode, string $contactTrip, int $offset, int $limit): array {
		// both directions of the conversation, oldest first
		return $this->from()
			->whereExpr($this->conversationVisibleTo($tripCode, $contactTrip))
			->orderBy('date_sent', 'ASC')
			->limit($limit, $offset)
			->get();
	}

	public function getConversationCount(string $tripCode, string $contactTrip): int {
		// both directions of the conversation
		return $this->from()
			->whereExpr($this->conversationVisibleTo($tripCode, $contactTrip))
			->count();
	}

	public function getLatestUniqueMessages(string $userTripCode): array {
		// columns every conversation row carries
		$columns = ['id', 'sender_tripcode', 'sender_name', 'recipient_tripcode', 'message_body', 'message_subject', 'date_sent', 'is_read'];

		// newest message per contact, newest conversation first
		return $this->fromDerived($this->rankedMessagesFor($userTripCode, $columns), 'sub')
			->select(...$columns)
			->select('contact_tripcode')
			->where('rn', 1)
			->orderBy('date_sent', 'DESC')
			->get();
	}

	/**
	 * A user's messages tagged with the other party and ranked newest first per party.
	 *
	 * @param string   $userTripCode User's trip key.
	 * @param string[] $columns      Message columns to carry through.
	 * @return queryBuilder
	 */
	private function rankedMessagesFor(string $userTripCode, array $columns): queryBuilder {
		// rank within each conversation, newest first
		$rank = sql::over(sql::fn('ROW_NUMBER'))
			->partitionBy($this->contactTripFor($userTripCode))
			->orderBy('date_sent', 'DESC')
			->orderBy('id', 'DESC');

		// every message the user sent or received
		return $this->from()
			->select(...$columns)
			->selectAs($this->contactTripFor($userTripCode), 'contact_tripcode')
			->selectAs($rank, 'rn')
			->whereExpr($this->visibleTo($userTripCode));
	}

	/**
	 * The other party of a message, seen from the given user.
	 *
	 * @param string $userTripCode User's trip key.
	 * @return sqlExpr
	 */
	private function contactTripFor(string $userTripCode): sqlExpr {
		// recipient when the user sent it, otherwise the sender
		return sql::case()
			->when(sql::op('sender_tripcode', '=', sql::value($userTripCode)), sql::col('recipient_tripcode'))
			->else(sql::col('sender_tripcode'));
	}

	/**
	 * Condition matching messages from one trip to another.
	 *
	 * @param string $senderTripCode    Sender trip key.
	 * @param string $recipientTripCode Recipient trip key.
	 * @return sqlExpr
	 */
	private function sentBetween(string $senderTripCode, string $recipientTripCode): sqlExpr {
		// sender and recipient both match
		return sql::op(
			sql::op('sender_tripcode', '=', sql::value($senderTripCode)),
			'AND',
			sql::op('recipient_tripcode', '=', sql::value($recipientTripCode))
		);
	}

	public function markMessagesAsRead(string $recipientTripCode, string $senderTripCode): void {
		// unread messages in this direction
		$this->from()
			->where('recipient_tripcode', $recipientTripCode)
			->where('sender_tripcode', $senderTripCode)
			->where('is_read', 0)
			->update(['is_read' => 1]);
	}

	public function getAllMessagesForUser(string $userTripCode, int $offset, int $limit): array {
		// everything the user sent or received and has not deleted, newest first
		return $this->from()
			->whereExpr($this->visibleTo($userTripCode))
			->orderBy('date_sent', 'DESC')
			->limit($limit, $offset)
			->get();
	}

	public function getAllMessagesCountForUser(string $userTripCode): int {
		// sent or received by the user and not deleted on their side
		return $this->from()
			->whereExpr($this->visibleTo($userTripCode))
			->count();
	}

	public function getMessageById(int $messageId): ?array {
		return $this->findBy('id', $messageId);
	}

	public function markMessageAsRead(int $messageId): void {
		$this->updateWhere(['is_read' => 1], 'id', $messageId);
	}

	public function getAllMessages(int $offset, int $limit): array {
		// every message, newest first
		return $this->from()
			->orderBy('date_sent', 'DESC')
			->limit($limit, $offset)
			->get();
	}

	public function getAllMessagesCount(): int {
		return $this->count();
	}

	public function getUnreadMessageCount(string $recipientTripCode): int {
		// unread messages addressed to the user
		return $this->from()
			->where('recipient_tripcode', $recipientTripCode)
			->where('recipient_deleted', 0)
			->where('is_read', 0)
			->count();
	}

	public function deleteMessages(array $ids): void {
		$this->deleteWhereIn('id', $ids);
	}

	/**
	 * Delete messages on the user's side only. Each side hides its own copy; a row goes
	 * once both sides have deleted it. Ids the user is not party to are ignored, so a
	 * forged POST cannot touch other conversations.
	 *
	 * @param array<int, int> $ids Message ids.
	 * @param string $userTripCode User's trip key.
	 * @return void
	 */
	public function deleteMessagesForUser(array $ids, string $userTripCode): void {
		// nothing selected
		if (empty($ids)) {
			return;
		}

		// hide the copies the user sent
		$this->markDeletedFor($ids, 'sender_tripcode', 'sender_deleted', $userTripCode);

		// hide the copies the user received
		$this->markDeletedFor($ids, 'recipient_tripcode', 'recipient_deleted', $userTripCode);

		// drop rows neither side can see any more
		$this->from()
			->whereIn('id', $ids)
			->where('sender_deleted', 1)
			->where('recipient_deleted', 1)
			->delete();
	}

	/**
	 * Set one side's deleted flag on the given ids where the user is that side.
	 *
	 * @param array<int, int> $ids Message ids.
	 * @param string $tripColumn sender_tripcode or recipient_tripcode.
	 * @param string $flagColumn The matching *_deleted column.
	 * @param string $userTripCode User's trip key.
	 * @return void
	 */
	private function markDeletedFor(array $ids, string $tripColumn, string $flagColumn, string $userTripCode): void {
		$this->from()
			->whereIn('id', $ids)
			->where($tripColumn, $userTripCode)
			->update([$flagColumn => 1]);
	}

	/**
	 * Messages a trip sent since a time, for the send limit.
	 *
	 * @param string $senderTripCode Sender trip key.
	 * @param string $since Y-m-d H:i:s lower bound.
	 * @return int
	 */
	public function countSentByTripSince(string $senderTripCode, string $since): int {
		return $this->from()
			->where('sender_tripcode', $this->normalizeTripCode($senderTripCode))
			->where('date_sent', '>=', $since)
			->count();
	}

	/**
	 * Messages sent from an address since a time, for the send limit.
	 *
	 * @param array<int, string> $ipForms Every stored form of the address (raw and anonymized).
	 * @param string $since Y-m-d H:i:s lower bound.
	 * @return int
	 */
	public function countSentByIpSince(array $ipForms, string $since): int {
		return $this->from()
			->whereIn('ip_address', $ipForms)
			->where('date_sent', '>=', $since)
			->count();
	}

	/**
	 * Whether the user may still see a message: they are a party and have not deleted it.
	 *
	 * @param array<string, mixed> $message Message row.
	 * @param string $userTripCode User's trip key.
	 * @return bool
	 */
	public static function isVisibleTo(array $message, string $userTripCode): bool {
		$sentAndKept = $message['sender_tripcode'] === $userTripCode && empty($message['sender_deleted']);

		$receivedAndKept = $message['recipient_tripcode'] === $userTripCode && empty($message['recipient_deleted']);

		return $sentAndKept || $receivedAndKept;
	}

	/**
	 * Condition matching messages the user sent or received and has not deleted.
	 *
	 * @param string $userTripCode User's trip key.
	 * @return sqlExpr
	 */
	private function visibleTo(string $userTripCode): sqlExpr {
		// either side is the user, counting only their own undeleted copy
		return sql::op(
			$this->sideKept('sender_tripcode', 'sender_deleted', $userTripCode),
			'OR',
			$this->sideKept('recipient_tripcode', 'recipient_deleted', $userTripCode)
		);
	}

	/**
	 * Condition matching both directions of a conversation, as seen by the user.
	 *
	 * @param string $userTripCode User's trip key.
	 * @param string $contactTrip The other party's trip key.
	 * @return sqlExpr
	 */
	private function conversationVisibleTo(string $userTripCode, string $contactTrip): sqlExpr {
		// what the user sent and kept
		$sent = sql::op($this->sentBetween($userTripCode, $contactTrip), 'AND', sql::op('sender_deleted', '=', sql::value(0)));

		// what the user received and kept
		$received = sql::op($this->sentBetween($contactTrip, $userTripCode), 'AND', sql::op('recipient_deleted', '=', sql::value(0)));

		return sql::op($sent, 'OR', $received);
	}

	/**
	 * Condition: the user is this side of the message and has not deleted it.
	 *
	 * @param string $tripColumn sender_tripcode or recipient_tripcode.
	 * @param string $flagColumn The matching *_deleted column.
	 * @param string $userTripCode User's trip key.
	 * @return sqlExpr
	 */
	private function sideKept(string $tripColumn, string $flagColumn, string $userTripCode): sqlExpr {
		return sql::op(
			sql::op($tripColumn, '=', sql::value($userTripCode)),
			'AND',
			sql::op($flagColumn, '=', sql::value(0))
		);
	}
}