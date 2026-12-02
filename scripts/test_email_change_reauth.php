<?php
/**
 * ShopWise Platform - Profile Email-Change Re-authentication Tests
 *
 * Reproduces and guards against F4: changing the account email address (the
 * address that receives password-reset links) must require re-authentication
 * with the account password. Google-only accounts (no password) must set a
 * password before they can move the account email.
 *
 * Non-email profile updates (name/phone) must NOT require a password.
 *
 * Run with:  SHOPWISE_CONFIG=testing php scripts/test_email_change_reauth.php
 * It only ever touches a database whose name ends with "_test".
 */

require_once __DIR__ . '/../app/bootstrap.php';

use App\Database\Database;
use App\Services\CustomerAuthService;

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$pdo = Database::getInstance();
$dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
if (!str_ends_with($dbName, '_test')) {
    fwrite(STDERR, "FATAL: refusing to run against non-test database '{$dbName}'.\n");
    exit(1);
}

$GLOBALS['passed'] = 0;
$GLOBALS['failed'] = 0;
$GLOBALS['failures'] = [];

function pass(string $message): void
{
    $GLOBALS['passed']++;
    echo "  [PASS] {$message}\n";
}

function fail(string $message): void
{
    $GLOBALS['failed']++;
    $GLOBALS['failures'][] = $message;
    echo "  [FAIL] {$message}\n";
}

function check(bool $condition, string $message): void
{
    $condition ? pass($message) : fail($message);
}

$ip = '127.0.0.1';
$createdUserIds = [];
$createdEmails = [];
$startAuditId = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM audit_log')->fetchColumn();

$fetchEmail = static function (int $id) use ($pdo): string {
    $stmt = $pdo->prepare('SELECT email FROM users WHERE id = :id');
    $stmt->execute([':id' => $id]);
    return (string)$stmt->fetchColumn();
};

echo "==============================================================================\n";
echo " Profile Email-Change Re-auth Tests (database: {$dbName})\n";
echo "==============================================================================\n";

/* ---------------------------------------------------------------------------
 * Account with a password
 * ------------------------------------------------------------------------- */
echo "\nScenario 1: password-protected account changing email\n";

$originalEmail = 'reauth_' . bin2hex(random_bytes(4)) . '@test.local';
$password = 'CurrentPass123!';
$pdo->prepare("
    INSERT INTO users (role, first_name, last_name, email, password_hash, status, email_verified_at, created_at, updated_at)
    VALUES ('customer', 'Re', 'Auth', :email, :hash, 'active', NOW(), NOW(), NOW())
")->execute([':email' => $originalEmail, ':hash' => password_hash($password, PASSWORD_DEFAULT)]);
$userId = (int)$pdo->lastInsertId();
$createdUserIds[] = $userId;
$createdEmails[] = $originalEmail;

$base = ['first_name' => 'Re', 'last_name' => 'Auth', 'phone' => ''];

// 1. Email change without supplying the current password
$target1 = 'reauth_target1_' . bin2hex(random_bytes(4)) . '@test.local';
$createdEmails[] = $target1;
[$ok1, $msg1] = CustomerAuthService::updateProfile($userId, $base + ['email' => $target1], $ip);
check(
    $ok1 === false,
    'Email change without current password is rejected (pre-fix: allowed without any re-auth; msg=' .
        var_export($msg1, true) . ')'
);
check($fetchEmail($userId) === $originalEmail, 'Email unchanged after unauthenticated change attempt');

// 2. Email change with a wrong current password
$target2 = 'reauth_target2_' . bin2hex(random_bytes(4)) . '@test.local';
$createdEmails[] = $target2;
[$ok2, $msg2] = CustomerAuthService::updateProfile(
    $userId,
    $base + ['email' => $target2, 'current_password' => 'WrongPass999!'],
    $ip
);
check($ok2 === false, 'Email change with wrong current password is rejected');
check($fetchEmail($userId) === $originalEmail, 'Email unchanged after wrong-password attempt');

// 3. Email change with the correct current password succeeds
$target3 = 'reauth_target3_' . bin2hex(random_bytes(4)) . '@test.local';
$createdEmails[] = $target3;
[$ok3, $msg3] = CustomerAuthService::updateProfile(
    $userId,
    $base + ['email' => $target3, 'current_password' => $password],
    $ip
);
check($ok3 === true, 'Email change with correct current password succeeds (' . $msg3 . ')');
check($fetchEmail($userId) === $target3, 'Email updated after authenticated change');

// 4. Name/phone updates must not require a password (no regression)
[$ok4, $msg4] = CustomerAuthService::updateProfile(
    $userId,
    ['first_name' => 'Re', 'last_name' => 'Updated', 'email' => $target3, 'phone' => '0712345678'],
    $ip
);
check($ok4 === true, 'Non-email profile update still works without a password (' . $msg4 . ')');

/* ---------------------------------------------------------------------------
 * Google-only account (no local password)
 * ------------------------------------------------------------------------- */
echo "\nScenario 2: Google-only account without a password\n";

$googleEmail = 'reauth_google_' . bin2hex(random_bytes(4)) . '@test.local';
$pdo->prepare("
    INSERT INTO users (role, first_name, last_name, email, password_hash, google_id, status, email_verified_at, created_at, updated_at)
    VALUES ('customer', 'Google', 'Only', :email, NULL, :gid, 'active', NOW(), NOW(), NOW())
")->execute([':email' => $googleEmail, ':gid' => 'sub-reauth-test-google-1']);
$googleId = (int)$pdo->lastInsertId();
$createdUserIds[] = $googleId;
$createdEmails[] = $googleEmail;

$target4 = 'reauth_target4_' . bin2hex(random_bytes(4)) . '@test.local';
$createdEmails[] = $target4;
[$ok5, $msg5] = CustomerAuthService::updateProfile(
    $googleId,
    ['first_name' => 'Google', 'last_name' => 'Only', 'email' => $target4, 'phone' => ''],
    $ip
);
check(
    $ok5 === false && str_contains((string)$msg5, 'set a password'),
    'Google-only account must set a password before changing email (pre-fix: allowed; msg=' .
        var_export($msg5, true) . ')'
);
check($fetchEmail($googleId) === $googleEmail, 'Google-only email unchanged after blocked attempt');

/* ---------------------------------------------------------------------------
 * Cleanup
 * ------------------------------------------------------------------------- */
$inIds = implode(',', array_map('intval', array_filter($createdUserIds)));
$quotedList = implode(',', array_map(fn($e) => $pdo->quote($e), $createdEmails));

if ($inIds !== '') {
    $pdo->exec("DELETE FROM email_verifications WHERE user_id IN ({$inIds})");
    $pdo->exec("DELETE FROM users WHERE id IN ({$inIds})");
}
$pdo->exec("DELETE FROM email_queue WHERE to_email IN ({$quotedList})");
$pdo->exec("DELETE FROM audit_log WHERE id > {$startAuditId}");

echo "\n==============================================================================\n";
echo sprintf(" Summary: %d passed, %d failed\n", $GLOBALS['passed'], $GLOBALS['failed']);
echo "==============================================================================\n";

if ($GLOBALS['failed'] > 0) {
    echo "\nFailures:\n";
    foreach ($GLOBALS['failures'] as $f) {
        echo "  - {$f}\n";
    }
    exit(1);
}
exit(0);
