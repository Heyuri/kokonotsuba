<?php

/**
 * Integration tests for deletedPostsRepository after its move to the query builder (batch F):
 * every converted method run against the migrated schema.
 *
 *   KOKO_TEST_DSN='mysql:host=127.0.0.1;dbname=koko_test;charset=utf8mb4' \
 *   KOKO_TEST_USER=claude KOKO_TEST_PASS=claude_local_dev php tests/integration/builderBatchF.php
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
// Fixtures: board 1; T1 = OP 1, replies 2 and 3 (file 10 on 3); T2 = OP 4, replies 5 and 6
// ---------------------------------------------------------------------------

$pdo->exec("INSERT INTO `{$tableNames['ACCOUNT_TABLE']}` (id, username, role, password_hash) VALUES (1, 'Mod', 4, 'x'), (2, 'Other', 4, 'x')");
$pdo->exec("INSERT INTO `{$tableNames['BOARD_TABLE']}` (board_uid, board_identifier, board_title, storage_directory_name, listed) VALUES (1, 'a', 'Board A', 'b1', 1)");

$insertThread = $pdo->prepare("INSERT INTO `{$tableNames['THREAD_TABLE']}` (thread_uid, post_op_number, post_op_post_uid, boardUID) VALUES (?, ?, ?, 1)");
$insertPost = $pdo->prepare(
	"INSERT INTO `{$tableNames['POST_TABLE']}` (post_uid, no, boardUID, thread_uid, is_op, root, pwd, now, name, email, sub, com, host, status)
	 VALUES (?, ?, 1, ?, ?, NOW(), '', '', '', '', '', '', ?, '')"
);

// thread rows first: posts.thread_uid references them
$insertThread->execute(['T1', 1, 1]);
$insertThread->execute(['T2', 4, 4]);
$posts = [[1, 'T1', 1], [2, 'T1', 0], [3, 'T1', 0], [4, 'T2', 1], [5, 'T2', 0], [6, 'T2', 0]];
foreach ($posts as [$uid, $thread, $isOp]) {
	$insertPost->execute([$uid, $uid, $thread, $isOp, "10.0.0.{$uid}"]);
}
$pdo->exec("INSERT INTO `{$tableNames['FILE_TABLE']}` (id, post_uid, file_name, stored_filename, file_ext, file_md5) VALUES (10, 3, 'f', 'f', 'png', 'x')");

$repoArgs = [
	$databaseConnection,
	$tableNames['DELETED_POSTS_TABLE'],
	$tableNames['POST_TABLE'],
	$tableNames['ACCOUNT_TABLE'],
	$tableNames['FILE_TABLE'],
	$tableNames['THREAD_TABLE'],
	$tableNames['SOUDANE_TABLE'],
	$tableNames['NOTE_TABLE'],
];
$repo = new deletedPostsRepository(...$repoArgs);
$repoWithBoards = new deletedPostsRepository(...[...$repoArgs, $tableNames['BOARD_TABLE']]);
$dpTable = $tableNames['DELETED_POSTS_TABLE'];

/**
 * Newest deletion id in the table.
 *
 * @return int
 */
$lastId = static fn(): int => (int)$pdo->query("SELECT MAX(id) FROM `{$dpTable}`")->fetchColumn();

/**
 * One deletion row as an assoc array.
 *
 * @param int $id Deletion id.
 * @return array|false
 */
$dpRow = static fn(int $id): array|false => $pdo->query("SELECT restored_by, open_flag, file_only FROM `{$dpTable}` WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);

echo "\ndeletedPostsRepository (builder batch F)\n";

// A: post 2 by Mod; B: post 3 by Other; C: file 10 of post 3 by Mod
$repo->insertDeletedPostEntry(2, 1, false, false);
$a = $lastId();
$repo->insertDeletedPostEntries([3], 2, false, false);
$b = $lastId();
$repo->insertDeletedPostEntry(3, 1, true, false, 10);
$c = $lastId();

// T2: F (post 6, Mod) before D (OP 4, Mod) so the own-record CASE is what puts F first; E is 5's proxy row
$repo->insertDeletedPostEntries([6], 1, false, false);
$f = $lastId();
$repo->insertDeletedPostEntry(4, 1, false, false);
$d = $lastId();
$repo->insertDeletedPostEntries([5], 1, false, true);
$e = $lastId();

testCase('insertDeletedPostEntries writes the shared metadata', function () use ($dpRow, $e) {
	assertSameValue(['restored_by' => null, 'open_flag' => 1, 'file_only' => 0], $dpRow($e), 'proxy row');
});

testCase('id lookups by post uid and file id', function () use ($repo, $a, $b, $c) {
	assertSameValue($a, $repo->getDeletedPostIdByPostUid(2), 'by post uid');
	assertSameValue(false, $repo->getDeletedPostIdByPostUid(1), 'undeleted post');
	assertSameValue([2 => $a, 3 => $b], $repo->getDeletedPostIdsByPostUids([2, 3, 99]), 'by post uids');
	assertSameValue([10 => $c], $repo->getDeletedPostIdsByFileIds([10, 11]), 'by file ids');
	assertSameValue($c, $repo->getDeletedPostIdByFileId(10), 'by file id');
	assertSameValue($c, $repo->getOpenEntryIdByFileId(10), 'open by file id');
});

testCase('ownership checks', function () use ($repo, $a, $b, $c) {
	assertSameValue(true, $repo->deletedPostExistsByAccountId($a, 1), 'own');
	assertSameValue(false, $repo->deletedPostExistsByAccountId($a, 2), 'not own');
	$owned = $repo->filterDeletedPostIdsByAccountId([$a, $b, $c], 1);
	sort($owned);
	assertSameValue([$a, $c], $owned, 'filtered');
	assertSameValue([], $repo->filterDeletedPostIdsByAccountId([], 1), 'empty');
});

testCase('core row and board lookups', function () use ($repo, $repoWithBoards, $a, $b, $c) {
	$core = $repo->getDeletedPostCoreById($c);
	assertSameValue([$c, 10, true], [$core->getDeletedPostId(), $core->getFileId(), $core->getFileOnlyDeleted()], 'core row');
	assertSameValue(false, $repo->getDeletedPostCoreById(999999), 'missing core row');
	assertSameValue(1, (int)$repo->getBoardUidByDeletedPostId($a), 'board uid');
	assertSameValue(false, $repo->getBoardUidByDeletedPostId(999999), 'missing board uid');
	assertSameValue([1], $repo->getBoardUidsByDeletedPostIds([$a, $b]), 'board uids');
	$pair = ['thread_uid' => 'T1', 'boardUID' => 1, 'storage_directory_name' => ''];
	assertSameValue([$pair], $repo->getThreadPairsByDeletedPostIds([$a, $b, $c]), 'pairs without board table');
	$pair['storage_directory_name'] = 'b1';
	assertSameValue([$pair], $repoWithBoards->getThreadPairsByDeletedPostIds([$a, $b]), 'pairs with board table');
});

testCase('totals, plain and filtered', function () use ($repo) {
	// open non-proxy rows: A, B, C, F, D
	assertSameValue(5, $repo->getTotalAmount(), 'open');
	assertSameValue(1, $repo->getTotalAmount(2), 'open by Other');
	assertSameValue(0, $repo->getTotalAmount(null, true), 'restored');
	// distinct posts: 2, 3, 4, 6
	assertSameValue(4, $repo->getTotalAmountFiltered(), 'filtered, none');
	assertSameValue(4, $repo->getTotalAmountFiltered(false, null, ['deleted_by_type' => 'staff']), 'staff');
	assertSameValue(0, $repo->getTotalAmountFiltered(false, null, ['deleted_by_type' => 'user']), 'user');
	assertSameValue(1, $repo->getTotalAmountFiltered(false, null, ['post_type' => 'op']), 'op');
	assertSameValue(3, $repo->getTotalAmountFiltered(false, null, ['post_type' => 'reply']), 'reply');
	assertSameValue(1, $repo->getTotalAmountFiltered(false, null, ['ip_address' => '10.0.0.3']), 'ip');
	assertSameValue(1, $repo->getTotalAmountFiltered(false, null, ['staff_username' => 'Oth']), 'staff username');
	assertSameValue(1, $repo->getTotalAmountFiltered(false, 2), 'by account');
});

testCase('paged entries group by post and order by the grouped field', function () use ($repo, $a, $b, $c, $d, $f) {
	$ids = static fn(array|false $page): array => $page === false ? [] : array_map(static fn($p): int => $p->getDeletedPostId(), $page);
	// newest max(id) per post first: 4 (D), 6 (F), 3 (C, B), 2 (A)
	assertSameValue([$d, $f, $c, $b, $a], $ids($repo->getPagedEntries(10, 0, 'id', 'DESC')), 'id DESC');
	assertSameValue([$a, $b, $c], $ids($repo->getPagedEntries(2, 0, 'post_uid', 'ASC')), 'post_uid ASC, two posts');
	assertSameValue([$b], $ids($repo->getPagedEntries(10, 0, 'id', 'DESC', false, null, ['staff_username' => 'Oth'])), 'username filter');
	assertSameValue([$d], $ids($repo->getPagedEntries(10, 0, 'deleted_at', 'DESC', false, null, ['post_type' => 'op'])), 'op filter');
	assertSameValue(false, $repo->getPagedEntries(10, 0, 'id', 'DESC', true), 'nothing restored');
});

testCase('own open deletion lookup prefers the post\'s own record', function () use ($repo, $a, $d, $f) {
	assertSameValue($a, $repo->findOwnOpenDeletionIdForPostNumber(2, 1, 1), 'own reply');
	assertSameValue(false, $repo->findOwnOpenDeletionIdForPostNumber(3, 1, 1), 'someone else\'s');
	assertSameValue($d, $repo->findOwnOpenDeletionIdForPostNumber(5, 1, 1), 'proxy reply resolves to OP');
	assertSameValue($f, $repo->findOwnOpenDeletionIdForPostNumber(6, 1, 1), 'own record beats newer OP record');
	assertSameValue(false, $repo->findOwnOpenDeletionIdForPostNumber(6, 2, 1), 'other board');
});

testCase('restores', function () use ($repo, $dpRow, $a, $c, $d, $e, $f) {
	$repo->restorePostsByThreadUid('T2', 2);
	assertSameValue(['restored_by' => 2, 'open_flag' => 0, 'file_only' => 0], $dpRow($d), 'OP restored');
	assertSameValue(0, $dpRow($e)['open_flag'], 'proxy restored');
	assertSameValue(1, $dpRow($f)['open_flag'], 'non-proxy reply untouched');
	assertSameValue(true, $repo->hasBeenRestored(4), 'OP has been restored');
	assertSameValue(false, $repo->hasBeenRestored(5), 'proxy restore does not count');

	$repo->restoreFileOnlyEntriesByPostUid(3, 1);
	assertSameValue(['restored_by' => 1, 'open_flag' => 0, 'file_only' => 0], $dpRow($c), 'file-only restored');
	assertSameValue(false, $repo->getOpenEntryIdByFileId(10), 'no open file entry');

	$repo->restorePostData($a, 2);
	assertSameValue(['restored_by' => 2, 'open_flag' => 0, 'file_only' => 0], $dpRow($a), 'single restore');
	assertSameValue(3, $repo->getTotalAmount(null, true), 'restored non-proxy count (A, C, D)');
});

testCase('expired entries', function () use ($repo, $pdo, $dpTable, $b) {
	$pdo->exec("UPDATE `{$dpTable}` SET deleted_at = NOW() - INTERVAL 2 DAY WHERE id = {$b}");
	assertSameValue([$b], array_map('intval', $repo->getExpiredEntryIDs(24)), 'post-level');
	assertSameValue([], $repo->getExpiredEntryIDs(24, true), 'attachment-level');
});

testCase('removing open rows and purging', function () use ($repo, $pdo, $dpTable, $tableNames, $a, $b, $d, $f) {
	$repo->removeOpenRows([3, 6]);
	assertSameValue([false, false], [$pdo->query("SELECT 1 FROM `{$dpTable}` WHERE id = {$b}")->fetchColumn(), $pdo->query("SELECT 1 FROM `{$dpTable}` WHERE id = {$f}")->fetchColumn()], 'open rows removed');

	$repo->purgeDeletedPostById($a);
	$repo->purgeDeletedPostsFromList([$d]);
	$left = $pdo->query("SELECT post_uid FROM `{$tableNames['POST_TABLE']}` ORDER BY post_uid")->fetchAll(PDO::FETCH_COLUMN);
	assertSameValue([1, 3, 5, 6], array_map('intval', $left), 'posts 2 and 4 purged');
});

echo "\n{$passed} passed, " . count($failed) . " failed\n";
exit($failed ? 1 : 0);
