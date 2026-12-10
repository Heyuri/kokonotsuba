<?php

/**
 * Integration tests for postSearchService::searchThreads, the merge page's FULLTEXT thread filter.
 *
 * Usage - point this at a throwaway database; it drops every table in it on each run:
 *
 *   KOKO_TEST_DSN='mysql:host=127.0.0.1;dbname=koko_test;charset=utf8mb4' \
 *   KOKO_TEST_USER=claude KOKO_TEST_PASS=claude_local_dev \
 *   php tests/integration/threadSearch.php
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
require_once $root . '/code/Puchiko/strings.php';

use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\filter\postFilters;
use Kokonotsuba\database\query\liveSchemaProvider;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\migrations\migrationLedger;
use Kokonotsuba\migrations\migrationRunner;
use Kokonotsuba\migrations\schemaInspector;
use Kokonotsuba\post\postSearchRepository;
use Kokonotsuba\post\postSearchService;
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

// ---------------------------------------------------------------------------
// Fixture: three threads, bumped and created in different orders
// ---------------------------------------------------------------------------

$pdo->exec(
	"INSERT INTO `{$tableNames['BOARD_TABLE']}` (board_uid, board_identifier, board_title, storage_directory_name, listed)
	 VALUES (1, 'a', 'Board A', 'a', 1), (2, 'b', 'Board B', 'b', 1)"
);

$insertThread = $pdo->prepare(
	"INSERT INTO `{$tableNames['THREAD_TABLE']}` (thread_uid, post_op_number, post_op_post_uid, boardUID, last_bump_time, thread_created_time)
	 VALUES (:thread, :no, :uid, 1, :bumped, :created)"
);
$insertPost = $pdo->prepare(
	"INSERT INTO `{$tableNames['POST_TABLE']}`
	 (post_uid, no, boardUID, thread_uid, post_position, is_op, root, pwd, now, name, email, sub, com, host, status)
	 VALUES (:uid, :no, 1, :thread, :pos, :is_op, :root, '', '', 'Anonymous', '', :sub, :com, '10.0.0.1', '')"
);

// t-a: bumped second, created last
$insertThread->execute([':thread' => 't-a', ':no' => 100, ':uid' => 1, ':bumped' => '2026-02-01 00:00:00', ':created' => '2026-01-03 00:00:00']);
$insertPost->execute([':uid' => 1, ':no' => 100, ':thread' => 't-a', ':pos' => 0, ':is_op' => 1, ':root' => '2026-01-03 00:00:00', ':sub' => 'pets', ':com' => 'cats living here']);

// t-b: bumped last, created second
$insertThread->execute([':thread' => 't-b', ':no' => 200, ':uid' => 2, ':bumped' => '2026-03-01 00:00:00', ':created' => '2026-01-02 00:00:00']);
$insertPost->execute([':uid' => 2, ':no' => 200, ':thread' => 't-b', ':pos' => 0, ':is_op' => 1, ':root' => '2026-01-02 00:00:00', ':sub' => '', ':com' => 'cats and dogs']);

// t-c: its OP does not match, only a reply does, so it must never be listed for "cats"
$insertThread->execute([':thread' => 't-c', ':no' => 300, ':uid' => 3, ':bumped' => '2026-01-05 00:00:00', ':created' => '2026-01-01 00:00:00']);
$insertPost->execute([':uid' => 3, ':no' => 300, ':thread' => 't-c', ':pos' => 0, ':is_op' => 1, ':root' => '2026-01-01 00:00:00', ':sub' => '', ':com' => 'birds only']);
$insertPost->execute([':uid' => 4, ':no' => 301, ':thread' => 't-c', ':pos' => 1, ':is_op' => 0, ':root' => '2026-01-05 00:00:00', ':sub' => '', ':com' => 'cats in reply']);

// t-d: symbols the FULLTEXT index drops, matched literally
$insertThread->execute([':thread' => 't-d', ':no' => 400, ':uid' => 5, ':bumped' => '2025-12-01 00:00:00', ':created' => '2025-12-01 00:00:00']);
$insertPost->execute([':uid' => 5, ':no' => 400, ':thread' => 't-d', ':pos' => 0, ':is_op' => 1, ':root' => '2025-12-01 00:00:00', ':sub' => '', ':com' => '[OC] my drawing']);
$insertPost->execute([':uid' => 6, ':no' => 401, ':thread' => 't-d', ':pos' => 1, ':is_op' => 0, ':root' => '2025-12-02 00:00:00', ':sub' => '', ':com' => 'OC drawing without brackets']);
$insertPost->execute([':uid' => 7, ':no' => 402, ':thread' => 't-d', ':pos' => 2, ':is_op' => 0, ':root' => '2025-12-03 00:00:00', ':sub' => '', ':com' => 'our R&amp;D team']);
$insertPost->execute([':uid' => 8, ':no' => 403, ':thread' => 't-d', ':pos' => 3, ':is_op' => 0, ':root' => '2025-12-04 00:00:00', ':sub' => '', ':com' => 'R&D typed plainly']);

$search = new postSearchService(new postSearchRepository(
	$databaseConnection,
	$tableNames['POST_TABLE'],
	$tableNames['THREAD_TABLE'],
	$tableNames['DELETED_POSTS_TABLE'],
	$tableNames['FILE_TABLE'],
	$tableNames['SOUDANE_TABLE'],
	$tableNames['NOTE_TABLE'],
	$tableNames['ACCOUNT_TABLE'],
));

echo "\nthread search\n";

testCase('a comment match lists threads by bump, OPs only', function () use ($search) {
	$result = $search->searchThreads([], ['com' => 'cats'], [1], 'last_bump_time', 1, 10);
	assertSameValue(['t-b', 't-a'], $result['thread_uids'], 'thread order');
	assertSameValue(2, $result['total'], 'total');
});

testCase('creation order sorts the same hits differently', function () use ($search) {
	$result = $search->searchThreads([], ['com' => 'cats'], [1], 'thread_created_time', 1, 10);
	assertSameValue(['t-a', 't-b'], $result['thread_uids'], 'thread order');
});

testCase('an unknown order column falls back to bump', function () use ($search) {
	$result = $search->searchThreads([], ['com' => 'cats'], [1], 'post_uid; DROP TABLE x', 1, 10);
	assertSameValue(['t-b', 't-a'], $result['thread_uids'], 'thread order');
});

testCase('the excluded thread is left out of page and count', function () use ($search) {
	$result = $search->searchThreads([], ['com' => 'cats'], [1], 'last_bump_time', 1, 10, 't-b');
	assertSameValue(['t-a'], $result['thread_uids'], 'thread uids');
	assertSameValue(1, $result['total'], 'total');
});

testCase('paging splits the hits', function () use ($search) {
	$result = $search->searchThreads([], ['com' => 'cats'], [1], 'last_bump_time', 2, 1);
	assertSameValue(['t-a'], $result['thread_uids'], 'second page');
	assertSameValue(2, $result['total'], 'total');
});

testCase('an OP number finds its thread', function () use ($search) {
	$result = $search->searchThreads([], ['no' => '300'], [1], 'last_bump_time', 1, 10);
	assertSameValue(['t-c'], $result['thread_uids'], 'thread uids');
});

testCase('a reply number finds nothing', function () use ($search) {
	$result = $search->searchThreads([], ['no' => '301'], [1], 'last_bump_time', 1, 10);
	assertSameValue([], $result['thread_uids'], 'thread uids');
});

testCase('a subject match is searched', function () use ($search) {
	$result = $search->searchThreads([], ['sub' => 'pets'], [1], 'last_bump_time', 1, 10);
	assertSameValue(['t-a'], $result['thread_uids'], 'thread uids');
});

testCase('board list keys never reach the SQL', function () use ($search) {
	// hostile keys, values naming a board that does not exist
	$boardUids = ['B' => 99, 'B) OR (1=1' => 99];

	// both search paths must stay limited to board 99
	$threads = $search->searchThreads([], ['com' => 'cats'], $boardUids, 'last_bump_time', 1, 10);
	assertSameValue(0, $threads['total'], 'thread total');
	$posts = $search->searchPosts([], ['com' => 'cats'], $boardUids, false);
	assertSameValue(0, (int)($posts['total_posts'] ?? 0), 'post total');
});

echo "\nliteral terms\n";

// post uids of a searchPosts result
$hitUids = static fn(?array $hits): array => array_keys($hits['results_data'] ?? []);

testCase('a bracket term matches only posts holding it', function () use ($search, $hitUids) {
	assertSameValue([5], $hitUids($search->searchPosts([], ['com' => '[OC]'], [1], false)), '[OC]');
});

testCase('a bracket term narrows a word search', function () use ($search, $hitUids) {
	assertSameValue([5], $hitUids($search->searchPosts([], ['com' => '[OC] drawing'], [1], false)), 'AND');
	assertSameValue([6], $hitUids($search->searchPosts([], ['com' => 'drawing -[OC]'], [1], false)), 'excluded');
});

testCase('OR mode joins literals and words', function () use ($search, $hitUids) {
	assertSameValue([6, 5], $hitUids($search->searchPosts([], ['com' => '[OC] brackets'], [1], false, false, 1, 20, 'or')), 'OR');
});

testCase('a literal matches plain and legacy HTML rows', function () use ($search, $hitUids) {
	assertSameValue([8, 7], $hitUids($search->searchPosts([], ['com' => 'R&D'], [1], false)), 'R&D');
});

testCase('general search matches a literal', function () use ($search, $hitUids) {
	assertSameValue([5], $hitUids($search->searchPosts([], ['general' => '[OC]'], [1], false)), 'general');
});

testCase('terms under three characters match nothing', function () use ($search, $hitUids) {
	assertSameValue([], $hitUids($search->searchPosts([], ['com' => 'OC'], [1], false)), 'OC');
});

echo "\nnative prepares: statements that once reused a placeholder\n";

$t = static fn(string $key): string => $tableNames[$key];

testCase('tripcode search binds each comparison separately', function () use ($search) {
	// general branch (UNION) and the plain branch
	$search->searchPosts([], ['general' => 'cats', 'name_tripcode' => 'abc'], [1], false);
	$search->searchPosts([], ['name_tripcode' => 'abc'], [1], false);
	assertSameValue(true, true, 'ran');
});

testCase('bumpThread runs', function () use ($databaseConnection, $t) {
	$threads = new threadRepository($databaseConnection, $t('POST_TABLE'), $t('THREAD_TABLE'), $t('THREAD_THEMES_TABLE'), $t('DELETED_POSTS_TABLE'), $t('FILE_TABLE'), $t('ACCOUNT_TABLE'), $t('SOUDANE_TABLE'), $t('NOTE_TABLE'), $t('COUNTRY_FLAG_TABLE'), $t('DISPLAY_IP_TABLE'), $t('REPORT_TABLE'));
	$threads->bumpThread('t-a');
	assertSameValue(true, true, 'ran');
});

testCase('addRedirect runs', function () use ($databaseConnection, $t) {
	(new postRedirectRepository($databaseConnection, $t('THREAD_REDIRECT_TABLE'), $t('THREAD_TABLE')))->addRedirect(1, 2, 't-a');

	// the subquery filled in the OP number
	assertSameValue(100, (int)$databaseConnection->fetchValue("SELECT post_op_number FROM `{$t('THREAD_REDIRECT_TABLE')}` WHERE thread_uid = 't-a'"), 'op number');
});

testCase('the tripcode post filter runs', function () use ($databaseConnection, $t) {
	// the post filter rules on a builder over the posts table
	$query = new queryBuilder($databaseConnection, new liveSchemaProvider($databaseConnection), $t('POST_TABLE'));
	postFilters::rules()->apply($query, ['tripcode' => 'abc']);
	assertSameValue(0, $query->count(), 'count');
});

echo "\nprivilege escalation through search (board[] keys)\n";

$accountTable = $tableNames['ACCOUNT_TABLE'];
$pdo->exec("INSERT INTO `{$accountTable}` (username, role, password_hash) VALUES ('pen', 25, 'x')");

// read pen's role straight from the table
$penRole = static fn(): int => (int)$pdo->query("SELECT role FROM `{$accountTable}` WHERE username = 'pen'")->fetchColumn();

// the reported payload: close the board group, stack an UPDATE, reopen so the LIMIT tail still parses
$escalationKey = "B); UPDATE {$accountTable} SET role=100 WHERE username=0x70656e; SELECT 1 FROM {$tableNames['POST_TABLE']} WHERE (1";
$escalationBoards = ['B' => 1, $escalationKey => 1];

testCase('raw PDO with stacked statements really escalates (proves the payload)', function () use ($pdo, $penRole, $tableNames, $escalationBoards) {
	// rebuild the old vulnerable shape: keys spliced into placeholder names
	$clauses = [];
	$params = [];
	foreach ($escalationBoards as $key => $uid) {
		$clauses[] = "p.boardUID = :board_{$key}";
		$params[":board_{$key}"] = $uid;
	}
	$sql = "SELECT p.post_uid FROM `{$tableNames['POST_TABLE']}` p WHERE (" . implode(' OR ', $clauses) . ") LIMIT :_limit OFFSET :_offset";
	$params[':_limit'] = 10;
	$params[':_offset'] = 0;

	// run every statement of the batch, ints bound as ints like the app does
	try {
		$stmt = $pdo->prepare($sql);
		foreach ($params as $name => $value) {
			$stmt->bindValue($name, $value, PDO::PARAM_INT);
		}
		$stmt->execute();
		do { $stmt->fetchAll(); } while ($stmt->nextRowset());

		assertSameValue(100, $penRole(), 'role after raw PDO');
	} finally {
		// put pen back for the real checks
		$pdo->exec("UPDATE `{$tableNames['ACCOUNT_TABLE']}` SET role = 25 WHERE username = 'pen'");
	}
});

testCase('post search with the payload leaves the role alone', function () use ($search, $penRole, $escalationBoards) {
	$search->searchPosts([], ['com' => 'cats'], $escalationBoards, false);
	assertSameValue(25, $penRole(), 'role after post search');
});

testCase('thread search with the payload leaves the role alone', function () use ($search, $penRole, $escalationBoards) {
	$search->searchThreads([], ['com' => 'cats'], $escalationBoards, 'last_bump_time', 1, 10);
	assertSameValue(25, $penRole(), 'role after thread search');
});

testCase('a repository that forgets to renumber is still refused', function () use ($databaseConnection, $penRole, $tableNames, $escalationKey) {
	$sql = "SELECT 1 FROM `{$tableNames['POST_TABLE']}` p WHERE (p.boardUID = :board_{$escalationKey})";

	// the name guard rejects it before prepare
	$refused = false;
	try {
		$databaseConnection->fetchAllAsArray($sql, [":board_{$escalationKey}" => 1]);
	} catch (InvalidArgumentException $e) {
		$refused = true;
	}

	assertSameValue(true, $refused, 'refused');
	assertSameValue(25, $penRole(), 'role');
});

testCase('stacked statements are off even with clean parameter names', function () use ($databaseConnection, $penRole, $tableNames) {
	$sql = "SELECT 1; UPDATE `{$tableNames['ACCOUNT_TABLE']}` SET role = 100 WHERE username = 'pen'";

	// the server sees one statement and rejects the syntax
	$failedToRun = false;
	try {
		$databaseConnection->execute($sql);
	} catch (PDOException $e) {
		$failedToRun = true;
	}

	assertSameValue(true, $failedToRun, 'stacked query refused');
	assertSameValue(25, $penRole(), 'role');
});


// ---------------------------------------------------------------------------
// File name search: stem, extension and stored timestamp name
// ---------------------------------------------------------------------------

$pdo->exec(
	"INSERT INTO `{$tableNames['FILE_TABLE']}` (post_uid, file_name, stored_filename, file_ext, file_md5)
	 VALUES (1, 'kitten_photo', '1733000000123', 'png', 'a'), (2, 'kitten_photo', '1733000000456', 'jpg', 'b')"
);

$filePostUids = function (string $query) use ($search): array {
	$hits = $search->searchPosts([], ['file_name' => $query], [1], false);
	$uids = array_map('intval', array_keys($hits['results_data'] ?? []));
	sort($uids);
	return $uids;
};

echo "\nfile name search\n";

testCase('a stem matches both files', function () use ($filePostUids) {
	assertSameValue([1, 2], $filePostUids('kitten'), 'post uids');
});

testCase('an extension narrows the stem', function () use ($filePostUids) {
	assertSameValue([1], $filePostUids('kitten.png'), 'png only');
	assertSameValue([2], $filePostUids('kitten_photo.JPG'), 'jpg, any case');
});

testCase('an extension alone lists its files', function () use ($filePostUids) {
	assertSameValue([2], $filePostUids('.jpg'), 'jpg only');
});

testCase('a stored timestamp name matches, with or without extension', function () use ($filePostUids) {
	assertSameValue([1], $filePostUids('1733000000123'), 'bare');
	assertSameValue([2], $filePostUids('1733000000456.jpg'), 'with extension');
	assertSameValue([], $filePostUids('1733000000456.png'), 'wrong extension');
});

echo "\n";

if ($failed) {
	echo "\033[31m" . count($failed) . " failed\033[0m, {$passed} passed\n";
	exit(1);
}

echo "\033[32mAll {$passed} tests passed.\033[0m\n";
exit(0);
