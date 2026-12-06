<?php

/**
 * Integration tests for the threadRepository reads moved onto the query builder, against a real
 * MariaDB. A fixture of three boards with sticky, bumped, merged and deleted threads, deleted and
 * restored posts and file-level deletions pins the rows, order and derived columns of every read.
 *
 * Usage - point this at a throwaway database; it drops every table in it on each run:
 *
 *   KOKO_TEST_DSN='mysql:host=127.0.0.1;dbname=koko_test;charset=utf8mb4' \
 *   KOKO_TEST_USER=claude KOKO_TEST_PASS=claude_local_dev \
 *   php tests/integration/builderThreads.php
 *
 * KOKO_SNAPSHOT=/path/file additionally writes every result serialized, so two versions of the
 * repository can be compared row for row.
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
require_once $root . '/code/Kokonotsuba/libraries/lib_query.php';

use Kokonotsuba\board\board;
use Kokonotsuba\board\boardData;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\migrations\migrationLedger;
use Kokonotsuba\migrations\migrationRunner;
use Kokonotsuba\migrations\schemaInspector;
use Kokonotsuba\thread\threadRepository;

$passed = 0;
$failed = [];
$snapshots = [];

/**
 * Run one named test and record the outcome.
 *
 * @param string $name Test name.
 * @param callable $fn Test body.
 * @return void
 */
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

/**
 * Strict equality assertion.
 *
 * @param mixed $expected Expected value.
 * @param mixed $actual Actual value.
 * @param string $message Failure message.
 * @return void
 */
function assertSameValue(mixed $expected, mixed $actual, string $message): void {
	if ($expected !== $actual) {
		throw new RuntimeException($message . "\n      expected: " . json_encode($expected) . "\n      actual:   " . json_encode($actual));
	}
}

/**
 * Record a result for the snapshot file and hand it back.
 *
 * @param string $label Unique label of the call.
 * @param mixed $value Result.
 * @return mixed The result.
 */
function snap(string $label, mixed $value): mixed {
	global $snapshots;

	$snapshots[$label] = serialize($value);

	return $value;
}

/**
 * Post uids of a result, in order.
 *
 * @param array|null $posts Post objects.
 * @return int[]
 */
function postUids(?array $posts): array {
	return array_map(fn($post) => $post->getUid(), $posts ?? []);
}

/**
 * post_uid => objective position of a result.
 *
 * @param array|null $posts Post objects.
 * @return array<int, int>
 */
function postPositions(?array $posts): array {
	$positions = [];

	foreach ($posts ?? [] as $post) {
		$positions[$post->getUid()] = $post->getObjectivePosition();
	}

	return $positions;
}

/**
 * Thread uids of a result, in order.
 *
 * @param array|null $threads Thread objects.
 * @return string[]
 */
function threadUids(?array $threads): array {
	return array_map(fn($thread) => $thread->getUid(), $threads ?? []);
}

/**
 * thread_uid => number_of_posts of a result.
 *
 * @param array|null $threads Thread objects.
 * @return array<string, int>
 */
function threadCounts(?array $threads): array {
	$counts = [];

	foreach ($threads ?? [] as $thread) {
		$counts[$thread->getUid()] = $thread->getPostCount();
	}

	return $counts;
}

/**
 * A board object carrying only its uid.
 *
 * @param int $boardUid Board uid.
 * @return board
 */
function stubBoard(int $boardUid): board {
	$data = new boardData();
	$data->board_uid = $boardUid;

	$board = (new ReflectionClass(board::class))->newInstanceWithoutConstructor();
	(new ReflectionProperty(board::class, 'boardData'))->setValue($board, $data);

	return $board;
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
// Fixture
// ---------------------------------------------------------------------------

$pdo->exec(
	"INSERT INTO `{$tableNames['BOARD_TABLE']}` (board_uid, board_identifier, board_title, storage_directory_name, listed)
	 VALUES (1, 'a', 'A', 'a', 1), (2, 'b', 'B', 'b', 1), (3, 'c', 'C', 'c', 1)"
);

$insertThread = $pdo->prepare(
	"INSERT INTO `{$tableNames['THREAD_TABLE']}`
	 (thread_uid, post_op_number, post_op_post_uid, boardUID, last_bump_time, last_reply_time, thread_created_time, is_sticky)
	 VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
);
$insertPost = $pdo->prepare(
	"INSERT INTO `{$tableNames['POST_TABLE']}`
	 (post_uid, no, boardUID, thread_uid, post_position, is_op, root, pwd, now, name, email, sub, com, host, status)
	 VALUES (?, ?, ?, ?, 0, ?, ?, '', '', 'Anonymous', ?, '', ?, '10.0.0.1', '')"
);

// thread uid, op number, op uid, board, bumped, replied, created, sticky
$threadRows = [
	['t1', 10, 1, 1, '2026-01-05 00:00:00', '2026-01-05 00:00:00', '2026-01-01 00:00:00', 1],
	['t2', 20, 4, 1, '2026-01-06 00:00:00', '2026-01-07 00:00:00', '2026-01-02 00:00:00', 0],
	['t3', 30, 9, 1, '2026-01-08 00:00:00', '2026-01-08 00:00:00', '2026-01-03 00:00:00', 0],
	['1234', 40, 12, 1, '2026-01-04 00:00:00', '2026-01-04 00:00:00', '2026-01-04 00:00:00', 0],
	['t5', 50, 25, 1, '2026-01-03 00:00:00', '2026-01-03 00:00:00', '2026-01-05 00:00:00', 0],
	['t6', 5, 30, 2, '2026-01-09 00:00:00', '2026-01-09 00:00:00', '2026-01-06 00:00:00', 0],
	['t7', 7, 32, 2, '2026-01-01 00:00:00', '2026-01-01 00:00:00', '2026-01-07 00:00:00', 1],
	['t8', 8, 33, 3, '2026-01-02 00:00:00', '2026-01-02 00:00:00', '2026-01-08 00:00:00', 0],
];
foreach ($threadRows as $row) {
	$insertThread->execute($row);
}

// post uid, number, board, thread, is_op, email
$postRows = [
	[1, 10, 1, 't1', 1, ''], [2, 11, 1, 't1', 0, ''], [3, 12, 1, 't1', 0, ''],
	[4, 20, 1, 't2', 1, ''], [5, 21, 1, 't2', 0, ''], [6, 22, 1, 't2', 0, ''], [7, 23, 1, 't2', 0, 'sage'], [8, 24, 1, 't2', 0, ''],
	[9, 30, 1, 't3', 1, ''], [10, 31, 1, 't3', 0, ''], [11, 32, 1, 't3', 0, ''],
	[12, 40, 1, '1234', 1, ''],
	[13, 41, 1, '1234', 0, ''], [14, 42, 1, '1234', 0, ''], [15, 43, 1, '1234', 0, ''], [16, 44, 1, '1234', 0, ''],
	[17, 45, 1, '1234', 0, ''], [18, 46, 1, '1234', 0, ''], [19, 47, 1, '1234', 0, ''], [20, 48, 1, '1234', 0, ''],
	// merged thread: an absorbed reply older than the OP
	[24, 49, 1, 't5', 0, ''], [25, 50, 1, 't5', 1, ''], [26, 51, 1, 't5', 0, ''],
	[30, 5, 2, 't6', 1, ''], [31, 6, 2, 't6', 0, ''],
	[32, 7, 2, 't7', 1, ''],
	[33, 8, 3, 't8', 1, ''],
];
foreach ($postRows as [$uid, $no, $board, $thread, $isOp, $email]) {
	$insertPost->execute([$uid, $no, $board, $thread, $isOp, "2026-01-01 00:00:{$uid}", $email, "post {$uid}"]);
}

// files: one on reply 3, two on OP 4
$pdo->exec(
	"INSERT INTO `{$tableNames['FILE_TABLE']}` (id, post_uid, file_name, stored_filename, file_ext, file_md5, timestamp_added)
	 VALUES (1, 3, 'a', 's1', '.png', 'm1', '2026-01-01 00:00:00'), (2, 4, 'b', 's2', '.png', 'm2', '2026-01-01 00:00:00'), (3, 4, 'c', 's3', '.png', 'm3', '2026-01-01 00:00:00')"
);

// post deletions (5, OP 9, 11, 16), a restored one (8) and a file-only one (file 3 of OP 4)
$pdo->exec(
	"INSERT INTO `{$tableNames['DELETED_POSTS_TABLE']}` (post_uid, deleted_by, file_only, file_id, restored_at, deleted_at)
	 VALUES (5, NULL, 0, NULL, NULL, '2026-01-02 00:00:00'),
	        (9, NULL, 0, NULL, NULL, '2026-01-02 00:00:00'),
	        (11, NULL, 0, NULL, NULL, '2026-01-02 00:00:00'),
	        (16, NULL, 0, NULL, NULL, '2026-01-02 00:00:00'),
	        (8, NULL, 0, NULL, '2026-01-03 00:00:00', '2026-01-02 00:00:00'),
	        (4, NULL, 1, 3, NULL, '2026-01-02 00:00:00')"
);

// a theme on thread 1234, added by an account
$pdo->exec("INSERT INTO `{$tableNames['ACCOUNT_TABLE']}` (id, username, password_hash) VALUES (1, 'mod', 'x')");
$pdo->exec(
	"INSERT INTO `{$tableNames['THREAD_THEMES_TABLE']}` (thread_uid, background_hex_color, date_added, added_by)
	 VALUES ('1234', '#123456', '2026-01-01 00:00:00', 1)"
);

$threads = new threadRepository(
	$databaseConnection,
	$tableNames['POST_TABLE'],
	$tableNames['THREAD_TABLE'],
	$tableNames['THREAD_THEMES_TABLE'],
	$tableNames['DELETED_POSTS_TABLE'],
	$tableNames['FILE_TABLE'],
	$tableNames['ACCOUNT_TABLE'],
	$tableNames['SOUDANE_TABLE'],
	$tableNames['NOTE_TABLE'],
);

echo "threadRepository builder reads ({$nameMatch[1]})\n\n";

// ---------------------------------------------------------------------------
// Thread rows
// ---------------------------------------------------------------------------

testCase('getThreadByUid hides a deleted thread unless asked', function () use ($threads) {
	assertSameValue(false, snap('byUid t3', $threads->getThreadByUid('t3')), 'deleted thread');
	assertSameValue(false, $threads->getThreadByUid('nope'), 'missing thread');

	$t3 = snap('byUid t3 incl', $threads->getThreadByUid('t3', true));
	assertSameValue([true, 3], [$t3->isThreadDeleted(), $t3->getPostCount()], 'deleted thread, counted with deleted posts');
});

testCase('getThreadByUid carries counts, file deletion and theme', function () use ($threads) {
	$t2 = snap('byUid t2', $threads->getThreadByUid('t2'));
	assertSameValue([false, true, 4], [$t2->isThreadDeleted(), $t2->isAttachmentDeleted(), $t2->getPostCount()], 't2');

	$t2all = snap('byUid t2 incl', $threads->getThreadByUid('t2', true));
	assertSameValue(5, $t2all->getPostCount(), 't2 with deleted posts');

	$themed = snap('byUid 1234', $threads->getThreadByUid('1234'));
	assertSameValue(['#123456', 'mod', '2026-01-01 00:00:00', 8, false], [$themed->getBackgroundColor(), $themed->getThemeAddedBy(), $themed->getThemeDateAdded(), $themed->getPostCount(), $themed->isAttachmentDeleted()], 'theme');
});

testCase('fetchThreadUIDsByBoard orders, pages and hides deleted threads', function () use ($threads) {
	assertSameValue(['t2', 't1', '1234', 't5'], snap('uids default', $threads->fetchThreadUIDsByBoard('1')), 'by bump');
	assertSameValue(['t1', '1234'], snap('uids page', $threads->fetchThreadUIDsByBoard('1', 1, 2)), 'paged');
	assertSameValue(['t1', 't2', '1234', 't5'], snap('uids op asc', $threads->fetchThreadUIDsByBoard('1', 0, 0, 'post_op_number', 'asc')), 'op number asc');
	assertSameValue(['t2', 't1', '1234', 't5'], snap('uids bogus', $threads->fetchThreadUIDsByBoard('1', 0, 0, 'bogus', 'sideways')), 'fallbacks');
	assertSameValue([], $threads->fetchThreadUIDsByBoard('9'), 'empty board');
});

testCase('fetchThreadUIDsByBoard sorts by visible post count', function () use ($threads) {
	// number_of_posts is allowlisted but is no column of the thread table
	$byPosts = $threads->fetchThreadUIDsByBoard('1', 0, 0, 'number_of_posts', 'DESC');
	assertSameValue(['1234', 't2'], array_slice($byPosts, 0, 2), 'most posts first');
	assertSameValue(4, count($byPosts), 'every visible thread');
});

testCase('getFilteredThreadCount applies every filter', function () use ($threads) {
	$cases = [
		'none'            => [[], false, 7],
		'none incl'       => [[], true, 8],
		'board'           => [['board' => [1]], false, 4],
		'hostile keys'    => [['board' => ["x') OR 1=1 --" => 2, 'k`' => 3]], false, 3],
		'hostile values'  => [['board' => ['1 OR 1=1', '2']], false, 2],
		'created after'   => [['created_after' => '2026-01-03 12:00:00'], false, 5],
		'created before'  => [['created_before' => '2026-01-03 00:00:00'], true, 2],
		'bumped after'    => [['bumped_after' => '2026-01-05 00:00:00'], false, 2],
		'bumped incl'     => [['bumped_after' => '2026-01-05 00:00:00'], true, 3],
		'replied after'   => [['replied_after' => '2026-01-06 00:00:00'], false, 2],
		'thread uid'      => [['thread_uid' => 't1'], false, 1],
		'deleted uid'     => [['board' => [1], 'thread_uid' => 't3'], false, 0],
		'deleted uid inc' => [['board' => [1], 'thread_uid' => 't3'], true, 1],
		'quote in uid'    => [['thread_uid' => "t1' OR '1'='1"], true, 0],
	];

	foreach ($cases as $label => [$filters, $includeDeleted, $expected]) {
		assertSameValue($expected, snap("count {$label}", $threads->getFilteredThreadCount($filters, $includeDeleted)), $label);
	}
});

testCase('fetchFilteredThreads orders, pages and filters', function () use ($threads) {
	$boards = ['board' => [1, 2]];
	assertSameValue(['t6', 't2', 't1', '1234', 't5', 't7'], threadUids(snap('fft bump', $threads->fetchFilteredThreads($boards, 'last_bump_time', 10, 0))), 'by bump, no sticky lead');
	assertSameValue(['t2', 't1'], threadUids(snap('fft page', $threads->fetchFilteredThreads($boards, 'last_bump_time', 2, 1))), 'paged');
	assertSameValue(['t5', '1234', 't2', 't1', 't7', 't6'], threadUids(snap('fft op', $threads->fetchFilteredThreads($boards, 'post_op_number', 10, 0))), 'op number desc');
	assertSameValue(['t6', 't2', 't1', '1234', 't5', 't7'], threadUids($threads->fetchFilteredThreads($boards, 'bogus; DROP', 10, 0)), 'order fallback');
	assertSameValue(['t6', 't2', 't1', '1234', 't5', 't7'], threadUids($threads->fetchFilteredThreads($boards, 'last_post_time', 10, 0)), 'non-column name falls back');

	$all = snap('fft incl', $threads->fetchFilteredThreads($boards, 'last_bump_time', 10, 0, true));
	assertSameValue(['t6' => 2, 't3' => 3, 't2' => 5, 't1' => 3, '1234' => 9, 't5' => 3, 't7' => 1], threadCounts($all), 'with deleted');
	assertSameValue(['t8'], threadUids(snap('fft created', $threads->fetchFilteredThreads(['created_after' => '2026-01-07 12:00:00'], 'last_bump_time', 10, 0))), 'created after');
	assertSameValue([], $threads->fetchFilteredThreads($boards, 'last_bump_time', 0, 0), 'zero amount');
});

testCase('getThreadsFromBoard puts sticky threads first', function () use ($threads) {
	$visible = snap('board 1', $threads->getThreadsFromBoard(1));
	assertSameValue(['t1' => 3, 't2' => 4, '1234' => 8, 't5' => 3], threadCounts($visible), 'visible');
	assertSameValue(['t1', 't3', 't2', '1234', 't5'], threadUids(snap('board 1 incl', $threads->getThreadsFromBoard(1, 50, 0, 'last_bump_time', 'DESC', true))), 'with deleted');
	assertSameValue(['t2', '1234'], threadUids(snap('board 1 page', $threads->getThreadsFromBoard(1, 2, 1))), 'paged');
	assertSameValue(['t1', '1234', 't2', 't5'], threadUids(snap('board 1 posts', $threads->getThreadsFromBoard(1, 0, 0, 'number_of_posts'))), 'by post count');
	assertSameValue(['t1', 't2', '1234', 't5'], threadUids(snap('board 1 op asc', $threads->getThreadsFromBoard(1, 0, 0, 'post_op_number', 'ASC'))), 'op asc');
	assertSameValue(['t7', 't6'], threadUids(snap('board 2', $threads->getThreadsFromBoard(2))), 'board 2 sticky first');
	assertSameValue(null, $threads->getThreadsFromBoard(9), 'empty board');
});

testCase('getThreadsFromBoard refuses an unknown order', function () use ($threads) {
	try {
		$threads->getThreadsFromBoard(1, 10, 0, 'bogus');
	} catch (RuntimeException $e) {
		return;
	}
	throw new RuntimeException('no exception');
});

testCase('threadCountFromBoard', function () use ($threads) {
	assertSameValue(4, (int)snap('tcount 1', $threads->threadCountFromBoard(stubBoard(1))), 'board 1');
	assertSameValue(5, (int)snap('tcount 1 incl', $threads->threadCountFromBoard(stubBoard(1), true)), 'board 1 incl');
	assertSameValue(2, (int)snap('tcount 2', $threads->threadCountFromBoard(stubBoard(2))), 'board 2');
});

// ---------------------------------------------------------------------------
// Posts of threads
// ---------------------------------------------------------------------------

testCase('getPostsFromThread pages replies and keeps the OP', function () use ($threads) {
	$t2 = snap('pft t2', $threads->getPostsFromThread('t2'));
	assertSameValue([4 => 0, 6 => 1, 7 => 2, 8 => 3], postPositions($t2), 'visible');
	assertSameValue([4 => 0, 5 => 1, 6 => 2, 7 => 3, 8 => 4], postPositions(snap('pft t2 incl', $threads->getPostsFromThread('t2', true))), 'with deleted');
	assertSameValue([4 => 0, 7 => 2, 8 => 3], postPositions(snap('pft t2 page', $threads->getPostsFromThread('t2', false, 2, 1))), 'paged');
	assertSameValue([4], postUids(snap('pft t2 op', $threads->getPostsFromThread('t2', false, 0))), 'zero amount keeps the OP');
	assertSameValue([25, 24, 26], postUids(snap('pft t5', $threads->getPostsFromThread('t5'))), 'merged: OP first');
	assertSameValue(null, $threads->getPostsFromThread('t3'), 'deleted thread');
	assertSameValue([9, 10, 11], postUids(snap('pft t3 incl', $threads->getPostsFromThread('t3', true))), 'deleted thread incl');
});

testCase('getPostsFromThread merges attachment rows', function () use ($threads) {
	$t2 = $threads->getPostsFromThread('t2', true);
	assertSameValue(2, count($t2[0]->getAttachments()), 'OP 4 holds two files');

	$t1 = $threads->getPostsFromThread('t1');
	assertSameValue([0, 0, 1], array_map(fn($post) => count($post->getAttachments()), $t1), 'reply 3 holds one');
});

testCase('getObjectivePositions', function () use ($threads) {
	$expected = [4 => 0, 6 => 1, 7 => 2, 8 => 3, 12 => 0, 13 => 1, 14 => 2, 15 => 3, 17 => 4, 18 => 5, 19 => 6, 20 => 7];
	$actual = snap('objpos', $threads->getObjectivePositions(['t2', '1234']));
	ksort($actual);
	assertSameValue($expected, $actual, 'two threads');

	$restricted = snap('objpos restrict', $threads->getObjectivePositions(['t2', '1234'], false, [7, 17]));
	ksort($restricted);
	assertSameValue([7 => 2, 17 => 4], $restricted, 'restricted');

	$all = snap('objpos incl', $threads->getObjectivePositions(['t2'], true));
	ksort($all);
	assertSameValue([4 => 0, 5 => 1, 6 => 2, 7 => 3, 8 => 4], $all, 'with deleted');
	assertSameValue([], $threads->getObjectivePositions([]), 'empty');
});

testCase('getRepliesFromThreadAfterUid', function () use ($threads) {
	assertSameValue([6, 7, 8], postUids(snap('after uid t2', $threads->getRepliesFromThreadAfterUid('t2', 5))), 'visible');
	assertSameValue([5, 6, 7, 8], postUids(snap('after uid t2 incl', $threads->getRepliesFromThreadAfterUid('t2', 4, true))), 'with deleted');
	assertSameValue([13 => 1, 14 => 2], postPositions(snap('after uid cap', $threads->getRepliesFromThreadAfterUid('1234', 12, false, 2))), 'capped');
	assertSameValue([], $threads->getRepliesFromThreadAfterUid('t3', 0), 'deleted thread');
	assertSameValue([10, 11], postUids(snap('after uid t3 incl', $threads->getRepliesFromThreadAfterUid('t3', 0, true))), 'deleted thread incl');
	assertSameValue([24, 26], postUids(snap('after uid t5', $threads->getRepliesFromThreadAfterUid('t5', 0))), 'merged');
});

testCase('getAllPostsFromThread', function () use ($threads) {
	assertSameValue([25 => 0, 24 => 1, 26 => 2], postPositions(snap('all t5', $threads->getAllPostsFromThread('t5'))), 'merged');
	assertSameValue([4, 6, 7, 8], postUids(snap('all t2', $threads->getAllPostsFromThread('t2'))), 'visible');
	assertSameValue([4, 5, 6, 7, 8], postUids(snap('all t2 incl', $threads->getAllPostsFromThread('t2', true))), 'with deleted');
	assertSameValue(null, $threads->getAllPostsFromThread('t3'), 'deleted thread');
	assertSameValue([9, 10, 11], postUids(snap('all t3 incl', $threads->getAllPostsFromThread('t3', true))), 'deleted thread incl');
});

testCase('getVisiblePostsFromDeletedThread', function () use ($threads) {
	assertSameValue([10 => 0], postPositions(snap('vis t3', $threads->getVisiblePostsFromDeletedThread('t3'))), 'deleted thread');
	assertSameValue([4, 6, 7, 8], postUids(snap('vis t2', $threads->getVisiblePostsFromDeletedThread('t2'))), 'live thread');
	assertSameValue(null, $threads->getVisiblePostsFromDeletedThread('nope'), 'missing');
});

testCase('getRepliesAfterPostNumber', function () use ($threads) {
	assertSameValue([17 => 4, 18 => 5, 19 => 6, 20 => 7], postPositions(snap('after no', $threads->getRepliesAfterPostNumber('1234', 44))), 'visible');
	assertSameValue([16, 17, 18, 19, 20], postUids(snap('after no incl', $threads->getRepliesAfterPostNumber('1234', 43, true))), 'with deleted');
	assertSameValue(null, $threads->getRepliesAfterPostNumber('t3', 0), 'deleted thread');
	assertSameValue([10, 11], postUids(snap('after no t3 incl', $threads->getRepliesAfterPostNumber('t3', 0, true))), 'deleted thread incl');
});

testCase('getPostsForThreads previews each thread', function () use ($threads) {
	$board = $threads->getThreadsFromBoard(1);
	$preview = snap('preview', $threads->getPostsForThreads($board, 2));
	assertSameValue([1, 4, 12, 25, 2, 3, 7, 8, 19, 20, 24, 26], postUids($preview), 'OPs first, then by number');
	assertSameValue([1 => 0, 4 => 0, 12 => 0, 25 => 0, 2 => 1, 3 => 2, 7 => 2, 8 => 3, 19 => 6, 20 => 7, 24 => 1, 26 => 2], postPositions($preview), 'positions');

	$single = snap('preview single', $threads->getPostsForThreads([$board[1]], 0));
	assertSameValue([4], postUids($single), 'OP only');

	$all = snap('preview incl', $threads->getPostsForThreads($threads->getThreadsFromBoard(1, 50, 0, 'last_bump_time', 'DESC', true), 1, true));
	assertSameValue([1, 4, 9, 12, 25, 3, 8, 11, 20, 26], postUids($all), 'with deleted');
	assertSameValue([], $threads->getPostsForThreads([], 3), 'no threads');
});

echo "\n";

// optional row-for-row snapshot
$snapshotPath = getenv('KOKO_SNAPSHOT') ?: '';
if ($snapshotPath !== '') {
	file_put_contents($snapshotPath, serialize($snapshots));
}

if ($failed) {
	echo "\033[31m" . count($failed) . " failed\033[0m, {$passed} passed\n";
	exit(1);
}

echo "\033[32mAll {$passed} tests passed.\033[0m\n";
exit(0);
