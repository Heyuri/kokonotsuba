<?php

/**
 * Integration tests for postRepository and deletedPostsRepository after their last raw SQL moved
 * to the query builder: every converted method run against a fixture with files, deletions,
 * restorations, votes, notes and two boards.
 *
 *   KOKO_TEST_DSN='mysql:host=127.0.0.1;dbname=koko_test;charset=utf8mb4' \
 *   KOKO_TEST_USER=claude KOKO_TEST_PASS=claude_local_dev php tests/integration/builderPosts.php
 *
 * KOKO_BUILDERPOSTS_DUMP=/path writes every result as JSON, to diff two versions of the code.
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
use Kokonotsuba\post\deletion\deletedPostsRepository;
use Kokonotsuba\post\Post;
use Kokonotsuba\post\postRepository;

$passed = 0;
$failed = [];
$dump = [];

/**
 * Run one named case and report it.
 *
 * @param string $name Case name.
 * @param callable $fn Case body.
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
 * Record a result for the optional dump, Post objects as arrays.
 *
 * @param string $key Result name.
 * @param mixed $value Result.
 * @return mixed The result, unchanged.
 */
function record(string $key, mixed $value): mixed {
	global $dump;

	$dump[$key] = normalizeForDump($value);

	return $value;
}

/**
 * Turn Post objects (and arrays of them) into plain arrays.
 *
 * @param mixed $value Result.
 * @return mixed
 */
function normalizeForDump(mixed $value): mixed {
	// a post: its data plus attachments
	if ($value instanceof Post) {
		return $value->toArray();
	}

	// lists: each element
	if (is_array($value)) {
		return array_map('normalizeForDump', $value);
	}

	return $value;
}

/**
 * Post uids of a result list, in order.
 *
 * @param array|false $posts Posts.
 * @return int[]|false
 */
function uids(array|false $posts): array|false {
	return $posts === false ? false : array_map(static fn(Post $post): int => $post->getUid(), $posts);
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
// Fixtures
//   board 1: T1 = OP 1, replies 2 (deleted by Mod), 3 (files 30, 31; 31 file-deleted by Other),
//            4 (deleted, then restored), 7 (deleted by its poster); T2 = OP 5, reply 6 (proxy row)
//   board 2: T3 = OP 10, replies 11, 12 (deleted by Mod)
// ---------------------------------------------------------------------------

$t = $tableNames;
$pdo->exec("INSERT INTO `{$t['ACCOUNT_TABLE']}` (id, username, role, password_hash) VALUES (1, 'Mod', 4, 'x'), (2, 'Other', 4, 'x')");
$pdo->exec("INSERT INTO `{$t['BOARD_TABLE']}` (board_uid, board_identifier, board_title, storage_directory_name, listed) VALUES (1, 'a', 'A', 'b1', 1), (2, 'b', 'B', 'b2', 1)");

$insertThread = $pdo->prepare("INSERT INTO `{$t['THREAD_TABLE']}` (thread_uid, post_op_number, post_op_post_uid, boardUID, last_reply_time, last_bump_time, thread_created_time) VALUES (?, ?, ?, ?, '2026-01-01', '2026-01-01', '2026-01-01')");
foreach ([['T1', 1, 1, 1], ['T2', 5, 5, 1], ['T3', 1, 10, 2]] as $thread) {
	$insertThread->execute($thread);
}

$insertPost = $pdo->prepare(
	"INSERT INTO `{$t['POST_TABLE']}` (post_uid, no, boardUID, thread_uid, is_op, root, pwd, now, name, tripcode, email, sub, com, host, visitor_token_hash, status)
	 VALUES (?, ?, ?, ?, ?, ?, '', '', ?, ?, '', ?, ?, ?, ?, '')"
);
$posts = [
	// uid, no, board, thread, op, root, name, trip, sub, com, host, token
	[1, 1, 1, 'T1', 1, '2026-06-01 09:00:00', 'alice', '!abc', 'First', 'hello world', '10.0.0.1', 'tokA'],
	[2, 2, 1, 'T1', 0, '2026-06-01 10:30:00', 'bob', null, '', 'deleted reply', '10.0.0.2', 'tokB'],
	[3, 3, 1, 'T1', 0, '2026-06-01 11:10:00', 'alice', '!abc', '', 'files here', '10.0.0.1', 'tokA'],
	[4, 4, 1, 'T1', 0, '2026-06-01 11:40:00', 'carol', null, '', 'restored', '10.0.1.4', null],
	[5, 5, 1, 'T2', 1, '2026-06-01 11:50:00', 'dave', null, 'Second', 'thread two', '10.0.1.5', null],
	[6, 6, 1, 'T2', 0, '2026-06-01 11:55:00', 'erin', null, '', 'proxy', '10.0.1.5', null],
	[7, 7, 1, 'T1', 0, '2026-06-01 11:58:00', 'bob', null, '', 'self deleted', '10.0.0.2', 'tokB'],
	[10, 1, 2, 'T3', 1, '2026-06-01 08:00:00', 'alice', '!abc', 'Other board', 'b op', '10.0.0.1', 'tokA'],
	[11, 2, 2, 'T3', 0, '2026-06-01 11:30:00', 'frank', null, '', 'b reply', '10.0.2.11', null],
	[12, 3, 2, 'T3', 0, '2026-06-01 11:45:00', 'gina', null, '', 'b deleted', '10.0.2.12', null],
];
foreach ($posts as $post) {
	$insertPost->execute($post);
}

$pdo->exec("INSERT INTO `{$t['FILE_TABLE']}` (id, post_uid, file_name, stored_filename, file_ext, file_md5, file_size, timestamp_added) VALUES
	(30, 3, 'a', 's30', 'png', 'm30', 100, '2026-06-01 11:10:00'),
	(31, 3, 'b', 's31', 'jpg', 'm31', 200, '2026-06-01 11:10:00'),
	(60, 6, 'c', 's60', 'gif', 'm60', 300, '2026-06-01 11:55:00')");
$pdo->exec("INSERT INTO `{$t['SOUDANE_TABLE']}` (ip_address, yeah, post_uid, date_added) VALUES
	('1.1.1.1', 1, 1, '2026-06-01'), ('1.1.1.2', 1, 1, '2026-06-01'), ('1.1.1.3', 0, 1, '2026-06-01'), ('1.1.1.1', 0, 3, '2026-06-01')");
$pdo->exec("INSERT INTO `{$t['NOTE_TABLE']}` (id, post_uid, note_submitted, added_by, note_text) VALUES
	(1, 3, '2026-06-02', 1, 'note one'), (2, 3, '2026-06-03', 2, 'note two'), (3, 2, '2026-06-02', 1, 'on deleted')");
$pdo->exec("INSERT INTO `{$t['COUNTRY_FLAG_TABLE']}` (post_uid, country) VALUES (1, 'JP')");
$pdo->exec("INSERT INTO `{$t['DISPLAY_IP_TABLE']}` (post_uid, ip_part) VALUES (3, '10.0')");
$pdo->exec("INSERT INTO `{$t['REPORT_TABLE']}` (post_uid, board_uid, reporter_ip, status, date_reported) VALUES (3, 1, 'x', 0, '2026-06-02'), (3, 1, 'y', 0, '2026-06-02'), (3, 1, 'z', 1, '2026-06-02')");
$pdo->exec("INSERT INTO `{$t['DELETED_POSTS_TABLE']}` (id, post_uid, deleted_by, deleted_at, file_only, by_proxy, restored_at, restored_by, file_id) VALUES
	(1, 2, 1, '2026-06-02 01:00:00', 0, 0, NULL, NULL, NULL),
	(2, 3, 2, '2026-06-02 02:00:00', 1, 0, NULL, NULL, 31),
	(3, 4, 1, '2026-06-02 03:00:00', 0, 0, '2026-06-03 00:00:00', 2, NULL),
	(4, 6, 1, '2026-06-02 04:00:00', 0, 1, NULL, NULL, NULL),
	(5, 7, NULL, '2026-06-02 05:00:00', 0, 0, NULL, NULL, NULL),
	(6, 12, 1, '2026-06-02 06:00:00', 0, 0, NULL, NULL, NULL),
	(7, 4, 2, '2026-06-01 23:00:00', 0, 0, '2026-06-02 00:00:00', 1, NULL)");

$posts = new postRepository($databaseConnection, $t['POST_TABLE'], $t['THREAD_TABLE'], $t['DELETED_POSTS_TABLE'], $t['FILE_TABLE'], $t['SOUDANE_TABLE'], $t['NOTE_TABLE'], $t['ACCOUNT_TABLE'], $t['COUNTRY_FLAG_TABLE'], $t['DISPLAY_IP_TABLE'], $t['REPORT_TABLE'], $t['BOARD_TABLE']);
$plainPosts = new postRepository($databaseConnection, $t['POST_TABLE'], $t['THREAD_TABLE'], $t['DELETED_POSTS_TABLE'], $t['FILE_TABLE'], $t['SOUDANE_TABLE'], $t['NOTE_TABLE'], $t['ACCOUNT_TABLE']);
$deleted = new deletedPostsRepository($databaseConnection, $t['DELETED_POSTS_TABLE'], $t['POST_TABLE'], $t['ACCOUNT_TABLE'], $t['FILE_TABLE'], $t['THREAD_TABLE'], $t['SOUDANE_TABLE'], $t['NOTE_TABLE'], $t['BOARD_TABLE']);
$hostile = ['board' => ["1' OR '1'='1" => '1', 'x) OR (1' => '2', ':pflt0' => 'zz']];

echo "\npostRepository (builder)\n";

testCase('postCount with and without filters', function () use ($posts, $hostile) {
	assertSameValue(10, (int)record('count.all', $posts->postCount()), 'all');
	assertSameValue(7, (int)record('count.board1', $posts->postCount(['board' => ['1']])), 'board 1');
	assertSameValue(3, (int)record('count.alice', $posts->postCount(['post_name' => 'alice'])), 'name');
	assertSameValue(2, (int)record('count.ip', $posts->postCount(['ip_address' => '10.0.0.2'])), 'ip');
	assertSameValue(10, (int)record('count.hostile', $posts->postCount($hostile)), 'hostile list keys');
	assertSameValue(3, (int)record('count.trip', $posts->postCount(['tripcode' => 'abc'])), 'tripcode');
});

testCase('getFilteredPosts pages, orders and hides deleted posts', function () use ($posts, $plainPosts, $hostile) {
	assertSameValue([11, 10, 5, 4, 3, 1], uids(record('filtered.visible', $posts->getFilteredPosts(10))), 'visible');
	assertSameValue([12, 11, 10, 7, 6, 5, 4, 3, 2, 1], uids(record('filtered.all', $posts->getFilteredPosts(20, 0, [], true))), 'all');
	assertSameValue([5, 4], uids(record('filtered.page', $posts->getFilteredPosts(2, 2))), 'page 2');
	assertSameValue([5, 4, 11, 3, 1, 10], uids(record('filtered.root', $posts->getFilteredPosts(10, 0, [], false, 'root'))), 'root order');
	assertSameValue([], $posts->getFilteredPosts(10, 0, [], false, 'host'), 'bad order');
	assertSameValue([3, 1], uids(record('filtered.alice1', $posts->getFilteredPosts(10, 0, ['board' => ['1'], 'post_name' => 'alice']))), 'filters');
	assertSameValue([12, 11, 10, 7, 6, 5, 4, 3, 2, 1], uids(record('filtered.hostile', $posts->getFilteredPosts(20, 0, $hostile, true))), 'hostile');
	assertSameValue([], record('filtered.none', $posts->getFilteredPosts(10, 0, ['post_name' => 'nobody'])), 'none');
	$three = record('filtered.three', $posts->getFilteredPosts(10, 0, ['comment' => 'files'])[0]);
	assertSameValue([2, '10.0', 'JP'], [count($three->getAttachments()), $three->getStoredIpPart(), $posts->getFilteredPosts(10, 0, ['comment' => 'hello'])[0]->getCountryCode()], 'joined columns');
	assertSameValue([1, 2], [(int)$three->toArray()['objective_position'], (int)$three->toArray()['pending_report_count']], 'position and reports');
	record('filtered.plain', $plainPosts->getFilteredPosts(20, 0, [], true));
});

testCase('fetchPostsFromBoardsAndThreads', function () use ($posts) {
	$map = [1 => ['T1'], 2 => ['T3'], 3 => []];
	$found = uids(record('boards.visible', $posts->fetchPostsFromBoardsAndThreads($map)));
	sort($found);
	assertSameValue([1, 3, 4, 10, 11], $found, 'visible');
	$all = uids(record('boards.all', $posts->fetchPostsFromBoardsAndThreads([1 => ['T1', 'T2']], true)));
	sort($all);
	assertSameValue([1, 2, 3, 4, 5, 6, 7], $all, 'deleted too');
	assertSameValue([], $posts->fetchPostsFromBoardsAndThreads([]), 'empty');
	assertSameValue([], $posts->fetchPostsFromBoardsAndThreads([1 => []]), 'empty threads');
	assertSameValue([], $posts->fetchPostsFromBoardsAndThreads([1 => ['no-such-thread']]), 'no match is a list');
});

testCase('getPostByUid and getPostsByUids', function () use ($posts) {
	assertSameValue(false, record('byUid.deleted', $posts->getPostByUid(2)), 'deleted hidden');
	$two = record('byUid.deletedView', $posts->getPostByUid(2, true));
	assertSameValue([2, true, 1], [$two->getUid(), $two->isDeleted(), count($two->toArray()['staff_notes'])], 'deleted shown');
	$three = record('byUid.files', $posts->getPostByUid(3));
	assertSameValue([2, 1], [count($three->getAttachments()), count($three->getDeletedAttachments())], 'file-only deletion');
	assertSameValue(false, $posts->getPostByUid(999), 'missing');
	$list = uids(record('byUids', $posts->getPostsByUids([1, 2, 3, 12])));
	sort($list);
	assertSameValue([1, 3], $list, 'list');
	$listAll = uids(record('byUids.all', $posts->getPostsByUids([1, 2, 3, 12], true)));
	sort($listAll);
	assertSameValue([1, 2, 3, 12], $listAll, 'list with deleted');
	assertSameValue(false, $posts->getPostsByUids([]), 'empty');
});

testCase('getPostsByThreadUIDs and getOpeningPostFromThread', function () use ($posts) {
	$visible = uids(record('thread.visible', $posts->getPostsByThreadUIDs(['k' => 'T1', 'T3'])));
	sort($visible);
	assertSameValue([1, 3, 4, 10, 11], $visible, 'visible');
	$all = uids(record('thread.all', $posts->getPostsByThreadUIDs(['T2'], true)));
	sort($all);
	assertSameValue([5, 6], $all, 'deleted too');
	assertSameValue(false, $posts->getPostsByThreadUIDs([]), 'empty');
	assertSameValue(1, record('op.T1', $posts->getOpeningPostFromThread('T1'))->getUid(), 'op');
	assertSameValue(10, $posts->getOpeningPostFromThread('T3', true)->getUid(), 'op other board');
	assertSameValue(false, $posts->getOpeningPostFromThread('nope'), 'missing');
});

testCase('getThreadPostsForDeletion', function () use ($posts) {
	$rows = record('forDeletion', $posts->getThreadPostsForDeletion(['T1', 'T1', 'T2']));
	$state = array_map(static fn(Post $p): array => [$p->getUid(), $p->getOpenFlag(), $p->isByProxy()], $rows);
	usort($state, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
	assertSameValue([[1, 0, false], [3, 1, false], [4, 0, false], [5, 0, false]], $state, 'state');
	assertSameValue([], $posts->getThreadPostsForDeletion([]), 'empty');
	assertSameValue([], $posts->getThreadPostsForDeletion(['nope']), 'none');
});

testCase('countRecentPosts and boardActivity', function () use ($posts) {
	assertSameValue(['hour' => 3, 'day' => 3], record('recent', $posts->countRecentPosts([1], '2026-06-01 11:00:00', '2026-06-01 09:30:00')), 'board 1');
	assertSameValue(['hour' => 4, 'day' => 6], $posts->countRecentPosts(['1', 2], '2026-06-01 11:00:00', '2026-06-01 00:00:00'), 'both');
	assertSameValue(['hour' => 0, 'day' => 0], $posts->countRecentPosts([], 'x', 'y'), 'empty');
	$activity = record('activity', $posts->boardActivity([1, 2, 9], '2026-06-01 11:00:00', '2026-06-01 09:00:00', '2026-06-01 08:00:00'));
	assertSameValue([
		1 => ['hour' => 3, 'day' => 4, 'users' => 3, 'posts' => 4],
		2 => ['hour' => 1, 'day' => 1, 'users' => 2, 'posts' => 2],
	], $activity, 'activity');
	assertSameValue([], $posts->boardActivity([], 'x', 'y', 'z'), 'empty');
});

echo "\ndeletedPostsRepository (builder)\n";

testCase('getPostsByIdList', function () use ($deleted) {
	$list = uids(record('idList', $deleted->getPostsByIdList([1, 2, 3, 99])));
	sort($list);
	assertSameValue([2, 3, 4], $list, 'posts');
	assertSameValue(false, $deleted->getPostsByIdList([]), 'empty');
});

testCase('getPagedEntries with filters', function () use ($deleted, $hostile) {
	$ids = static fn(array|false $rows): array|false => $rows === false ? false : array_map(static fn($r) => [$r->getUid(), $r->getDeletedPostId()], $rows);
	assertSameValue([[12, 6], [7, 5], [3, 2], [2, 1]], $ids(record('paged.open', $deleted->getPagedEntries(10, 0))), 'open');
	assertSameValue([[7, 5], [3, 2]], $ids(record('paged.page', $deleted->getPagedEntries(2, 1))), 'page');
	assertSameValue([[2, 1], [3, 2], [7, 5], [12, 6]], $ids(record('paged.asc', $deleted->getPagedEntries(10, 0, 'id', 'ASC'))), 'asc');
	assertSameValue([[4, 7], [4, 3]], $ids(record('paged.restored', $deleted->getPagedEntries(10, 0, 'id', 'DESC', true))), 'restored');
	assertSameValue([[12, 6], [2, 1]], $ids(record('paged.mod', $deleted->getPagedEntries(10, 0, 'id', 'DESC', false, 1))), 'account');
	assertSameValue([[7, 5]], $ids(record('paged.user', $deleted->getPagedEntries(10, 0, 'id', 'DESC', false, null, ['deleted_by_type' => 'user']))), 'by user');
	assertSameValue([[12, 6], [3, 2], [2, 1]], $ids(record('paged.staff', $deleted->getPagedEntries(10, 0, 'deleted_at', 'DESC', false, null, ['deleted_by_type' => 'staff']))), 'by staff');
	assertSameValue([[7, 5], [2, 1]], $ids(record('paged.ip', $deleted->getPagedEntries(10, 0, 'post_uid', 'DESC', false, null, ['ip_address' => '10.0.0.2']))), 'ip');
	assertSameValue([[3, 2]], $ids(record('paged.other', $deleted->getPagedEntries(10, 0, 'id', 'DESC', false, null, ['staff_username' => 'Oth', 'post_type' => 'reply']))), 'staff name');
	assertSameValue(false, $deleted->getPagedEntries(10, 0, 'id', 'DESC', false, null, ['post_type' => 'op']), 'no op');
	assertSameValue([[12, 6], [7, 5], [3, 2], [2, 1]], $ids(record('paged.hostile', $deleted->getPagedEntries(10, 0, 'id', 'DESC', false, null, $hostile + ['staff_username' => ''] ))), 'hostile');
	$three = record('paged.three', $deleted->getPagedEntries(10, 0, 'id', 'DESC', false, 2))[0];
	assertSameValue([31, 'Other'], [$three->getFileId(), $three->getDeletedByUsername()], 'file row');
});

testCase('single deletion rows by id, post uid and file id', function () use ($deleted) {
	$byId = record('row.id', $deleted->getDeletedPostRowById(3));
	assertSameValue([3, 4, 'Other'], [$byId->getDeletedPostId(), $byId->getUid(), $byId->getRestoredByUsername()], 'by id');
	assertSameValue(false, $deleted->getDeletedPostRowById(99), 'missing id');
	$byUid = record('row.uid', $deleted->getDeletedPostRowByPostUid(4));
	assertSameValue(7, $byUid->getDeletedPostId(), 'newest id wins');
	record('row.uid3', $deleted->getDeletedPostRowByPostUid(3));
	assertSameValue(false, $deleted->getDeletedPostRowByPostUid(1), 'not deleted');
	$byFile = record('row.file', $deleted->getDeletedPostRowByFileId(31));
	assertSameValue([2, 3, 31], [$byFile->getDeletedPostId(), $byFile->getUid(), $byFile->getFileId()], 'by file');
	assertSameValue(false, $deleted->getDeletedPostRowByFileId(30), 'file not deleted');
});

testCase('copyDeletionEntries', function () use ($deleted, $pdo, $t) {
	// copies of posts 2, 3, 4, 7 as 20, 21, 22, 23 with file 31 as 310
	$pdo->exec("INSERT INTO `{$t['POST_TABLE']}` (post_uid, no, boardUID, thread_uid, is_op, root, pwd, now, name, email, sub, com, host, status)
		VALUES (20, 20, 1, 'T2', 0, '2026-06-01', '', '', '', '', '', '', '', ''), (21, 21, 1, 'T2', 0, '2026-06-01', '', '', '', '', '', '', '', ''), (22, 22, 1, 'T2', 0, '2026-06-01', '', '', '', '', '', '', '', ''), (23, 23, 1, 'T2', 0, '2026-06-01', '', '', '', '', '', '', '', '')");
	$pdo->exec("INSERT INTO `{$t['FILE_TABLE']}` (id, post_uid, file_name, stored_filename, file_ext, file_md5, timestamp_added) VALUES (310, 21, 'b', 's310', 'jpg', 'm31', '2026-06-01')");
	$deleted->copyDeletionEntries([2, 3, 4], [20, 21, 22], [31], [310]);
	$deleted->copyDeletionEntries([7], [23], [], []);
	$rows = $pdo->query("SELECT post_uid, deleted_by, deleted_at, file_only, by_proxy, restored_at, restored_by, file_id FROM `{$t['DELETED_POSTS_TABLE']}` WHERE id > 7 ORDER BY post_uid, id")->fetchAll(PDO::FETCH_NUM);
	record('copied', $rows);
	assertSameValue([
		[20, 1, '2026-06-02 01:00:00', 0, 0, null, null, null],
		[21, 2, '2026-06-02 02:00:00', 1, 0, null, null, 310],
		[22, 1, '2026-06-02 03:00:00', 0, 0, '2026-06-03 00:00:00', 2, null],
		[22, 2, '2026-06-01 23:00:00', 0, 0, '2026-06-02 00:00:00', 1, null],
		[23, null, '2026-06-02 05:00:00', 0, 0, null, null, null],
	], $rows, 'copied rows');
});

// optional dump for comparing two versions of the code
$dumpPath = getenv('KOKO_BUILDERPOSTS_DUMP') ?: '';
if ($dumpPath !== '') {
	file_put_contents($dumpPath, json_encode($dump, JSON_PRETTY_PRINT));
}

echo "\n{$passed} passed, " . count($failed) . " failed\n";
exit($failed ? 1 : 0);
