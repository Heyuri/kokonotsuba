<?php

namespace Koko\Tests\Unit\Kokonotsuba;

use Koko\Tests\Framework\TestCase;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\arraySchemaProvider;
use Kokonotsuba\database\query\compileContext;
use Kokonotsuba\database\query\conditionGroup;
use Kokonotsuba\database\query\liveSchemaProvider;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;
use Kokonotsuba\database\query\sqlBinder;

/** Query builder audit: the bugs it found, and hostile strings fed into every entry point. */
final class QueryBuilderAuditTest extends TestCase {
	/** Strings no entry point may splice into SQL text. */
	private const HOSTILE = [
		"no'", 'no"', 'zz`', '`zz` OR 1', 'no``; x', 'no; DROP TABLE posts', 'no/*', '/* x */no', 'no -- x', 'no#', "no\n", "no\r",
		"no\0", "no\0x", "col\n", 'no｀', 'ｎo', 'nö', 'a.b.c', 'posts.no.x', 'no) OR (1=1', '1no', ' no', 'no ',
		'', 'DESC; DROP TABLE posts', 'SLEEP(5)', 'no\\', "no\t", "no\u{2028}",
	];

	/**
	 * Recording connection that answers every read and write without a database.
	 *
	 * @return databaseConnection
	 */
	private function connection(): databaseConnection {
		return new class extends databaseConnection {
			public string $query = '';
			public array $params = [];
			public mixed $answer = false;

			public function __construct() {}

			public function executeWithRowCount(string $query, array $params = []): int {
				return $this->record($query, $params, 1);
			}

			public function fetchOne(string $query, array $params = [], int $fetchMode = \PDO::FETCH_ASSOC) {
				return $this->record($query, $params, $this->answer);
			}

			public function fetchAsClass(string $query, array $params = [], string $className = '') {
				return $this->record($query, $params, false);
			}

			public function fetchValue(string $query, array $params = [], int $columnIndex = 0) {
				return $this->record($query, $params, $this->answer);
			}

			public function fetchAllAsArray(string $query, array $params = []) {
				return $this->record($query, $params, []);
			}

			public function lastInsertId() {
				return '7';
			}

			private function record(string $query, array $params, mixed $result): mixed {
				$this->query = $query;
				$this->params = $params;

				return $result;
			}
		};
	}

	/**
	 * Builder over a fixed schema.
	 *
	 * @param databaseConnection|null $connection Connection, a recording one by default.
	 * @param mixed $source Table or derived source.
	 * @param string|null $alias Alias.
	 * @return queryBuilder
	 */
	private function qb(?databaseConnection $connection = null, mixed $source = 'posts', ?string $alias = null): queryBuilder {
		$schema = new arraySchemaProvider([
			'posts' => ['post_uid', 'no', 'thread_uid', 'boardUID', 'com', 'sub', 'root', 'is_op'],
			'threads' => ['thread_uid', 'boardUID', 'last_bump_time'],
		]);

		return new queryBuilder($connection ?? $this->connection(), $schema, $source, $alias);
	}

	// ─── Fixed bugs ─────────────────────────────────────────────

	public function testEmptyGroupDoesNotScopeAnUpdateOrDelete(): void {
		$noop = static function (conditionGroup $group): void {};

		$this->assertThrows(fn() => $this->qb()->whereGroup($noop)->update(['no' => 1]), \LogicException::class);
		$this->assertThrows(fn() => $this->qb()->whereExpr(new conditionGroup())->delete(), \LogicException::class);
	}

	public function testEmptyOrGroupDoesNotWidenTheMatch(): void {
		[$sql] = $this->qb()->where('no', 1)->orWhereGroup(static function (conditionGroup $group): void {})->toSql();

		$this->assertSame('SELECT * FROM `posts` AS `posts` WHERE ((`no` = :p0))', $sql);
	}

	public function testSubqueryWithoutWhereStillCounts(): void {
		$builder = $this->qb();
		$builder->whereExpr($builder->sub('threads')->select('thread_uid'));

		$this->assertFalse($builder->isEmpty());
	}

	public function testNullInsideInListIsANullTest(): void {
		[$in, $inParams] = $this->qb()->whereIn('sub', ['a', null])->toSql();
		[$notIn] = $this->qb()->whereNotIn('sub', [null, 'a'])->toSql();
		[$onlyNull] = $this->qb()->whereIn('sub', [null])->toSql();

		$this->assertStringContains('WHERE ((`sub` IN (:p0) OR `sub` IS NULL))', $in);
		$this->assertSame([':p0' => 'a'], $inParams);
		$this->assertStringContains('WHERE ((`sub` NOT IN (:p0) AND `sub` IS NOT NULL))', $notIn);
		$this->assertStringContains('WHERE (`sub` IS NULL)', $onlyNull);
	}

	public function testIsOperatorWithNullIsANullTest(): void {
		[$sql, $params] = $this->qb()->where('sub', 'IS', null)->where('com', 'is not', null)->toSql();

		$this->assertStringContains('`sub` IS NULL AND `com` IS NOT NULL', $sql);
		$this->assertSame([], $params);
	}

	public function testFirstValueAndFirstAsReadOneRow(): void {
		$connection = $this->connection();

		$this->qb($connection)->where('no', 1)->first();
		$this->assertStringContains(' LIMIT :p1', $connection->query);
		$this->assertSame(1, $connection->params[':p1']);

		$this->qb($connection)->select('no')->value();
		$this->assertStringContains(' LIMIT :p0', $connection->query);

		$this->qb($connection)->firstAs(\stdClass::class);
		$this->assertStringContains(' LIMIT :p0', $connection->query);
	}

	public function testFirstKeepsAnExplicitLimitAndRowLocks(): void {
		$connection = $this->connection();
		$builder = $this->qb($connection)->limit(5, 10);

		$builder->first();
		$this->assertSame([':p0' => 5, ':p1' => 10], $connection->params);

		$this->qb($connection)->where('no', 1)->forUpdate()->first();
		$this->assertStringNotContains('LIMIT', $connection->query);

		// the builder itself is untouched
		[$sql] = $this->qb()->where('no', 1)->toSql();
		$this->assertStringNotContains('LIMIT', $sql);
	}

	public function testExistsKeepsAGroupedSelectList(): void {
		$connection = $this->connection();
		$connection->answer = '1';

		$found = $this->qb($connection)->selectAs(sql::fn('DATE', 'root'), 'day')->groupBy('day')->exists();

		$this->assertTrue($found);
		$this->assertStringContains('GROUP BY `day` LIMIT', $connection->query);
	}

	public function testInsertWithoutColumnsIsRefused(): void {
		$this->assertThrows(fn() => $this->qb()->insert([]), \InvalidArgumentException::class);
		$this->assertThrows(fn() => $this->qb()->insertMany([[]]), \InvalidArgumentException::class);
	}

	public function testInsertReturnsTheIdAsString(): void {
		$this->assertSame('7', $this->qb()->insert(['no' => 1]));
	}

	public function testWildcardsAndListKeysCannotBeWritten(): void {
		$this->assertThrows(fn() => $this->qb()->allRows()->update(['*' => 1]), \InvalidArgumentException::class);
		$this->assertThrows(fn() => $this->qb()->allRows()->update(['posts.*' => 1]), \InvalidArgumentException::class);
		$this->assertThrows(fn() => $this->qb()->insert([1]), \InvalidArgumentException::class);
		$this->assertThrows(fn() => $this->qb()->onDuplicate(['*' => 1])->insert(['no' => 1]), \InvalidArgumentException::class);
	}

	public function testIdentifiersLongerThanMariaDbAllowsAreRefused(): void {
		compileContext::assertIdentifier(str_repeat('a', 64));

		$this->assertThrows(fn() => compileContext::assertIdentifier(str_repeat('a', 65)), \InvalidArgumentException::class);
	}

	public function testShapeOnlyReachesSubqueries(): void {
		$where = new conditionGroup();
		$where->whereExists($this->qb(null, 'anything')->where('whatever', 1));

		$sql = $where->compile(compileContext::shapeOnly(new sqlBinder()));

		$this->assertStringContains('`whatever` = :p0', $sql);
	}

	public function testShapeOnlyIsNeverUsedOutsideTests(): void {
		$root = dirname(__DIR__, 3);
		$offenders = [];

		// every PHP file under code/ and module/
		foreach ($this->sourceFiles([$root . '/code', $root . '/module']) as $path) {
			$offenders = array_merge($offenders, $this->shapeOnlyCaller($path));
		}

		$this->assertSame([], $offenders);
	}

	public function testUnknownColumnsReloadTheSchemaOnlyOnce(): void {
		$connection = new class extends databaseConnection {
			public int $loads = 0;

			public function __construct() {}

			public function fetchAllAsIndexArray(string $query, array $params = []) {
				$this->loads++;

				return [['t', 'a']];
			}
		};
		liveSchemaProvider::forget();
		$schema = new liveSchemaProvider($connection);

		// hit, then one reload on the first miss, then no more
		$this->assertTrue($schema->hasColumn('t', 'a'));
		$this->assertFalse($schema->hasColumn('t', 'b'));
		$this->assertFalse($schema->hasColumn('t', 'c'));
		$this->assertFalse($schema->hasColumn('u', 'd'));
		$this->assertSame(2, $connection->loads);

		// forget() restores the reload
		liveSchemaProvider::forget();
		$this->assertFalse($schema->hasColumn('t', 'b'));
		$this->assertSame(4, $connection->loads);
		liveSchemaProvider::forget();
	}

	// ─── Hostile input sweep ────────────────────────────────────

	public function testHostileStringsNeverBecomeSqlText(): void {
		// every hostile string through every entry point
		foreach (self::HOSTILE as $hostile) {
			$this->sweepEntryPoints($hostile);
		}
	}

	public function testHostileValuesAreOnlyBound(): void {
		// value positions bind the string as it is
		foreach (self::HOSTILE as $hostile) {
			$this->assertBound($hostile, fn() => $this->qb()->where('com', 'LIKE', $hostile)->toSql());
			$this->assertBound($hostile, fn() => $this->qb()->whereIn('com', [$hostile])->toSql());
			$this->assertBound($hostile, fn() => $this->qb()->where(sql::match(['com'], $hostile), '>', 0)->toSql());
			$this->assertBound($hostile, fn() => $this->writeSql(fn(queryBuilder $q) => $q->insert(['com' => $hostile])));
			$this->assertBound($hostile, fn() => $this->writeSql(fn(queryBuilder $q) => $q->where('no', 1)->update(['com' => $hostile])));
		}
	}

	/**
	 * Run every identifier, operator and keyword entry point with one hostile string.
	 *
	 * @param string $hostile Hostile string.
	 * @return void
	 */
	private function sweepEntryPoints(string $hostile): void {
		$entryPoints = $this->entryPoints($hostile);

		// each must throw or leave the string out of the SQL
		foreach ($entryPoints as $name => $build) {
			$this->assertRefusedOrAbsent($hostile, $name, $build);
		}
	}

	/**
	 * Builders that take the string where SQL text is made.
	 *
	 * @param string $h Hostile string.
	 * @return array<string, callable(): array{0: string, 1: array}>
	 */
	private function entryPoints(string $h): array {
		$join = fn(string $table, string $alias, string $left, string $op, string $right) => $this->qb()->join($table, $alias, $left, $op, $right)->toSql();

		return [
			'select' => fn() => $this->qb()->select($h)->toSql(),
			'selectAs alias' => fn() => $this->qb()->selectAs('no', $h)->toSql(),
			'where column' => fn() => $this->qb()->where($h, 1)->toSql(),
			'where operator' => fn() => $this->qb()->where('no', $h, 1)->toSql(),
			'whereColumn' => fn() => $this->qb()->whereColumn('no', '=', $h)->toSql(),
			'whereIn column' => fn() => $this->qb()->whereIn($h, [1])->toSql(),
			'whereNull' => fn() => $this->qb()->whereNull($h)->toSql(),
			'whereRowIn' => fn() => $this->qb()->whereRowIn([$h], [[1]])->toSql(),
			'orderBy column' => fn() => $this->qb()->orderBy($h)->toSql(),
			'orderBy direction' => fn() => $this->qb()->orderBy('no', $h)->toSql(),
			'groupBy' => fn() => $this->qb()->groupBy($h)->toSql(),
			'join table' => fn() => $join($h, 't', 't.thread_uid', '=', 'posts.thread_uid'),
			'join alias' => fn() => $join('threads', $h, 'posts.thread_uid', '=', 'posts.thread_uid'),
			'join operator' => fn() => $join('threads', 't', 't.thread_uid', $h, 'posts.thread_uid'),
			'join right' => fn() => $join('threads', 't', 't.thread_uid', '=', $h),
			'from table' => fn() => $this->qb(null, $h)->toSql(),
			'from alias' => fn() => $this->qb(null, 'posts', $h)->toSql(),
			'derived alias' => fn() => $this->qb(null, $this->qb()->select('no'), $h)->toSql(),
			'union alias' => fn() => $this->qb(null, sql::unionAll($this->qb()->select('no'), $this->qb()->select('no')), $h)->toSql(),
			'sub table' => fn() => $this->qb()->whereExists($this->qb()->sub($h))->toSql(),
			'fn name' => fn() => $this->qb()->select(sql::fn($h, 'no'))->toSql(),
			'fn argument' => fn() => $this->qb()->select(sql::fn('MAX', $h))->toSql(),
			'count' => fn() => $this->qb()->select(sql::countDistinct($h))->toSql(),
			'coalesce' => fn() => $this->qb()->select(sql::coalesce('no', $h))->toSql(),
			'cast type' => fn() => $this->qb()->select(sql::cast('no', $h))->toSql(),
			'interval unit' => fn() => $this->qb()->select(sql::fn('DATE_SUB', 'root', sql::interval(1, $h)))->toSql(),
			'keyword' => fn() => $this->qb()->select(sql::keyword($h))->toSql(),
			'op' => fn() => $this->qb()->select(sql::op('no', $h, 'no'))->toSql(),
			'col' => fn() => $this->qb()->select(sql::col($h))->toSql(),
			'match column' => fn() => $this->qb()->where(sql::match([$h], 'x'), '>', 0)->toSql(),
			'window partition' => fn() => $this->qb()->select(sql::over(sql::fn('ROW_NUMBER'))->partitionBy($h))->toSql(),
			'window order' => fn() => $this->qb()->select(sql::over(sql::fn('ROW_NUMBER'))->orderBy('no', $h))->toSql(),
			'inserted' => fn() => $this->writeSql(fn(queryBuilder $q) => $q->onDuplicate(['no' => sql::inserted($h)])->insert(['no' => 1])),
			'increment' => fn() => $this->writeSql(fn(queryBuilder $q) => $q->where('no', 1)->update(['no' => sql::increment($h)])),
			'insert key' => fn() => $this->writeSql(fn(queryBuilder $q) => $q->insert([$h => 1])),
			'insertMany key' => fn() => $this->writeSql(fn(queryBuilder $q) => $q->insertMany([['no' => 1], [$h => 1]])),
			'update key' => fn() => $this->writeSql(fn(queryBuilder $q) => $q->where('no', 1)->update([$h => 1])),
			'onDuplicate key' => fn() => $this->writeSql(fn(queryBuilder $q) => $q->onDuplicate([$h => 1])->insert(['no' => 1])),
			'insertFrom column' => fn() => $this->writeSql(fn(queryBuilder $q) => $q->insertFrom([$h], $this->qb()->select('no'))),
			'binder prefix' => fn() => [(new sqlBinder($h))->bind(1), []],
		];
	}

	/**
	 * Run a write on a recording connection and return what it sent.
	 *
	 * @param callable(queryBuilder): mixed $write Write to run.
	 * @return array{0: string, 1: array}
	 */
	private function writeSql(callable $write): array {
		$connection = $this->connection();
		$write($this->qb($connection));

		return [$connection->query, $connection->params];
	}

	/**
	 * The build throws InvalidArgumentException, or its SQL text does not hold the string.
	 *
	 * @param string $hostile Hostile string.
	 * @param string $name Entry point name, for the failure message.
	 * @param callable(): array{0: string, 1: array} $build Build to run.
	 * @return void
	 */
	private function assertRefusedOrAbsent(string $hostile, string $name, callable $build): void {
		// refused is fine
		try {
			[$sql] = $build();
		} catch (\InvalidArgumentException) {
			$this->pass();
			return;
		}

		// otherwise the string must not be in the text (the empty string is in every text)
		$leaked = $hostile !== '' && str_contains($sql, $hostile);
		$this->assertFalse($leaked, "{$name} put " . json_encode($hostile) . " into SQL: {$sql}");
	}

	/**
	 * The build binds the string as a parameter and leaves it out of the SQL text.
	 *
	 * @param string $hostile Hostile string.
	 * @param callable(): array{0: string, 1: array} $build Build to run.
	 * @return void
	 */
	private function assertBound(string $hostile, callable $build): void {
		[$sql, $params] = $build();

		// bound as is
		$this->assertContains($hostile, array_values($params));

		// never spliced
		$this->assertFalse($hostile !== '' && str_contains($sql, $hostile), json_encode($hostile) . " in SQL: {$sql}");
	}

	/**
	 * Every PHP file under the given directories.
	 *
	 * @param array<int, string> $directories Directories.
	 * @return array<int, string>
	 */
	private function sourceFiles(array $directories): array {
		$files = [];

		// walk each tree
		foreach ($directories as $directory) {
			$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
			$files = array_merge($files, $this->phpPaths($iterator));
		}

		return $files;
	}

	/**
	 * Paths of the PHP files an iterator yields.
	 *
	 * @param iterable<\SplFileInfo> $iterator Files.
	 * @return array<int, string>
	 */
	private function phpPaths(iterable $iterator): array {
		$paths = [];

		// keep .php only
		foreach ($iterator as $file) {
			if ($file->getExtension() === 'php') {
				$paths[] = $file->getPathname();
			}
		}

		return $paths;
	}

	/**
	 * The file, when it calls compileContext::shapeOnly() and is not compileContext itself.
	 *
	 * @param string $path File.
	 * @return array<int, string>
	 */
	private function shapeOnlyCaller(string $path): array {
		$callsIt = str_contains((string)file_get_contents($path), 'shapeOnly(');

		return $callsIt && basename($path) !== 'compileContext.php' ? [$path] : [];
	}
}
