<?php
/**
 * ShopWise Platform - Registration & Verification-Resend Privacy Tests
 *
 * Reproduces and guards against account-enumeration oracles:
 *  - F2: registering an address that already exists must return byte-identical
 *        feedback to registering a brand-new address.
 *  - F3: POST /verify-email/resend must return identical feedback for
 *        unknown, already-verified and unverified addresses, and the rate
 *        limit must trip at the same point for every address state.
 *
 * Run with:  SHOPWISE_CONFIG=testing php scripts/test_registration_resend_privacy.php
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

function make_reg_data(string $email): array
{
    return [
        'first_name'         => 'Enum',
        'last_name'          => 'Tester',
        'email'              => $email,
        'phone'              => '',
        'password'           => 'RegPassw0rd!2026',
        'confirm_password'   => 'RegPassw0rd!2026',
        'terms'              => true,
    ];
}

echo "==============================================================================\n";
echo " Registration & Resend Privacy Tests (database: {$dbName})\n";
echo "==============================================================================\n";

/* ---------------------------------------------------------------------------
 * F2: duplicate registration must be indistinguishable from a new registration
 * ------------------------------------------------------------------------- */
echo "\nScenario F2: duplicate vs new registration feedback\n";

$newEmail = 'enum_new_' . bin2hex(random_bytes(4)) . '@test.local';
$createdEmails[] = $newEmail;

[$okNew, $msgNew] = CustomerAuthService::register(make_reg_data($newEmail), $ip);
unset($_SESSION[CustomerAuthService::SESSION_KEY]);
$createdUserIds[] = (int)$pdo->query("SELECT id FROM users WHERE email = " . $pdo->quote($newEmail))->fetchColumn();

[$okDup, $msgDup] = CustomerAuthService::register(make_reg_data($newEmail), $ip);
unset($_SESSION[CustomerAuthService::SESSION_KEY]);

check($okNew === true, 'New registration succeeds (' . $msgNew . ')');
check($okDup === true, 'Duplicate registration also reports success (pre-fix: different flow)');
check(
    $msgNew === $msgDup,
    "Registration messages identical for new vs duplicate address (pre-fix: '{$msgDup}' vs '{$msgNew}')"
);

$stmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE email = :e');
$stmt->execute([':e' => $newEmail]);
check((int)$stmt->fetchColumn() === 1, 'Duplicate registration did not create a second user row');

/* ---------------------------------------------------------------------------
 * F3: resend-verification must not reveal account state
 * ------------------------------------------------------------------------- */
echo "\nScenario F3: resend-verification enumeration\n";

$unknownEmail = 'enum_unknown_' . bin2hex(random_bytes(4)) . '@test.local';
$verifiedEmail = 'enum_verified_' . bin2hex(random_bytes(4)) . '@test.local';
$unverifiedEmail = 'enum_unverified_' . bin2hex(random_bytes(4)) . '@test.local';
$createdEmails[] = $unknownEmail;
$createdEmails[] = $verifiedEmail;
$createdEmails[] = $unverifiedEmail;

$pdo->prepare("
    INSERT INTO users (role, first_name, last_name, email, password_hash, status, email_verified_at, created_at, updated_at)
    VALUES ('customer', 'Verified', 'User', :email, :hash, 'active', NOW(), NOW(), NOW())
")->execute([':email' => $verifiedEmail, ':hash' => password_hash('VerifyPass123!', PASSWORD_DEFAULT)]);
$verifiedId = (int)$pdo->lastInsertId();
$createdUserIds[] = $verifiedId;

$pdo->prepare("
    INSERT INTO users (role, first_name, last_name, email, password_hash, status, email_verified_at, created_at, updated_at)
    VALUES ('customer', 'Unverified', 'User', :email, :hash, 'active', NULL, NOW(), NOW())
")->execute([':email' => $unverifiedEmail, ':hash' => password_hash('VerifyPass123!', PASSWORD_DEFAULT)]);
$unverifiedId = (int)$pdo->lastInsertId();
$createdUserIds[] = $unverifiedId;

[$okUnknown, $msgUnknown] = CustomerAuthService::resendVerification($unknownEmail, $ip);
[$okVerified, $msgVerified] = CustomerAuthService::resendVerification($verifiedEmail, $ip);

check($okUnknown === true, 'Resend for unknown address returns success flag');
check(
    $okVerified === true && $msgVerified === $msgUnknown,
    "Verified address gets identical response to unknown address (pre-fix: ok=" .
        var_export($okVerified, true) . ", msg='{$msgVerified}')"
);

[$okUnverified, $msgUnverified] = CustomerAuthService::resendVerification($unverifiedEmail, $ip);
check(
    $okUnverified === true && $msgUnverified === $msgUnknown,
    "Unverified address gets identical response to unknown address (pre-fix: msg='{$msgUnverified}')"
);

// Uniform rate limiting: 4th resend must be refused identically for every state.
$rlUnknown = 'enum_rl_unknown_' . bin2hex(random_bytes(4)) . '@test.local';
$rlUnverified = 'enum_rl_unverified_' . bin2hex(random_bytes(4)) . '@test.local';
$createdEmails[] = $rlUnknown;
$createdEmails[] = $rlUnverified;
$pdo->prepare("
    INSERT INTO users (role, first_name, last_name, email, password_hash, status, email_verified_at, created_at, updated_at)
    VALUES ('customer', 'Rate', 'Limited', :email, :hash, 'active', NULL, NOW(), NOW())
")->execute([':email' => $rlUnverified, ':hash' => password_hash('VerifyPass123!', PASSWORD_DEFAULT)]);
$rlUnverifiedId = (int)$pdo->lastInsertId();
$createdUserIds[] = $rlUnverifiedId;

$unknownResponses = [];
$unverifiedResponses = [];
for ($i = 0; $i < 4; $i++) {
    $unknownResponses[] = CustomerAuthService::resendVerification($rlUnknown, $ip);
    $unverifiedResponses[] = CustomerAuthService::resendVerification($rlUnverified, $ip);
}

$fourthUnknown = $unknownResponses[3];
$fourthUnverified = $unverifiedResponses[3];
check(
    $fourthUnknown[0] === false && str_contains($fourthUnknown[1], 'Too many'),
    "Unknown address is rate-limited on the 4th resend (pre-fix: ok=" . var_export($fourthUnknown[0], true) .
        ", msg='{$fourthUnknown[1]}')"
);
check(
    $fourthUnknown === $fourthUnverified,
    'Rate-limit response identical for registered-unverified and unknown addresses (pre-fix: divergence)'
);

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

$identList = implode(',', array_map(fn($e) => $pdo->quote('verify_resend:' . $e), $createdEmails));
$pdo->exec("DELETE FROM login_attempts WHERE identifier IN ({$identList})");

unset($_SESSION[CustomerAuthService::SESSION_KEY]);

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
