<?php

/**
 * Integration tests for databaseConnection's parameter name guard, against a real MariaDB.
 *
 * Repositories build placeholders such as ":board_{$index}" and splice the same name into the
 * SQL text. When $index is a request array key, that key is injected SQL. The guard in
 * databaseConnection::run() refuses any named parameter that is not a plain identifier.
 *
 * Usage - point this at a throwaway database:
 *
 *   KOKO_TEST_DSN='mysql:host=127.0.0.1;dbname=koko_test;charset=utf8mb4' \
 *   KOKO_TEST_USER=claude KOKO_TEST_PASS=claude_local_dev \
 *   php tests/integration/paramNameGuard.php
 *
 * Exit code is 0 when everything passes, 1 on failure, 2 when no database is reachable.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit("This script must be run from the command line.\n");
}

$root = dirname(__DIR__, 2);

require_once $root . '/autoload.php';
require_once $root . '/code/Kokonotsuba/constants.php';
require_once $root . '/code/Kokonotsuba/libraries/lib_database.php';

use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\liveSchemaProvider;
use Kokonotsuba\database\query\queryBuilder;

// ---------------------------------------------------------------------------
// Tiny runner
// ---------------------------------------------------------------------------

$passed = 0;
$failed = [];

/**
 * Run one named test and record the result.
 *
 * @param string $name Test name.
 * @param callable $fn Test body; throws on failure.
 * @return void
 */
function testCase(string $name, callable $fn): void {
	global $passed, $failed;

	try {
		$fn();
		$passed++;
		echo "  \033[32m✓\033[0m {$name}\n";
	} catch (Throwable $e) {
		echo "  \033[31m✗\033[0m {$name}\n";
		$failed[] = $name . "\n      " . str_replace("\n", "\n      ", $e->getMessage());
	}
}

/**
 * Fail unless both values are identical.
 *
 * @param mixed $expected Expected value.
 * @param mixed $actual Actual value.
 * @param string $message Failure message.
 * @return void
 */
function assertSameValue(mixed $expected, mixed $actual, string $message): void {
	if ($expected !== $actual) {
		throw new RuntimeException(
			$message . "\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true)
		);
	}
}

/**
 * Fail unless the callable throws InvalidArgumentException.
 *
 * @param callable $fn Code expected to be refused.
 * @param string $message Failure message.
 * @return void
 */
function assertRefused(callable $fn, string $message): void {
	try {
		$fn();
	} catch (InvalidArgumentException $e) {
		return;
	}

	throw new RuntimeException($message . ': no InvalidArgumentException');
}

// ---------------------------------------------------------------------------
// Connection
// ---------------------------------------------------------------------------

$dsn = getenv('KOKO_TEST_DSN') ?: '';
$user = getenv('KOKO_TEST_USER') ?: '';
$pass = getenv('KOKO_TEST_PASS') ?: '';

if ($dsn === '' || !preg_match('/host=([^;]+)/', $dsn, $hostMatch) || !preg_match('/dbname=([^;]+)/', $dsn, $nameMatch)) {
	fwrite(STDERR, "Set KOKO_TEST_DSN (with host= and dbname=) / KOKO_TEST_USER / KOKO_TEST_PASS.\n");
	exit(2);
}

try {
	$pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
	fwrite(STDERR, "Cannot reach the test database: {$e->getMessage()}\n");
	exit(2);
}

databaseConnection::createInstance([
	'DATABASE_DRIVER' => 'mysql',
	'DATABASE_HOST' => $hostMatch[1],
	'DATABASE_NAME' => $nameMatch[1],
	'DATABASE_CHARSET' => 'utf8mb4',
	'DATABASE_USERNAME' => $user,
	'DATABASE_PASSWORD' => $pass,
]);

$db = databaseConnection::getInstance();

// scratch table: rows 1 and 2, nothing matches 99
$pdo->exec('DROP TABLE IF EXISTS guard_probe');
$pdo->exec('CREATE TABLE guard_probe (id INT NOT NULL PRIMARY KEY)');
$pdo->exec('INSERT INTO guard_probe (id) VALUES (1), (2)');

// the vulnerable pattern: request keys spliced into placeholder names
$hostileKeys = ['B' => 99, 'B) OR (1=1' => 99];
$clauses = [];
$hostileParams = [];
foreach ($hostileKeys as $key => $value) {
	$clauses[] = "id = :b_{$key}";
	$hostileParams[":b_{$key}"] = $value;
}
$hostileQuery = 'SELECT id FROM guard_probe WHERE (' . implode(' OR ', $clauses) . ')';

echo "\nparameter name guard\n";

testCase('raw PDO really is injectable with this pattern (proves the test means something)', function () use ($pdo, $hostileQuery, $hostileParams) {
	// raw PDO, emulated prepares, same query and params
	$stmt = $pdo->prepare($hostileQuery);
	$stmt->execute($hostileParams);

	// board 99 does not exist, yet every row comes back
	assertSameValue(2, count($stmt->fetchAll()), 'rows leaked through raw PDO');
});

testCase('the guard refuses the same hostile named parameter', function () use ($db, $hostileQuery, $hostileParams) {
	assertRefused(fn() => $db->fetchAllAsArray($hostileQuery, $hostileParams), 'hostile key');
});

testCase('every query helper is guarded', function () use ($db) {
	$params = [':bad name' => 1];
	$query = 'SELECT id FROM guard_probe WHERE id = 1';
	assertRefused(fn() => $db->execute($query, $params), 'execute');
	assertRefused(fn() => $db->executeWithRowCount($query, $params), 'executeWithRowCount');
	assertRefused(fn() => $db->fetchAllAsArray($query, $params), 'fetchAllAsArray');
	assertRefused(fn() => $db->fetchAllAsIndexArray($query, $params), 'fetchAllAsIndexArray');
	assertRefused(fn() => $db->fetchOne($query, $params), 'fetchOne');
	assertRefused(fn() => $db->fetchColumn($query, $params), 'fetchColumn');
	assertRefused(fn() => $db->fetchValue($query, $params), 'fetchValue');
});

testCase('malformed named parameters are refused, with or without the colon', function () use ($db) {
	// each of these could carry SQL or break the placeholder parser
	$badNames = [
		':a b', 'a b', ':a)', ':a-b', ":a'", ':a"', ':a`', ':a;', ':a/*', ":a\n", "a\n",
		':', '', ':1a', '1a', '::a', ':a.b', ':é', ":a\0",
	];

	// all must be refused
	foreach ($badNames as $name) {
		assertRefused(fn() => $db->fetchOne('SELECT 1', [$name => 1]), var_export($name, true));
	}
});

testCase('a refused write never reaches the database', function () use ($db, $pdo) {
	// the hostile parameter rides on an otherwise valid delete
	$params = [':id' => 1, ':x) OR (1=1' => 1];
	assertRefused(fn() => $db->execute('DELETE FROM guard_probe WHERE id = :id', $params), 'delete');

	// both rows still there
	assertSameValue(2, (int)$pdo->query('SELECT COUNT(*) FROM guard_probe')->fetchColumn(), 'row count');
});

testCase('well-formed named and positional parameters still work', function () use ($db) {
	// with colon, without colon, underscores and digits
	assertSameValue(1, (int)$db->fetchValue('SELECT id FROM guard_probe WHERE id = :id_1', [':id_1' => 1]), 'colon');
	assertSameValue(2, (int)$db->fetchValue('SELECT id FROM guard_probe WHERE id = :_Id2', ['_Id2' => 2]), 'no colon');

	// positional list
	assertSameValue(2, count($db->fetchAllAsArray('SELECT id FROM guard_probe WHERE id IN (?, ?)', [1, 2])), 'positional');

	// no parameters at all
	assertSameValue(2, (int)$db->fetchValue('SELECT COUNT(*) FROM guard_probe'), 'none');
});

testCase('a builder IN list ignores hostile string keys', function () use ($db) {
	// keys from a request must not show up in the statement
	$query = (new queryBuilder($db, new liveSchemaProvider($db), 'guard_probe'))->whereIn('id', ['B) OR (1=1' => 1, 'x' => 2]);
	[$sql] = $query->toSql();
	assertSameValue(false, str_contains($sql, '1=1'), 'hostile key in SQL');

	// and the result runs
	assertSameValue(2, count($query->get()), 'rows');
});

$pdo->exec('DROP TABLE IF EXISTS guard_probe');

echo "\n";

if ($failed) {
	echo "\033[31m" . count($failed) . " failed\033[0m, {$passed} passed\n";
	foreach ($failed as $failure) {
		echo "  - {$failure}\n";
	}
	exit(1);
}

echo "\033[32mAll {$passed} tests passed.\033[0m\n";
exit(0);
