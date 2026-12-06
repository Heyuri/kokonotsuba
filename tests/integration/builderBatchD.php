<?php

/**
 * Integration tests for the repositories of builder batch D (post, file, quote link, action log,
 * redirect) against a real MariaDB with the migrated schema.
 *
 *   KOKO_TEST_DSN='mysql:host=127.0.0.1;dbname=koko_test;charset=utf8mb4' \
 *   KOKO_TEST_USER=claude KOKO_TEST_PASS=claude_local_dev php tests/integration/builderBatchD.php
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

echo "\nbuilder batch D\n";

testCase('post inserts return consecutive uids', function () use ($opUid, $replyA, $replyB, $otherUid) {
	assertSameValue([$opUid + 1, $opUid + 2, $opUid + 3], [$replyA, $replyB, $otherUid], 'uids');
});

testCase('getCorePostByUid joins the thread and attachments', function () use ($posts, $files, $opUid) {
	$files->insertFileRow($opUid, 'pic', 'stored', '.png', 'abc', 10, 10, 5, 5, 1024, 'image/png', false);
	$post = $posts->getCorePostByUid($opUid);
	assertSameValue(10, (int)$post->getOpNumber(), 'op number');
	assertSameValue(1, count($post->getAttachments()), 'attachments');
	assertSameValue(false, $posts->getCorePostByUid(999999), 'missing');
});

testCase('resolvePostUidsFromArray and resolvePostUidFromPostNumber', function () use ($posts, $replyA, $replyB) {
	$board = new class { public function getBoardUid(): int { return 1; } };
	$resolved = $posts->resolvePostUidsFromArray($board, [11, '12', 11, 99]);
	ksort($resolved);
	assertSameValue([11 => $replyA, 12 => $replyB], $resolved, 'map');
	assertSameValue($replyA, (int)$posts->resolvePostUidFromPostNumber($board, 11), 'single');
	assertSameValue(false, $posts->resolvePostUidFromPostNumber($board, 99), 'missing');
});

testCase('setPostStatuses writes each post its own status', function () use ($posts, $databaseConnection, $t, $replyA, $replyB) {
	$posts->setPostStatuses([$replyA => 'x', $replyB => 'y']);
	$rows = $databaseConnection->fetchAllAsArray("SELECT post_uid, status FROM `{$t('POST_TABLE')}` WHERE post_uid IN ({$replyA}, {$replyB}) ORDER BY post_uid");
	assertSameValue([['post_uid' => $replyA, 'status' => 'x'], ['post_uid' => $replyB, 'status' => 'y']], $rows, 'statuses');
});

testCase('getMaxPostPosition and getOpPostEmailAndStatus', function () use ($posts) {
	assertSameValue(12, $posts->getMaxPostPosition('t-1'), 'max');
	assertSameValue(null, $posts->getMaxPostPosition('nope'), 'none');
	assertSameValue(['email' => 'sage', 'status' => ''], $posts->getOpPostEmailAndStatus('t-1'), 'op row');
	assertSameValue(false, $posts->getOpPostEmailAndStatus('nope'), 'missing');
});

testCase('thread and pair lookups by post uids', function () use ($posts, $opUid, $replyA, $otherUid) {
	assertSameValue('t-1', $posts->getThreadUIDsByPostUIDs([$opUid, $replyA]), 'thread uid');
	$pairs = $posts->getUniquePairFromPostUids([$opUid, $replyA, $otherUid]);
	usort($pairs, fn($a, $b) => strcmp($a['thread_uid'], $b['thread_uid']));
	assertSameValue([['thread_uid' => 't-1', 'boardUID' => 1], ['thread_uid' => 't-2', 'boardUID' => 2]], $pairs, 'pairs');
	$touched = $posts->getThreadsTouchedByPosts([$replyA, $otherUid, 0]);
	usort($touched, fn($a, $b) => strcmp($a['thread_uid'], $b['thread_uid']));
	assertSameValue([
		['thread_uid' => 't-1', 'boardUID' => 1, 'storage_directory_name' => 'one'],
		['thread_uid' => 't-2', 'boardUID' => 2, 'storage_directory_name' => 'two'],
	], $touched, 'touched');
	assertSameValue([], $posts->getThreadsTouchedByPosts([]), 'none touched');
});

testCase('getRepeatedPosts and getRepeatedOpPosts', function () use ($posts, $replyA, $opUid) {
	assertSameValue([$replyA], array_map('intval', $posts->getRepeatedPosts('reply a', null, 3600)), 'repeat');
	assertSameValue(null, $posts->getRepeatedPosts('reply a', 'reply a', 3600), 'default excluded');
	assertSameValue(null, $posts->getRepeatedPosts('reply a', null, 3600, '10.9.9.9'), 'other host');
	assertSameValue([$replyA], array_map('intval', $posts->getRepeatedPosts('reply a', null, 3600, '10.0.0.1')), 'same host');
	assertSameValue([$opUid], array_map('intval', $posts->getRepeatedOpPosts('opening', null, 3600)), 'op repeat');
	assertSameValue(null, $posts->getRepeatedOpPosts('reply a', null, 3600), 'reply is not op');
});

testCase('findThreadNumbersForPostNumbers spans boards', function () use ($posts) {
	$found = $posts->findThreadNumbersForPostNumbers([1 => [11, 12, 99], 2 => [5], 3 => []]);
	ksort($found);
	assertSameValue([1 => [11 => 10, 12 => 10], 2 => [5 => 5]], $found, 'numbers');
	assertSameValue([], $posts->findThreadNumbersForPostNumbers([1 => []]), 'empty');
});

testCase('fileRepository reads, deleted filter and hash check', function () use ($files, $databaseConnection, $t, $opUid, $replyA) {
	$fileA = $files->insertFileRow($replyA, 'a', 'sa', '.jpg', 'hash-a', 1, 1, 1, 1, 1024, 'image/jpeg', false);
	$byId = $files->getFileById($fileA);
	assertSameValue('t-1', $byId->thread_uid ?? null, 'thread uid on entry');
	assertSameValue(false, $files->getFileById(999999), 'missing');
	assertSameValue(1, count($files->getFilesForPost($replyA)), 'for post');
	assertSameValue(2, count($files->getAttachmentsFromPostUids([$opUid, $replyA])), 'for uids');
	assertSameValue([], $files->getAttachmentsFromPostUids([]), 'no uids');
	assertSameValue(2, count($files->getFilesForThread('t-1')), 'for thread');

	// a file-level deletion of the reply's file hides it
	$databaseConnection->execute("INSERT INTO `{$t('DELETED_POSTS_TABLE')}` (post_uid, file_id, by_proxy, file_only) VALUES ({$replyA}, {$fileA}, 0, 1)");
	assertSameValue(1, count($files->getFilesForThread('t-1', true)), 'file deletion excluded');
	$databaseConnection->execute("DELETE FROM `{$t('DELETED_POSTS_TABLE')}`");

	// so does a post-level one, but not a proxy deletion
	$databaseConnection->execute("INSERT INTO `{$t('DELETED_POSTS_TABLE')}` (post_uid, by_proxy) VALUES ({$replyA}, 0)");
	assertSameValue(1, count($files->getFilesForThread('t-1', true)), 'post deletion excluded');
	$databaseConnection->execute("UPDATE `{$t('DELETED_POSTS_TABLE')}` SET by_proxy = 1");
	assertSameValue(2, count($files->getFilesForThread('t-1', true)), 'proxy kept');
	$databaseConnection->execute("DELETE FROM `{$t('DELETED_POSTS_TABLE')}`");

	// duplicate hash checks
	assertSameValue(true, $files->checkDuplicateHash('hash-a'), 'dup');
	assertSameValue(false, $files->checkDuplicateHash('nope'), 'no dup');
	assertSameValue(true, $files->checkDuplicateHash('hash-a', false, 3600), 'recent live');
	$files->toggleIsDeleted([$fileA], true);
	assertSameValue(false, $files->checkDuplicateHash('hash-a', false), 'deleted ignored');
	assertSameValue(true, $files->checkDuplicateHash('hash-a', true, 3600), 'deleted counted');
});

testCase('insertQuoteLinks skips malformed rows and counts the rest', function () use ($quoteLinks, $opUid, $replyA, $replyB) {
	$inserted = $quoteLinks->insertQuoteLinks([
		['board_uid' => 1, 'host_post_uid' => $replyA, 'target_post_uid' => $opUid],
		['board_uid' => 1, 'host_post_uid' => (string)$replyB, 'target_post_uid' => $replyA],
		['board_uid' => 1, 'host_post_uid' => 'x', 'target_post_uid' => $opUid],
		['board_uid' => 1, 'target_post_uid' => $opUid],
	]);
	assertSameValue(2, $inserted, 'inserted');
	assertSameValue(0, $quoteLinks->insertQuoteLinks([['board_uid' => 1]]), 'none valid');
	assertSameValue(0, $quoteLinks->insertQuoteLinks([]), 'empty');
	assertSameValue(2, count($quoteLinks->getQuoteLinksByPostUids([$replyA, $replyB])), 'read back');
});

testCase('insertLogEntry copies the board title', function () use ($actionLog, $databaseConnection, $t) {
	$actionLog->insertLogEntry('mod', '20', 'did No.11', 'thing', '127.0.0.1', 2);
	$rows = $databaseConnection->fetchAllAsArray("SELECT board_uid, board_title, action_type FROM `{$t('ACTIONLOG_TABLE')}` ORDER BY id");
	assertSameValue([['board_uid' => 2, 'board_title' => 'Board Two', 'action_type' => 'thing']], $rows, 'row');
});

testCase('postRedirectRepository adds, replaces and finds a redirect', function () use ($redirects, $databaseConnection, $t) {
	$redirects->addRedirect(1, 2, 't-1');
	$redirects->addRedirect(1, 2, 't-1');
	$redirects->addRedirect(1, 1, 't-1');
	assertSameValue(1, (int)$databaseConnection->fetchValue("SELECT COUNT(*) FROM `{$t('THREAD_REDIRECT_TABLE')}`"), 'one row');
	$found = $redirects->getRedirectByBoardAndPostOpNumber(1, 10);
	assertSameValue('t-1', $found?->getThreadUID(), 'found');
	assertSameValue(10, (int)$found->getPostOPNumber(), 'op number');
	assertSameValue(null, $redirects->getRedirectByBoardAndPostOpNumber(1, 99), 'missing');
});

echo "\n{$passed} passed, " . count($failed) . " failed\n";
exit($failed === [] ? 0 : 1);
