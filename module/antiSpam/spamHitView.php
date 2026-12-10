<?php

namespace Kokonotsuba\Modules\antiSpam;

use Kokonotsuba\post\helper\postDateFormatter;

use function Puchiko\html\highlightSpan;
use function Puchiko\strings\sanitizeStr;

/** Template values for one spam filter hit, with the matched text highlighted. */
final class spamHitView {
	/** Class of the <mark> around the matched text, styled in antiSpam.css. */
	public const MATCH_CLASS = 'spamHitMatch';

	/** Hit fields stored under another column name. */
	private const FIELD_COLUMNS = ['filename' => 'filenames'];

	/** Text columns shown for every hit, by template placeholder. */
	private const TEXT_COLUMNS = [
		'{$NAME}' => 'name',
		'{$EMAIL}' => 'email',
		'{$SUBJECT}' => 'subject',
		'{$COMMENT}' => 'comment',
		'{$FILENAMES}' => 'filenames',
	];

	/**
	 * @param postDateFormatter $dateFormatter Draws the hit time the way post dates are drawn.
	 */
	public function __construct(private postDateFormatter $dateFormatter) {}

	/**
	 * Template values for a hit row.
	 *
	 * @param array<string, mixed> $hit     Hit row.
	 * @param string               $hitUrl  Link to this hit.
	 * @param string|null          $ruleUrl Link to its rule, or null when the rule was deleted.
	 * @return array<string, string>
	 */
	public function templateValues(array $hit, string $hitUrl, ?string $ruleUrl): array {
		// the hit's own details
		$values = [
			'{$ID}' => sanitizeStr($hit['id']),
			'{$HIT_URL}' => sanitizeStr($hitUrl),
			'{$HIT_AT}' => $this->dateFormatter->formatFromDateString((string)$hit['hit_at']),
			'{$BOARD_UID}' => sanitizeStr($hit['board_uid']),
			'{$RULE_LINK}' => $this->ruleLink($hit, $ruleUrl),
			'{$RULE_PATTERN}' => sanitizeStr($hit['rule_pattern']),
			'{$MATCH_TYPE}' => sanitizeStr($hit['match_type']),
			'{$RULE_ACTION}' => sanitizeStr($hit['rule_action']),
			'{$BAN_ID}' => $hit['ban_id'] === null ? '' : sanitizeStr($hit['ban_id']),
			'{$HIT_FIELD}' => sanitizeStr($hit['hit_field']),
			'{$IP}' => sanitizeStr($hit['ip_address'] ?? ''),
		];

		// each text, the one that tripped highlighted
		return $values + $this->textValues($hit);
	}

	/**
	 * Every stored text, escaped, with the match marked in the field that tripped.
	 *
	 * @param array<string, mixed> $hit Hit row.
	 * @return array<string, string>
	 */
	private function textValues(array $hit): array {
		$values = [];

		// one placeholder per column
		foreach (self::TEXT_COLUMNS as $placeholder => $column) {
			$values[$placeholder] = $this->renderColumn($hit, $column);
		}

		return $values;
	}

	/**
	 * One stored text as HTML.
	 *
	 * @param array<string, mixed> $hit    Hit row.
	 * @param string               $column Text column.
	 * @return string
	 */
	private function renderColumn(array $hit, string $column): string {
		$text = (string)$hit[$column];

		// only the field that tripped has a span to mark
		$html = $column === $this->hitColumn((string)$hit['hit_field'])
			? highlightSpan($text, (int)$hit['match_start'], (int)$hit['match_length'], self::MATCH_CLASS)
			: sanitizeStr($text);

		return $this->lineBreaks($html);
	}

	/**
	 * Line breaks in escaped text as <br> elements.
	 *
	 * @param string $html Escaped text.
	 * @return string HTML.
	 */
	private function lineBreaks(string $html): string {
		return str_replace(["\r\n", "\r", "\n"], '<br>', $html);
	}

	/**
	 * The column a hit field is stored in.
	 *
	 * @param string $field Hit field.
	 * @return string
	 */
	private function hitColumn(string $field): string {
		return self::FIELD_COLUMNS[$field] ?? $field;
	}

	/**
	 * Link to the rule, or a note when it has been deleted.
	 *
	 * @param array<string, mixed> $hit     Hit row.
	 * @param string|null          $ruleUrl Rule link or null.
	 * @return string HTML.
	 */
	private function ruleLink(array $hit, ?string $ruleUrl): string {
		// the rule is gone, its pattern is still on the hit
		if ($ruleUrl === null) {
			return 'deleted rule';
		}

		return '<a href="' . sanitizeStr($ruleUrl) . '">rule #' . sanitizeStr($hit['rule_id']) . '</a>';
	}
}
