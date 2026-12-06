<?php

namespace Koko\Tests\Unit\Kokonotsuba;

use Koko\Tests\Framework\FilterCompiler;
use Koko\Tests\Framework\TestCase;
use Kokonotsuba\database\filter\actionLogFilters;
use Kokonotsuba\database\filter\deletedPostFilters;
use Kokonotsuba\database\filter\filterSet;
use Kokonotsuba\database\filter\likePattern;
use Kokonotsuba\database\filter\postFilters;
use Kokonotsuba\database\filter\threadFilters;
use Kokonotsuba\request\request;

/** The shared filter rules: input cleaning, escaping and the conditions they add. */
final class FilterSetTest extends TestCase {

	/**
	 * Compile a filter set to SQL and parameters.
	 *
	 * @param filterSet $set Rules.
	 * @param array $filters Filter values.
	 * @param string $alias Alias.
	 * @return array{0: string, 1: array}
	 */
	private function compile(filterSet $set, array $filters, string $alias = ''): array {
		return FilterCompiler::compile($set, $filters, $alias, 'f');
	}

	public function testNothingSetAddsNothing(): void {
		$this->assertSame(['1=1', []], $this->compile(postFilters::rules(), []));
	}

	public function testHostileListKeysNeverReachSql(): void {
		[$sql, $params] = $this->compile(actionLogFilters::rules(), [
			'board' => ['B) OR (1=1' => 4, 'x' => 'nope', 2 => '5'],
			'role' => "10 x) 20",
			'action_type' => ['a) OR (1=1' => 'ban'],
		]);

		$this->assertStringNotContains('1=1', $sql);
		$this->assertStringContains('`board_uid` IN (:f0, :f1)', $sql);
		$this->assertStringContains('`role` IN (:f2, :f3)', $sql);
		$this->assertStringContains('`action_type` IN (:f4)', $sql);
		$this->assertSame([':f0' => 4, ':f1' => 5, ':f2' => 10, ':f3' => 20, ':f4' => 'ban'], $params);
	}

	public function testContainsEscapesLikeMetacharactersButKeepsStar(): void {
		[$sql, $params] = $this->compile(postFilters::rules(), ['comment' => '100%_a*b\\']);

		$this->assertStringContains('(`com` LIKE :f0)', $sql);
		$this->assertSame('%100\\%\\_a%b\\\\%', $params[':f0']);
		$this->assertSame('a\\%b', likePattern::escape('a%b'));
	}

	public function testTripcodeSearchesBothColumns(): void {
		[$sql] = $this->compile(postFilters::rules(), ['tripcode' => 'abc'], 'p');

		$this->assertStringContains('((`p`.`tripcode` LIKE :f0) OR (`p`.`secure_tripcode` LIKE :f1))', $sql);
	}

	public function testIpWildcardLikeAndRegexp(): void {
		[, $likeParams] = $this->compile(postFilters::rules(), ['ip_address' => '10.0.*']);
		[$regexpSql, $regexpParams] = $this->compile(actionLogFilters::rules(), ['ip_address' => '10.0.*']);

		$this->assertSame('10.0.%', $likeParams[':f0']);
		$this->assertStringContains('`ip_address` REGEXP :f0', $regexpSql);
		$this->assertSame('^10\.0\..*$', $regexpParams[':f0']);
	}

	public function testMalformedIpIsIgnored(): void {
		$this->assertSame(['1=1', []], $this->compile(postFilters::rules(), ['ip_address' => "1.2.3.4' OR 1=1"]));
	}

	public function testDateRangeSwapsReversedBounds(): void {
		[$sql, $params] = $this->compile(actionLogFilters::rules(), ['date_after' => '2026-12-01', 'date_before' => '2026-01-01']);

		$this->assertStringContains('(`date_added` >= :f0) AND (`date_added` <= :f1)', $sql);
		$this->assertSame([':f0' => '2026-01-01', ':f1' => '2026-12-01'], $params);
	}

	public function testDeselectedActionTypesMatchNothing(): void {
		[$sql] = $this->compile(actionLogFilters::rules(), ['action_type' => []]);

		$this->assertStringContains('1=0', $sql);
	}

	public function testIdMustBeNumeric(): void {
		$this->assertSame(['1=1', []], $this->compile(actionLogFilters::rules(), ['id' => '1 OR 1=1']));
	}

	public function testChoiceRulesMapToValuesAndNullTests(): void {
		[$sql, $params] = $this->compile(deletedPostFilters::rules(), ['deleted_by_type' => 'user', 'post_type' => 'op', 'staff_username' => 'mod']);

		$this->assertStringContains('`dp`.`deleted_by` IS NULL', $sql);
		$this->assertStringContains('(`p`.`is_op` = :f0)', $sql);
		$this->assertStringContains('`da`.`username` LIKE :f1', $sql);
		$this->assertSame([':f0' => 1, ':f1' => '%mod%'], $params);
		$this->assertSame(['1=1', []], $this->compile(deletedPostFilters::rules(), ['post_type' => 'everything']));
	}

	public function testThreadBoundsAndAlias(): void {
		[$sql] = $this->compile(threadFilters::rules(), ['created_before' => '2026-01-01', 'board' => [3]], 't');

		$this->assertStringContains('`t`.`boardUID` IN (:f0)', $sql);
		$this->assertStringContains('(`t`.`thread_created_time` < :f1)', $sql);
	}

	public function testFromRequestCleansInput(): void {
		$request = new request(['board' => '1  2 ', 'comment' => '  hi  ', 'role' => ['a' => ' 3 ', 'b' => ['x']], 'subject' => ['array']]);
		$defaults = ['board' => [], 'comment' => '', 'role' => [], 'subject' => '', 'tripcode' => 'def'];

		$filters = actionLogFilters::rules()->fromRequest($request, $defaults);

		$this->assertSame(['1', '2'], $filters['board']);
		$this->assertSame('hi', $filters['comment']);
		$this->assertSame(['3'], $filters['role']);
		$this->assertSame('', $filters['subject']);
		$this->assertSame('def', $filters['tripcode']);
	}
}
