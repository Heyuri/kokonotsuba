<?php

/**
 * Integration tests for repositories converted to the query builder (batch C): ads, sideNav,
 * soudane, postStats, banner, threadCache, edit, blotter, sticky, notes, config, front pages,
 * news and boards, each converted method run against the migrated schema.
 *
 *   KOKO_TEST_DSN='mysql:host=127.0.0.1;dbname=koko_test;charset=utf8mb4' \
 *   KOKO_TEST_USER=claude KOKO_TEST_PASS=claude_local_dev php tests/integration/builderBatchC.php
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

// module classes are not autoloaded
$moduleFiles = [
	'ads/adEntry.php', 'ads/adRepository.php', 'sideNav/sideNavRepository.php', 'soudane/soudaneRepository.php',
	'postStats/postStatsRepository.php', 'banner/bannerEntry.php', 'banner/bannerRepository.php',
	'threadCache/threadCacheHitRepository.php', 'edit/postRevisionRepository.php', 'blotter/blotterEntry.php',
	'blotter/blotterRepository.php', 'sticky/stickyRepository.php', 'notes/noteRepository.php',
];
foreach ($moduleFiles as $moduleFile) {
	require_once $root . '/module/' . $moduleFile;
}

use Kokonotsuba\Modules\ads\adRepository;
use Kokonotsuba\Modules\sideNav\sideNavRepository;
use Kokonotsuba\Modules\soudane\soudaneRepository;
use Kokonotsuba\Modules\postStats\postStatsRepository;
use Kokonotsuba\Modules\banner\bannerRepository;
use Kokonotsuba\Modules\threadCache\threadCacheHitRepository;
use Kokonotsuba\Modules\edit\postRevisionRepository;
use Kokonotsuba\Modules\blotter\blotterRepository;
use Kokonotsuba\Modules\sticky\stickyRepository;
use Kokonotsuba\Modules\notes\noteRepository;
use Kokonotsuba\config\configRepository;
use Kokonotsuba\front_pages\frontPageRepository;
use Kokonotsuba\news\newsRepository;
use Kokonotsuba\board\boardRepository;

$db = $databaseConnection;

// the anonymizer reads its salt from the site settings, which a CLI test has none of
if (!function_exists('getDatabaseSettings')) {
	function getDatabaseSettings(): array {
		return ['ANON_IP_SALT' => 'batch-c-salt'];
	}
}
$t = static fn(string $key): string => $tableNames[$key];

// one staff account to join usernames against
$pdo->exec("INSERT INTO `{$t('ACCOUNT_TABLE')}` (id, username, role, password_hash) VALUES (7, 'mod', 30, 'h')");

// boards 1 and 2, threads tA/tB, and posts the vote and stats rows point at
$pdo->exec("INSERT INTO `{$t('BOARD_TABLE')}` (board_uid, board_identifier, board_title, storage_directory_name) VALUES (1, 'b1', 'B1', 'b1'), (2, 'b2', 'B2', 'b2')");
$pdo->exec("INSERT INTO `{$t('THREAD_TABLE')}` (thread_uid, post_op_number, post_op_post_uid, boardUID) VALUES ('tA', 5, 1, 1), ('tB', 6, 2, 1)");
$insertPost = $pdo->prepare("INSERT INTO `{$t('POST_TABLE')}` (post_uid, no, boardUID, thread_uid, is_op, root, pwd, now, name, email, sub, com, host) VALUES (?, ?, 1, 'tA', 0, ?, '', '', '', '', '', '', '')");
foreach ([[10, 1, '2026-01-01 10:00:00'], [11, 2, '2026-01-01 11:00:00'], [12, 4, '2026-01-01 12:00:00'], [13, 5, '2026-01-02 01:00:00'], [14, 6, '2026-01-02 02:00:00']] as $postRow) {
	$insertPost->execute($postRow);
}

echo "\nbuilder batch C\n";

testCase('ads: slot reads, paging, counts, by id', function () use ($db, $t) {
	$ads = new adRepository($db, $t('ADS_TABLE'));
	$ads->insertAd('top', 'image', 'a.png', null, null, null);
	$ads->insertAd('top', 'image', 'b.png', null, null, null);
	$ads->insertAd('side', 'html', null, null, null, '<b>x</b>');
	$ads->setEnabled(2, false);

	assertSameValue([1], array_map(fn($a) => (int)$a->id, $ads->getEnabledAdsForSlot('top')), 'enabled in slot');
	assertSameValue(['top', 'side'], array_keys($ads->getAllEnabledBySlot()), 'grouped by slot');
	assertSameValue([3, 2], array_map(fn($a) => (int)$a->id, $ads->getPagedAds(2, 0)), 'paged desc');
	assertSameValue([1], array_map(fn($a) => (int)$a->id, $ads->getPagedAds(5, 1, 'top')), 'paged slot offset');
	assertSameValue(3, $ads->countAll(), 'count all');
	assertSameValue(2, $ads->countAll('top'), 'count slot');
	assertSameValue('b.png', $ads->getAdById(2)->src, 'by id');
	assertSameValue(null, $ads->getAdById(99), 'missing id');
});

testCase('sideNav: groups, links, update, delete', function () use ($db, $t) {
	$nav = new sideNavRepository($db, $t('SIDE_NAV_GROUP_TABLE'), $t('SIDE_NAV_LINK_TABLE'));
	$group = $nav->addGroup('Test', 'links', 99);
	$nav->addLink(['label' => 'A', 'url' => '/a', 'slug' => 'a', 'source' => null, 'hidden' => 0], $group, 2);
	$nav->addLink(['label' => 'B', 'url' => '/b', 'source' => 'x', 'hidden' => 1], $group, 1);
	$mine = array_values(array_filter($nav->getLinks(), fn($l) => (int)$l['group_id'] === $group));

	assertSameValue(['B', 'A'], array_column($mine, 'label'), 'links ordered');
	assertSameValue(['id', 'label', 'url', 'slug', 'source', 'hidden', 'group_id', 'sort_order'], array_keys($mine[0]), 'link keys');
	assertSameValue(['id', 'title', 'kind', 'sort_order'], array_keys($nav->getGroups()[0]), 'group keys');

	$nav->updateLink((int)$mine[0]['id'], ['label' => 'B2', 'url' => '/b2', 'slug' => '', 'source' => null, 'hidden' => 0], $group, 5);
	$nav->deleteLinks([(int)$mine[1]['id']]);
	$mine = array_values(array_filter($nav->getLinks(), fn($l) => (int)$l['group_id'] === $group));
	assertSameValue([['B2', '/b2', 5]], array_map(fn($l) => [$l['label'], $l['url'], (int)$l['sort_order']], $mine), 'after update and delete');
});

testCase('soudane: fetch, page, counts, delete one', function () use ($db, $t) {
	$votes = new soudaneRepository($db, $t('SOUDANE_TABLE'));
	$votes->insertVote(10, '1.1.1.1', true);
	$votes->insertVote(10, '2.2.2.2', true);
	$votes->insertVote(10, '3.3.3.3', false);
	$votes->insertVote(11, '1.1.1.1', true);

	assertSameValue(2, count($votes->fetchVotes(10, true)), 'yeah votes');
	assertSameValue(['post_uid', 'ip_address', 'yeah'], array_keys($votes->fetchVotes(10, false)[0]), 'vote keys');
	assertSameValue(2, count($votes->fetchVotesPaginated(10, 2, 0)), 'page size');
	assertSameValue(1, count($votes->fetchVotesPaginated(10, 2, 2)), 'second page');
	$counts = array_column($votes->getVoteCountsByPostUids([10, 11], true), 'vote_count', 'post_uid');
	assertSameValue([10 => 2, 11 => 1], array_map('intval', $counts), 'counts');
	assertSameValue([], $votes->getVoteCountsByPostUids([], true), 'empty list');

	$votes->deleteVote(10, '2.2.2.2', true);
	assertSameValue(['1.1.1.1'], array_column($votes->fetchVotes(10, true), 'ip_address'), 'one deleted');
});

testCase('postStats: history upsert keeps the highest, snapshot, runs', function () use ($db, $t, $pdo) {
	$stats = new postStatsRepository($db, $t('POST_TABLE'), $t('POST_NUMBER_TABLE'), $t('POST_NUMBER_HISTORY_TABLE'));
	$stats->recordCounterHistory([1 => 50, 2 => 9], '2026-01-01');
	$stats->recordCounterHistory([1 => 40], '2026-01-01');
	$stats->recordCounterHistory([1 => 60], '2026-01-02');

	$history = $stats->getCounterHistory([1, 2]);
	assertSameValue([[1, '2026-01-01', 50], [1, '2026-01-02', 60], [2, '2026-01-01', 9]],
		array_map(fn($r) => [(int)$r['board_uid'], (string)$r['day'], (int)$r['post_number']], $history), 'history');

	$pdo->exec("INSERT INTO `{$t('POST_NUMBER_TABLE')}` (board_uid, post_number) VALUES (1, 77)");
	$snapshot = $stats->getSnapshot([1, 2]);
	assertSameValue([1 => 77], $snapshot['numbers'], 'snapshot numbers');
	$dbToday = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
	assertSameValue($dbToday, $snapshot['today'], 'snapshot date');
	assertSameValue($dbToday, $stats->getSnapshot([])['today'], 'snapshot with no boards');
	assertSameValue(true, $snapshot['secondsToday'] > 0, 'seconds today');

	$runs = array_map(fn($r) => [(int)$r['board_uid'], (string)$r['day'], (int)$r['first_no'], (int)$r['last_no']], $stats->getRuns([1 => 1]));
	assertSameValue([[1, '2026-01-01', 2, 2], [1, '2026-01-01', 4, 4], [1, '2026-01-02', 5, 6]], $runs, 'runs');
});

testCase('banner: paging, random, last submission', function () use ($db, $t) {
	$banners = new bannerRepository($db, $t('BANNER_AD_TABLE'));
	$banners->insertBanner('p', 'a.png', null, '1.1.1.1', true, true);
	$banners->insertBanner('p', 'b.png', null, '1.1.1.1', false, true);
	$banners->insertBanner('q', 'c.png', null, null, true, true);

	assertSameValue(['a.png'], array_map(fn($b) => $b->banner_file_name, $banners->getApprovedActivePaginated('p', 10)), 'approved active');
	assertSameValue(2, count($banners->getAllPaginated('p', 10)), 'all of preset');
	assertSameValue(3, count($banners->getAllPaginated(null, 10)), 'all');
	assertSameValue(1, count($banners->getAllPaginated(null, 1, 2)), 'paged');
	assertSameValue('a.png', $banners->getRandomActive('p')->banner_file_name, 'random');
	assertSameValue(null, $banners->getRandomActive('none'), 'random none');
	assertSameValue(true, is_string($banners->getLastSubmissionTimeForIp('p', '1.1.1.1')), 'last submission');
	assertSameValue(null, $banners->getLastSubmissionTimeForIp('p', '9.9.9.9'), 'no submission');
});

testCase('threadCache: upsert adds, totals, most hit', function () use ($db, $t, $pdo) {
	$hits = new threadCacheHitRepository($db, $t('THREAD_FRAGMENT_HIT_TABLE'), $t('THREAD_TABLE'));
	$hits->record([
		['boardUid' => 1, 'threadUid' => 'tA', 'variant' => 'thread-x', 'hits' => 2, 'misses' => 1],
		['boardUid' => 1, 'threadUid' => 'tB', 'variant' => 'index-1', 'hits' => 0, 'misses' => 3],
	]);
	$hits->record([['boardUid' => 1, 'threadUid' => 'tA', 'variant' => 'thread-x', 'hits' => 3, 'misses' => 0]]);

	$totals = array_map(fn($r) => [$r['kind'], (int)$r['hits'], (int)$r['misses'], $r['last_hit_at'] !== null], $hits->totalsByBoardAndKind());
	usort($totals, fn($a, $b) => strcmp($a[0], $b[0]));
	assertSameValue([['index', 0, 3, false], ['thread', 5, 1, true]], $totals, 'totals');

	$most = $hits->mostHitThreads(1, 1);
	assertSameValue([['tA', 5, 5]], array_map(fn($r) => [$r['thread_uid'], (int)$r['post_op_number'], (int)$r['hits']], $most), 'most hit');
	assertSameValue(['board_uid', 'thread_uid', 'post_op_number', 'hits', 'misses', 'last_hit_at'], array_keys($most[0]), 'keys');
	assertSameValue(2, count($hits->mostHitThreads(10)), 'every board');
});

testCase('edit: revisions with editor, latest per post', function () use ($db, $t) {
	$revisions = new postRevisionRepository($db, $t('POST_EDIT_REVISION_TABLE'), $t('ACCOUNT_TABLE'));
	$first = $revisions->insertRevision(20, 1, 7, ['com' => 'one']);
	$revisions->insertRevision(20, 1, null, ['com' => 'two']);
	$revisions->insertRevision(21, 1, 7, ['com' => 'three']);

	$list = $revisions->getRevisionsForPost(20);
	assertSameValue(2, count($list), 'two revisions');
	assertSameValue('edited_by_username', array_key_last($list[0]), 'username column last');
	assertSameValue('mod', $revisions->getRevisionById($first)['edited_by_username'], 'by id');
	assertSameValue(false, $revisions->getRevisionById(999), 'missing');
	$latest = $revisions->getLatestEditsForPosts([20, 21, 22]);
	assertSameValue([20 => null, 21 => 7], array_map(fn($e) => $e['edited_by'], $latest), 'latest per post');
});

testCase('blotter: changed ids, entries', function () use ($db, $t) {
	$blotter = new blotterRepository($db, $t('BLOTTER_TABLE'), $t('ACCOUNT_TABLE'));
	$blotter->insertEntry('first', 7);
	$blotter->insertEntry('second', null);

	assertSameValue([2], $blotter->getChangedEntryIds([1 => 'first', 2 => 'changed']), 'changed ids');
	assertSameValue([], $blotter->getChangedEntryIds([1 => 'first']), 'unchanged');
	$entries = $blotter->getEntries();
	assertSameValue(2, count($entries), 'all entries');
	assertSameValue([2], $blotter->getChangedEntryIds([2 => 'lone']), 'single entry');
	assertSameValue(1, count($blotter->getEntries(1)), 'limited');
	$byId = array_column(array_map(fn($e) => (array)$e, $entries), 'added_by_username', 'id');
	assertSameValue('mod', $byId[1], 'username');
});

testCase('sticky, notes, config, boards', function () use ($db, $t, $pdo) {
	$sticky = new stickyRepository($db, $t('THREAD_TABLE'));
	$sticky->setStickyForThreads(['tA'], true);
	assertSameValue(['tA'], $sticky->getStickyThreadUids(['tA', 'tB']), 'sticky uids');

	$notes = new noteRepository($db, $t('NOTE_TABLE'));
	$notes->insertNote(10, 'n', 7);
	assertSameValue(true, $notes->noteOwnedByAccount(7, 1), 'owned');
	assertSameValue(false, $notes->noteOwnedByAccount(8, 1), 'not owned');

	$config = new configRepository($db, $t('BOARD_CONFIG_TABLE'));
	$config->saveOverridesForBoardUid(1, ['A' => 1]);
	assertSameValue([1 => ['A' => 1]], $config->getAllOverrides(), 'overrides');

	$boards = new boardRepository($db, $t('BOARD_TABLE'));
	$uid = $boards->addNewBoard('qc', 'QC', '', 1, 'qc');
	$all = array_map('intval', $boards->getAllBoardUIDs());
	assertSameValue(true, in_array($uid, $all, true), 'all uids');
	assertSameValue(true, in_array($uid, array_map(fn($b) => (int)$b->getBoardUID(), $boards->getAllRegularBoards()), true), 'regular boards');
	assertSameValue(count($boards->getAllRegularBoards()), count($boards->getAllRegularBoardUIDs()), 'regular uids');
	assertSameValue(true, $boards->isIdentifierTaken('qc'), 'taken');
	assertSameValue(false, $boards->isIdentifierTaken('qc', $uid), 'taken by itself only');
});

testCase('front pages and news', function () use ($db, $t) {
	$pages = new frontPageRepository($db, $t('FRONT_PAGES_TABLE'));
	$pages->insertPage('b', 'B', '', true, true, 2, null);
	$pages->insertPage('a', 'A', '', true, false, 1, null);
	assertSameValue(['B'], array_map(fn($p) => $p->title, $pages->listNavPages()), 'nav pages');
	assertSameValue(['A', 'B'], array_map(fn($p) => $p->title, $pages->listAllPages()), 'all pages ordered');
	assertSameValue('B', $pages->findBySlug('b')->title, 'by slug');
	assertSameValue(null, $pages->findById(999), 'missing id');

	$news = new newsRepository($db, $t('NEWS_TABLE'), $t('ACCOUNT_TABLE'));
	$id = $news->insertEntry('s1', 'b', 'by', '', 7, true, '2026-01-01 00:00:00');
	$news->insertEntry('s2', 'b', 'by', '', null, false, '2026-01-02 00:00:00');
	assertSameValue(['s2', 's1'], array_map(fn($n) => $n->subject, $news->listEntries(true, 10, 0)), 'with drafts');
	assertSameValue(['s1'], array_map(fn($n) => $n->subject, $news->listEntries(false, 10, 0)), 'published');
	assertSameValue(['s1'], array_map(fn($n) => $n->subject, $news->listEntries(true, 1, 1)), 'paged');
	assertSameValue('mod', $news->findEntry($id)->authorName, 'author');
});

echo "\n";

if ($failed) {
	echo "\033[31m" . count($failed) . " failed\033[0m, {$passed} passed\n";
	exit(1);
}

echo "\033[32mAll {$passed} tests passed.\033[0m\n";
exit(0);
