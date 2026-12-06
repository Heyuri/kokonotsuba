<?php

/**
 * Integration tests for post-deletion visibility, run against a real MariaDB.
 *
 * The unit suite pins the *shape* of the SQL the builder generates. This pins what that SQL actually
 * means once the database evaluates it — which is the part that matters, because the whole predicate rests on
 * a STORED generated column and its UNIQUE index:
 *
 *     open_key = CASE WHEN restored_at IS NULL AND file_id IS NULL THEN post_uid ELSE NULL END
 *     UNIQUE KEY uq_open_post (open_key)
 *
 * Repeated NULLs are permitted in a MySQL unique index, so a post keeps its full delete/restore
 * history while the database still guarantees at most one *open post-level* row per post. The
 * queries rely on that guarantee instead of re-deriving each post's current state at read time.
 *
 * The schema below is a faithful cut-down of install.php: same generated columns, same unique key,
 * same cascade, minus the columns and indexes these queries never touch.
 *
 * Usage — point this at a throwaway database; it drops and recreates its tables on every run:
 *
 *   KOKO_TEST_DSN='mysql:host=127.0.0.1;dbname=koko_predicate_test;charset=utf8mb4' \
 *   KOKO_TEST_USER=koko_test KOKO_TEST_PASS=kokotest \
 *   php tests/integration/deletionSemantics.php
 *
 * Exit code is 0 when everything passes, 1 on failure, 2 when no database is reachable.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit("This script must be run from the command line.\n");
}

require_once __DIR__ . '/../../autoload.php';
require_once __DIR__ . '/../../code/Kokonotsuba/libraries/lib_query.php';

use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\basePostQuery;
use Kokonotsuba\database\query\liveSchemaProvider;
use Kokonotsuba\database\query\postQueryTables;
use Kokonotsuba\database\query\postVisibility;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\post\Post;

use Kokonotsuba\userRole;

use function Kokonotsuba\libraries\mergeMultiplePostRows;

const POSTS = 'posts';
const DELETED = 'deleted_posts';
const FILES = 'files';
const THREADS = 'threads';
const SOUDANE = 'soudane_votes';
const NOTES = 'notes';
const ACCOUNTS = 'accounts';

// ---------------------------------------------------------------------------
// Tiny runner
// ---------------------------------------------------------------------------

$passed = 0;
$failed = [];

/** Register and immediately run a case. */
function testCase(string $name, callable $fn): void {
	global $passed, $failed;

	try {
		$fn();
		$passed++;
		echo "  \033[32m✓\033[0m {$name}\n";
	} catch (Throwable $e) {
		echo "  \033[31m✗\033[0m {$name}\n";
		$failed[] = $name . "\n      " . str_replace("\n", "\n      ", $e->getMessage());
	}
}

function assertSameValue(mixed $expected, mixed $actual, string $message): void {
	if ($expected !== $actual) {
		throw new RuntimeException(
			$message . "\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true)
		);
	}
}

function assertVisible(array $uids, int $uid, string $message): void {
	if (!in_array($uid, $uids, true)) {
		throw new RuntimeException($message . "\n  post {$uid} should be visible; visible set: " . implode(',', $uids));
	}
}

function assertHidden(array $uids, int $uid, string $message): void {
	if (in_array($uid, $uids, true)) {
		throw new RuntimeException($message . "\n  post {$uid} should be hidden; visible set: " . implode(',', $uids));
	}
}

// ---------------------------------------------------------------------------
// Connection
// ---------------------------------------------------------------------------

$dsn = getenv('KOKO_TEST_DSN') ?: 'mysql:host=127.0.0.1;dbname=koko_predicate_test;charset=utf8mb4';
$user = getenv('KOKO_TEST_USER') ?: 'koko_test';
$pass = getenv('KOKO_TEST_PASS') ?: 'kokotest';

if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
	fwrite(STDERR, "pdo_mysql is not installed; cannot run the integration suite.\n");
	exit(2);
}

try {
	$pdo = new PDO($dsn, $user, $pass, [
		PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
		PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
		PDO::ATTR_EMULATE_PREPARES => false,
	]);
} catch (PDOException $e) {
	fwrite(STDERR, "Cannot reach the test database: {$e->getMessage()}\n");
	fwrite(STDERR, "Create one with:\n");
	fwrite(STDERR, "  sudo mysql -e \"CREATE DATABASE IF NOT EXISTS koko_predicate_test;"
		. " CREATE USER IF NOT EXISTS 'koko_test'@'localhost' IDENTIFIED BY 'kokotest';"
		. " GRANT ALL PRIVILEGES ON \\`koko_predicate_test\\`.* TO 'koko_test'@'localhost';\"\n");
	exit(2);
}

// the builder runs on the app's connection to the same database
preg_match('/host=([^;]+)/', $dsn, $hostMatch);
preg_match('/dbname=([^;]+)/', $dsn, $nameMatch);
preg_match('/charset=([^;]+)/', $dsn, $charsetMatch);
databaseConnection::createInstance([
	'DATABASE_DRIVER' => 'mysql',
	'DATABASE_HOST' => $hostMatch[1] ?? '127.0.0.1',
	'DATABASE_NAME' => $nameMatch[1] ?? '',
	'DATABASE_CHARSET' => $charsetMatch[1] ?? 'utf8mb4',
	'DATABASE_USERNAME' => $user,
	'DATABASE_PASSWORD' => $pass,
]);

// ---------------------------------------------------------------------------
// Schema + fixtures
// ---------------------------------------------------------------------------

/**
 * Rebuild the schema from scratch.
 *
 * Only this script's own tables are dropped, and constraint checking is off while they go: a
 * table left behind by another integration script (the ban tables reference posts and accounts)
 * would otherwise block the drop depending on which script ran last.
 */
function resetSchema(PDO $pdo): void {
	$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

	foreach ([SOUDANE, NOTES, DELETED, FILES, POSTS, THREADS, ACCOUNTS] as $table) {
		$pdo->exec("DROP TABLE IF EXISTS `{$table}`");
	}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	$pdo->exec("CREATE TABLE `" . THREADS . "` (
		insert_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
		thread_uid VARCHAR(255) NOT NULL,
		post_op_number INT NOT NULL,
		post_op_post_uid INT NOT NULL,
		boardUID INT NOT NULL,
		last_bump_time TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
		is_sticky BOOL DEFAULT FALSE,
		UNIQUE KEY uq_thread_uid (thread_uid)
	) ENGINE=InnoDB");

	$pdo->exec("CREATE TABLE `" . POSTS . "` (
		post_uid INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
		no INT NOT NULL,
		boardUID INT NOT NULL,
		thread_uid VARCHAR(255) NOT NULL,
		post_position INT DEFAULT 0,
		is_op BOOLEAN NOT NULL,
		root TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
		pwd TEXT NOT NULL, now TEXT NOT NULL, name TEXT NOT NULL,
		email TEXT NOT NULL, sub TEXT NOT NULL, com MEDIUMTEXT NOT NULL,
		host VARCHAR(45) NOT NULL DEFAULT '',
		CONSTRAINT fk_t FOREIGN KEY (thread_uid) REFERENCES `" . THREADS . "`(thread_uid) ON DELETE CASCADE,
		INDEX (thread_uid)
	) ENGINE=InnoDB");

	$pdo->exec("CREATE TABLE `" . ACCOUNTS . "` (
		id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
		username VARCHAR(255) NOT NULL,
		role INT DEFAULT 0
	) ENGINE=InnoDB");

	$pdo->exec("CREATE TABLE `" . FILES . "` (
		id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
		post_uid INT NOT NULL,
		file_name VARCHAR(255) NOT NULL, stored_filename TEXT NOT NULL,
		file_ext VARCHAR(16) NOT NULL, file_md5 VARCHAR(32) NOT NULL,
		file_width INT NULL, file_height INT NULL,
		thumb_file_width INT NULL, thumb_file_height INT NULL,
		file_size BIGINT UNSIGNED NULL, mime_type VARCHAR(255) NULL,
		is_hidden TINYINT(1) NOT NULL DEFAULT 0, is_deleted TINYINT(1) NOT NULL DEFAULT 0,
		is_animated TINYINT(1) NOT NULL DEFAULT 0, is_spoilered TINYINT(1) NOT NULL DEFAULT 0,
		timestamp_added TIMESTAMP DEFAULT CURRENT_TIMESTAMP NOT NULL,
		CONSTRAINT fk_f FOREIGN KEY (post_uid) REFERENCES `" . POSTS . "`(post_uid) ON DELETE CASCADE,
		INDEX idx_post_uid (post_uid)
	) ENGINE=InnoDB");

	// The columns under test, copied verbatim from install.php.
	$pdo->exec("CREATE TABLE `" . DELETED . "` (
		id INT AUTO_INCREMENT PRIMARY KEY,
		post_uid INT NOT NULL,
		deleted_by INT NULL,
		deleted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
		file_only TINYINT(1) DEFAULT 0,
		by_proxy TINYINT(1) DEFAULT 0,
		restored_at TIMESTAMP NULL,
		restored_by INT NULL,
		file_id INT NULL,
		open_flag TINYINT(1) AS (IF(restored_at IS NULL, 1, 0)) STORED,
		open_key INT AS (CASE WHEN restored_at IS NULL AND file_id IS NULL THEN post_uid ELSE NULL END) STORED,
		CONSTRAINT fk_dp_post FOREIGN KEY (post_uid) REFERENCES `" . POSTS . "`(post_uid) ON DELETE CASCADE,
		CONSTRAINT fk_dp_file FOREIGN KEY (file_id) REFERENCES `" . FILES . "`(id) ON DELETE CASCADE,
		INDEX idx_post_uid (post_uid),
		UNIQUE KEY uq_open_post (open_key)
	) ENGINE=InnoDB");

	$pdo->exec("CREATE TABLE `" . SOUDANE . "` (
		id INT AUTO_INCREMENT PRIMARY KEY,
		ip_address VARCHAR(255), yeah TINYINT(1) DEFAULT 0, post_uid INT NULL,
		date_added DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL,
		INDEX idx_soudane_vote (post_uid, yeah),
		CONSTRAINT fk_s FOREIGN KEY (post_uid) REFERENCES `" . POSTS . "`(post_uid) ON DELETE CASCADE
	) ENGINE=InnoDB");

	$pdo->exec("CREATE TABLE `" . NOTES . "` (
		id INT AUTO_INCREMENT PRIMARY KEY,
		post_uid INT NOT NULL,
		note_submitted TIMESTAMP DEFAULT CURRENT_TIMESTAMP NOT NULL,
		added_by INT NULL, note_text TEXT NOT NULL,
		CONSTRAINT fk_n FOREIGN KEY (post_uid) REFERENCES `" . POSTS . "`(post_uid) ON DELETE CASCADE
	) ENGINE=InnoDB");
}

/**
 * Fixture layout. Every post below is a reply in thread 'T1' unless noted, so a single query over
 * the thread exercises them all at once.
 *
 *   1  OP of T1                      visible
 *   2  plain reply                   visible
 *   3  deleted                       hidden
 *   4  deleted, then restored        visible  (2 history rows)
 *   5  deleted, restored, deleted    hidden   (3 history rows)
 *   6  deleted, then a file deleted  hidden   (the regression: a later attachment-level row
 *                                              must not un-hide an already deleted post)
 *   7  only its file deleted         visible
 *   8  deleted by proxy              hidden
 *   9  OP of T2, deleted             hidden   (T2 itself must disappear)
 *  10  OP of T3, only file deleted   visible  (T3 must survive)
 *
 * Thread 'T4' covers posts carrying several files at once:
 *
 *  11  OP of T4, no files            visible
 *  12  three files, middle one deleted on its own
 *  13  two files, whole post deleted
 */
function loadFixtures(PDO $pdo): void {
	$pdo->exec("INSERT INTO `" . ACCOUNTS . "` (id, username, role) VALUES (1, 'mod', 50)");

	foreach ([['T1', 1, 1], ['T2', 9, 9], ['T3', 10, 10], ['T4', 11, 11]] as [$uid, $no, $opUid]) {
		$pdo->exec("INSERT INTO `" . THREADS . "` (thread_uid, post_op_number, post_op_post_uid, boardUID)
			VALUES ('{$uid}', {$no}, {$opUid}, 1)");
	}

	$post = $pdo->prepare("INSERT INTO `" . POSTS . "`
		(post_uid, no, boardUID, thread_uid, is_op, pwd, now, name, email, sub, com)
		VALUES (?, ?, 1, ?, ?, '', '', '', '', '', '')");

	foreach ([
		[1, 1, 'T1', 1], [2, 2, 'T1', 0], [3, 3, 'T1', 0], [4, 4, 'T1', 0],
		[5, 5, 'T1', 0], [6, 6, 'T1', 0], [7, 7, 'T1', 0], [8, 8, 'T1', 0],
		[9, 9, 'T2', 1], [10, 10, 'T3', 1],
		[11, 11, 'T4', 1], [12, 12, 'T4', 0], [13, 13, 'T4', 0],
	] as $row) {
		$post->execute($row);
	}

	// One attachment per post that needs one, except posts 12 and 13 which carry several.
	// is_deleted mirrors what moveFilesToPurgatory() sets when the file goes down.
	$file = $pdo->prepare("INSERT INTO `" . FILES . "` (id, post_uid, file_name, stored_filename, file_ext, file_md5, is_deleted, is_hidden)
		VALUES (?, ?, 'a.png', 's.png', 'png', 'd41d8cd98f00b204e9800998ecf8427e', ?, ?)");
	foreach ([
		[60, 6, 1, 1], [70, 7, 1, 1], [100, 10, 1, 1],
		// post 12: only the middle file is deleted
		[120, 12, 0, 0], [121, 12, 1, 1], [122, 12, 0, 0],
		// post 13: the post went down, so both of its files went with it
		[130, 13, 1, 1], [131, 13, 1, 1],
	] as $row) {
		$file->execute($row);
	}

	$del = $pdo->prepare("INSERT INTO `" . DELETED . "`
		(post_uid, deleted_by, file_only, by_proxy, restored_at, restored_by, file_id)
		VALUES (?, 1, ?, ?, ?, ?, ?)");

	// 3: a single open post-level deletion.
	$del->execute([3, 0, 0, null, null, null]);

	// 4: deleted then restored — the history row stays, but restored_at clears open_key.
	$del->execute([4, 0, 0, '2024-01-01 00:00:00', 1, null]);

	// 5: deleted, restored, deleted again — three rows, only the last one open.
	$del->execute([5, 0, 0, '2024-01-01 00:00:00', 1, null]);
	$del->execute([5, 0, 0, '2024-01-02 00:00:00', 1, null]);
	$del->execute([5, 0, 0, null, null, null]);

	// 6: post deleted first, then one of its files — the attachment row has the higher id, which is
	//    what used to make "the newest row wins" conclude the post was merely missing a file.
	$del->execute([6, 0, 0, null, null, null]);
	$del->execute([6, 1, 0, null, null, 60]);

	// 7: only the attachment was deleted; the post itself stays up.
	$del->execute([7, 1, 0, null, null, 70]);

	// 8: deleted as a side effect of its thread going.
	$del->execute([8, 0, 1, null, null, null]);

	// 9 / 10: an OP deleted outright, and an OP that only lost its file.
	$del->execute([9, 0, 0, null, null, null]);
	$del->execute([10, 1, 0, null, null, 100]);

	// 12: one of three files deleted on its own — no post-level row.
	$del->execute([12, 1, 0, null, null, 121]);

	// 13: post-level deletion covering both files, with no per-file rows.
	$del->execute([13, 0, 0, null, null, null]);
}

// ---------------------------------------------------------------------------
// Helpers over the production query builders
// ---------------------------------------------------------------------------

/**
 * Builder on the test database. The schema is read on first use, which is after resetSchema().
 *
 * @param string|null $table Table.
 * @param string|null $alias Alias.
 * @return queryBuilder
 */
function qb(?string $table = null, ?string $alias = null): queryBuilder {
	static $schema = null;

	// one live schema read per run
	$db = databaseConnection::getInstance();
	$schema ??= new liveSchemaProvider($db);

	return new queryBuilder($db, $schema, $table, $alias);
}

/**
 * Table names of the post queries.
 *
 * @return postQueryTables
 */
function postTables(): postQueryTables {
	return new postQueryTables(POSTS, DELETED, FILES, THREADS, SOUDANE, NOTES, ACCOUNTS);
}

/**
 * Post uids the board/thread rendering path considers visible, in a given thread.
 *
 * @param string $threadUid Thread uid.
 * @param bool $viewDeleted Include deleted posts.
 * @return int[]
 */
function visiblePostUids(string $threadUid, bool $viewDeleted = false): array {
	// the production post-centric query
	$rows = basePostQuery::postCentric(qb(), postTables(), $viewDeleted)->where('p.thread_uid', $threadUid)->get();

	$uids = array_map('intval', array_column($rows, 'post_uid'));

	return array_values(array_unique($uids));
}

/**
 * Posts of a thread as the renderers see them: merged into Post objects with their attachments and
 * deletion metadata attached, keyed by post uid.
 *
 * @param string $threadUid Thread uid.
 * @return array<int, Post>
 */
function mergedPosts(string $threadUid): array {
	// every post, deleted ones included
	$rows = basePostQuery::postCentric(qb(), postTables(), true)->where('p.thread_uid', $threadUid)->get();

	$posts = [];
	foreach (mergeMultiplePostRows($rows) ?: [] as $post) {
		$posts[$post->getUid()] = $post;
	}

	return $posts;
}

/**
 * Thread uids that survive the deleted-thread filter.
 *
 * @return string[]
 */
function visibleThreadUids(): array {
	// threads t without a deleted OP
	$query = qb(THREADS, 't')->select('t.thread_uid');
	postVisibility::whereThreadVisible($query, DELETED);

	return $query->pluck();
}

// ---------------------------------------------------------------------------
// Cases
// ---------------------------------------------------------------------------

resetSchema($pdo);
loadFixtures($pdo);

echo "\n\033[1mopen_key invariant\033[0m\n";

testCase('the database rejects a second open post-level deletion for one post', function () use ($pdo) {
	// This is the guarantee every read path depends on. If it ever stops holding, "the open row"
	// stops being well-defined and the predicates below become ambiguous.
	try {
		$pdo->exec("INSERT INTO `" . DELETED . "` (post_uid, deleted_by, file_only, by_proxy) VALUES (3, 1, 0, 0)");
	} catch (PDOException $e) {
		assertSameValue('23000', $e->getCode(), 'should fail as an integrity constraint violation');
		return;
	}

	throw new RuntimeException('uq_open_post did not reject a duplicate open deletion');
});

testCase('a post keeps every delete and restore in its history', function () use ($pdo) {
	$rows = (int) $pdo->query("SELECT COUNT(*) FROM `" . DELETED . "` WHERE post_uid = 5")->fetchColumn();
	assertSameValue(3, $rows, 'all three history rows should still be present');

	$open = (int) $pdo->query("SELECT COUNT(*) FROM `" . DELETED . "` WHERE open_key = 5")->fetchColumn();
	assertSameValue(1, $open, 'exactly one of them should be the open one');
});

echo "\n\033[1mpost visibility\033[0m\n";

testCase('an undeleted post is visible', function () use ($pdo) {
	assertVisible(visiblePostUids('T1'), 2, 'plain reply');
});

testCase('a deleted post is hidden', function () use ($pdo) {
	assertHidden(visiblePostUids('T1'), 3, 'post with an open deletion');
});

testCase('a deleted post carries its deleter\'s role, and a stub keeps only its place', function () use ($pdo) {
	$post = mergedPosts('T1')[3];
	assertSameValue(userRole::LEV_MODERATOR, $post->getDeletedByRole(), 'deleted by the mod account');

	$post->stubAs('staff');
	assertSameValue('', $post->getComment(), 'stub drops the comment');
	assertSameValue([], $post->getAttachments(), 'stub drops the attachments');
	assertSameValue(3, $post->getUid(), 'stub keeps the uid');
	assertSameValue('staff', $post->getStubKind(), 'stub kind');
});

testCase('a restored post is visible again', function () use ($pdo) {
	assertVisible(visiblePostUids('T1'), 4, 'deleted then restored');
});

testCase('a post deleted, restored, then deleted again is hidden', function () use ($pdo) {
	assertHidden(visiblePostUids('T1'), 5, 'three history rows, newest open');
});

testCase('deleting an attachment of an already deleted post does not un-hide it', function () use ($pdo) {
	// The regression. Under "newest row wins" the attachment-level row shadowed the post-level one
	// and the deleted post reappeared publicly.
	assertHidden(visiblePostUids('T1'), 6, 'post deleted, then its file deleted');
});

testCase('deleting only an attachment leaves the post visible', function () use ($pdo) {
	assertVisible(visiblePostUids('T1'), 7, 'attachment-level deletion only');
});

testCase('a post deleted by proxy is hidden', function () use ($pdo) {
	assertHidden(visiblePostUids('T1'), 8, 'proxy deletion');
});

testCase('the admin view shows every post regardless of deletion', function () use ($pdo) {
	$uids = visiblePostUids('T1', true);

	foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $uid) {
		assertVisible($uids, $uid, 'viewDeleted should hide nothing');
	}
});

echo "\n\033[1mattachment-level state\033[0m\n";

testCase('an attachment-level deletion is reported separately from a post-level one', function () use ($pdo) {
	// both predicates as columns
	$query = qb(POSTS, 'p')->select('p.post_uid');
	$query->selectAs(postVisibility::openDeletionExists($query, DELETED, 'p.post_uid'), 'post_deleted')
		->selectAs(postVisibility::openFileDeletionExists($query, DELETED, 'p.post_uid'), 'file_deleted')
		->whereIn('p.post_uid', [3, 6, 7]);

	$state = [];
	foreach ($query->get() as $row) {
		$state[(int) $row['post_uid']] = [(int) $row['post_deleted'], (int) $row['file_deleted']];
	}

	assertSameValue([1, 0], $state[3], 'post 3 is deleted outright');
	assertSameValue([1, 1], $state[6], 'post 6 is deleted and has a deleted attachment');
	assertSameValue([0, 1], $state[7], 'post 7 only lost its attachment');
});

echo "\n\033[1mposts with several files\033[0m\n";

testCase('each file carries its own deletion state', function () use ($pdo) {
	$post = mergedPosts('T4')[12];
	$attachments = $post->getAttachments();

	assertSameValue([120, 121, 122], array_keys($attachments), 'all three files come back');

	assertSameValue(0, (int) $attachments[120]['isDeleted'], 'first file is untouched');
	assertSameValue(1, (int) $attachments[121]['isDeleted'], 'second file is the deleted one');
	assertSameValue(0, (int) $attachments[122]['isDeleted'], 'third file is untouched');

	// the deletion entry belongs to file 121 alone — this is what decides which attachment menu
	// offers View entry / Restore file
	assertSameValue(null, $attachments[120]['deletedPostId'], 'no entry on the first file');
	assertSameValue(null, $attachments[122]['deletedPostId'], 'no entry on the third file');

	if (!$attachments[121]['deletedPostId']) {
		throw new RuntimeException('the deleted file should name its deletion entry');
	}
});

testCase('a file-only deletion is not a deleted post', function () use ($pdo) {
	// canRenderButton() reads this: the post menu must not offer a Deletion submenu here, or it
	// would act on the file's entry as though the whole post were deleted
	$post = mergedPosts('T4')[12];

	assertSameValue(1, $post->getOpenFlag(), 'the joined row is an open deletion');
	assertSameValue(true, $post->isFileOnlyDeleted(), 'but a file-only one');
	assertSameValue(false, $post->isDeleted(), 'so the post itself is not deleted');
});

testCase('a post-level deletion covers every file without naming one', function () use ($pdo) {
	$post = mergedPosts('T4')[13];
	$attachments = $post->getAttachments();

	assertSameValue(true, $post->isDeleted(), 'the post is deleted outright');
	assertSameValue(false, $post->isFileOnlyDeleted(), 'not a file-only deletion');
	assertSameValue([130, 131], array_keys($attachments), 'both files come back');

	foreach ($attachments as $fileId => $attachment) {
		assertSameValue(1, (int) $attachment['isDeleted'], "file {$fileId} went down with the post");

		// no per-file entry exists, so purging one is addressed by file id instead
		assertSameValue(null, $attachment['deletedPostId'], "file {$fileId} has no entry of its own");
	}
});

echo "\n\033[1mthread visibility\033[0m\n";

testCase('a thread whose OP is deleted disappears', function () use ($pdo) {
	$threads = visibleThreadUids();

	if (in_array('T2', $threads, true)) {
		throw new RuntimeException('T2 has a deleted OP and should not be listed');
	}
});

testCase('a thread whose OP merely lost a file survives', function () use ($pdo) {
	$threads = visibleThreadUids();

	if (!in_array('T3', $threads, true)) {
		throw new RuntimeException('T3 only had an attachment deleted and should still be listed');
	}
});

echo "\n\033[1mreply numbering\033[0m\n";

testCase('objective position numbers only the replies that are rendered', function () use ($pdo) {
	// Pagination slices on this ordinal, so it has to agree with visiblePostUids(): replies 2 and 7
	// are visible, 3/4/5/6/8 vary. Positions must be gapless over the visible set.
	$query = qb(POSTS, 'p')->select('p.post_uid');
	$query->selectAs(postVisibility::objectivePosition($query, POSTS, DELETED, 'p', false), 'pos')
		->where('p.thread_uid', 'T1')
		->orderBy('p.post_uid');

	$positions = [];
	foreach ($query->get() as $row) {
		$positions[(int) $row['post_uid']] = (int) $row['pos'];
	}

	assertSameValue(0, $positions[1], 'the OP is position 0');

	// Visible replies are 2, 4 and 7 — they should be numbered 1, 2, 3 with no gaps.
	assertSameValue(1, $positions[2], 'first visible reply');
	assertSameValue(2, $positions[4], 'second visible reply (restored)');
	assertSameValue(3, $positions[7], 'third visible reply (attachment-only deletion)');
});

echo "\n\033[1mcascade\033[0m\n";

testCase('purging a post removes its deletion history with it', function () use ($pdo) {
	$pdo->exec("DELETE FROM `" . POSTS . "` WHERE post_uid = 5");

	$rows = (int) $pdo->query("SELECT COUNT(*) FROM `" . DELETED . "` WHERE post_uid = 5")->fetchColumn();
	assertSameValue(0, $rows, 'ON DELETE CASCADE should clear the history rows');
});

// ---------------------------------------------------------------------------

foreach ($failed as $failure) {
	echo "\n\033[31mFAILED\033[0m {$failure}\n";
}

echo "\n{$passed} passed, " . count($failed) . " failed\n";

exit($failed === [] ? 0 : 1);
