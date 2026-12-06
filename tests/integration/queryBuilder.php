<?php

/**
 * Integration tests for the query builder against a real MariaDB with the migrated schema:
 * reads, writes, upserts, joins, unions, windows, locks.
 *
 *   KOKO_TEST_DSN='mysql:host=127.0.0.1;dbname=koko_test;charset=utf8mb4' \
 *   KOKO_TEST_USER=claude KOKO_TEST_PASS=claude_local_dev php tests/integration/queryBuilder.php
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit("This script must be run from the command line.\n");
}

$root = dirname(__DIR__, 2);

require_once $root . '/autoload.php';
require_once $root . '/code/Kokonotsuba/constants.php';
require_once $root . '/code/Kokonotsuba/libraries/lib_database.php';
require_once $root . '/code/Kokonotsuba/libraries/lib_query.php';

use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\migrations\migrationLedger;
use Kokonotsuba\migrations\migrationRunner;
use Kokonotsuba\migrations\schemaInspector;
use Kokonotsuba\database\query\liveSchemaProvider;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;

$passed = 0;
$failed = [];

function testCase(string $name, callable $fn): void {
	global $passed, $failed;

	try {
		$fn();
		$passed++;
		echo "  \033[32m✓\033[0m {$name}\n";
	} catch (Throwable $e) {
		$failed[] = $name;
		echo "  \033[31m✗\033[0m {$name}\n      {$e->getMessage()}\n";
	}
}

function assertSameValue(mixed $expected, mixed $actual, string $message): void {
	if ($expected !== $actual) {
		throw new RuntimeException($message . "\n      expected: " . json_encode($expected) . "\n      actual:   " . json_encode($actual));
	}
}

$dsn  = getenv('KOKO_TEST_DSN') ?: '';
$user = getenv('KOKO_TEST_USER') ?: '';
$pass = getenv('KOKO_TEST_PASS') ?: '';

if ($dsn === '' || !preg_match('/host=([^;]+)/', $dsn, $hostMatch) || !preg_match('/dbname=([^;]+)/', $dsn, $nameMatch)) {
	fwrite(STDERR, "KOKO_TEST_DSN must be set and contain host= and dbname=.\n");
	exit(2);
}

preg_match('/charset=([^;]+)/', $dsn, $charsetMatch);

try {
	$pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
	fwrite(STDERR, "No database reachable: {$e->getMessage()}\n");
	exit(2);
}

databaseConnection::createInstance([
	'DATABASE_DRIVER' => 'mysql',
	'DATABASE_HOST' => $hostMatch[1],
	'DATABASE_NAME' => $nameMatch[1],
	'DATABASE_CHARSET' => $charsetMatch[1] ?? 'utf8mb4',
	'DATABASE_USERNAME' => $user,
	'DATABASE_PASSWORD' => $pass,
]);

$databaseConnection = databaseConnection::getInstance();
$tableNames = require $root . '/tables.php';

$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
	$pdo->exec("DROP TABLE IF EXISTS `{$table}`");
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

(new migrationRunner(
	$databaseConnection,
	new migrationLedger($databaseConnection, $tableNames['SCHEMA_MIGRATION_TABLE']),
	new schemaInspector($databaseConnection, $nameMatch[1]),
	$tableNames,
	$root,
	Kokonotsuba\KOKO_VERSION,
	static function (string $message, string $level): void {}
))->up();

$schema = new liveSchemaProvider($databaseConnection);
$accounts = $tableNames['ACCOUNT_TABLE'];

/**
 * Fresh builder on a table.
 *
 * @param mixed $source Table or derived source.
 * @param string|null $alias Alias.
 * @return queryBuilder
 */
$qb = static fn(mixed $source = null, ?string $alias = null): queryBuilder => new queryBuilder($databaseConnection, $schema, $source ?? $accounts, $alias);

/**
 * Fail unless the callable throws the class.
 *
 * @param callable $fn Code.
 * @param string $class Expected throwable.
 * @return void
 */
function assertThrowsClass(callable $fn, string $class): void {
	try {
		$fn();
	} catch (Throwable $e) {
		if ($e instanceof $class) {
			return;
		}
		throw new RuntimeException('expected ' . $class . ', got ' . get_class($e) . ': ' . $e->getMessage());
	}
	throw new RuntimeException("expected {$class}, nothing thrown");
}

echo "\nquery builder\n";

testCase('insert returns the new id and first() reads it back', function () use ($qb) {
	$id = $qb()->insert(['username' => 'alice', 'role' => 10, 'password_hash' => 'h']);
	$row = $qb()->select('username', 'role')->where('id', (int)$id)->first();

	assertSameValue(['username' => 'alice', 'role' => 10], $row, 'row');
});

testCase('insertMany writes every row', function () use ($qb) {
	$written = $qb()->insertMany([
		['username' => 'bob', 'role' => 20, 'password_hash' => 'h'],
		['username' => 'carol', 'role' => 30, 'password_hash' => 'h'],
	]);

	assertSameValue(2, $written, 'rows');
	assertSameValue(3, $qb()->count(), 'count');
});

testCase('insert ignore skips a duplicate, upsert updates it', function () use ($qb) {
	assertSameValue(0, $qb()->ignore()->insertMany([['username' => 'bob', 'role' => 99, 'password_hash' => 'h']]), 'ignored');

	$qb()->onDuplicate(['role' => sql::inserted('role')])->insertMany([['username' => 'bob', 'role' => 25, 'password_hash' => 'h']]);
	assertSameValue(25, $qb()->select('role')->where('username', 'bob')->value(), 'upserted');
});

testCase('update with an increment, scoped by where', function () use ($qb) {
	$changed = $qb()->where('username', 'carol')->update(['number_of_actions' => sql::increment('number_of_actions', 2)]);

	assertSameValue(1, $changed, 'affected');
	assertSameValue(2, $qb()->select('number_of_actions')->where('username', 'carol')->value(), 'value');
});

testCase('update and delete without where are refused', function () use ($qb) {
	assertThrowsClass(fn() => $qb()->update(['role' => 0]), LogicException::class);
	assertThrowsClass(fn() => $qb()->delete(), LogicException::class);
});

testCase('pluck, whereIn with hostile keys, exists', function () use ($qb) {
	$names = $qb()->select('username')->whereIn('role', ['x) OR (1=1' => 10, 'y' => 30])->orderBy('username')->pluck();

	assertSameValue(['alice', 'carol'], $names, 'names');
	assertSameValue(true, $qb()->where('username', 'alice')->exists(), 'exists');
	assertSameValue(false, $qb()->where('username', 'nobody')->exists(), 'missing');
});

testCase('count respects distinct and group by', function () use ($qb) {
	$qb()->insert(['username' => 'dave', 'role' => 10, 'password_hash' => 'h']);

	assertSameValue(3, $qb()->select('role')->distinct()->count(), 'distinct roles');
	assertSameValue(3, $qb()->select('role')->groupBy('role')->count(), 'groups');
});

testCase('union all as a derived table, window function, case', function () use ($qb, $accounts) {
	$low = $qb(null, 'a')->select('a.username')->where('a.role', '<', 20);
	$high = $qb(null, 'a')->select('a.username')->where('a.role', '>=', 30);
	$names = $qb(sql::unionAll($low, $high), 'u')->select('u.username')->orderBy('u.username')->pluck();
	assertSameValue(['alice', 'carol', 'dave'], $names, 'union');

	$ranked = $qb()->select('username')
		->selectAs(sql::over(sql::fn('ROW_NUMBER'))->partitionBy('role')->orderBy('username'), 'rn')
		->selectAs(sql::case()->when(sql::op('role', '>=', sql::value(30)), sql::value('staff'))->else(sql::value('user')), 'kind')
		->where('role', 10)->orderBy('username')->get();
	assertSameValue([['username' => 'alice', 'rn' => 1, 'kind' => 'user'], ['username' => 'dave', 'rn' => 2, 'kind' => 'user']], $ranked, 'window');
});

testCase('joined update and joined delete', function () use ($qb, $accounts) {
	// self-join: bump everyone sharing alice's role
	$qb(null, 'a')->join($accounts, 'b', 'b.role', '=', 'a.role')->where('b.username', 'alice')->update(['a.number_of_actions' => 7]);
	assertSameValue([7, 7], array_map('intval', $qb()->select('number_of_actions')->where('role', 10)->orderBy('username')->pluck()), 'joined update');

	$deleted = $qb(null, 'a')->join($accounts, 'b', 'b.role', '=', 'a.role')->where('b.username', 'dave')->delete();
	assertSameValue(2, $deleted, 'joined delete');
});

testCase('plain delete', function () use ($qb) {
	assertSameValue(1, $qb()->where('username', 'carol')->delete(), 'deleted');
});

testCase('for update inside a transaction, get_lock without a table', function () use ($qb, $databaseConnection) {
	$databaseConnection->beginTransaction();
	$role = $qb()->select('role')->where('username', 'bob')->forUpdate()->value();
	$databaseConnection->commit();
	assertSameValue(25, $role, 'locked read');

	$got = (new queryBuilder($databaseConnection, new liveSchemaProvider($databaseConnection)))->selectAs(sql::fn('GET_LOCK', sql::value('qb_test'), sql::value(1)), 'got')->value();
	assertSameValue(1, (int)$got, 'lock');
});

testCase('the guard and the schema refuse what the builder never emits', function () use ($qb) {
	assertThrowsClass(fn() => $qb()->where('no_such_column', 1)->get(), InvalidArgumentException::class);
	assertThrowsClass(fn() => $qb()->where('role) OR (1=1', 1)->get(), InvalidArgumentException::class);
});

testCase('a NULL inside an IN list matches NULL rows, NOT IN still matches the rest', function () use ($qb) {
	// fresh rows: qa1 and qa2 never logged in, qa3 did
	$qb()->insertMany([
		['username' => 'qa1', 'role' => 10, 'password_hash' => 'h', 'number_of_actions' => 0],
		['username' => 'qa2', 'role' => 20, 'password_hash' => 'h', 'number_of_actions' => 0],
	]);
	$qb()->insert(['username' => 'qa3', 'role' => 30, 'password_hash' => 'h', 'number_of_actions' => 4, 'last_login' => '2026-01-01 00:00:00']);
	$qa = fn() => $qb()->select('username')->where('username', 'LIKE', 'qa%')->orderBy('username');

	assertSameValue(['qa1', 'qa2'], $qa()->whereIn('last_login', [null])->pluck(), 'IN (NULL)');
	assertSameValue(['qa1', 'qa2', 'qa3'], $qa()->whereIn('last_login', ['2026-01-01 00:00:00', null])->pluck(), 'IN (x, NULL)');
	assertSameValue(['qa2', 'qa3'], $qa()->whereNotIn('username', ['qa1', null])->pluck(), 'NOT IN (x, NULL)');
});

testCase('an empty group never scopes an update', function () use ($qb) {
	assertThrowsClass(fn() => $qb()->whereGroup(static function ($group): void {})->update(['role' => 0]), LogicException::class);
	assertSameValue(20, $qb()->select('role')->where('username', 'qa2')->value(), 'untouched');
});

testCase('typed binding: ints in LIMIT/OFFSET, bools and floats compare as numbers', function () use ($qb) {
	$qa = fn() => $qb()->select('username')->where('username', 'LIKE', 'qa%')->orderBy('username');

	assertSameValue(['qa2'], $qa()->limit(1, 1)->pluck(), 'limit offset');
	assertSameValue(['qa1', 'qa2'], $qa()->where('number_of_actions', false)->pluck(), 'false = 0');
	assertSameValue(['qa3'], $qa()->where('number_of_actions', '>', false)->where('role', '>', 24.5)->pluck(), '> false, float');
});

testCase('first() reads one row, exists() keeps a grouped alias, firstAs hydrates', function () use ($qb) {
	$qa = fn() => $qb()->select('username')->where('username', 'LIKE', 'qa%');

	assertSameValue('qa1', $qa()->orderBy('username')->first()['username'], 'first');
	assertSameValue(true, $qb()->selectAs(sql::fn('DATE', 'date_added'), 'day')->groupBy('day')->exists(), 'grouped exists');
	assertSameValue('qa3', $qa()->orderBy('username', 'DESC')->firstAs(stdClass::class)->username, 'firstAs');
	assertSameValue(false, $qa()->where('username', 'nobody')->first(), 'no row');
	assertSameValue(false, $qa()->where('username', 'nobody')->value(), 'no value');
	assertSameValue([], $qa()->where('username', 'nobody')->pluck(), 'no pluck');
});

testCase('stacked statements are refused by the connection', function () use ($databaseConnection, $qb, $accounts) {
	$before = $qb()->count();

	assertThrowsClass(fn() => $databaseConnection->execute("UPDATE `{$accounts}` SET role = 1 WHERE id = 0; DELETE FROM `{$accounts}`"), PDOException::class);
	assertSameValue($before, $qb()->count(), 'rows survive');
});

echo "\n";

if ($failed) {
	echo "\033[31m" . count($failed) . " failed\033[0m, {$passed} passed\n";
	exit(1);
}

echo "\033[32mAll {$passed} tests passed.\033[0m\n";
exit(0);
