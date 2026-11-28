<?php

/**
 * Integration tests for account management guards, against a real MariaDB.
 *
 * Pins phase 0c: accountService refuses self-actions and actions on equal or higher roles,
 * refuses roles the viewer may not give, checks a bulk delete before deleting anything, and
 * turns a duplicate username into a 409 instead of a PDO crash.
 *
 * Usage - point this at a throwaway database; it drops every table in it on each run:
 *
 *   KOKO_TEST_DSN='mysql:host=127.0.0.1;dbname=koko_test;charset=utf8mb4' \
 *   KOKO_TEST_USER=claude KOKO_TEST_PASS=claude_local_dev \
 *   php tests/integration/accountGuards.php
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

// the function libraries, for _T() in the refusal messages
Kokonotsuba\kernel\kernel::loadLibraries($root);

use Kokonotsuba\account\accountRepository;
use Kokonotsuba\account\accountService;
use Kokonotsuba\action_log\actionLoggerRepository;
use Kokonotsuba\action_log\actionLoggerService;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\transactionManager;
use Kokonotsuba\error\BoardException;
use Kokonotsuba\migrations\migrationLedger;
use Kokonotsuba\migrations\migrationRunner;
use Kokonotsuba\migrations\schemaInspector;
use Kokonotsuba\policy\accountPolicy;
use Kokonotsuba\request\request;
use Kokonotsuba\userRole;

// ---------------------------------------------------------------------------
// Tiny runner
// ---------------------------------------------------------------------------

$passed = 0;
$failed = [];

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

function assertTrueValue(mixed $condition, string $message): void {
	if ($condition !== true) {
		throw new RuntimeException($message);
	}
}

// ---------------------------------------------------------------------------
// Connection
// ---------------------------------------------------------------------------

$dsn = getenv('KOKO_TEST_DSN') ?: '';
$user = getenv('KOKO_TEST_USER') ?: '';
$pass = getenv('KOKO_TEST_PASS') ?: '';

if ($dsn === '') {
	fwrite(STDERR, "Set KOKO_TEST_DSN / KOKO_TEST_USER / KOKO_TEST_PASS to a scratch database.\n");
	exit(2);
}

if (!preg_match('/host=([^;]+)/', $dsn, $hostMatch) || !preg_match('/dbname=([^;]+)/', $dsn, $nameMatch)) {
	fwrite(STDERR, "KOKO_TEST_DSN must contain host= and dbname=.\n");
	exit(2);
}

preg_match('/charset=([^;]+)/', $dsn, $charsetMatch);

try {
	$pdo = new PDO($dsn, $user, $pass, [
		PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
		PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
	]);
} catch (PDOException $e) {
	fwrite(STDERR, "Cannot reach the test database: {$e->getMessage()}\n");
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

// ---------------------------------------------------------------------------
// Schema
// ---------------------------------------------------------------------------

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
// ---------------------------------------------------------------------------

$accounts = new accountRepository($databaseConnection, $tableNames['ACCOUNT_TABLE']);
$request = new request();
$service = new accountService(
	$accounts,
	new actionLoggerService(
		new actionLoggerRepository($databaseConnection, $tableNames['ACTIONLOG_TABLE'], $tableNames['BOARD_TABLE']),
		$accounts,
		$request,
		new transactionManager($databaseConnection)
	),
	$request
);

/** Insert an account and return its id. */
function seedAccount(string $username, userRole $role): int {
	global $accounts;

	$accounts->addNewAccount($username, $role->value, password_hash('x', PASSWORD_DEFAULT));
	return (int) $accounts->getAccountByUsername($username)->getId();
}

/** The role an account holds now. */
function roleOf(int $id): userRole {
	global $accounts;

	return $accounts->getAccountByID($id)->getRoleLevel();
}

/** Run $fn and require a BoardException with this HTTP code. */
function assertRefused(int $code, callable $fn, string $message): void {
	try {
		$fn();
	} catch (BoardException $e) {
		assertSameValue($code, $e->getCode(), $message . ' (code)');
		return;
	}
	throw new RuntimeException($message . ': no BoardException');
}

$adminId = seedAccount('admin_a', userRole::LEV_ADMIN);
$otherAdminId = seedAccount('admin_b', userRole::LEV_ADMIN);
$managerId = seedAccount('manager', userRole::LEV_MANAGER);
$janitorId = seedAccount('janitor', userRole::LEV_JANITOR);

// the session that logAction reads
$_SESSION = ['accountUID' => $adminId, 'username' => 'admin_a', 'role_level' => userRole::LEV_ADMIN->value];

$adminPolicy = new accountPolicy([], userRole::LEV_ADMIN, $adminId);

echo "accountService guards\n";

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

testCase('an admin cannot demote, delete or reset themselves', function () use ($service, $adminPolicy, $adminId) {
	assertRefused(403, fn() => $service->handleAccountDemote($adminId, $adminPolicy), 'self demote');
	assertRefused(403, fn() => $service->handleAccountDelete($adminId, $adminPolicy), 'self delete');
	assertRefused(403, fn() => $service->handleAdminPasswordReset($adminId, 'new', $adminPolicy), 'self reset');
	assertSameValue(userRole::LEV_ADMIN, roleOf($adminId), 'role unchanged');
});

testCase('an admin cannot act on another admin', function () use ($service, $adminPolicy, $otherAdminId) {
	assertRefused(403, fn() => $service->handleAccountDemote($otherAdminId, $adminPolicy), 'demote peer');
	assertRefused(403, fn() => $service->handleAccountDelete($otherAdminId, $adminPolicy), 'delete peer');
	assertSameValue(userRole::LEV_ADMIN, roleOf($otherAdminId), 'peer unchanged');
});

testCase('an admin may promote a manager to admin and demote a janitor', function () use ($service, $adminPolicy, $managerId, $janitorId) {
	$service->handleAccountPromote($managerId, $adminPolicy);
	assertSameValue(userRole::LEV_ADMIN, roleOf($managerId), 'manager promoted');

	$service->handleAccountDemote($janitorId, $adminPolicy);
	assertSameValue(userRole::LEV_USER, roleOf($janitorId), 'janitor demoted');
});

testCase('a delegated manager cannot promote to their own role', function () use ($service, $adminId) {
	$moderatorId = seedAccount('moderator', userRole::LEV_MODERATOR);
	$managerPolicy = new accountPolicy(['CAN_MANAGE_ACCOUNTS' => userRole::LEV_MANAGER], userRole::LEV_MANAGER, $adminId + 1000);

	assertRefused(403, fn() => $service->handleAccountPromote($moderatorId, $managerPolicy), 'promote to manager');
	assertSameValue(userRole::LEV_MODERATOR, roleOf($moderatorId), 'moderator unchanged');
});

testCase('a missing account is a 404', function () use ($service, $adminPolicy) {
	assertRefused(404, fn() => $service->handleAccountDelete(999999, $adminPolicy), 'missing');
});

testCase('a bulk delete with one refused id deletes nothing', function () use ($service, $adminPolicy, $accounts, $otherAdminId) {
	$userId = seedAccount('plain_user', userRole::LEV_USER);

	assertRefused(403, fn() => $service->handleAccountBulkDelete([(string) $userId, (string) $otherAdminId], $adminPolicy), 'bulk');
	assertTrueValue($accounts->getAccountByID($userId) !== false && $accounts->getAccountByID($userId) !== null, 'user kept');

	$service->handleAccountBulkDelete([(string) $userId], $adminPolicy);
	assertTrueValue(!$accounts->getAccountByID($userId), 'user deleted');
});

testCase('creating with a role the viewer may not give is refused', function () use ($service, $adminPolicy) {
	assertRefused(403, fn() => $service->handleAccountCreation(false, 'pw', 'sysacct', userRole::LEV_SYSTEM->value, $adminPolicy), 'system');
	assertRefused(403, fn() => $service->handleAccountCreation(false, 'pw', 'noneacct', userRole::LEV_NONE->value, $adminPolicy), 'none');
});

testCase('an admin may create another admin', function () use ($service, $adminPolicy, $accounts) {
	$service->handleAccountCreation(false, 'pw', 'admin_c', userRole::LEV_ADMIN->value, $adminPolicy);
	assertSameValue(userRole::LEV_ADMIN, $accounts->getAccountByUsername('admin_c')->getRoleLevel(), 'created');
});

testCase('a duplicate username is a 409, not a crash', function () use ($service, $adminPolicy) {
	assertRefused(409, fn() => $service->handleAccountCreation(false, 'pw', 'janitor', userRole::LEV_USER->value, $adminPolicy), 'dup');
});

// ---------------------------------------------------------------------------
// Summary
// ---------------------------------------------------------------------------

echo "\n";
if ($failed) {
	echo "\033[31m" . count($failed) . " failed\033[0m, {$passed} passed.\n";
	foreach ($failed as $failure) {
		echo "\n  - {$failure}\n";
	}
	exit(1);
}

echo "\033[32m{$passed} passed\033[0m\n";
exit(0);
