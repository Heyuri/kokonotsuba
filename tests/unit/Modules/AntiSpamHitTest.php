<?php

namespace Koko\Tests\Unit\Modules;

use Koko\Tests\Framework\TestCase;
use Kokonotsuba\Modules\antiSpam\spamCheckUnanswerable;
use Kokonotsuba\post\helper\postDateFormatter;
use Kokonotsuba\Modules\antiSpam\spamHitView;
use Kokonotsuba\Modules\antiSpam\spamRuleMatcher;

require_once KOKO_TEST_ROOT . '/module/antiSpam/spamRuleMatcher.php';
require_once KOKO_TEST_ROOT . '/module/antiSpam/spamHitView.php';

/** Spam rules report where they matched in the text they saw, and a hit draws that span marked. */
final class AntiSpamHitTest extends TestCase {

	/**
	 * A rule row with the defaults a new rule gets.
	 *
	 * @param array<string, mixed> $fields Columns to override.
	 * @return array<string, mixed>
	 */
	private function rule(array $fields): array {
		return $fields + ['pattern' => '', 'match_type' => 'contains', 'case_sensitive' => 0, 'max_distance' => null];
	}

	/**
	 * Where a rule matches a value, from the text it sees.
	 *
	 * @param string               $value Field value.
	 * @param array<string, mixed> $rule  Rule row.
	 * @return array{0: string, 1: array|null} Seen text and span.
	 */
	private function match(string $value, array $rule): array {
		$matcher = new spamRuleMatcher();

		$seen = $matcher->seenText($value, $rule);

		return [$seen, $matcher->find($seen, $rule)];
	}

	public function testContainsRuleSpansTheMatchInTheNormalizedText(): void {
		[$seen, $span] = $this->match("Buy   CHEAP\npills", $this->rule(['pattern' => 'Cheap']));

		$this->assertSame('buy cheap pills', $seen);
		$this->assertSame(['start' => 4, 'length' => 5], $span);
	}

	public function testSpacedOutLettersAreJoinedBeforeMatching(): void {
		[$seen, $span] = $this->match('v i a g r a now', $this->rule(['pattern' => 'viagra']));

		$this->assertSame('viagra now', $seen);
		$this->assertSame(['start' => 0, 'length' => 6], $span);
	}

	public function testSpanIsInBytesPastMultibyteText(): void {
		[, $span] = $this->match("\u{3042}\u{3042}spam", $this->rule(['pattern' => 'spam']));

		$this->assertSame(['start' => 6, 'length' => 4], $span);
	}

	public function testRegexRuleSeesTheTextAsTyped(): void {
		[$seen, $span] = $this->match('Hello  World', $this->rule(['pattern' => 'wor', 'match_type' => 'regex']));

		$this->assertSame('Hello  World', $seen);
		$this->assertSame(['start' => 7, 'length' => 3], $span);
	}

	public function testExactAndFuzzyRulesSpanTheWholeText(): void {
		[, $exact] = $this->match('Spam', $this->rule(['pattern' => 'spam', 'match_type' => 'exact']));
		[, $fuzzy] = $this->match('spamm', $this->rule(['pattern' => 'spam', 'match_type' => 'fuzzy', 'max_distance' => 1]));
		[, $noDistance] = $this->match('spamm', $this->rule(['pattern' => 'spam', 'match_type' => 'fuzzy']));

		$this->assertSame(['start' => 0, 'length' => 4], $exact);
		$this->assertSame(['start' => 0, 'length' => 5], $fuzzy);
		$this->assertNull($noDistance);
	}

	public function testBrokenRegexIsSkippedAndAnEngineFailureIsNoAnswer(): void {
		$matcher = new spamRuleMatcher();

		$this->assertNull($matcher->find('abc', $this->rule(['pattern' => 'a(b', 'match_type' => 'regex'])));

		$this->assertThrows(
			fn() => $matcher->find("\xff\xfe", $this->rule(['pattern' => 'x', 'match_type' => 'regex'])),
			spamCheckUnanswerable::class
		);
	}

	public function testHitViewMarksOnlyTheFieldThatTripped(): void {
		$values = (new spamHitView(new postDateFormatter('0')))->templateValues($this->hit(['hit_field' => 'comment']), '/hit', '/rule');

		$this->assertSame('buy <mark class="spamHitMatch">&lt;b&gt;cheap&lt;/b&gt;</mark>', $values['{$COMMENT}']);
		$this->assertSame('&lt;b&gt;cheap&lt;/b&gt;', $values['{$SUBJECT}']);
		$this->assertStringContains('rule #7', $values['{$RULE_LINK}']);
	}

	public function testHitViewMarksAFileNameInTheStoredList(): void {
		$values = (new spamHitView(new postDateFormatter('0')))->templateValues($this->hit(['hit_field' => 'filename', 'match_start' => 6, 'match_length' => 4]), '/hit', null);

		$this->assertSame("a.png<br><mark class=\"spamHitMatch\">spam</mark>.jpg", $values['{$FILENAMES}']);
		$this->assertSame('deleted rule', $values['{$RULE_LINK}']);
	}

	/**
	 * A stored hit row.
	 *
	 * @param array<string, mixed> $fields Columns to override.
	 * @return array<string, mixed>
	 */
	private function hit(array $fields): array {
		return $fields + [
			'id' => 3, 'rule_id' => 7, 'rule_pattern' => 'cheap', 'match_type' => 'contains', 'rule_action' => 'ban',
			'ban_id' => null, 'board_uid' => 1, 'hit_field' => 'comment', 'match_start' => 4, 'match_length' => 12,
			'name' => '', 'email' => '', 'subject' => '<b>cheap</b>', 'comment' => 'buy <b>cheap</b>',
			'filenames' => "a.png\nspam.jpg", 'ip_address' => '127.0.0.1', 'hit_at' => '2026-12-09 12:00:00',
		];
	}
}
