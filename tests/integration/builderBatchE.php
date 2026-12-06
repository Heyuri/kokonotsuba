<?php

/**
 * Integration tests for threadRepository methods converted to the query builder (batch E).
 * Each converted public method runs against a real MariaDB with the migrated schema.
 *
 *   KOKO_TEST_DSN='mysql:host=127.0.0.1;dbname=koko_test;charset=utf8mb4' \
 *   KOKO_TEST_USER=claude KOKO_TEST_PASS=claude_local_dev php tests/integration/builderBatchE.php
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

// ---------------------------------------------------------------------------
// Fixtures: board 1 holds t-one (3 posts) and t-two (2 posts); board 2 holds t-three
// ---------------------------------------------------------------------------

$postTable = $tableNames['POST_TABLE'];
$threadTable = $tableNames['THREAD_TABLE'];

$pdo->exec(
	"INSERT INTO `{$tableNames['BOARD_TABLE']}` (board_uid, board_identifier, board_title, storage_directory_name, listed)
	 VALUES (1, 'a', 'Board A', 'a', 1), (2, 'b', 'Board B', 'b', 1), (3, 'c', 'Board C', 'c', 1)"
);

$insertThread = $pdo->prepare(
	"INSERT INTO `{$threadTable}` (thread_uid, post_op_number, post_op_post_uid, boardUID, last_bump_time, last_reply_time, thread_created_time)
	 VALUES (:thread, :no, :uid, :board, :bump, :bump, :created)"
);

$insertPost = $pdo->prepare(
	"INSERT INTO `{$postTable}`
	 (post_uid, no, boardUID, thread_uid, post_position, is_op, root, pwd, now, name, email, sub, com, host, status)
	 VALUES (:uid, :no, :board, :thread, :pos, :is_op, :root, '', '', 'Anonymous', '', '', 'c', '10.0.0.1', '')"
);

// thread rows: uid, OP number, OP post uid, board, bump time, created time
$threadFixtures = [
	['t-one', 1, 1, 1, '2026-01-01 10:00:00', '2026-01-01 09:00:00'],
	['t-two', 4, 4, 1, '2026-01-02 10:00:00', '2026-01-02 09:00:00'],
	['t-three', 1, 6, 2, '2026-01-03 10:00:00', '2026-01-03 09:00:00'],
];
foreach ($threadFixtures as [$thread, $no, $uid, $board, $bump, $created]) {
	$insertThread->execute([':thread' => $thread, ':no' => $no, ':uid' => $uid, ':board' => $board, ':bump' => $bump, ':created' => $created]);
}

// post rows: uid, no, board, thread, position, is_op, root
$postFixtures = [
	[1, 1, 1, 't-one', 0, 1, '2026-01-01 09:00:00'],
	[2, 2, 1, 't-one', 1, 0, '2026-01-01 09:30:00'],
	[3, 3, 1, 't-one', 2, 0, '2026-01-04 12:00:00'],
	[4, 4, 1, 't-two', 0, 1, '2026-01-02 09:00:00'],
	[5, 5, 1, 't-two', 1, 0, '2026-01-02 09:10:00'],
	[6, 1, 2, 't-three', 0, 1, '2026-01-03 09:00:00'],
];
foreach ($postFixtures as [$uid, $no, $board, $thread, $pos, $isOp, $rootTime]) {
	$insertPost->execute([':uid' => $uid, ':no' => $no, ':board' => $board, ':thread' => $thread, ':pos' => $pos, ':is_op' => $isOp, ':root' => $rootTime]);
}

$threads = new threadRepository(
	$databaseConnection,
	$postTable,
	$threadTable,
	$tableNames['THREAD_THEMES_TABLE'],
	$tableNames['DELETED_POSTS_TABLE'],
	$tableNames['FILE_TABLE'],
	$tableNames['ACCOUNT_TABLE'],
	$tableNames['SOUDANE_TABLE'],
	$tableNames['NOTE_TABLE'],
);

/**
 * Minimal board stand-in: the repository only asks for its UID.
 *
 * @param int $uid Board UID.
 * @return object
 */
function boardStub(int $uid): object {
	return new class($uid) {
		public function __construct(private int $uid) {}
		public function getBoardUID(): int { return $this->uid; }
	};
}

/**
 * One column of one thread row.
 *
 * @param PDO $pdo Connection.
 * @param string $table Thread table.
 * @param string $column Column.
 * @param string $threadUid Thread UID.
 * @return mixed
 */
function threadColumn(PDO $pdo, string $table, string $column, string $threadUid): mixed {
	$statement = $pdo->prepare("SELECT `{$column}` FROM `{$table}` WHERE thread_uid = ?");
	$statement->execute([$threadUid]);

	return $statement->fetchColumn();
}

echo "threadRepository (builder batch E)\n";

testCase('mapThreadUidListToPostNumber returns OP number and board, newest bump first', function () use ($threads) {
	assertSameValue(
		[['post_op_number' => 1, 'boardUID' => 2], ['post_op_number' => 1, 'boardUID' => 1]],
		$threads->mapThreadUidListToPostNumber(['a' => 't-one', 'b' => 't-three']),
		'rows'
	);
	assertSameValue([], $threads->mapThreadUidListToPostNumber([]), 'empty');
});

testCase('getLastThreadTimeFromBoard is the newest creation time, null on an empty board', function () use ($threads) {
	assertSameValue('2026-01-02 09:00:00', $threads->getLastThreadTimeFromBoard(boardStub(1)), 'board 1');
	assertSameValue(null, $threads->getLastThreadTimeFromBoard(boardStub(3)), 'empty board');
});

testCase('resolveThreadUidFromResno finds the thread on its own board only', function () use ($threads) {
	assertSameValue('t-two', $threads->resolveThreadUidFromResno(boardStub(1), 4), 'hit');
	assertSameValue('t-three', $threads->resolveThreadUidFromResno(boardStub(2), 1), 'same number, other board');
	assertSameValue(false, $threads->resolveThreadUidFromResno(boardStub(2), 99), 'miss');
});

testCase('getAllPostCounts and getPostCountFromThread count every post', function () use ($threads) {
	assertSameValue(['t-one' => 3, 't-two' => 2], $threads->getAllPostCounts(['t-one', 't-two', 't-one']), 'counts');
	assertSameValue(3, (int)$threads->getPostCountFromThread('t-one'), 'single');
	assertSameValue(0, (int)$threads->getPostCountFromThread('t-missing'), 'missing thread');
});

testCase('getFirstPostsFromThreads indexes each OP by thread', function () use ($threads) {
	$ops = $threads->getFirstPostsFromThreads(['t-one', 't-two']);
	assertSameValue(['t-one', 't-two'], array_keys($ops), 'keys');
	assertSameValue(4, (int)$ops['t-two']->getUid(), 'OP of t-two');
});

testCase('getPageOfThread counts threads bumped no later than it', function () use ($threads) {
	assertSameValue(1, (int)$threads->getPageOfThread('t-one', 2), 't-one');
	assertSameValue(2, (int)$threads->getPageOfThread('t-three', 2), 't-three');
	assertSameValue(false, $threads->getPageOfThread('t-missing', 2), 'missing');
});

testCase('getThreadUidsCreatedBetween is a half-open window on one board', function () use ($threads) {
	assertSameValue(['t-one'], $threads->getThreadUidsCreatedBetween(1, '2026-01-01 09:00:00', '2026-01-02 09:00:00'), 'window');
	assertSameValue([], $threads->getThreadUidsCreatedBetween(2, '2026-01-01 00:00:00', '2026-01-02 00:00:00'), 'other board');
});

testCase('bumpThread sets bump and reply time to the newest post', function () use ($threads, $pdo, $threadTable) {
	$threads->bumpThread('t-one');
	assertSameValue('2026-01-04 12:00:00', threadColumn($pdo, $threadTable, 'last_bump_time', 't-one'), 'bump');
	assertSameValue('2026-01-04 12:00:00', threadColumn($pdo, $threadTable, 'last_reply_time', 't-one'), 'reply');
	assertSameValue('2026-01-02 10:00:00', threadColumn($pdo, $threadTable, 'last_bump_time', 't-two'), 'other thread untouched');
});

testCase('updateThreadLastReplyTime stamps the current time', function () use ($threads, $pdo, $threadTable) {
	$threads->updateThreadLastReplyTime('t-two');
	$now = (string)$pdo->query('SELECT CURRENT_TIMESTAMP')->fetchColumn();
	$stamped = (string)threadColumn($pdo, $threadTable, 'last_reply_time', 't-two');
	assertSameValue(true, abs(strtotime($now) - strtotime($stamped)) <= 5, "stamped {$stamped} vs {$now}");
});

testCase('updatePostForBoardMove renumbers and rehomes one post', function () use ($threads, $pdo, $postTable) {
	$threads->updatePostForBoardMove(5, 50, 2, 'moved');
	$row = $pdo->query("SELECT no, boardUID, com FROM `{$postTable}` WHERE post_uid IN (4, 5) ORDER BY post_uid")->fetchAll(PDO::FETCH_ASSOC);
	assertSameValue([['no' => 4, 'boardUID' => 1, 'com' => 'c'], ['no' => 50, 'boardUID' => 2, 'com' => 'moved']], $row, 'rows');
});

testCase('reparentPostsToThread and reindexPostPositions renumber the merged thread', function () use ($threads, $pdo, $postTable) {
	$threads->reparentPostsToThread(['t-two'], 't-one');
	$threads->reindexPostPositions('t-one');
	$rows = $pdo->query("SELECT post_uid, is_op, post_position FROM `{$postTable}` WHERE thread_uid = 't-one' ORDER BY post_position")->fetchAll(PDO::FETCH_ASSOC);
	$expected = [
		['post_uid' => 1, 'is_op' => 1, 'post_position' => 0],
		['post_uid' => 2, 'is_op' => 0, 'post_position' => 1],
		['post_uid' => 4, 'is_op' => 0, 'post_position' => 2],
		['post_uid' => 5, 'is_op' => 0, 'post_position' => 3],
		['post_uid' => 3, 'is_op' => 0, 'post_position' => 4],
	];
	assertSameValue($expected, $rows, 'positions');
	assertSameValue(0, (int)$pdo->query("SELECT COUNT(*) FROM `{$postTable}` WHERE thread_uid = 't-two'")->fetchColumn(), 'source emptied');
	$threads->reparentPostsToThread([], 't-one');
});

testCase('addThreadsBatch inserts every row and returns consecutive ids', function () use ($threads, $pdo, $threadTable) {
	$ids = $threads->addThreadsBatch([
		['board_uid' => 3, 'post_op_number' => 7, 'thread_uid' => 't-batch-1'],
		['board_uid' => 3, 'post_op_number' => 8, 'thread_uid' => 't-batch-2'],
	]);
	$rows = $pdo->query("SELECT insert_id, thread_uid, post_op_post_uid, post_op_number FROM `{$threadTable}` WHERE boardUID = 3 ORDER BY insert_id")->fetchAll(PDO::FETCH_ASSOC);
	assertSameValue(array_map('intval', $ids), array_column($rows, 'insert_id'), 'ids');
	assertSameValue(['t-batch-1', 't-batch-2'], array_column($rows, 'thread_uid'), 'uids');
	assertSameValue([0, 0], array_column($rows, 'post_op_post_uid'), 'placeholder OP uid');
	assertSameValue([], $threads->addThreadsBatch([]), 'empty');
});

echo "\n";

if ($failed) {
	echo "\033[31m" . count($failed) . " failed\033[0m, {$passed} passed\n";
	exit(1);
}

echo "\033[32mAll {$passed} tests passed.\033[0m\n";
exit(0);
