<?php

/**
 * Integration tests for the repositories built on postVisibility and basePostQuery: each method
 * run against one fixture must return the exact expected result.
 *
 *   KOKO_TEST_DSN='mysql:host=127.0.0.1;dbname=koko_test;charset=utf8mb4' \
 *   KOKO_TEST_USER=claude KOKO_TEST_PASS=claude_local_dev php tests/integration/postVisibility.php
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

$passed = 0;
$failed = [];

/**
 * Run one named case and record the outcome.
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

$db = databaseConnection::getInstance();
$tableNames = require $root . '/tables.php';

$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
	$pdo->exec("DROP TABLE IF EXISTS `{$table}`");
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

(new migrationRunner(
	$db,
	new migrationLedger($db, $tableNames['SCHEMA_MIGRATION_TABLE']),
	new schemaInspector($db, $nameMatch[1]),
	$tableNames,
	$root,
	Kokonotsuba\KOKO_VERSION,
	static function (string $message, string $level): void {}
))->up();

// module classes are not autoloaded
$moduleFiles = ['threadWatcher/threadWatcherRepository.php', 'catalog/catalogRepository.php', 'threadMod/threadModRepository.php', 'lockDown/lockDownRepository.php'];
foreach ($moduleFiles as $moduleFile) {
	require_once $root . '/module/' . $moduleFile;
}

use Kokonotsuba\Modules\catalog\catalogRepository;
use Kokonotsuba\Modules\lockDown\lockDownRepository;
use Kokonotsuba\Modules\threadMod\threadModRepository;
use Kokonotsuba\Modules\threadWatcher\threadWatcherRepository;
use Kokonotsuba\post\postSearchRepository;
use Kokonotsuba\post\postSearchTerms;
use Kokonotsuba\quote_link\quoteLinkRepository;
use Kokonotsuba\quote_link\textQuoteRepository;

$t = static fn(string $key): string => $tableNames[$key];

// one staff account
$pdo->exec("INSERT INTO `{$t('ACCOUNT_TABLE')}` (id, username, role, password_hash) VALUES (7, 'mod', 30, 'h')");

// board 1 and 2 listed, board 3 unlisted
$pdo->exec("INSERT INTO `{$t('BOARD_TABLE')}` (board_uid, board_identifier, board_title, storage_directory_name, listed) VALUES (1, 'b1', 'B1', 'b1', 1), (2, 'b2', 'B2', 'b2', 1), (3, 'b3', 'B3', 'b3', 0)");

// tA live on board 1, tB with a deleted OP, tC on board 2, tD on unlisted board 3
$pdo->exec("INSERT INTO `{$t('THREAD_TABLE')}` (thread_uid, post_op_number, post_op_post_uid, boardUID, thread_created_time, last_reply_time, last_bump_time, is_sticky) VALUES
	('tA', 1, 1, 1, '2026-01-01 00:00:00', NOW(), '2026-01-03 00:00:00', 0),
	('tB', 5, 5, 1, '2026-01-02 00:00:00', '2026-01-02 01:00:00', '2026-01-02 01:00:00', 1),
	('tC', 1, 8, 2, '2026-01-03 00:00:00', '2026-01-03 01:00:00', '2026-01-03 01:00:00', 0),
	('tD', 1, 10, 3, '2026-01-04 00:00:00', '2026-01-04 00:00:00', '2026-01-04 00:00:00', 0)");

// posts: uid, no, board, thread, is_op, root, com, status, token, host
$insertPost = $pdo->prepare("INSERT INTO `{$t('POST_TABLE')}` (post_uid, no, boardUID, thread_uid, is_op, root, pwd, now, name, email, sub, com, host, status, visitor_token_hash) VALUES (?, ?, ?, ?, ?, ?, '', '', '', '', ?, ?, ?, ?, ?)");
$postRows = [
	[1, 1, 1, 'tA', 1, '2026-01-01 00:00:00', 'Op subject', 'opening hello world', '10.0.0.1', '', 'tokA'],
	[2, 2, 1, 'tA', 0, '2026-01-01 01:00:00', '', 'reply >>1 hello there', '10.0.0.2', '', 'tokB'],
	[3, 3, 1, 'tA', 0, '2026-01-01 02:00:00', '', 'deleted hello', '10.0.0.3', '', 'tokC'],
	[4, 4, 1, 'tA', 0, '2026-01-01 03:00:00', '', 'two files hello', '10.0.0.2', '_opdel:owner:x_', 'tokB'],
	[5, 5, 1, 'tB', 1, '2026-01-02 00:00:00', 'Dead', 'dead op', '10.0.0.1', '', 'tokA'],
	[6, 6, 1, 'tB', 0, '2026-01-02 01:00:00', '', 'reply in dead thread', '10.0.0.4', '', 'tokD'],
	[7, 7, 1, 'tA', 0, '2026-01-01 04:00:00', '', 'restored hello', '10.0.0.4', '', 'tokD'],
	[8, 1, 2, 'tC', 1, '2026-01-03 00:00:00', 'Board two', 'board two op', '10.0.0.5', '', 'tokE'],
	[9, 2, 2, 'tC', 0, '2026-01-03 01:00:00', '', 'board two reply', '10.0.0.5', '', 'tokE'],
	[10, 1, 3, 'tD', 1, '2026-01-04 00:00:00', 'Hidden', 'unlisted op', '10.0.0.6', '', 'tokF'],
];
foreach ($postRows as $postRow) {
	$insertPost->execute($postRow);
}

// files: one on the OP, one on reply 2, two on reply 4 (one deleted), one on deleted reply 3
$pdo->exec("INSERT INTO `{$t('FILE_TABLE')}` (id, post_uid, file_name, stored_filename, file_ext, file_md5, is_deleted, is_hidden) VALUES
	(1, 1, 'opfile', 's1', 'png', 'm1', 0, 0),
	(2, 2, 'cat', 's2', 'jpg', 'm2', 0, 0),
	(3, 4, 'dog', 's3', 'png', 'm3', 0, 0),
	(4, 4, 'gone', 's4', 'png', 'm4', 1, 0),
	(5, 3, 'cat', 's5', 'jpg', 'm5', 0, 0),
	(6, 8, 'b2file', 's6', 'gif', 'm6', 0, 0)");

// deletions: reply 3 and OP 5 deleted, file 4 deleted alone, reply 7 deleted then restored
$pdo->exec("INSERT INTO `{$t('DELETED_POSTS_TABLE')}` (post_uid, deleted_by, file_only, by_proxy, file_id, restored_at, restored_by) VALUES
	(3, 7, 0, 0, NULL, NULL, NULL),
	(4, 7, 1, 0, 4, NULL, NULL),
	(5, 7, 0, 1, NULL, NULL, NULL),
	(7, 7, 0, 0, NULL, '2026-01-05 00:00:00', 7)");

// votes on reply 2 and deleted reply 3, notes, flags, display ips, reports
$pdo->exec("INSERT INTO `{$t('SOUDANE_TABLE')}` (ip_address, yeah, post_uid) VALUES ('a', 1, 2), ('b', 1, 2), ('c', 0, 2), ('d', 1, 3)");
$pdo->exec("INSERT INTO `{$t('NOTE_TABLE')}` (post_uid, added_by, note_text) VALUES (2, 7, 'watch'), (3, NULL, 'gone')");
$pdo->exec("INSERT INTO `{$t('COUNTRY_FLAG_TABLE')}` (post_uid, country) VALUES (2, 'JP')");
$pdo->exec("INSERT INTO `{$t('DISPLAY_IP_TABLE')}` (post_uid, ip_part) VALUES (2, '10.0')");
$pdo->exec("INSERT INTO `{$t('REPORT_TABLE')}` (post_uid, board_uid, reporter_ip, status) VALUES (2, 1, 'x', 0), (2, 1, 'y', 0), (4, 1, 'z', 1)");

// quote links: 2 quotes 1, 4 quotes 2, 3 (deleted) quotes 2, 9 quotes 8, 7 quotes 4
$pdo->exec("INSERT INTO `{$t('QUOTE_LINK_TABLE')}` (board_uid, host_post_uid, target_post_uid) VALUES (1, 2, 1), (1, 4, 2), (1, 3, 2), (2, 9, 8), (1, 7, 4)");

echo "\nconverted repositories\n";

testCase('threadWatcher: state, meta, quote counts, first unread, latest, new threads', function () use ($db, $t) {
	$watcher = new threadWatcherRepository($db, $t('THREAD_TABLE'), $t('POST_TABLE'), $t('DELETED_POSTS_TABLE'), $t('BOARD_TABLE'), $t('FILE_TABLE'), $t('QUOTE_LINK_TABLE'));

	// state: deleted tB and unknown threads dropped; only the recently replied tA has recent_max_no
	$state = $watcher->batchGetThreadState(['tA', 'tB', 'tC', 'nope']);
	usort($state, static fn(array $a, array $b): int => strcmp($a['thread_uid'], $b['thread_uid']));
	assertSameValue(['tA', 'tC'], array_column($state, 'thread_uid'), 'state threads');
	assertSameValue([7, null], array_map(static fn($v) => $v === null ? null : (int)$v, array_column($state, 'recent_max_no')), 'recent max no');
	assertSameValue(['', ''], array_column($state, 'status'), 'op status');
	assertSameValue([], $watcher->batchGetThreadState([]), 'empty state');

	// meta: live post counts, labels and the first live file
	$meta = $watcher->batchGetThreadMeta(['tA', 'tB', 'tC']);
	usort($meta, static fn(array $a, array $b): int => strcmp($a['thread_uid'], $b['thread_uid']));
	assertSameValue(['tA', 'tC'], array_column($meta, 'thread_uid'), 'meta threads');
	assertSameValue([4, 2], array_map('intval', array_column($meta, 'post_count')), 'meta counts');
	assertSameValue(['opfile', 'b2file'], array_column($meta, 'op_file_name'), 'meta file');
	assertSameValue(['B1', 'B2'], array_column($meta, 'board_title'), 'meta board');
	assertSameValue(['Op subject', 'Board two'], array_column($meta, 'subject'), 'meta subject');
	assertSameValue(['opening hello world', 'board two op'], array_column($meta, 'comment'), 'meta comment');

	// quotes of own post 1 and 2 on board 1: 4 quotes 2 (live), 2 quotes 1 but is own, 3 is deleted
	assertSameValue(['tA' => 1], $watcher->batchGetQuoteCounts(['tA', 'tC'], [[1, 1], [1, 2]]), 'quote counts own pair');
	assertSameValue(['tA' => 1, 'tC' => 1], $watcher->batchGetQuoteCounts(['tA', 'tC'], [[1, 1], [1, 2], [2, 1], [1, 4]]), 'quote counts more pairs');
	assertSameValue(['tA' => 1], $watcher->batchGetQuoteCounts(['tA'], [[1, 1]]), 'quote counts op only');
	assertSameValue([], $watcher->batchGetQuoteCounts(['tA'], []), 'quote counts no pairs');

	// first unread quoting post by rank
	assertSameValue(['tA' => 2], $watcher->batchGetFirstUnreadQuoteNo(['tA' => 0], [[1, 1]]), 'first unread quote rank 1');
	assertSameValue(['tA' => 7, 'tC' => 2], $watcher->batchGetFirstUnreadQuoteNo(['tA' => 0, 'tC' => 0], [[1, 2], [1, 4], [2, 1]]), 'first unread quote two threads');
	assertSameValue([], $watcher->batchGetFirstUnreadQuoteNo(['tA' => 5], [[1, 1]]), 'first unread past the end');

	// first unread post walking back from the newest live post
	assertSameValue(['tA' => 7, 'tC' => 1], $watcher->batchGetFirstUnreadNo(['tA' => 0, 'tC' => 1]), 'first unread two threads');
	assertSameValue(['tA' => 2], $watcher->batchGetFirstUnreadNo(['tA' => 2]), 'first unread one thread');
	assertSameValue(['tA' => 7], $watcher->batchGetFirstUnreadNo(['tA' => -3]), 'negative offset');

	// newest live thread on a listed board
	assertSameValue('2026-01-03 00:00:00', $watcher->getLatestThreadTime(), 'latest thread time');

	// new threads since, with blacklist and limit
	$since = $watcher->getNewThreadsSince('2025-12-31 00:00:00', [], 10);
	assertSameValue(['tC', 'tA'], array_column($since, 'thread_uid'), 'new threads');
	assertSameValue(['b2file', 'opfile'], array_column($since, 'op_file_name'), 'new thread files');
	assertSameValue(['b2', 'b1'], array_column($since, 'board_identifier'), 'new thread boards');
	assertSameValue(['tA'], array_column($watcher->getNewThreadsSince('2025-12-31 00:00:00', [2, 0], 10), 'thread_uid'), 'blacklisted board');
	assertSameValue(['tC'], array_column($watcher->getNewThreadsSince('2025-12-31 00:00:00', [], 1), 'thread_uid'), 'limit');
	assertSameValue([], $watcher->getNewThreadsSince('2026-01-03 00:00:00', [], 10), 'nothing newer');
});

testCase('textQuote: candidates by text, opening post and file name; post by number', function () use ($db, $t) {
	$quotes = new textQuoteRepository($db, $t('POST_TABLE'), $t('THREAD_TABLE'), $t('DELETED_POSTS_TABLE'), $t('FILE_TABLE'));
	$uids = static fn(array $rows): array => array_map(static fn(array $row): string => $row['post_uid'] . ':' . ($row['file_name'] ?? '-'), $rows);

	// replies only, nearest first; deleted 3 is skipped
	assertSameValue(['4:-', '2:-'], $uids($quotes->findCandidates('tA', 7, ['hello'], 10, 10, false)), 'replies');
	assertSameValue(['4:-'], $uids($quotes->findCandidates('tA', 7, ['hello'], 10, 1, false)), 'reply limit');
	assertSameValue(['4:-'], $uids($quotes->findCandidates('tA', 7, ['hello'], 1, 10, false)), 'reply window');
	assertSameValue([], $uids($quotes->findCandidates('tA', 7, [], 10, 10, false)), 'no needles');
	assertSameValue(['4:-', '2:-', '1:-'], $uids($quotes->findCandidates('tA', 7, ['hello'], 10, 10, true)), 'with opening post');
	assertSameValue(['4:-', '2:-', '2:cat', '1:-'], $uids($quotes->findCandidates('tA', 7, ['hello', 'zzz'], 10, 10, true, ['cat', 'jpg'])), 'with file');
	assertSameValue(['1:opfile'], $uids($quotes->findCandidates('tA', 7, ['zzz'], 10, 10, false, ['opfile', 'png'])), 'opening post file');
	assertSameValue([], $uids($quotes->findCandidates('tA', 1, ['hello'], 10, 10, true)), 'quoting from the OP');
	assertSameValue([], $uids($quotes->findCandidates('tB', 6, ['dead'], 10, 10, true)), 'deleted thread');
	assertSameValue(['opening hello world'], array_column($quotes->findCandidates('tA', 2, ['HELLO', 'hello world'], 10, 10, true), 'com'), 'byte-exact');

	// by number
	assertSameValue(2, $quotes->findPostUidByNumber('tA', 7, 2), 'number 2');
	assertSameValue(1, $quotes->findPostUidByNumber('tA', 7, 1), 'opening post number');
	assertSameValue(null, $quotes->findPostUidByNumber('tA', 7, 3), 'deleted number');
	assertSameValue(null, $quotes->findPostUidByNumber('tA', 2, 4), 'after the quoting post');
	assertSameValue(null, $quotes->findPostUidByNumber('tB', 6, 5), 'deleted thread number');
});

testCase('catalog: entries, order, paging, count', function () use ($db, $t, $pdo) {
	$catalog = new catalogRepository($db, $t('THREAD_TABLE'), $t('POST_TABLE'), $t('FILE_TABLE'), $t('DELETED_POSTS_TABLE'));

	// a second live thread on board 1 whose OP has only a deleted file
	$pdo->exec("INSERT INTO `{$t('THREAD_TABLE')}` (thread_uid, post_op_number, post_op_post_uid, boardUID, thread_created_time, last_bump_time, is_sticky) VALUES ('tE', 11, 11, 1, '2026-01-06 00:00:00', '2026-01-01 00:00:00', 0)");
	$pdo->exec("INSERT INTO `{$t('POST_TABLE')}` (post_uid, no, boardUID, thread_uid, is_op, root, pwd, now, name, email, sub, com, host) VALUES (11, 11, 1, 'tE', 1, '2026-01-06 00:00:00', '', '', '', '', 'E', 'e op', '')");
	$pdo->exec("INSERT INTO `{$t('FILE_TABLE')}` (id, post_uid, file_name, stored_filename, file_ext, file_md5, is_deleted) VALUES (7, 11, 'old', 's7', 'png', 'm7', 1)");

	$entries = $catalog->getCatalogEntries(1, 0);
	assertSameValue(['tA', 'tE'], array_column($entries, 'thread_uid'), 'bump order');
	assertSameValue([3, 0], array_map('intval', array_column($entries, 'reply_count')), 'reply counts');
	assertSameValue([1, 7], array_map('intval', array_column($entries, 'file_id')), 'first file, deleted fallback');
	assertSameValue(['Op subject', 'E'], array_column($entries, 'op_subject'), 'subjects');
	assertSameValue(['tE', 'tA'], array_column($catalog->getCatalogEntries(1, 0, 0, 'thread_created_time'), 'thread_uid'), 'created order');
	assertSameValue(['tA', 'tE'], array_column($catalog->getCatalogEntries(1, 0, 0, 'thread_created_time', 'asc'), 'thread_uid'), 'asc');
	assertSameValue(['tE'], array_column($catalog->getCatalogEntries(1, 1, 1), 'thread_uid'), 'paged');
	assertSameValue(['tA', 'tE'], array_column($catalog->getCatalogEntries(1, 0, 0, 'bogus'), 'thread_uid'), 'bad order field');
	assertSameValue(2, $catalog->countCatalogEntries(1), 'count board 1');
	assertSameValue(1, $catalog->countCatalogEntries(2), 'count board 2');

	// remove the extra thread again
	$pdo->exec("DELETE FROM `{$t('FILE_TABLE')}` WHERE id = 7");
	$pdo->exec("DELETE FROM `{$t('POST_TABLE')}` WHERE post_uid = 11");
	$pdo->exec("DELETE FROM `{$t('THREAD_TABLE')}` WHERE thread_uid = 'tE'");
});

testCase('quoteLink: by post uids with and without deleted, by board', function () use ($db, $t) {
	$links = new quoteLinkRepository($db, $t('QUOTE_LINK_TABLE'), $t('POST_TABLE'), $t('THREAD_TABLE'), $t('DELETED_POSTS_TABLE'));
	$summary = static fn(array $indexed): array => array_map(static fn(array $entries): array => array_map(static fn(array $e): string => $e['quote_link']['target_post_uid'] . '@' . $e['target_post']['post_position'], $entries), $indexed);

	// host 3 is deleted; host 4 is file-only deleted so it stays
	assertSameValue([2 => ['1@0'], 4 => ['2@1']], $summary($links->getQuoteLinksByPostUids([2, 3, 4])), 'live links');
	assertSameValue([2 => ['1@0'], 3 => ['2@1'], 4 => ['2@1']], $summary($links->getQuoteLinksByPostUids([2, 3, 4], true)), 'with deleted');

	// target 4 sits behind deleted reply 3 unless deleted posts count
	assertSameValue([7 => ['4@2']], $summary($links->getQuoteLinksByPostUids([7])), 'position skips deleted');
	assertSameValue([7 => ['4@3']], $summary($links->getQuoteLinksByPostUids([7], false, true)), 'position counts deleted');
	assertSameValue([9 => ['8@0']], $summary($links->getQuoteLinksByBoardUid(2)), 'by board');
	assertSameValue([], $links->getQuoteLinksByPostUids([]), 'empty');
});

testCase('threadMod listReplies and lockDown postedBefore', function () use ($db, $t) {
	$mods = new threadModRepository($db, $t('THREAD_MOD_TABLE'), $t('POST_TABLE'), $t('DELETED_POSTS_TABLE'));
	$replies = $mods->listReplies('tA');
	assertSameValue([2, 4, 7], array_map('intval', array_column($replies, 'post_uid')), 'live replies');
	assertSameValue(['post_uid', 'no', 'status'], array_keys($replies[0]), 'reply columns');
	assertSameValue('_opdel:owner:x_', $replies[1]['status'], 'status');
	$allMods = new threadModRepository($db, $t('THREAD_MOD_TABLE'), $t('POST_TABLE'));
	assertSameValue([2, 3, 4, 7], array_map('intval', array_column($allMods->listReplies('tA'), 'post_uid')), 'without deleted table');

	$lock = new lockDownRepository($db, $t('POST_TABLE'), $t('DELETED_POSTS_TABLE'));
	assertSameValue(true, $lock->tokenPostedBefore(1, 'tokB', '2026-01-01 02:00:00'), 'token before');
	assertSameValue(false, $lock->tokenPostedBefore(1, 'tokB', '2026-01-01 01:00:00'), 'token not before');
	assertSameValue(false, $lock->tokenPostedBefore(1, 'tokC', '2026-02-01 00:00:00'), 'token only on deleted post');
	assertSameValue(false, $lock->tokenPostedBefore(2, 'tokB', '2026-02-01 00:00:00'), 'other board');
	assertSameValue(true, $lock->hostPostedBefore(1, ['nope', '10.0.0.4'], '2026-02-01 00:00:00'), 'host before');
	assertSameValue(false, $lock->hostPostedBefore(1, ['10.0.0.3'], '2026-02-01 00:00:00'), 'host only on deleted post');
	assertSameValue(false, $lock->hostPostedBefore(1, [], '2026-02-01 00:00:00'), 'no hosts');
});

testCase('postSearch: full post data for matches', function () use ($db, $t) {
	$search = new postSearchRepository($db, $t('POST_TABLE'), $t('THREAD_TABLE'), $t('DELETED_POSTS_TABLE'), $t('FILE_TABLE'), $t('SOUDANE_TABLE'), $t('NOTE_TABLE'), $t('ACCOUNT_TABLE'), $t('COUNTRY_FLAG_TABLE'), $t('DISPLAY_IP_TABLE'));

	// one field's terms, as postSearchService compiles them
	$terms = static function (string $word): postSearchTerms {
		$terms = new postSearchTerms();
		$terms->addWord($word, false);

		return $terms;
	};
	$found = $search->fetchPostsByFullText(['com' => $terms('hello')], [1], false, 10, 0);
	$summary = array_map(static fn($post): string => $post->getUid() . ':' . count($post->getAttachments()), array_values($found ?: []));

	// newest first, deleted 3 left out, reply 4 keeps both files
	assertSameValue(['7:0', '4:2', '2:1', '1:1'], $summary, 'posts with attachments');
	assertSameValue(4, $search->countPostsByFullText(['com' => $terms('hello')], [1], false), 'count');
});

echo "\n";

if ($failed) {
	echo "\033[31m" . count($failed) . " failed\033[0m, {$passed} passed\n";
	exit(1);
}

echo "\033[32mAll {$passed} tests passed.\033[0m\n";
exit(0);
