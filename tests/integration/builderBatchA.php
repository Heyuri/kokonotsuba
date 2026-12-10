<?php

/**
 * Integration tests for the repositories converted to the query builder in batch A: search,
 * bans, appeals, login attempts, private messages, perceptual/file bans and capcodes.
 * Every converted public method runs at least once against MariaDB.
 *
 *   KOKO_TEST_DSN='mysql:host=127.0.0.1;dbname=koko_test;charset=utf8mb4' \
 *   KOKO_TEST_USER=claude KOKO_TEST_PASS=claude_local_dev php tests/integration/builderBatchA.php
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
require_once $root . '/module/fileBan/fileBanRepository.php';
require_once $root . '/module/perceptualBan/perceptualBanRepository.php';
require_once $root . '/module/privateMessage/messageRepository.php';

use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\migrations\migrationLedger;
use Kokonotsuba\migrations\migrationRunner;
use Kokonotsuba\migrations\schemaInspector;
use Kokonotsuba\ban\banAppealRepository;
use Kokonotsuba\ban\banAppealStatus;
use Kokonotsuba\ban\banRepository;
use Kokonotsuba\capcode_backend\capcodeRepository;
use Kokonotsuba\log_in\loginAttemptRepository;
use Kokonotsuba\Modules\fileBan\fileBanRepository;
use Kokonotsuba\Modules\perceptualBan\perceptualBanRepository;
use Kokonotsuba\Modules\privateMessage\messageRepository;
use Kokonotsuba\post\postSearchRepository;
use Kokonotsuba\post\postSearchTerms;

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
$db = $databaseConnection;
$past = date('Y-m-d H:i:s', time() - 86400);
$future = date('Y-m-d H:i:s', time() + 86400);

// fixture: staff account, two boards, one thread with posts and a file
$pdo->exec("INSERT INTO `{$t('ACCOUNT_TABLE')}` (id, username, role, password_hash) VALUES (7, 'mod', 30, 'h'), (8, 'admin', 40, 'h')");
$pdo->exec("INSERT INTO `{$t('BOARD_TABLE')}` (board_uid, board_identifier, board_title, storage_directory_name) VALUES (1, 'b1', 'B1', 'b1'), (2, 'b2', 'B2', 'b2')");
$pdo->exec("INSERT INTO `{$t('THREAD_TABLE')}` (thread_uid, post_op_number, post_op_post_uid, boardUID) VALUES ('tA', 1, 1, 1), ('tB', 10, 10, 2)");
$insertPost = $pdo->prepare(
	"INSERT INTO `{$t('POST_TABLE')}` (post_uid, no, boardUID, thread_uid, is_op, root, pwd, now, name, tripcode, secure_tripcode, email, sub, com, host, visitor_token_hash, tag)
	VALUES (?, ?, ?, ?, ?, ?, '', '', ?, ?, NULL, '', ?, ?, '', ?, ?)"
);
$insertPost->execute([1, 1, 1, 'tA', 1, '2026-01-01 00:00:00', 'Anonymous', null, 'zebra thread', 'zebra stripes', 'tok1', null]);
$insertPost->execute([2, 2, 1, 'tA', 0, '2026-01-02 00:00:00', 'Anonymous', '◆trip', '', 'a reply about lions', null, 'news']);
$insertPost->execute([3, 3, 1, 'tA', 0, '2026-01-03 00:00:00', 'Anonymous', null, '', 'zebra again', null, null]);
$insertPost->execute([4, 4, 1, 'tA', 0, '2026-01-04 00:00:00', 'Anonymous', null, '', 'deleted zebra', null, null]);
$insertPost->execute([10, 10, 2, 'tB', 1, '2026-01-05 00:00:00', 'Anonymous', null, '', 'zebra elsewhere', null, null]);
$pdo->exec("INSERT INTO `{$t('FILE_TABLE')}` (post_uid, file_name, stored_filename, file_ext, file_md5) VALUES (2, 'giraffe', 's2', 'png', 'm2')");
$pdo->exec("INSERT INTO `{$t('DELETED_POSTS_TABLE')}` (post_uid) VALUES (4)");

echo "\npost search\n";

$search = new postSearchRepository($db, $t('POST_TABLE'), $t('THREAD_TABLE'), $t('DELETED_POSTS_TABLE'), $t('FILE_TABLE'), $t('SOUDANE_TABLE'), $t('NOTE_TABLE'), $t('ACCOUNT_TABLE'));

// one field's terms, as postSearchService compiles them
$terms = static function (string $word): postSearchTerms {
	$terms = new postSearchTerms();
	$terms->addWord($word, false);

	return $terms;
};
$uids = static fn(array|false $rows): array => $rows === false ? [] : array_map(static fn($post): int => $post->getUid(), array_values($rows));

testCase('comment search skips deleted posts, newest first, scoped to boards', function () use ($search, $uids, $terms) {
	assertSameValue([3, 1], $uids($search->fetchPostsByFullText(['com' => $terms('zebra')], [1], false, 10, 0)), 'board 1');
	assertSameValue(2, $search->countPostsByFullText(['com' => $terms('zebra')], [1], false), 'count');
	assertSameValue([10, 3, 1], $uids($search->fetchPostsByFullText(['com' => $terms('zebra')], [], false, 10, 0)), 'all boards');
	assertSameValue([3], $uids($search->fetchPostsByFullText(['com' => $terms('zebra')], [1], false, 1, 0)), 'page size');
	assertSameValue([1], $uids($search->fetchPostsByFullText(['com' => $terms('zebra')], [1], true, 10, 0)), 'OPs only');
	assertSameValue(false, $search->fetchPostsByFullText(['com' => $terms('nothinghere')], [1], false, 10, 0), 'no hits');
});

testCase('equality, tripcode, file name and date filters', function () use ($search, $uids, $terms) {
	assertSameValue([2], $uids($search->fetchPostsByFullText(['no' => 2], [1], false, 10, 0)), 'post number');
	assertSameValue([2], $uids($search->fetchPostsByFullText(['tag' => 'news'], [1], false, 10, 0)), 'tag');
	assertSameValue([2], $uids($search->fetchPostsByFullText(['name_tripcode' => '◆trip'], [1], false, 10, 0)), 'tripcode');
	assertSameValue([2], $uids($search->fetchPostsByFullText(['file_name' => $terms('giraffe')], [1], false, 10, 0)), 'file name');
	assertSameValue(1, $search->countPostsByFullText(['file_name' => $terms('giraffe')], [1], false), 'file name count');
	assertSameValue([3], $uids($search->fetchPostsByFullText(['com' => $terms('zebra'), 'root_after' => '2026-01-02 00:00:00', 'root_before' => '2026-01-04 00:00:00'], [1], false, 10, 0)), 'date range');
});

testCase('general search unions post text and file names', function () use ($search, $uids, $terms) {
	assertSameValue([3, 1], $uids($search->fetchPostsByFullText(['general' => $terms('zebra')], [1], false, 10, 0)), 'text branch');
	assertSameValue([2], $uids($search->fetchPostsByFullText(['general' => $terms('giraffe')], [1], false, 10, 0)), 'file branch');
	assertSameValue(2, $search->countPostsByFullText(['general' => $terms('zebra')], [1], false), 'count');
	assertSameValue(1, $search->countPostsByFullText(['general' => $terms('zebra')], [1], true), 'OPs only count');
	assertSameValue(false, $search->fetchPostsByFullText(['general' => $terms('zebra')], [1], false, 10, 5), 'past the end');
});

testCase('thread matches page and exclude', function () use ($search, $pdo, $t, $terms) {
	$pdo->exec("UPDATE `{$t('THREAD_TABLE')}` SET last_bump_time = IF(thread_uid = 'tA', '2026-02-01', '2026-01-01')");
	assertSameValue(['tA', 'tB'], $search->fetchMatchingThreadUids(['com' => $terms('zebra')], [], 'last_bump_time', 10, 0), 'by bump');
	assertSameValue(['tA', 'tB'], $search->fetchMatchingThreadUids(['com' => $terms('zebra')], [], 'last_bump_time; DROP', 10, 0), 'bad order falls back');
	assertSameValue(['tB'], $search->fetchMatchingThreadUids(['com' => $terms('zebra')], [], 'last_bump_time', 1, 1), 'paged');
	assertSameValue(['tA'], $search->fetchMatchingThreadUids(['com' => $terms('zebra')], [], 'last_bump_time', 10, 0, 'tB'), 'excluded');
	assertSameValue(2, $search->countMatchingThreads(['com' => $terms('zebra')], []), 'count');
	assertSameValue(1, $search->countMatchingThreads(['com' => $terms('zebra')], [2]), 'board count');
});

testCase('thread search by file name, one row per thread with several files', function () use ($search, $pdo, $t, $terms) {
	$pdo->exec("INSERT INTO `{$t('FILE_TABLE')}` (post_uid, file_name, stored_filename, file_ext, file_md5) VALUES (10, 'okapi', 's10a', 'png', 'm10a'), (10, 'okapi', 's10b', 'png', 'm10b')");
	assertSameValue(['tB'], $search->fetchMatchingThreadUids(['file_name' => $terms('okapi')], [], 'last_bump_time', 10, 0), 'by file name');
	assertSameValue(1, $search->countMatchingThreads(['file_name' => $terms('okapi')], []), 'counted once');
	assertSameValue([], $search->fetchMatchingThreadUids(['file_name' => $terms('giraffe')], [], 'last_bump_time', 10, 0), 'reply files do not match threads');
	assertSameValue(1, $search->countPostsByFullText(['file_name' => $terms('okapi')], [], false), 'post count once');
});

echo "\nbans and appeals\n";

$bans = new banRepository($db, $t('BAN_TABLE'), $t('BAN_APPEAL_TABLE'), $t('ACCOUNT_TABLE'), $t('POST_TABLE'), $t('BOARD_TABLE'));
$appeals = new banAppealRepository($db, $t('BAN_APPEAL_TABLE'), $t('BAN_TABLE'), $t('ACCOUNT_TABLE'), $t('BOARD_TABLE'));
$ids = static fn(array $entries): array => array_map(static fn($entry): int => $entry->id, $entries);

$active = $bans->insertBan(['board_uid' => 1, 'ip_pattern' => '10.0.0.1', 'post_uid' => 1, 'reason' => 'spam', 'public_reason' => 'USER WAS BANNED', 'checkpoints' => 'post,report', 'filed_at' => '2026-01-01 10:00:00', 'expires_at' => $future, 'filed_by' => 7]);
$expired = $bans->insertBan(['board_uid' => 2, 'ip_pattern' => '10.0.0.2', 'reason' => 'old', 'filed_at' => '2026-01-02 10:00:00', 'expires_at' => $past, 'filed_by' => 8]);
$tokenBan = $bans->insertBan(['board_uid' => 1, 'ip_pattern' => '10.9.9.9', 'visitor_token_hash' => 'tokX', 'reason' => 'evasion', 'filed_at' => '2026-01-03 10:00:00', 'filed_by' => 7]);
$warning = $bans->insertBan(['board_uid' => 1, 'ip_pattern' => '10.0.0.1', 'reason' => 'warned', 'is_warning' => 1, 'filed_at' => '2026-01-04 10:00:00', 'expires_at' => $past]);
$mute = $bans->insertBan(['board_uid' => 1, 'ip_pattern' => '10.0.0.3', 'reason' => 'flood', 'is_mute' => 1, 'filed_at' => '2026-01-05 10:00:00', 'expires_at' => $past]);

testCase('token hash, single lookup and joined names', function () use ($bans, $active) {
	assertSameValue('tok1', $bans->findVisitorTokenHashForPost(1), 'token');
	assertSameValue(null, $bans->findVisitorTokenHashForPost(2), 'no token');
	assertSameValue(null, $bans->findVisitorTokenHashForPost(999), 'no post');
	$ban = $bans->findById($active);
	assertSameValue(['mod', 1, 'B1', 0], [$ban->filedByUsername, $ban->postNumber, $ban->boardTitle, $ban->appealCount], 'joins');
	assertSameValue(null, $bans->findById(999), 'missing');
});

testCase('enforceable and visible rows for a visitor', function () use ($bans, $ids, $active, $expired, $tokenBan, $warning) {
	assertSameValue([$active], $ids($bans->findEnforceableFor('10.0.0.1', [1, 0])), 'address; lapsed warning is not owed a notice');
	assertSameValue([$tokenBan], $ids($bans->findEnforceableFor('10.5.5.5', [1, 0], ['tokX'])), 'token');
	assertSameValue([], $ids($bans->findEnforceableFor('10.0.0.1', [2])), 'other board');
	assertSameValue([$expired], $ids($bans->findEnforceableFor('10.0.0.2', [2])), 'lapsed ban with notice owed');
	assertSameValue([], $ids($bans->findEnforceableFor('10.0.0.1', [])), 'no scopes');
	assertSameValue([$tokenBan, $active], $ids(array_values(array_filter($bans->findVisibleFor('10.0.0.1', ['tokX']), static fn($b): bool => !$b->isWarning))), 'visible');
});

testCase('expiry bookkeeping and seen markers', function () use ($bans, $expired, $active) {
	$bans->markExpirySeen($expired);
	assertSameValue([], array_map(static fn($b) => $b->id, $bans->findEnforceableFor('10.0.0.2', [2])), 'notice delivered');
	$bans->setExpiry($expired, time() + 3600);
	assertSameValue(null, $bans->findById($expired)->expirySeenAt, 'future expiry owes the notice again');
	$bans->setExpiry($expired, time() - 3600);
	$bans->markExpirySeen($expired);
	$seenAt = $bans->findById($expired)->expirySeenAt;
	$bans->setExpiry($expired, time() - 60);
	assertSameValue($seenAt, $bans->findById($expired)->expirySeenAt, 'past expiry keeps it');
	$bans->markSeen($active, true);
	$bans->markSeen($active, false);
	assertSameValue(true, $bans->findById($active)->seenWithCookies, 'first sighting kept');
});

testCase('filters narrow lists and counts alike', function () use ($bans, $ids, $active, $expired, $tokenBan, $warning, $mute) {
	$cases = [
		[['status' => 'active', 'kind' => 'ban'], [$tokenBan, $active]],
		[['status' => 'expired'], [$mute, $warning, $expired]],
		[['kind' => 'warning'], [$warning]],
		[['kind' => 'mute'], [$mute]],
		[['boards' => [2]], [$expired]],
		[['boardUid' => 2, 'boards' => [1]], [$mute, $warning, $tokenBan, $expired, $active]],
		[['ip' => '10.0.0.1'], [$warning, $active]],
		[['ip' => '10.0.0.1', 'searchAddresses' => false], [$mute, $warning, $tokenBan, $expired, $active]],
		[['token' => 'tokX'], [$tokenBan]],
		[['reason' => 'BANNED'], [$active]],
		[['staff' => 'adm'], [$expired]],
		[['postNumber' => 1], [$active]],
		[['checkpoints' => ['report', 'nothing']], [$active]],
		[['dateAfter' => '2026-01-02', 'dateBefore' => '2026-01-03'], [$tokenBan, $expired]],
		[['general' => 'mod'], [$tokenBan, $active]],
		[['search' => '10.0.0.3'], [$mute]],
		[['general' => '10.0.0.3', 'searchAddresses' => false], []],
		[['banId' => $tokenBan], [$tokenBan]],
	];
	foreach ($cases as [$filters, $expected]) {
		assertSameValue($expected, $ids($bans->listBans($filters, 50, 0)), 'list ' . json_encode($filters));
		assertSameValue(count($expected), $bans->countBans($filters), 'count ' . json_encode($filters));
	}
	assertSameValue([$warning], $ids($bans->listBans([], 1, 1)), 'paging');
});

testCase('appeals: file, decide, count, list, purge', function () use ($bans, $appeals, $ids, $active, $expired, $tokenBan) {
	$first = $appeals->insertAppeal($active, '10.0.0.1', 'please');
	$onLapsed = $appeals->insertAppeal($expired, '10.0.0.2', 'me too');
	assertSameValue($first, $appeals->findById($first)->id, 'findById');
	assertSameValue('spam', $appeals->findById($first)->banReason, 'ban joined');
	assertSameValue(null, $appeals->findById(999), 'missing');
	assertSameValue($first, $appeals->findPendingForBan($active)->id, 'pending');
	assertSameValue([$expired, $active], $ids($bans->listBans(['status' => 'appealed'], 50, 0)), 'appealed filter');
	assertSameValue(1, $bans->findById($active)->pendingAppealCount, 'pending tally');
	assertSameValue(1, $appeals->countPending(), 'pending on live bans only');
	assertSameValue(2, $appeals->countAppeals('pending'), 'count pending');
	assertSameValue(1, $appeals->decideAppeals([$first, 999], banAppealStatus::DENIED, 7, 'no'), 'decided');
	assertSameValue(0, $appeals->decideAppeals([$first], banAppealStatus::APPROVED, 7, 'again'), 'already handled');
	assertSameValue(0, $appeals->decideAppeals([], banAppealStatus::APPROVED, 7, ''), 'empty');
	assertSameValue('mod', $appeals->findById($first)->actionedByUsername, 'actioned by');
	assertSameValue(true, is_int($appeals->getLastDeniedAt($active)), 'denied at');
	assertSameValue(null, $appeals->getLastDeniedAt($tokenBan), 'never denied');
	assertSameValue(null, $appeals->findPendingForBan($active), 'none pending');
	assertSameValue([$first], $ids($appeals->findForBan($active)), 'history');
	assertSameValue([$first], $ids($appeals->listAppeals('actioned', 10, 0)), 'actioned');
	assertSameValue([$onLapsed], $ids($appeals->listAppeals('pending', 10, 0)), 'pending list');
	assertSameValue(2, count($appeals->listAppeals('all', 10, 0)), 'all');
	assertSameValue(1, $appeals->countAppeals('actioned'), 'count actioned');
	assertSameValue(2, $appeals->countAppeals('all'), 'count all');
	assertSameValue(1, $appeals->deletePendingForLapsedBans(), 'purged');
	assertSameValue(null, $appeals->findById($onLapsed), 'gone');
});

testCase('public reasons, revocation, mute cleanup', function () use ($bans, $ids, $active, $tokenBan, $mute) {
	assertSameValue([1 => 'USER WAS BANNED'], $bans->findPublicReasonsForPosts([1, 2]), 'reasons');
	assertSameValue([], $bans->findPublicReasonsForPosts([]), 'none asked');
	$revoked = $ids($bans->revokeBans([$active, $tokenBan], 8));
	sort($revoked);
	assertSameValue([$active, $tokenBan], $revoked, 'revoked');
	assertSameValue([], $bans->revokeBans([$active], 8), 'already revoked');
	assertSameValue('admin', $bans->findById($active)->revokedByUsername, 'revoker');
	assertSameValue(1, $bans->deleteExpiredMutes(), 'mute removed');
	assertSameValue(null, $bans->findById($mute), 'mute gone');
});

echo "\nlogin attempts\n";

testCase('warning summary is marked once', function () use ($db, $t) {
	$attempts = new loginAttemptRepository($db, $t('LOGIN_ATTEMPT_TABLE'));
	$attempts->recordFailure('Mod', 7, '10.0.0.1', 'ua');
	$attempts->recordFailure('mod', 7, '10.0.0.2', '');
	$warning = $attempts->pendingWarningForAccount(7);
	assertSameValue([2, 2], [$warning['count'], $warning['addresses']], 'pending');
	$attempts->markNotifiedForAccount(7);
	assertSameValue(0, $attempts->pendingWarningForAccount(7)['count'], 'marked');
	assertSameValue(2, $attempts->failureStatsForUsername('MOD', 60)['count'], 'stats');
	assertSameValue(true, $attempts->failureStatsForIp('10.0.0.1', 60)['secondsSinceLast'] !== null, 'since last');
	$attempts->pruneOlderThan(1);
	assertSameValue(1, $attempts->failureStatsForIp('10.0.0.2', 60)['count'], 'recent rows kept');
});

echo "\nprivate messages\n";

testCase('conversations, inbox, read flags and scoped delete', function () use ($db, $t, $pdo) {
	$messages = new messageRepository($db, $t('PRIVATE_MESSAGE_TABLE'));
	$messages->sendMessage('!A', '!B', 'a', 's1', 'hi b', '10.0.0.1');
	$messages->sendMessage('!B', '!A', 'b', 's2', 'hi a', '10.0.0.2');
	$messages->sendMessage('!A', '!!C', 'a', 's3', 'hi c', '10.0.0.1');
	$messages->sendMessage('!!C', '!B', 'c', 's4', 'c to b', '10.0.0.3');
	$pdo->exec("UPDATE `{$t('PRIVATE_MESSAGE_TABLE')}` SET date_sent = DATE_ADD('2026-01-01 00:00:00', INTERVAL id HOUR)");

	assertSameValue(['hi b', 'hi a'], array_column($messages->getMessagesForTripCode('◆A', '◆B', 0, 10), 'message_body'), 'conversation');
	assertSameValue(['hi a'], array_column($messages->getMessagesForTripCode('◆A', '◆B', 1, 10), 'message_body'), 'offset');
	$latest = $messages->getLatestUniqueMessages('◆A');
	assertSameValue(['★C', '◆B'], array_column($latest, 'contact_tripcode'), 'one row per contact, newest first');
	assertSameValue(['id', 'sender_tripcode', 'sender_name', 'recipient_tripcode', 'message_body', 'message_subject', 'date_sent', 'is_read', 'contact_tripcode'], array_keys($latest[0]), 'row shape');
	assertSameValue('hi a', $latest[1]['message_body'], 'latest in conversation');
	$messages->markMessagesAsRead('◆A', '◆B');
	assertSameValue(0, $messages->getUnreadMessageCount('◆A'), 'read');
	assertSameValue(2, $messages->getUnreadMessageCount('◆B'), 'other side untouched');
	assertSameValue(['hi c', 'hi a', 'hi b'], array_column($messages->getAllMessagesForUser('◆A', 0, 10), 'message_body'), 'inbox');
	assertSameValue(['c to b', 'hi c'], array_column($messages->getAllMessages(0, 2), 'message_body'), 'all');
	$allIds = array_map('intval', array_column($messages->getAllMessages(0, 10), 'id'));
	assertSameValue(0, $messages->getUnreadMessageCount('◆b'), 'case-different trip sees nothing');
	assertSameValue(2, $messages->countSentByTripSince('◆A', '2000-01-01 00:00:00'), 'sent by trip');
	assertSameValue(2, $messages->countSentByIpSince(['10.0.0.1'], '2000-01-01 00:00:00'), 'sent by address');
	assertSameValue(0, $messages->countSentByTripSince('◆A', '2030-01-01 00:00:00'), 'window excludes old');
	$messages->deleteMessagesForUser($allIds, '◆A');
	assertSameValue([], array_column($messages->getAllMessagesForUser('◆A', 0, 10), 'message_body'), 'own side hidden');
	assertSameValue(['c to b', 'hi a', 'hi b'], array_column($messages->getAllMessagesForUser('◆B', 0, 10), 'message_body'), 'other side keeps its copies');
	assertSameValue(4, count($messages->getAllMessages(0, 10)), 'rows stay while one side keeps them');
	$messages->deleteMessagesForUser($allIds, '◆B');
	assertSameValue(['c to b', 'hi c'], array_column($messages->getAllMessages(0, 10), 'message_body'), 'rows go once both sides deleted');
	$messages->deleteMessagesForUser([], '◆A');
});

echo "\nperceptual, file bans and capcodes\n";

testCase('perceptual ban nearest match and entries', function () use ($db, $t) {
	$phash = new perceptualBanRepository($db, $t('PERCEPTUAL_BAN_TABLE'), $t('ACCOUNT_TABLE'));
	$phash->insertBan(15, '000000000000000f', 7);
	$phash->insertBan(0, '0000000000000000', 8);
	$match = $phash->findMatchingBans(14, 1);
	assertSameValue([15, 1], [(int)$match[0]['phash'], (int)$match[0]['distance']], 'within one bit');
	assertSameValue(1, count($match), 'limited to one');
	assertSameValue(0, (int)$phash->findMatchingBans(1, 4)[0]['phash'], 'closest wins');
	assertSameValue([], $phash->findMatchingBans(7, 0), 'outside threshold');
	assertSameValue(['admin', 'mod'], array_column($phash->getEntries(10, 0), 'added_by_username'), 'entries newest first');
	$firstId = (int)$phash->getEntries(1, 1)[0]['id'];
	assertSameValue([$firstId], array_map('intval', array_column($phash->getEntries(10, 0, $firstId), 'id')), 'one entry');
});

testCase('file ban entries page and filter', function () use ($db, $t) {
	$fileBans = new fileBanRepository($db, $t('FILE_BAN_TABLE'), $t('ACCOUNT_TABLE'));
	$fileBans->insertBan('aa', 7);
	$fileBans->insertBan('bb', 8);
	$fileBans->insertBan('cc', 7);
	assertSameValue(['cc', 'bb'], array_column($fileBans->getEntries(2, 0), 'file_md5'), 'page');
	assertSameValue(['bb'], array_column($fileBans->getEntries(1, 1), 'file_md5'), 'offset');
	$row = $fileBans->getEntries(10, 0)[2];
	assertSameValue(['aa', 'mod'], [$row['file_md5'], $row['added_by_username']], 'joined');
	assertSameValue(['aa'], array_column($fileBans->getEntries(10, 0, (int)$row['id']), 'file_md5'), 'one entry');
});

testCase('capcodes with the adder name', function () use ($db, $t) {
	$capcodes = new capcodeRepository($db, $t('CAPCODE_TABLE'), $t('ACCOUNT_TABLE'));
	$first = $capcodes->create('◆one', 0, 7, '#ff0000', 'Mod');
	$second = $capcodes->create('★two', 1, 8, '#00ff00', 'Admin');
	$capcodes->update($second, ['is_enabled' => 0]);
	assertSameValue('mod', $capcodes->getById($first)['added_by_username'], 'by id');
	assertSameValue(null, $capcodes->getById(999), 'missing');
	assertSameValue([$first, $second], array_map('intval', array_column($capcodes->getAll(), 'id')), 'all');
	assertSameValue([$first], array_map('intval', array_column($capcodes->getAllEnabled(), 'id')), 'enabled');
});

echo "\n";

if ($failed) {
	echo "\033[31m" . count($failed) . " failed\033[0m, {$passed} passed\n";
	exit(1);
}

echo "\033[32mAll {$passed} tests passed.\033[0m\n";
exit(0);
