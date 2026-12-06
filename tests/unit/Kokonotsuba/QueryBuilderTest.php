<?php

namespace Koko\Tests\Unit\Kokonotsuba;

use Koko\Tests\Framework\TestCase;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\arraySchemaProvider;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;

/** What the query builder compiles to; nothing here touches a database. */
final class QueryBuilderTest extends TestCase {

	/**
	 * Builder over a fixed schema with a connection that is never opened.
	 *
	 * @param mixed $source Table or derived source.
	 * @param string|null $alias Alias.
	 * @return queryBuilder
	 */
	private function qb(mixed $source = 'posts', ?string $alias = null): queryBuilder {
		$schema = new arraySchemaProvider([
			'posts' => ['post_uid', 'no', 'thread_uid', 'boardUID', 'com', 'sub', 'root', 'is_op', 'tripcode'],
			'threads' => ['thread_uid', 'boardUID', 'last_bump_time'],
			'accounts' => ['id', 'username', 'role', 'number_of_actions'],
		]);
		$connection = (new \ReflectionClass(databaseConnection::class))->newInstanceWithoutConstructor();

		return new queryBuilder($connection, $schema, $source, $alias);
	}

	public function testWhereBindsValues(): void {
		[$sql, $params] = $this->qb()->select('post_uid')->where('no', 5)->where('com', 'LIKE', '%x%')->toSql();

		$this->assertSame('SELECT `post_uid` FROM `posts` AS `posts` WHERE ((`no` = :p0) AND (`com` LIKE :p1))', $sql);
		$this->assertSame([':p0' => 5, ':p1' => '%x%'], $params);
	}

	public function testWhereInIgnoresHostileKeys(): void {
		[$sql, $params] = $this->qb()->whereIn('boardUID', ['B) OR (1=1' => 1, 'x' => 2])->toSql();

		$this->assertStringContains('`boardUID` IN (:p0, :p1)', $sql);
		$this->assertStringNotContains('1=1', $sql);
		$this->assertSame([':p0' => 1, ':p1' => 2], $params);
	}

	public function testEmptyInMatchesNothing(): void {
		[$sql, $params] = $this->qb()->whereIn('no', [])->toSql();

		$this->assertStringContains('WHERE (1=0)', $sql);
		$this->assertSame([], $params);
	}

	public function testNullComparisonBecomesIsNull(): void {
		[$sql] = $this->qb()->where('sub', null)->where('com', '<>', null)->toSql();

		$this->assertStringContains('`sub` IS NULL AND `com` IS NOT NULL', $sql);
	}

	public function testUnknownColumnIsRefused(): void {
		$this->assertThrows(fn() => $this->qb()->where('nope', 1)->toSql(), \InvalidArgumentException::class);
	}

	public function testSqlInAColumnReferenceIsRefused(): void {
		$this->assertThrows(fn() => $this->qb()->where('no) OR (1=1', 1)->toSql(), \InvalidArgumentException::class);
		$this->assertThrows(fn() => $this->qb()->orderBy('no; DROP TABLE posts')->toSql(), \InvalidArgumentException::class);
	}

	public function testDisallowedFunctionOperatorAndKeywordAreRefused(): void {
		$this->assertThrows(fn() => sql::fn('SLEEP', 'no'), \InvalidArgumentException::class);
		$this->assertThrows(fn() => sql::op('no', 'OR 1=1 --', 'no'), \InvalidArgumentException::class);
		$this->assertThrows(fn() => sql::interval(1, 'SECOND; DROP'), \InvalidArgumentException::class);
	}

	public function testJoinsAliasesOrderAndLimit(): void {
		[$sql, $params] = $this->qb('posts', 'p')
			->select('p.post_uid')
			->selectAs(sql::max('t.last_bump_time'), 'bumped')
			->join('threads', 't', 't.thread_uid', '=', 'p.thread_uid')
			->where('t.boardUID', 3)
			->groupBy('p.post_uid')
			->orderBy('bumped', 'desc')
			->limit(10, 20)
			->toSql();

		$this->assertSame(
			'SELECT `p`.`post_uid`, MAX(`t`.`last_bump_time`) AS `bumped` FROM `posts` AS `p` JOIN `threads` AS `t` ON ((`t`.`thread_uid` = `p`.`thread_uid`)) WHERE ((`t`.`boardUID` = :p0)) GROUP BY `p`.`post_uid` ORDER BY `bumped` DESC LIMIT :p1 OFFSET :p2',
			$sql
		);
		$this->assertSame([':p0' => 3, ':p1' => 10, ':p2' => 20], $params);
	}

	public function testOrderDirectionCannotCarrySql(): void {
		[$sql] = $this->qb()->orderBy('no', 'DESC; DROP TABLE posts')->toSql();

		$this->assertStringContains('ORDER BY `no` ASC', $sql);
	}

	public function testCorrelatedExistsSeesOuterAlias(): void {
		$outer = $this->qb('threads', 't');
		$outer->whereExists($outer->sub('posts', 'p')->select(sql::value(1))->whereColumn('p.thread_uid', '=', 't.thread_uid')->where('p.is_op', 1));
		[$sql, $params] = $outer->toSql();

		$this->assertStringContains('EXISTS (SELECT :p0 FROM `posts` AS `p` WHERE ((`p`.`thread_uid` = `t`.`thread_uid`) AND (`p`.`is_op` = :p1)))', $sql);
		$this->assertSame([':p0' => 1, ':p1' => 1], $params);
	}

	public function testUnionAsDerivedTable(): void {
		$a = $this->qb('posts', 'p')->select('p.post_uid')->where('p.no', 1);
		$b = $this->qb('posts', 'p')->select('p.post_uid')->where('p.no', 2);
		[$sql, $params] = $this->qb(sql::unionAll($a, $b), 'c')->select('c.post_uid')->orderBy('c.post_uid')->toSql();

		$this->assertSame(
			'SELECT `c`.`post_uid` FROM ((SELECT `p`.`post_uid` FROM `posts` AS `p` WHERE ((`p`.`no` = :p0))) UNION ALL (SELECT `p`.`post_uid` FROM `posts` AS `p` WHERE ((`p`.`no` = :p1)))) AS `c` ORDER BY `c`.`post_uid` ASC',
			$sql
		);
		$this->assertSame([':p0' => 1, ':p1' => 2], $params);
	}

	public function testGroupsNestWithOr(): void {
		[$sql] = $this->qb()->where('is_op', 1)->whereGroup(fn($g) => $g->where('no', 1)->orWhere('tripcode', 'x'))->toSql();

		$this->assertStringContains('WHERE ((`is_op` = :p0) AND ((`no` = :p1) OR (`tripcode` = :p2)))', $sql);
	}

	public function testExpressions(): void {
		$window = sql::over(sql::fn('ROW_NUMBER'))->partitionBy('thread_uid')->orderBy('no', 'DESC');
		$case = sql::case()->when(sql::op('is_op', '=', sql::value(1)), sql::value('op'))->else(sql::value('reply'));
		[$sql] = $this->qb()
			->selectAs($window, 'rn')
			->selectAs($case, 'kind')
			->whereExpr(sql::match(['com', 'sub'], '+cat*'))
			->whereExpr(sql::op('root', '>=', sql::fn('DATE_SUB', sql::now(), sql::interval(7, 'day'))))
			->whereExpr(sql::op(sql::cast('tripcode', 'binary'), 'LIKE', sql::value('a%')))
			->toSql();

		$this->assertStringContains('ROW_NUMBER() OVER (PARTITION BY `thread_uid` ORDER BY `no` DESC) AS `rn`', $sql);
		$this->assertStringContains('CASE WHEN (`is_op` = :p0) THEN :p1 ELSE :p2 END AS `kind`', $sql);
		$this->assertStringContains('MATCH (`com`, `sub`) AGAINST (:p3 IN BOOLEAN MODE)', $sql);
		$this->assertStringContains('(`root` >= DATE_SUB(NOW(), INTERVAL :p4 DAY))', $sql);
		$this->assertStringContains('(CAST(`tripcode` AS BINARY) LIKE :p5)', $sql);
	}

	public function testTableLessSelect(): void {
		[$sql, $params] = $this->qb(null)->selectAs(sql::fn('GET_LOCK', sql::value('k'), sql::value(5)), 'got')->toSql();

		$this->assertSame('SELECT GET_LOCK(:p0, :p1) AS `got`', $sql);
		$this->assertSame([':p0' => 'k', ':p1' => 5], $params);
	}

	public function testForUpdate(): void {
		[$sql] = $this->qb()->where('no', 1)->forUpdate()->toSql();

		$this->assertStringContains('FOR UPDATE', $sql);
	}

	/**
	 * Builder whose connection records the statement it is asked to run instead of running it.
	 *
	 * @param databaseConnection $connection Recording connection from recordingConnection().
	 * @param string $table Table.
	 * @return queryBuilder
	 */
	private function recordingQb(databaseConnection $connection, string $table = 'posts'): queryBuilder {
		$schema = new arraySchemaProvider([
			'posts' => ['post_uid', 'no', 'thread_uid', 'boardUID', 'com', 'sub', 'root', 'is_op', 'tripcode'],
			'threads' => ['thread_uid', 'boardUID', 'last_bump_time'],
		]);

		return new queryBuilder($connection, $schema, $table);
	}

	/**
	 * Connection that keeps the last write statement and its parameters.
	 *
	 * @return databaseConnection
	 */
	private function recordingConnection(): databaseConnection {
		return new class extends databaseConnection {
			public string $query = '';
			public array $params = [];

			public function __construct() {}

			public function executeWithRowCount(string $query, array $params = []): int {
				$this->query = $query;
				$this->params = $params;

				return 1;
			}
		};
	}

	public function testInsertFromSelect(): void {
		$connection = $this->recordingConnection();
		$select = $this->recordingQb($connection, 'threads')->select('thread_uid', 'boardUID')->where('boardUID', 3);

		$affected = $this->recordingQb($connection)->insertFrom(['thread_uid', 'boardUID'], $select);

		$this->assertSame(1, $affected);
		$this->assertSame('INSERT INTO `posts` (`thread_uid`, `boardUID`) SELECT `thread_uid`, `boardUID` FROM `threads` AS `threads` WHERE ((`boardUID` = :p0))', $connection->query);
		$this->assertSame([':p0' => 3], $connection->params);
	}

	public function testInsertIgnoreFromTableLessSelectWithNotExists(): void {
		$connection = $this->recordingConnection();
		$blocker = $this->recordingQb($connection)->select(sql::value(1))->where('root', '>=', '2026-01-01');
		$select = $this->recordingQb($connection)->sub(null)->select(sql::value('a'), sql::value(null))->whereNotExists($blocker);

		$this->recordingQb($connection)->ignore()->insertFrom(['com', 'sub'], $select);

		$this->assertSame('INSERT IGNORE INTO `posts` (`com`, `sub`) SELECT :p0, :p1 WHERE (NOT EXISTS (SELECT :p2 FROM `posts` AS `posts` WHERE ((`root` >= :p3))))', $connection->query);
		$this->assertSame([':p0' => 'a', ':p1' => null, ':p2' => 1, ':p3' => '2026-01-01'], $connection->params);
	}

	public function testInsertFromRejectsUnknownColumnAndEmptyList(): void {
		$connection = $this->recordingConnection();
		$select = $this->recordingQb($connection)->select('no');

		$this->assertThrows(fn() => $this->recordingQb($connection)->insertFrom(['nope'], $select), \InvalidArgumentException::class);
		$this->assertThrows(fn() => $this->recordingQb($connection)->insertFrom([], $select), \InvalidArgumentException::class);
	}

	public function testUpsertWithLiteralIntArgument(): void {
		$connection = $this->recordingConnection();
		$now = sql::fn('CURRENT_TIMESTAMP', sql::literalInt(3));

		$this->recordingQb($connection)->onDuplicate(['root' => $now])->insertMany([['no' => 7, 'root' => $now]]);

		$this->assertSame('INSERT INTO `posts` (`no`, `root`) VALUES (:p0, CURRENT_TIMESTAMP(3)) ON DUPLICATE KEY UPDATE `root` = CURRENT_TIMESTAMP(3)', $connection->query);
		$this->assertSame([':p0' => 7], $connection->params);
	}

	public function testLeftAndSha2(): void {
		$hash = sql::fn('LEFT', sql::fn('SHA2', sql::fn('CONCAT', sql::value('salt'), 'com'), sql::literalInt(512)), sql::literalInt(-16));
		[$sql, $params] = $this->qb()->selectAs($hash, 'h')->toSql();

		$this->assertSame('SELECT LEFT(SHA2(CONCAT(:p0, `com`), 512), -16) AS `h` FROM `posts` AS `posts`', $sql);
		$this->assertSame([':p0' => 'salt'], $params);
	}

	public function testRowInAndRowNotIn(): void {
		[$sql, $params] = $this->qb('posts', 'p')->select('p.no')
			->whereRowIn(['p.boardUID', 'p.no'], [[1, 2], ['k' => 3, 'j' => 4]])
			->whereRowNotIn(['p.boardUID', 'p.no'], [[5, 6]])
			->toSql();

		$this->assertSame('SELECT `p`.`no` FROM `posts` AS `p` WHERE ((`p`.`boardUID`, `p`.`no`) IN ((:p0, :p1), (:p2, :p3)) AND (`p`.`boardUID`, `p`.`no`) NOT IN ((:p4, :p5)))', $sql);
		$this->assertSame([':p0' => 1, ':p1' => 2, ':p2' => 3, ':p3' => 4, ':p4' => 5, ':p5' => 6], $params);
	}

	public function testRowInWithNullTuplesUsesIsNull(): void {
		[$sql, $params] = $this->qb('posts', 'p')->select('p.no')
			->whereRowIn(['p.boardUID', 'p.no'], [[1, 2], [null, 3]])
			->whereRowNotIn(['p.boardUID', 'p.no'], [[4, null]])
			->toSql();

		$this->assertSame('SELECT `p`.`no` FROM `posts` AS `p` WHERE (((`p`.`boardUID`, `p`.`no`) IN ((:p0, :p1)) OR (`p`.`boardUID` IS NULL AND `p`.`no` = :p2)) AND NOT ((`p`.`boardUID` = :p3 AND `p`.`no` IS NULL)))', $sql);
		$this->assertSame([':p0' => 1, ':p1' => 2, ':p2' => 3, ':p3' => 4], $params);
	}

	public function testEmptyRowInIsConstantAndWidthIsChecked(): void {
		[$sql, $params] = $this->qb()->whereRowIn(['boardUID', 'no'], [])->whereRowNotIn(['boardUID', 'no'], [])->toSql();

		$this->assertSame('SELECT * FROM `posts` AS `posts` WHERE (1=0 AND 1=1)', $sql);
		$this->assertSame([], $params);
		$this->assertThrows(fn() => $this->qb()->whereRowIn(['boardUID', 'no'], [[1]])->toSql(), \InvalidArgumentException::class);
		$this->assertThrows(fn() => $this->qb()->whereRowIn(['nope', 'no'], [[1, 2]])->toSql(), \InvalidArgumentException::class);
	}

	public function testWhereNeverInsideOrGroup(): void {
		[$sql, $params] = $this->qb()->where('no', 1)->whereGroup(fn($group) => $group->whereNever())->toSql();

		$this->assertSame('SELECT * FROM `posts` AS `posts` WHERE ((`no` = :p0) AND (1=0))', $sql);
		$this->assertSame([':p0' => 1], $params);
	}
}
