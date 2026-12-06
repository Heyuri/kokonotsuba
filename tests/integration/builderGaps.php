<?php

/**
 * Integration tests for the last builder gaps: INSERT ... SELECT, literal integer arguments,
 * LEFT / SHA2, the anonIp repositories, the antiFlood submission upsert and every repository
 * count() caller that used to pass a raw WHERE.
 *
 *   KOKO_TEST_DSN='mysql:host=127.0.0.1;dbname=koko_test;charset=utf8mb4' \
 *   KOKO_TEST_USER=claude KOKO_TEST_PASS=claude_local_dev php tests/integration/builderGaps.php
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
use Kokonotsuba\database\query\arraySchemaProvider;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;
use Kokonotsuba\front_pages\frontPageRepository;
use Kokonotsuba\Modules\anonIp\anonIpRepository;
use Kokonotsuba\Modules\anonIp\anonIpRunRepository;
use Kokonotsuba\Modules\anonIp\anonIpTargets;
use Kokonotsuba\Modules\antiFlood\submissionRepository;
use Kokonotsuba\Modules\banner\bannerRepository;
use Kokonotsuba\Modules\fileBan\fileBanRepository;
use Kokonotsuba\Modules\perceptualBan\perceptualBanRepository;
use Kokonotsuba\Modules\privateMessage\messageRepository;
use Kokonotsuba\Modules\soudane\soudaneRepository;
use Kokonotsuba\news\newsRepository;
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


foreach (['anonIp/anonIpTarget', 'anonIp/anonIpTargets', 'anonIp/anonIpRepository', 'anonIp/anonIpRunRepository',
	'antiFlood/submissionRepository', 'banner/bannerRepository', 'fileBan/fileBanRepository',
	'perceptualBan/perceptualBanRepository', 'privateMessage/messageRepository', 'soudane/soudaneRepository'] as $moduleFile) {
	require_once $root . "/module/{$moduleFile}.php";
}

$t = static fn(string $key): string => $tableNames[$key];
$db = $databaseConnection;
$salt = '0123456789abcdef';
$anonymizer = new ipAnonymizer($salt);

// a repository exposing its builders, for exercising the new builder API for real
$probe = new class($db, $t('NEWS_TABLE')) extends Kokonotsuba\database\baseRepository {
	public function on(?string $table = null): queryBuilder {
		return $this->from($table);
	}

	public function bare(): queryBuilder {
		return $this->selectWithoutTable();
	}
};

// fixtures: one board, one thread, three posts (one old)
$now = date('Y-m-d H:i:s');
$old = '2001-01-01 00:00:00';
$pdo->exec("INSERT INTO `{$t('BOARD_TABLE')}` (board_uid, board_identifier, board_title, storage_directory_name) VALUES (1, 'test', 'Test', 'test')");
$pdo->exec("INSERT INTO `{$t('THREAD_TABLE')}` (thread_uid, post_op_number, post_op_post_uid, boardUID) VALUES ('th1', 1, 1, 1)");
$insert = $pdo->prepare("INSERT INTO `{$t('POST_TABLE')}`
	(post_uid, no, boardUID, thread_uid, is_op, root, pwd, now, name, email, sub, com, host, visitor_token_hash, status, capcode)
	VALUES (?, ?, 1, 'th1', ?, ?, '', '', 'Anonymous', '', '', 'c', ?, ?, '', '')");
$insert->execute([1, 1, 1, $old, '198.51.100.7', 'tok1']);
$insert->execute([2, 2, 0, $old, '203.0.113.9', null]);
$insert->execute([3, 3, 0, $now, '192.0.2.1', 'tok3']);
$pdo->exec("INSERT INTO `{$t('ACCOUNT_TABLE')}` (id, username, password_hash) VALUES (1, 'staffA', 'h')");

echo "\nbuilder gaps\n";

testCase('builder: LEFT, SHA2 and CURRENT_TIMESTAMP(3) against MariaDB', function () use ($probe, $salt) {
	$hash = sql::fn('LEFT', sql::fn('SHA2', sql::fn('CONCAT', sql::value($salt), sql::value('1.2.3.4')), sql::literalInt(512)), sql::literalInt(16));
	assertSameValue(substr(hash('sha512', $salt . '1.2.3.4'), 0, 16), $probe->bare()->selectAs($hash, 'h')->value(), 'hash matches PHP');

	$stamp = (string)$probe->bare()->selectAs(sql::fn('CURRENT_TIMESTAMP', sql::literalInt(3)), 'ts')->value();
	assertSameValue(1, preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{3}$/', $stamp), 'millisecond precision');
});

testCase('builder: insertFrom copies the selected rows, IGNORE skips duplicates', function () use ($probe, $t) {
	$probe->on()->insertMany([['subject' => 'a', 'body' => 'x'], ['subject' => 'b', 'body' => 'y']]);
	$copy = $probe->on()->select('subject', 'body')->where('subject', 'a');
	assertSameValue(1, $probe->on()->insertFrom(['subject', 'body'], $copy), 'one copied');
	assertSameValue(['a', 'a', 'b'], $probe->on()->select('subject')->orderBy('subject')->pluck(), 'rows after copy');

	// IGNORE against a unique key
	$probe->on($t('FRONT_PAGES_TABLE'))->insert(['slug' => 's1', 'title' => 't', 'body' => 'b']);
	$again = $probe->on($t('FRONT_PAGES_TABLE'))->select('slug', 'title', 'body');
	assertSameValue(0, $probe->on($t('FRONT_PAGES_TABLE'))->ignore()->insertFrom(['slug', 'title', 'body'], $again), 'duplicate ignored');
	$probe->on($t('FRONT_PAGES_TABLE'))->allRows()->delete();
	$probe->on()->allRows()->delete();
});

testCase('anonIpRunRepository: claimScheduledRun claims once per window', function () use ($db, $t, $probe) {
	$repo = new anonIpRunRepository($db, $t('ANON_IP_RUN_TABLE'));
	$first = $repo->claimScheduledRun('2000-01-01 00:00:00', null);
	assertSameValue(true, is_int($first) && $first > 0, 'first claim');
	assertSameValue(null, $repo->claimScheduledRun('2000-01-01 00:00:00', 7), 'blocked by the run in the window');
	$second = $repo->claimScheduledRun('2999-01-01 00:00:00', 7);
	assertSameValue($first + 1, $second, 'window passed');
	$rows = $probe->on($t('ANON_IP_RUN_TABLE'))->select('older_than_days', 'trigger_source')->orderBy('id')->get();
	assertSameValue([['older_than_days' => null, 'trigger_source' => 'scheduled'], ['older_than_days' => 7, 'trigger_source' => 'scheduled']], $rows, 'rows written');
});

testCase('submissionRepository: recordSubmission upserts one row at ms precision', function () use ($db, $t, $probe) {
	$repo = new submissionRepository($db, $t('LAST_THREAD_SUBMISSIONS_TABLE'));
	assertSameValue(true, $repo->recordSubmission(1), 'insert');
	$first = $repo->getLastSubmissionTimeForBoard(1);
	usleep(5000);
	assertSameValue(true, $repo->recordSubmission(1), 'update');
	$second = $repo->getLastSubmissionTimeForBoard(1);
	assertSameValue(1, $probe->on($t('LAST_THREAD_SUBMISSIONS_TABLE'))->count(), 'one row per board');
	assertSameValue(1, preg_match('/\.\d{3}$/', (string)$second), 'milliseconds');
	assertSameValue(true, $second > $first, 'timestamp moved');
});

testCase('anonIpRepository: hash, clear and through-parent ageing', function () use ($db, $t, $tableNames, $anonymizer, $probe, $now) {
	$repo = new anonIpRepository($db, $t('POST_TABLE'), $anonymizer);
	$targets = [];
	foreach (anonIpTargets::build($tableNames, $now) as $target) {
		$targets[$target->key] = $target;
	}
	$probe->on($t('DISPLAY_IP_TABLE'))->insertMany([['post_uid' => 1, 'ip_part' => '198.51'], ['post_uid' => 3, 'ip_part' => '192.0']]);

	// posts.host: two old rows pending, three in all
	$cutoff = '2010-01-01 00:00:00';
	assertSameValue([2, 3], [$repo->countPending($targets['posts'], $cutoff), $repo->countPending($targets['posts'], null)], 'pending hosts');
	assertSameValue(2, $repo->anonymize($targets['posts'], $cutoff), 'hashed old rows');
	$hosts = $probe->on($t('POST_TABLE'))->select('host')->orderBy('post_uid')->pluck();
	assertSameValue([$anonymizer->hash('198.51.100.7'), $anonymizer->hash('203.0.113.9'), '192.0.2.1'], $hosts, 'SQL hash equals PHP hash');
	assertSameValue(0, $repo->anonymize($targets['posts'], $cutoff), 'idempotent');

	// visitor tokens cleared to NULL; the NULL one is not pending
	assertSameValue(1, $repo->countPending($targets['postTokens'], $cutoff), 'one token pending');
	assertSameValue(1, $repo->anonymize($targets['postTokens'], $cutoff), 'token cleared');
	assertSameValue([null, null, 'tok3'], $probe->on($t('POST_TABLE'))->select('visitor_token_hash')->orderBy('post_uid')->pluck(), 'tokens');

	// display_ip ages through its post
	assertSameValue(1, $repo->anonymize($targets['displayIp'], $cutoff), 'old post fragment cleared');
	assertSameValue(['', '192.0'], $probe->on($t('DISPLAY_IP_TABLE'))->select('ip_part')->orderBy('post_uid')->pluck(), 'fragments');
	assertSameValue(1, $repo->countPending($targets['displayIp'], null), 'the new one still pending');
});

testCase('anonIpRepository: the ban guard only touches dead exact bans', function () use ($db, $t, $tableNames, $anonymizer, $probe, $now) {
	$repo = new anonIpRepository($db, $t('POST_TABLE'), $anonymizer);
	$bans = anonIpTargets::build($tableNames, $now)[9];
	$past = date('Y-m-d H:i:s', time() - 3600);
	$future = date('Y-m-d H:i:s', time() + 3600);
	$probe->on($t('BAN_TABLE'))->insertMany([
		['board_uid' => 1, 'ip_pattern' => '10.0.0.1', 'is_wildcard' => 0, 'revoked_at' => $past, 'expires_at' => null],
		['board_uid' => 1, 'ip_pattern' => '10.0.0.2', 'is_wildcard' => 0, 'revoked_at' => null, 'expires_at' => $past],
		['board_uid' => 1, 'ip_pattern' => '10.0.0.3', 'is_wildcard' => 0, 'revoked_at' => null, 'expires_at' => $future],
		['board_uid' => 1, 'ip_pattern' => '10.0.0.4', 'is_wildcard' => 0, 'revoked_at' => null, 'expires_at' => null],
		['board_uid' => 1, 'ip_pattern' => '10.0.*', 'is_wildcard' => 1, 'revoked_at' => $past, 'expires_at' => null],
	]);
	assertSameValue('bans', $bans->key, 'target');
	assertSameValue(2, $repo->countPending($bans, null), 'revoked and lapsed only');
	assertSameValue(2, $repo->anonymize($bans, null), 'two hashed');
	$patterns = $probe->on($t('BAN_TABLE'))->select('ip_pattern')->orderBy('ban_id')->pluck();
	assertSameValue([$anonymizer->hash('10.0.0.1'), $anonymizer->hash('10.0.0.2'), '10.0.0.3', '10.0.0.4', '10.0.*'], $patterns, 'patterns');
});

testCase('anonIpRepository: an unageable target refuses a cutoff', function () use ($db, $t, $anonymizer) {
	$repo = new anonIpRepository($db, $t('POST_TABLE'), $anonymizer);
	$undatable = new Kokonotsuba\Modules\anonIp\anonIpTarget('undatable', $t('POST_TABLE'), 'host');
	try {
		$repo->countPending($undatable, '2010-01-01 00:00:00');
		throw new RuntimeException('no exception');
	} catch (LogicException $e) {
		assertSameValue(true, str_contains($e->getMessage(), 'cannot be filtered by age'), 'message');
	}
});

testCase('count callers: news, front pages, deleted posts', function () use ($db, $t, $probe) {
	$news = new newsRepository($db, $t('NEWS_TABLE'), $t('ACCOUNT_TABLE'));
	$probe->on()->insertMany([
		['subject' => 'a', 'body' => 'x', 'is_published' => 1, 'created_at' => '2026-01-01 00:00:00'],
		['subject' => 'b', 'body' => 'x', 'is_published' => 0, 'created_at' => '2026-01-02 00:00:00'],
	]);
	assertSameValue([2, 1], [$news->countEntries(true), $news->countEntries(false)], 'news counts');
	assertSameValue([true, false], [$news->hasEntry('a', '2026-01-01 00:00:00'), $news->hasEntry('a', '2026-01-02 00:00:00')], 'hasEntry');

	$pages = new frontPageRepository($db, $t('FRONT_PAGES_TABLE'));
	$id = (int)$probe->on($t('FRONT_PAGES_TABLE'))->insert(['slug' => 'rules', 'title' => 't', 'body' => 'b']);
	assertSameValue([true, false, false], [$pages->slugTaken('rules'), $pages->slugTaken('rules', $id), $pages->slugTaken('faq')], 'slugTaken');

	$deleted = new deletedPostsRepository($db, $t('DELETED_POSTS_TABLE'), $t('POST_TABLE'), $t('ACCOUNT_TABLE'), $t('FILE_TABLE'),
		$t('THREAD_TABLE'), $t('SOUDANE_TABLE'), $t('NOTE_TABLE'), $t('BOARD_TABLE'));
	$probe->on($t('DELETED_POSTS_TABLE'))->insertMany([
		['post_uid' => 1, 'deleted_by' => 1, 'by_proxy' => 0, 'restored_at' => null],
		['post_uid' => 2, 'deleted_by' => 1, 'by_proxy' => 1, 'restored_at' => null],
		['post_uid' => 3, 'deleted_by' => null, 'by_proxy' => 0, 'restored_at' => null],
		['post_uid' => 1, 'deleted_by' => 1, 'by_proxy' => 0, 'restored_at' => '2026-01-01 00:00:00'],
	]);
	assertSameValue([2, 1, 0], [$deleted->getTotalAmountOfDeletedPosts(), $deleted->getTotalAmountOfDeletedPostsByAccountId(1), $deleted->getTotalAmountOfDeletedPostsByAccountId(9)], 'deleted counts');
});

testCase('count callers: file bans, perceptual bans, soudane, banners', function () use ($db, $t, $probe) {
	$fileBans = new fileBanRepository($db, $t('FILE_BAN_TABLE'), $t('ACCOUNT_TABLE'));
	$first = (int)$probe->on($t('FILE_BAN_TABLE'))->insert(['file_md5' => 'm1']);
	$probe->on($t('FILE_BAN_TABLE'))->insert(['file_md5' => 'm2']);
	assertSameValue([2, 1, 0], [$fileBans->getTotalEntries(), $fileBans->getTotalEntries($first), $fileBans->getTotalEntries(999)], 'file ban counts');

	$phash = new perceptualBanRepository($db, $t('PERCEPTUAL_BAN_TABLE'), $t('ACCOUNT_TABLE'));
	$one = (int)$probe->on($t('PERCEPTUAL_BAN_TABLE'))->insert(['phash' => 1, 'phash_hex' => '01']);
	assertSameValue([1, 1, 0], [$phash->getTotalEntries(), $phash->getTotalEntries($one), $phash->getTotalEntries($one + 1)], 'perceptual counts');

	$soudane = new soudaneRepository($db, $t('SOUDANE_TABLE'));
	$probe->on($t('SOUDANE_TABLE'))->insertMany([['post_uid' => 1, 'ip_address' => 'a'], ['post_uid' => 1, 'ip_address' => 'b'], ['post_uid' => 2, 'ip_address' => 'a']]);
	assertSameValue([2, 1, 0], [$soudane->countVotesForPost(1), $soudane->countVotesForPost(2), $soudane->countVotesForPost(3)], 'votes');

	$banners = new bannerRepository($db, $t('BANNER_AD_TABLE'));
	$probe->on($t('BANNER_AD_TABLE'))->insertMany([
		['banner_file_name' => 'a', 'preset' => 'p', 'is_active' => 1, 'is_approved' => 1],
		['banner_file_name' => 'b', 'preset' => 'p', 'is_active' => 0, 'is_approved' => 1],
		['banner_file_name' => 'c', 'preset' => 'p', 'is_active' => 1, 'is_approved' => 0],
		['banner_file_name' => 'd', 'preset' => 'q', 'is_active' => 1, 'is_approved' => 1],
	]);
	assertSameValue([1, 1, 0], [$banners->countApprovedActive('p'), $banners->countApprovedActive('q'), $banners->countApprovedActive('r')], 'approved active');
	assertSameValue(1, $banners->countPending(), 'pending');
	assertSameValue([4, 3, 1], [$banners->countAll(null), $banners->countAll('p'), $banners->countAll('q')], 'countAll');
	assertSameValue(3, count($banners->getAllPaginated('p', 10)), 'paginated preset still works');
});

testCase('count callers: private messages', function () use ($db, $t, $probe) {
	$messages = new messageRepository($db, $t('PRIVATE_MESSAGE_TABLE'));
	$row = static fn(string $from, string $to, int $read): array => ['ip_address' => 'x', 'sender_tripcode' => $from, 'sender_name' => 'n',
		'recipient_tripcode' => $to, 'message_subject' => 's', 'message_body' => 'b', 'is_read' => $read];
	$probe->on($t('PRIVATE_MESSAGE_TABLE'))->insertMany([$row('A', 'B', 0), $row('B', 'A', 1), $row('A', 'C', 0), $row('C', 'B', 0)]);
	assertSameValue([2, 1, 0], [$messages->getConversationCount('A', 'B'), $messages->getConversationCount('A', 'C'), $messages->getConversationCount('B', 'D')], 'conversation');
	assertSameValue([3, 3, 2], [$messages->getAllMessagesCountForUser('A'), $messages->getAllMessagesCountForUser('B'), $messages->getAllMessagesCountForUser('C')], 'per user');
	assertSameValue(4, $messages->getAllMessagesCount(), 'all');
	assertSameValue([2, 0, 1], [$messages->getUnreadMessageCount('B'), $messages->getUnreadMessageCount('A'), $messages->getUnreadMessageCount('C')], 'unread');
});

echo "\n";

if ($failed) {
	echo "\033[31m" . count($failed) . " failed\033[0m, {$passed} passed\n";
	exit(1);
}

echo "\033[32mAll {$passed} tests passed.\033[0m\n";
exit(0);
