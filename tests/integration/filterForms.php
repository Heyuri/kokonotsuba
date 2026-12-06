<?php

/**
 * Integration tests for the shared filter rules against a real MariaDB, applied to builders.
 *
 *   KOKO_TEST_DSN='mysql:host=127.0.0.1;dbname=koko_test;charset=utf8mb4' \
 *   KOKO_TEST_USER=claude KOKO_TEST_PASS=claude_local_dev php tests/integration/filterForms.php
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
use Kokonotsuba\action_log\actionLoggerRepository;
use Kokonotsuba\post\attachment\fileRepository;
use Kokonotsuba\post\postRepository;
use Kokonotsuba\quote_link\quoteLinkRepository;
use Kokonotsuba\thread\postRedirectRepository;
use Kokonotsuba\thread\threadRepository;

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


$t = static fn(string $key): string => $tableNames[$key];

$posts = new postRepository($databaseConnection, $t('POST_TABLE'), $t('THREAD_TABLE'), $t('DELETED_POSTS_TABLE'), $t('FILE_TABLE'), $t('SOUDANE_TABLE'), $t('NOTE_TABLE'), $t('ACCOUNT_TABLE'), $t('COUNTRY_FLAG_TABLE'), $t('DISPLAY_IP_TABLE'), $t('REPORT_TABLE'), $t('BOARD_TABLE'));
$files = new fileRepository($databaseConnection, $t('FILE_TABLE'), $t('POST_TABLE'), $t('DELETED_POSTS_TABLE'));
$quoteLinks = new quoteLinkRepository($databaseConnection, $t('QUOTE_LINK_TABLE'), $t('POST_TABLE'), $t('THREAD_TABLE'), $t('DELETED_POSTS_TABLE'));
$actionLog = new actionLoggerRepository($databaseConnection, $t('ACTIONLOG_TABLE'), $t('BOARD_TABLE'));
$redirects = new postRedirectRepository($databaseConnection, $t('THREAD_REDIRECT_TABLE'), $t('THREAD_TABLE'));

/**
 * Post parameters as postRegistData::toParams() emits them.
 *
 * @param int $no Post number.
 * @param string $threadUid Thread UID.
 * @param int $isOp 1 for the opening post.
 * @param string $com Comment.
 * @param int $boardUid Board UID.
 * @return array<string, mixed>
 */
function postParams(int $no, string $threadUid, int $isOp, string $com, int $boardUid = 1): array {
	return [
		':no' => $no, ':poster_hash' => 'ph', ':boardUID' => $boardUid, ':thread_uid' => $threadUid,
		':post_position' => $no, ':is_op' => $isOp, ':root' => gmdate('Y-m-d H:i:s'), ':category' => '',
		':tag' => '', ':pwd' => 'pw', ':now' => 'now', ':name' => 'anon', ':tripcode' => '',
		':secure_tripcode' => '', ':capcode' => '', ':email' => 'sage', ':sub' => '', ':com' => $com,
		':host' => '10.0.0.1', ':visitor_token_hash' => null, ':status' => '', ':text_format' => 0,
	];
}

/**
 * The same parameters keyed by bare column names, as threadService passes them.
 *
 * @param array<string, mixed> $params Colon-keyed parameters.
 * @return array<string, mixed>
 */
function bareParams(array $params): array {
	$bare = [];
	foreach ($params as $key => $value) {
		$bare[ltrim($key, ':')] = $value;
	}
	return $bare;
}

// two boards, a thread with an OP and two replies, and a second thread on board 2
$databaseConnection->execute("INSERT INTO `{$t('BOARD_TABLE')}` (board_uid, board_title, storage_directory_name) VALUES (1, 'Board One', 'one'), (2, 'Board Two', 'two')");
$databaseConnection->execute("INSERT INTO `{$t('THREAD_TABLE')}` (thread_uid, post_op_number, post_op_post_uid, boardUID) VALUES ('t-1', 10, 0, 1), ('t-2', 5, 0, 2)");
$opUid = $posts->insertPost(postParams(10, 't-1', 1, 'opening'));
$batch = $posts->insertPostsBatch([postParams(11, 't-1', 0, 'reply a'), postParams(12, 't-1', 0, 'reply b')]);
$replyA = $batch[0];
$replyB = $batch[1];
$otherUid = $posts->insertPost(bareParams(postParams(5, 't-2', 1, 'other', 2)));
$databaseConnection->execute("UPDATE `{$t('THREAD_TABLE')}` SET post_op_post_uid = IF(thread_uid = 't-1', {$opUid}, {$otherUid})");

$threads = new threadRepository($databaseConnection, $t('POST_TABLE'), $t('THREAD_TABLE'), $t('THREAD_THEMES_TABLE'), $t('DELETED_POSTS_TABLE'), $t('FILE_TABLE'), $t('ACCOUNT_TABLE'), $t('SOUDANE_TABLE'), $t('NOTE_TABLE'), $t('COUNTRY_FLAG_TABLE'), $t('DISPLAY_IP_TABLE'), $t('REPORT_TABLE'));

$actionLog->insertLogEntry('alice', '10', 'Deleted No.5', 'post.delete', '10.0.0.1', 1);
$actionLog->insertLogEntry('bob', '20', 'Banned 100%', 'ban.add', '192.168.1.5', 2);
$actionLog->insertLogEntry('carol', '20', 'Edited', 'post.edit', '10.0.0.9', 1);

echo "\nfilter forms\n";

testCase('action log: board and role lists ignore hostile keys', function () use ($actionLog) {
	assertSameValue(2, $actionLog->getAmountOfLogEntries(['board' => [1]]), 'board 1');
	assertSameValue(2, $actionLog->getAmountOfLogEntries(['role' => ['x) OR (1=1' => 20]]), 'role 20');
	assertSameValue(2, count($actionLog->fetchLogEntries(10, 0, ['board' => ['B) OR (1=1' => 1]], 'id', 'ASC')), 'fetched');
});

testCase('action log: contains matches % literally', function () use ($actionLog) {
	assertSameValue(1, $actionLog->getAmountOfLogEntries(['log_action' => '100%']), '100%');
	assertSameValue(1, $actionLog->getAmountOfLogEntries(['log_action' => '%']), 'a lone % is literal');
	assertSameValue(3, $actionLog->getAmountOfLogEntries(['log_action' => '*']), '* is the wildcard');
});

testCase('action log: IP regexp wildcard, types, swapped dates', function () use ($actionLog) {
	assertSameValue(2, $actionLog->getAmountOfLogEntries(['ip_address' => '10.0.0.*']), 'ip');
	assertSameValue(0, $actionLog->getAmountOfLogEntries(['action_type' => []]), 'no types');
	assertSameValue(1, $actionLog->getAmountOfLogEntries(['action_type' => ['ban.add']]), 'one type');
	assertSameValue(3, $actionLog->getAmountOfLogEntries(['date_after' => '2999-01-01', 'date_before' => '2000-01-01']), 'swapped range');
});

testCase('posts through the bridge: boards, comment, IP', function () use ($posts) {
	assertSameValue(3, (int)$posts->postCount(['board' => [1]]), 'board 1');
	assertSameValue(1, (int)$posts->postCount(['board' => ['x) OR (1=1' => 2]]), 'hostile key');
	assertSameValue(2, (int)$posts->postCount(['comment' => 'reply']), 'comment');
	assertSameValue(0, (int)$posts->postCount(['comment' => '%']), 'literal %');
	assertSameValue(4, (int)$posts->postCount(['ip_address' => '10.0.*']), 'ip wildcard');
	assertSameValue(1, count($posts->getFilteredPosts(10, 0, ['comment' => 'reply*b']) ?: []), 'filtered fetch');
});

testCase('threads through the bridge: board and date bound', function () use ($threads) {
	assertSameValue(1, (int)$threads->getFilteredThreadCount(['board' => [2]]), 'board 2');
	assertSameValue(0, (int)$threads->getFilteredThreadCount(['created_before' => '2000-01-01']), 'created before');
	assertSameValue(2, count($threads->fetchFilteredThreads(['board' => ['a' => 1, 'b' => 2]], 'last_bump_time', 10, 0)), 'fetch');
});

echo "\n";

if ($failed) {
	echo "\033[31m" . count($failed) . " failed\033[0m, {$passed} passed\n";
	exit(1);
}

echo "\033[32mAll {$passed} tests passed.\033[0m\n";
exit(0);
