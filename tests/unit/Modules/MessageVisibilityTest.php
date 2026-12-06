<?php

namespace Koko\Tests\Unit\Modules;

use Koko\Tests\Framework\TestCase;
use Kokonotsuba\Modules\privateMessage\messageRepository;

/**
 * Per-side deletion of private messages: each party sees a message until they delete their
 * own copy, and only a party can see it at all.
 */
final class MessageVisibilityTest extends TestCase {

	protected function setUp(): void {
		requireModuleFile('privateMessage/messageRepository.php');
	}

	/**
	 * A message row from A to B.
	 *
	 * @param int $senderDeleted Sender's deleted flag.
	 * @param int $recipientDeleted Recipient's deleted flag.
	 * @return array<string, mixed>
	 */
	private function message(int $senderDeleted = 0, int $recipientDeleted = 0): array {
		return [
			'sender_tripcode' => '◆AAAAAAAAAA',
			'recipient_tripcode' => '◆BBBBBBBBBB',
			'sender_deleted' => $senderDeleted,
			'recipient_deleted' => $recipientDeleted,
		];
	}

	public function testBothPartiesSeeAnUndeletedMessage(): void {
		$this->assertTrue(messageRepository::isVisibleTo($this->message(), '◆AAAAAAAAAA'));
		$this->assertTrue(messageRepository::isVisibleTo($this->message(), '◆BBBBBBBBBB'));
	}

	public function testOutsiderNeverSeesIt(): void {
		$this->assertFalse(messageRepository::isVisibleTo($this->message(), '◆CCCCCCCCCC'));
	}

	public function testCaseDifferentTripIsAnOutsider(): void {
		$this->assertFalse(messageRepository::isVisibleTo($this->message(), '◆aaaaaaaaaa'));
	}

	public function testRecipientDeleteHidesOnlyTheirCopy(): void {
		$message = $this->message(0, 1);

		$this->assertTrue(messageRepository::isVisibleTo($message, '◆AAAAAAAAAA'));
		$this->assertFalse(messageRepository::isVisibleTo($message, '◆BBBBBBBBBB'));
	}

	public function testSenderDeleteHidesOnlyTheirCopy(): void {
		$message = $this->message(1, 0);

		$this->assertFalse(messageRepository::isVisibleTo($message, '◆AAAAAAAAAA'));
		$this->assertTrue(messageRepository::isVisibleTo($message, '◆BBBBBBBBBB'));
	}
}
