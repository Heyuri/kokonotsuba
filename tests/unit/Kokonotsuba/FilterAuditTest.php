<?php

namespace Koko\Tests\Unit\Kokonotsuba;

use Koko\Tests\Framework\FilterCompiler;
use Koko\Tests\Framework\TestCase;
use Kokonotsuba\database\filter\actionLogFilters;
use Kokonotsuba\database\filter\filterInput;
use Kokonotsuba\database\filter\postFilters;

/** Filter rule audit: date and IP input, and hostile values that must stay bound. */
final class FilterAuditTest extends TestCase {

	public function testMalformedDatesAreIgnored(): void {
		$badDates = ['2026-02-30', '2026-13-01', '26-01-01', '2026-01-01 OR 1', "2026-01-01\n9", 'yesterday', '2026-1-1'];

		// none adds a condition
		foreach ($badDates as $date) {
			$this->assertSame(['1=1', []], FilterCompiler::compile(actionLogFilters::rules(), ['date_after' => $date, 'date_before' => $date]));
		}
	}

	public function testValidDateIsKept(): void {
		$this->assertSame('2024-02-29', filterInput::date(['d' => ' 2024-02-29 '], 'd'));
		$this->assertNull(filterInput::date(['d' => ['2024-02-29']], 'd'));
	}

	public function testOneBadBoundKeepsTheOther(): void {
		[$sql, $params] = FilterCompiler::compile(actionLogFilters::rules(), ['date_after' => '2026-01-01', 'date_before' => 'zzz']);

		$this->assertStringContains('(`date_added` >= :f0)', $sql);
		$this->assertSame([':f0' => '2026-01-01'], $params);
	}

	public function testStackedIpWildcardsCollapse(): void {
		[, $regexp] = FilterCompiler::compile(actionLogFilters::rules(), ['ip_address' => '10.****.*.*']);
		[, $like] = FilterCompiler::compile(postFilters::rules(), ['ip_address' => '10.***']);

		$this->assertSame('^10\..*\..*\..*$', $regexp[':f0']);
		$this->assertSame('10.%', $like[':f0']);
	}

	public function testOverlongIpPatternIsIgnored(): void {
		$pattern = str_repeat('*.', 30);

		$this->assertSame(['1=1', []], FilterCompiler::compile(actionLogFilters::rules(), ['ip_address' => $pattern]));
	}

	public function testIpRegexpEscapesEveryMetacharacterButStar(): void {
		[, $params] = FilterCompiler::compile(actionLogFilters::rules(), ['ip_address' => 'fe80::1.*']);

		$this->assertSame('^fe80\:\:1\..*$', $params[':f0']);
	}

	public function testHostileFilterValuesStayBound(): void {
		$hostile = ["x') OR 1=1 -- ", "\\'; DROP TABLE posts; #", "a`b", "/*", "\0"];

		// every text rule binds; nothing reaches the SQL text
		foreach ($hostile as $value) {
			[$sql] = FilterCompiler::compile(postFilters::rules(), ['comment' => $value, 'name' => $value, 'subject' => $value, 'tripcode' => $value, 'ip_address' => $value]);
			$this->assertFalse(str_contains($sql, $value), json_encode($value) . " in SQL: {$sql}");
		}
	}
}
