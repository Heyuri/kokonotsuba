<?php

/**
 * Integration tests for the batch B repositories converted to the query builder:
 * report, threadMod, hostNotes, antiFlood, antiSpam (rules and hits), proxyCheck, countryFlags, displayIp, anonIp.
 *
 *   KOKO_TEST_DSN='mysql:host=127.0.0.1;dbname=koko_test;charset=utf8mb4' \
 *   KOKO_TEST_USER=claude KOKO_TEST_PASS=claude_local_dev php tests/integration/builderBatchB.php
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
use Kokonotsuba\ip\ipAnonymizer;
use Kokonotsuba\Modules\antiFlood\floodPoster;
use Kokonotsuba\Modules\antiFlood\floodRepository;
use Kokonotsuba\Modules\antiFlood\submissionRepository;
use Kokonotsuba\Modules\antiSpam\antiSpamRepository;
use Kokonotsuba\Modules\antiSpam\spamHitRepository;
use Kokonotsuba\Modules\anonIp\anonIpRunRepository;
use Kokonotsuba\Modules\countryFlags\countryFlagRepository;
use Kokonotsuba\Modules\displayIp\displayIpRepository;
use Kokonotsuba\Modules\hostNotes\hostNoteRepository;
use Kokonotsuba\Modules\proxyCheck\proxyCheckRepository;
use Kokonotsuba\Modules\proxyCheck\proxyConnectionType;
use Kokonotsuba\Modules\report\reportRepository;
use Kokonotsuba\Modules\report\reportStatus;
use Kokonotsuba\Modules\threadMod\threadModRepository;
use Kokonotsuba\Modules\threadMod\threadRole;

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

foreach (['report/reportStatus', 'report/reportRepository', 'threadMod/threadRole', 'threadMod/threadModService', 'threadMod/threadModRepository',
	'hostNotes/hostNoteRepository', 'antiFlood/floodRepository', 'antiFlood/floodPoster', 'antiFlood/submissionRepository', 'antiSpam/antiSpamRepository', 'antiSpam/spamHitRepository',
	'proxyCheck/proxyConnectionType', 'proxyCheck/proxyCheckRepository', 'countryFlags/countryFlagRepository',
	'displayIp/displayIpRepository', 'anonIp/anonIpRunRepository'] as $moduleFile) {
	require_once $root . "/module/{$moduleFile}.php";
}


$t = static fn(string $key): string => $tableNames[$key];
$db = $databaseConnection;

// a salted anonymizer, so every IP lookup has two stored forms
$anonymizer = new ipAnonymizer('0123456789abcdef');
(new ReflectionProperty(ipAnonymizer::class, 'instance'))->setValue(null, $anonymizer);
$hashed = $anonymizer->storedForms('198.51.100.7')[1];

// fixtures: two boards, one thread, four posts (one with a file), two accounts
$now = gmdate('Y-m-d H:i:s');
$pdo->exec("INSERT INTO `{$t('BOARD_TABLE')}` (board_uid, board_identifier, board_title, storage_directory_name) VALUES (1, 'test', 'Test', 'test'), (2, 'other', 'Other', 'other')");
$pdo->exec("INSERT INTO `{$t('THREAD_TABLE')}` (thread_uid, post_op_number, post_op_post_uid, boardUID) VALUES ('th1', 1, 1, 1)");
$insert = $pdo->prepare("INSERT INTO `{$t('POST_TABLE')}`
	(post_uid, no, boardUID, thread_uid, is_op, root, pwd, now, name, email, sub, com, host, visitor_token_hash, status, capcode)
	VALUES (?, ?, 1, 'th1', ?, ?, '', '', 'Anonymous', '', '', 'c', ?, ?, ?, '')");
$insert->execute([1, 1, 1, $now, '198.51.100.7', 'tok1', '']);
$insert->execute([2, 2, 0, $now, $hashed, '', '_opdel:1_']);
$insert->execute([3, 3, 0, '2001-01-01 00:00:00', '203.0.113.9', null, '']);
$insert->execute([4, 4, 0, $now, '203.0.113.9', 'tok4', '_opdel:1_']);
$pdo->exec("INSERT INTO `{$t('FILE_TABLE')}` (post_uid, file_name, stored_filename, file_ext, file_md5) VALUES (1, 'a', 'a', '.png', 'm')");
$pdo->exec("INSERT INTO `{$t('ACCOUNT_TABLE')}` (id, username, password_hash) VALUES (1, 'staffA', 'h'), (2, 'staffB', 'h')");

echo "\nbuilder batch B\n";

testCase('report: insert, lookups by IP form, paging and counts', function () use ($db, $t, $hashed) {
	$repo = new reportRepository($db, $t('REPORT_TABLE'), $t('REPORT_READ_TABLE'), $t('ACCOUNT_TABLE'), $t('POST_TABLE'), $t('BOARD_TABLE'));
	$r1 = $repo->insertReport(1, 1, '198.51.100.7', 'spam');
	$r2 = $repo->insertReport(2, 1, $hashed, null);
	$r3 = $repo->insertReport(3, 2, '203.0.113.9', 'x');

	assertSameValue(true, is_int($r1) && $r2 === $r1 + 1, 'insert ids');
	assertSameValue(true, $repo->hasPendingReportFromIp(2, '198.51.100.7'), 'hash form matches');
	assertSameValue(false, $repo->hasPendingReportFromIp(3, '198.51.100.7'), 'other post');

	$row = $repo->getReportById($r1);
	assertSameValue(['spam', null, 1, '198.51.100.7', 'Test'], [$row['reporter_reason'], $row['actioned_by_username'], $row['post_number'], $row['post_ip'], $row['board_title']], 'enriched row');
	assertSameValue(null, $repo->getReportById(999), 'missing report');

	assertSameValue([$r3, $r2, $r1], array_map(fn($r) => (int)$r['report_id'], $repo->getReportsPaged(10, 0)), 'paged order');
	assertSameValue([$r2], array_map(fn($r) => (int)$r['report_id'], $repo->getReportsPaged(1, 1)), 'page two');
	assertSameValue(2, $repo->countReports(reportStatus::PENDING->value, 1), 'count filtered');
	assertSameValue(3, $repo->countReports(), 'count all');
	assertSameValue(1, count($repo->getReportsForPost(1)), 'for post');
	assertSameValue([$r1], $repo->getPendingReportIdsForPost(1), 'pending for post');
	assertSameValue([$r1, $r2], $repo->getPendingReportIdsForIp('198.51.100.7'), 'pending for ip');
	assertSameValue(2, count($repo->getReportsByIp('198.51.100.7', 10, 0)), 'by ip');
	assertSameValue(2, $repo->countReportsByIp('198.51.100.7'), 'count by ip');

	$repo->actionReports([$r1], reportStatus::APPROVED->value, 1, 'pub', null);
	$row = $repo->getReportById($r1);
	assertSameValue([1, 'staffA', 'pub'], [(int)$row['status'], $row['actioned_by_username'], $row['public_reason']], 'actioned');
	assertSameValue(true, $row['actioned_at'] !== null, 'actioned_at stamped');

	assertSameValue(['report_count' => 2, 'pending_count' => 1, 'approved_count' => 1, 'dismissed_count' => 0], $repo->getIpReportStats('198.51.100.7'), 'ip stats');
	assertSameValue(['report_count' => 0, 'pending_count' => 0, 'approved_count' => 0, 'dismissed_count' => 0], $repo->getPostReportStats(77), 'empty stats');

	$posts = $repo->getReportedPostsPaged(10, 0);
	assertSameValue(['post_uid', 'board_uid', 'board_title', 'post_number', 'report_count', 'pending_count', 'approved_count', 'dismissed_count', 'last_reported'], array_keys($posts[0]), 'reported posts shape');
	assertSameValue(3, count($posts), 'reported posts');
	assertSameValue(3, $repo->countReportedPosts(), 'distinct posts');
});

testCase('report: read receipts', function () use ($db, $t) {
	$repo = new reportRepository($db, $t('REPORT_TABLE'), $t('REPORT_READ_TABLE'), $t('ACCOUNT_TABLE'), $t('POST_TABLE'), $t('BOARD_TABLE'));
	assertSameValue(2, $repo->countUnreadForAccount(1), 'two pending unread');

	$unread = $repo->getUnreadForAccountSince(1, '2000-01-01 00:00:00', 1);
	assertSameValue(['report_id', 'post_uid', 'board_uid', 'reporter_reason', 'date_reported', 'post_number', 'board_title'], array_keys($unread[0]), 'unread shape');

	$repo->markReportsRead([(int)$unread[0]['report_id']], 1);
	$repo->markReportsRead([(int)$unread[0]['report_id']], 1);
	assertSameValue(1, $repo->countUnreadForAccount(1), 'one left');
	assertSameValue(2, $repo->countUnreadForAccount(2), 'other account untouched');

	$repo->markAllPendingRead(1);
	assertSameValue(0, $repo->countUnreadForAccount(1), 'all read');
	assertSameValue([], $repo->getUnreadForAccountSince(1, '2000-01-01 00:00:00', 5), 'nothing unread');
});

testCase('threadMod: grants, regrant, revoke, owner demotion, token stamp, opdel', function () use ($db, $t) {
	$repo = new threadModRepository($db, $t('THREAD_MOD_TABLE'), $t('POST_TABLE'), $t('DELETED_POSTS_TABLE'));
	$repo->grant('th1', 'hashA', threadRole::OWNER, 1, '');
	$repo->grant('th1', 'hashB', threadRole::MOD, 2, 'hashA');

	assertSameValue(threadRole::OWNER->value, (int)$repo->findActiveOwner('th1')['role'], 'owner');
	assertSameValue(null, $repo->findActive('th1', ''), 'empty token');
	assertSameValue(null, $repo->findActive('th1', 'hashA')['granted_by_hash'], 'empty by-hash stored as null');

	assertSameValue(1, $repo->revoke('th1', 'hashB', 'hashA', null), 'revoke closes one');
	assertSameValue(0, $repo->revoke('th1', 'hashB', 'hashA', null), 'nothing left');
	assertSameValue(null, $repo->findActive('th1', 'hashB'), 'revoked');

	$repo->grant('th1', 'hashB', threadRole::MOD, 4, 'hashA');
	$row = $repo->findActive('th1', 'hashB');
	assertSameValue([4, null, null], [(int)$row['granted_from_post_uid'], $row['revoked_at'], $row['revoked_by_hash']], 'regrant reopened');

	$active = $repo->listActive('th1');
	assertSameValue(['hashA', 'hashB'], array_column($active, 'visitor_token_hash'), 'owner first');
	assertSameValue(4, (int)$active[1]['granted_from_no'], 'granted from no');

	assertSameValue(['th1' => threadRole::MOD], $repo->activeRolesForToken('hashB', ['th1', 'nope']), 'roles');
	assertSameValue(['th1' => true], $repo->threadsWithOwnerRow(['th1', 'nope']), 'owner rows');

	$repo->demoteOwner('th1');
	assertSameValue(null, $repo->findActiveOwner('th1'), 'demoted');

	assertSameValue(true, $repo->stampTokenIfMissing(3, 'tok3'), 'stamped a NULL token');
	assertSameValue(false, $repo->stampTokenIfMissing(3, 'other'), 'already stamped');
	assertSameValue(true, $repo->stampTokenIfMissing(2, 'tok2'), 'stamped an empty token');

	assertSameValue(2, $repo->countOpDeletions('th1'), 'opdel count');
	assertSameValue([2, 4], $repo->opDeletedPostUids('th1'), 'opdel uids');

	assertSameValue(2, $repo->revokeAll('th1', 1), 'revoke all');
});

testCase('hostNotes: notes by pattern, token, wildcard and owner', function () use ($db, $t, $hashed) {
	$repo = new hostNoteRepository($db, $t('HOST_NOTE_TABLE'), $t('ACCOUNT_TABLE'));
	$repo->insertNote('198.51.100.7', 'raw', 1);
	$repo->insertNote($hashed, 'hashed', 2);
	$repo->insertNote('10.0.*', 'wild', 1);
	$repo->insertTokenNote('tokX', 'token', 1);
	$id = (int)$repo->getLastInsertId();

	assertSameValue(['raw', 'hashed'], array_column($repo->getNotesForPattern('198.51.100.7'), 'note_text'), 'both forms');
	assertSameValue(['raw', 'hashed'], array_column($repo->getNotesForPatterns(['198.51.100.7', '198.51.100.7']), 'note_text'), 'patterns');
	assertSameValue([], $repo->getNotesForPatterns([]), 'no patterns');
	assertSameValue(['raw', 'hashed', 'wild'], array_column($repo->getNotesForPatternsWithWildcards(['198.51.100.7']), 'note_text'), 'with wildcards');
	assertSameValue(['wild'], array_column($repo->getNotesForPatternsWithWildcards([]), 'note_text'), 'wildcards only');
	assertSameValue(['wild'], array_column($repo->getWildcardNotes(), 'note_text'), 'wildcard notes');
	assertSameValue(['token'], array_column($repo->getNotesForVisitorToken('tokX'), 'note_text'), 'token notes');
	assertSameValue('staffA', $repo->getNoteById($id)['note_added_by_username'], 'by id');
	assertSameValue(false, $repo->getNoteById(999), 'missing');
	assertSameValue(true, $repo->noteOwnedByAccount(1, $id), 'owner');
	assertSameValue(false, $repo->noteOwnedByAccount(2, $id), 'not owner');
});

testCase('antiFlood: rates and named locks', function () use ($db, $t, $anonymizer, $pdo, $insert, $now) {
	$repo = new floodRepository($db, $t('POST_TABLE'), $t('FILE_TABLE'));
	$poster = new floodPoster($anonymizer->storedForms('198.51.100.7'), null, '');
	$other = new floodPoster(['203.0.113.9'], null, '');
	$since = '2020-01-01 00:00:00';

	assertSameValue(true, $repo->postedSince(1, $poster, $since), 'posted');
	assertSameValue(true, $repo->postedSince(1, $poster, $since, true, true), 'op with file');
	assertSameValue(false, $repo->postedSince(1, $other, $since, true), 'no file');
	assertSameValue(false, $repo->postedSince(2, $poster, $since), 'other board');
	assertSameValue(2, $repo->countPostsFrom(1, $poster, $since), 'both forms counted');
	assertSameValue(1, $repo->countPostsFrom(1, $other, $since), 'window');
	assertSameValue(3, $repo->countBoardPosts(1, $since), 'board posts');

	// the same browser from a fresh address is the same poster; a cookieless one is nobody
	assertSameValue(1, $repo->countPostsFrom(1, new floodPoster(['192.0.2.1'], null, 'tok1'), $since), 'token from another address');
	assertSameValue(0, $repo->countPostsFrom(1, new floodPoster(['192.0.2.1'], null, ''), $since), 'no token, no match');

	// IPv6 rows on board 2: two addresses of one /64, one of another
	$pdo->exec("INSERT INTO `{$t('THREAD_TABLE')}` (thread_uid, post_op_number, post_op_post_uid, boardUID) VALUES ('th6', 10, 10, 2)");
	$insert6 = $pdo->prepare("INSERT INTO `{$t('POST_TABLE')}`
		(post_uid, no, boardUID, thread_uid, is_op, root, pwd, now, name, email, sub, com, host, visitor_token_hash, status, capcode)
		VALUES (?, ?, 2, 'th6', 0, ?, '', '', 'Anonymous', '', '', 'c', ?, NULL, '', '')");
	$insert6->execute([10, 10, $now, '2001:db8:1:2::1']);
	$insert6->execute([11, 11, $now, '2001:0db8:0001:0002:ffff::9']);
	$insert6->execute([12, 12, $now, '2001:db8:1:3::1']);

	$rotated = floodPoster::from('2001:db8:1:2:abcd::77', '');
	assertSameValue('20010DB800010002', $rotated->ipv6Prefix64Hex, '/64 key');
	assertSameValue(2, $repo->countPostsFrom(2, $rotated, $since), 'whole /64 counted');
	assertSameValue(true, $repo->postedSince(2, $rotated, $since), 'rotation still posted');
	assertSameValue(1, $repo->countPostsFrom(2, floodPoster::from('2001:db8:1:3::5', ''), $since), 'next /64 apart');
	assertSameValue(0, $repo->countPostsFrom(1, $rotated, $since), 'hashed and IPv4 rows never match a /64');

	assertSameValue(true, $repo->tryLock('batchB'), 'lock');
	$repo->releaseLock('batchB');
	assertSameValue(true, $repo->tryLock('batchB'), 'relock');
	$repo->releaseLock('batchB');
});

testCase('antiFlood: submission row read under FOR UPDATE', function () use ($db, $t) {
	$repo = new submissionRepository($db, $t('LAST_THREAD_SUBMISSIONS_TABLE'));
	assertSameValue(null, $repo->getLastSubmissionTimeForBoard(1), 'none yet');
	$repo->recordSubmission(1);
	assertSameValue(1, preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{3}$/', (string)$repo->getLastSubmissionTimeForBoard(1)), 'timestamp');
});

testCase('antiSpam: applicable rules, paging, lookup', function () use ($db, $t) {
	$repo = new antiSpamRepository($db, $t('SPAM_STRING_TABLE'), $t('ACCOUNT_TABLE'));
	$repo->insertRow('a', applySubject: 1, applyComment: 0, applyName: 0, applyEmail: 0, createdBy: 1);
	$repo->insertRow('b', applySubject: 0, applyComment: 0, applyName: 0, applyEmail: 0, applyFilename: 1);
	$repo->insertRow('c', applySubject: 0, applyComment: 1, applyName: 0, applyEmail: 0, applyOpOnly: 1);

	$patterns = static fn(array $rows): array => array_column($rows, 'pattern');
	assertSameValue(['a'], $patterns($repo->getActiveSpamStringRules('s', 'c', null, null)), 'reply skips op-only');
	assertSameValue(['a', 'c'], $patterns($repo->getActiveSpamStringRules('s', 'c', null, null, false, true)), 'op sees op-only');
	assertSameValue(['b'], $patterns($repo->getActiveSpamStringRules(null, null, 'n', null, true)), 'filenames');
	assertSameValue([], $repo->getActiveSpamStringRules(null, null, null, null), 'no fields');

	$entries = $repo->getEntries(2, 0);
	assertSameValue(['c', 'b'], $patterns($entries), 'newest first');
	$first = $repo->getEntries(1, 2)[0];
	assertSameValue('staffA', $repo->getEntryById((int)$first['id'])['created_by_username'], 'creator name');
	assertSameValue(false, $repo->getEntryById(999), 'missing');
});

testCase('antiSpam: hits store, page, filter by rule, prune, outlive their rule', function () use ($db, $t, $pdo) {
	$repo = new spamHitRepository($db, $t('SPAM_HIT_TABLE'));
	$ruleId = (int)$pdo->query("SELECT id FROM `{$t('SPAM_STRING_TABLE')}` ORDER BY id LIMIT 1")->fetchColumn();
	$hit = static fn(?int $rule, string $at): array => [
		'rule_id' => $rule, 'rule_pattern' => 'cheap', 'match_type' => 'contains', 'rule_action' => 'reject',
		'board_uid' => 1, 'hit_field' => 'comment', 'match_start' => 4, 'match_length' => 5,
		'name' => '', 'email' => '', 'subject' => '', 'comment' => 'buy cheap pills', 'filenames' => '',
		'ip_address' => '198.51.100.7', 'hit_at' => $at,
	];

	$old = $repo->insertHit($hit($ruleId, '2026-01-01 00:00:00'));
	$new = $repo->insertHit($hit($ruleId, '2026-06-01 00:00:00'));
	$other = $repo->insertHit($hit(null, '2026-06-02 00:00:00'));

	assertSameValue(true, $new > $old && $other > $new, 'insert returns increasing ids');
	assertSameValue([$other, $new, $old], array_map('intval', array_column($repo->getHits(10, 0), 'id')), 'newest first');
	assertSameValue(2, $repo->countHits($ruleId), 'count by rule');
	assertSameValue([$new], array_map('intval', array_column($repo->getHits(1, 0, $ruleId), 'id')), 'page of one rule');
	assertSameValue('buy cheap pills', $repo->getHit($old)['comment'], 'lookup');

	$repo->deleteHitsBefore('2026-03-01 00:00:00');
	assertSameValue(false, $repo->getHit($old), 'pruned');
	assertSameValue(2, $repo->countHits(), 'newer kept');

	(new antiSpamRepository($db, $t('SPAM_STRING_TABLE'), $t('ACCOUNT_TABLE')))->deleteEntries([$ruleId]);
	assertSameValue(null, $repo->getHit($new)['rule_id'], 'rule deleted, hit kept');
});

testCase('insert-ignore modules keep the first row', function () use ($db, $t, $pdo) {
	(new proxyCheckRepository($db, $t('PROXY_CHECK_TABLE')))->insertVerdict(1, proxyConnectionType::VPN, '2026-01-01 00:00:00');
	(new proxyCheckRepository($db, $t('PROXY_CHECK_TABLE')))->insertVerdict(1, proxyConnectionType::BARE, '2026-01-01 00:00:00');
	(new countryFlagRepository($db, $t('COUNTRY_FLAG_TABLE')))->insertFlag(1, 'JP');
	(new countryFlagRepository($db, $t('COUNTRY_FLAG_TABLE')))->insertFlag(1, 'US');
	(new displayIpRepository($db, $t('DISPLAY_IP_TABLE')))->insertIpPart(1, '198.51');
	(new displayIpRepository($db, $t('DISPLAY_IP_TABLE')))->insertIpPart(1, '10.0');

	assertSameValue([1 => proxyConnectionType::VPN], (new proxyCheckRepository($db, $t('PROXY_CHECK_TABLE')))->getVerdicts([1]), 'verdict');
	assertSameValue('JP', $pdo->query("SELECT country FROM `{$t('COUNTRY_FLAG_TABLE')}` WHERE post_uid = 1")->fetchColumn(), 'flag');
	assertSameValue('198.51', $pdo->query("SELECT ip_part FROM `{$t('DISPLAY_IP_TABLE')}` WHERE post_uid = 1")->fetchColumn(), 'ip part');
});

testCase('anonIp: last run is the newest dispatch', function () use ($db, $t) {
	$repo = new anonIpRunRepository($db, $t('ANON_IP_RUN_TABLE'));
	assertSameValue(null, $repo->getLastRun(), 'no runs');
	$first = $repo->recordManualRun(30);
	$second = $repo->recordManualRun(60);
	assertSameValue($second, (int)$repo->getLastRun()['id'], 'id breaks the tie');
});

echo "\n";

if ($failed) {
	echo "\033[31m" . count($failed) . " failed\033[0m, {$passed} passed\n";
	exit(1);
}

echo "\033[32mAll {$passed} tests passed.\033[0m\n";
exit(0);
