<?php

namespace Koko\Tests\Unit\Kokonotsuba;

use Koko\Tests\Framework\FilterCompiler;
use Koko\Tests\Framework\TestCase;
use Kokonotsuba\database\filter\threadFilters;

/**
 * The thread filters behind the overboard. The list query and the count query bind the same
 * filters, so the pager always agrees with the page.
 */
final class ThreadFilterTest extends TestCase {

	/**
	 * The thread filter conditions on alias 't', as threadFilters::rules()->apply() adds them.
	 *
	 * @param array<string, mixed> $filters Filter values.
	 * @return array{0: string, 1: array<string, mixed>} Condition SQL and its parameters.
	 */
	private function build(array $filters): array {
		return FilterCompiler::compile(threadFilters::rules(), $filters, 't', 'tflt');
	}

	public function testBoardsAreBoundAsOneInList(): void {
		[$query, $params] = $this->build(['board' => [3, 1, 2]]);

		$this->assertMatchesRegex('/`t`\.`boardUID` IN \(:tflt0, :tflt1, :tflt2\)/', $query);
		$this->assertStringNotContains(' OR ', $query);
		$this->assertSame([3, 1, 2], array_values($params));
	}

	public function testNonNumericBoardsAreDropped(): void {
		[$query, $params] = $this->build(['board' => [1, 'x', '2', null]]);

		$this->assertSame([1, 2], array_values($params));
		$this->assertStringNotContains('x', substr($query, strpos($query, 'IN')));
	}

	public function testNoBoardsMeansNoBoardClause(): void {
		[$query, $params] = $this->build(['board' => []]);

		$this->assertStringNotContains('boardUID', $query);
		$this->assertSame([], $params);
	}
}
