<?php
/**
 * ShopWise Platform - Admin Password Policy Tests
 *
 * Reproduces and guards against B1: administrator password setting paths must
 * enforce the same shared password policy as customer accounts (>= 10 chars,
 * letter + digit, not a common password, not the email local-part), not a
 * weaker 8-character-only rule.
 *
 * Covered paths:
 *  - PasswordResetService::reset()  (admin forgot/reset-password flow)
 *  - public/admin/profile.php change_password (self-service, over HTTP)
 *  - CustomerAuthService::validatePasswordPolicy() is the shared policy both use.
 *
 * Run with:  SHOPWISE_CONFIG=testing php scripts/test_admin_password_policy.php
 * It only ever touches a database whose name ends with "_test".
 */

require_once __DIR__ . '/../app/bootstrap.php';

use App\Database\Database;
use App\Services\CustomerAuthService;
use App\Services\PasswordResetService;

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

/** @return array{status:int, headers:string, body:string} */
function admin_http(string $method, string $url, string $jar, array $fields = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEJAR      => $jar,
        CURLOPT_COOKIEFILE     => $jar,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => ['Host: 127.0.0.1'],
    ]);
    if (strtoupper($method) === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
    }
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);

    return [
        'status'  => $status,
        'headers' => $raw === false ? '' : substr($raw, 0, $headerSize),
        'body'    => $raw === false ? '' : substr($raw, $headerSize),
    ];
}

function admin_csrf(string $html): string
{
    if (preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $html, $m)) {
        return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
    }
    return '';
}

function admin_login(string $jar, string $email, string $password): bool
{
    global $BASE_URL;
    $page = admin_http('GET', $BASE_URL . '/admin/login.php', $jar);
    $token = admin_csrf($page['body']);
    if ($token === '') {
        return false;
    }
    $res = admin_http('POST', $BASE_URL . '/admin/login.php', $jar, [
        '_csrf_token' => $token,
        'email'       => $email,
        'password'    => $password,
        'return'      => '/admin/',
    ]);
    $location = '';
    if (preg_match('/^Location:\s*(.+)$/mi', $res['headers'], $m)) {
        $location = trim($m[1]);
    }
    return $res['status'] === 302 && !str_contains($location, 'login.php');
}

$ip = '127.0.0.1';
$BASE_URL = 'http://127.0.0.1/shopwise-platform/public';
$createdEmails = [];
$startAuditId = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM audit_log')->fetchColumn();

/**
 * Request a reset for the temp admin and extract the raw token from the
 * queued email (tokens are stored only as SHA-256 hashes).
 */
function request_reset_token(PDO $pdo, string $email, string $ip): string
{
    PasswordResetService::request($email, $ip);
    $stmt = $pdo->prepare("
        SELECT body_html FROM email_queue
        WHERE to_email = :e AND subject LIKE '%password%'
        ORDER BY id DESC LIMIT 1
    ");
    $stmt->execute([':e' => $email]);
    $body = (string)$stmt->fetchColumn();
    if (!preg_match('/token=([a-f0-9]{64})/', $body, $m)) {
        throw new RuntimeException('Could not extract reset token from queued email.');
    }
    return $m[1];
}

echo "==============================================================================\n";
echo " Admin Password Policy Tests (database: {$dbName})\n";
echo "==============================================================================\n";

/* ---------------------------------------------------------------------------
 * Seed a temporary administrator
 * ------------------------------------------------------------------------- */
$adminEmail = 'admin_policy_' . bin2hex(random_bytes(4)) . '@test.local';
$createdEmails[] = $adminEmail;
$pdo->prepare("
    INSERT INTO users (role, first_name, last_name, email, password_hash, status, created_at, updated_at)
    VALUES ('admin', 'Policy', 'Tester', :email, :hash, 'active', NOW(), NOW())
")->execute([':email' => $adminEmail, ':hash' => password_hash('OriginalAdminPass123!', PASSWORD_DEFAULT)]);
$adminId = (int)$pdo->lastInsertId();
$createdUserIds = [$adminId];

/* ---------------------------------------------------------------------------
 * Scenario 1: shared policy rejects weak passwords
 * ------------------------------------------------------------------------- */
echo "\nScenario 1: shared password policy\n";

$weak = 'Qvbx7392'; // 8 chars, letters+digits, not common -> passes the old 8-char rule
$policyError = CustomerAuthService::validatePasswordPolicy($weak, $adminEmail);
check(
    $policyError !== null,
    'Shared policy rejects an 8-character password (' . var_export($policyError, true) . ')'
);
check(
    CustomerAuthService::validatePasswordPolicy('StrongTempAdmin99!', $adminEmail) === null,
    'Shared policy accepts a strong 19-character password'
);

/* ---------------------------------------------------------------------------
 * Scenario 2: admin reset flow enforces the shared policy
 * ------------------------------------------------------------------------- */
echo "\nScenario 2: PasswordResetService::reset() policy enforcement\n";

$weakToken = request_reset_token($pdo, $adminEmail, $ip);
$weakResetOk = PasswordResetService::reset($weakToken, $weak);
check(
    $weakResetOk === false,
    'Admin password reset with an 8-character password is rejected (pre-fix: accepted, ok=' .
        var_export($weakResetOk, true) . ')'
);

$stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id');
$stmt->execute([':id' => $adminId]);
check(
    password_verify('OriginalAdminPass123!', (string)$stmt->fetchColumn()),
    'Account password unchanged after rejected weak reset'
);

$strongToken = request_reset_token($pdo, $adminEmail, $ip);
$strongResetOk = PasswordResetService::reset($strongToken, 'StrongTempAdmin99!');
check($strongResetOk === true, 'Admin password reset with a strong password succeeds');

$stmt->execute([':id' => $adminId]);
check(
    password_verify('StrongTempAdmin99!', (string)$stmt->fetchColumn()),
    'Account password updated after accepted strong reset'
);

/* ---------------------------------------------------------------------------
 * Scenario 3: admin profile self-service password change enforces the policy
 * ------------------------------------------------------------------------- */
echo "\nScenario 3: public/admin/profile.php change_password policy enforcement\n";

// AdminAuthService::login only accepts accounts holding an admin role row.
$pdo->prepare('INSERT INTO user_roles (user_id, role, assigned_at) VALUES (:uid, :role, NOW())')
    ->execute([':uid' => $adminId, 'role' => 'admin']);

$jar = sys_get_temp_dir() . '/shopwise_admin_policy_' . bin2hex(random_bytes(6)) . '.cookie';
check(admin_login($jar, $adminEmail, 'StrongTempAdmin99!'), 'Temporary administrator signs in to /admin');

$profile = admin_http('GET', $BASE_URL . '/admin/profile.php', $jar);
$csrf = admin_csrf($profile['body']);
check($profile['status'] === 200 && $csrf !== '', 'Profile page renders (HTTP 200) with a CSRF token');

// 3a. An 8-character password passes the old rule but must be refused now.
$weakPost = [
    'action'              => 'change_password',
    'current_password'    => 'StrongTempAdmin99!',
    'new_password'        => 'Qvbx7392',
    'password_confirmation' => 'Qvbx7392',
];
$res = admin_http('POST', $BASE_URL . '/admin/profile.php', $jar, ['_csrf_token' => $csrf] + $weakPost);
check(
    str_contains($res['body'], 'at least 10 characters'),
    'Profile change with an 8-character password is refused (pre-fix: accepted; status=' . $res['status'] . ')'
);
$stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id');
$stmt->execute([':id' => $adminId]);
check(
    password_verify('StrongTempAdmin99!', (string)$stmt->fetchColumn()),
    'Account password unchanged after refused weak profile change'
);

// 3b. A strong password still requires the correct current password.
$profile = admin_http('GET', $BASE_URL . '/admin/profile.php', $jar);
$csrf = admin_csrf($profile['body']);
$res = admin_http('POST', $BASE_URL . '/admin/profile.php', $jar, ['_csrf_token' => $csrf] + [
    'action'                => 'change_password',
    'current_password'      => 'WrongCurrentPass123!',
    'new_password'          => 'ProfileStrong99!',
    'password_confirmation' => 'ProfileStrong99!',
]);
check(
    str_contains($res['body'], 'entered incorrectly'),
    'Profile change with the wrong current password is refused (status=' . $res['status'] . ')'
);
$stmt->execute([':id' => $adminId]);
check(
    password_verify('StrongTempAdmin99!', (string)$stmt->fetchColumn()),
    'Account password unchanged after refused wrong-current change'
);

// 3c. Strong password + correct current password succeeds.
$profile = admin_http('GET', $BASE_URL . '/admin/profile.php', $jar);
$csrf = admin_csrf($profile['body']);
$res = admin_http('POST', $BASE_URL . '/admin/profile.php', $jar, ['_csrf_token' => $csrf] + [
    'action'                => 'change_password',
    'current_password'      => 'StrongTempAdmin99!',
    'new_password'          => 'ProfileStrong99!',
    'password_confirmation' => 'ProfileStrong99!',
]);
check($res['status'] === 302, 'Profile change with a strong password and correct current password succeeds (status=' . $res['status'] . ')');
$stmt->execute([':id' => $adminId]);
check(
    password_verify('ProfileStrong99!', (string)$stmt->fetchColumn()),
    'Account password updated after accepted profile change'
);

@unlink($jar);

/* ---------------------------------------------------------------------------
 * Cleanup
 * ------------------------------------------------------------------------- */
$inIds = implode(',', array_map('intval', $createdUserIds));
$quotedList = implode(',', array_map(fn($e) => $pdo->quote($e), $createdEmails));

$pdo->exec("DELETE FROM password_resets WHERE user_id IN ({$inIds})");
$pdo->exec("DELETE FROM user_roles WHERE user_id IN ({$inIds})");
$pdo->exec("DELETE FROM users WHERE id IN ({$inIds})");
$pdo->exec("DELETE FROM email_queue WHERE to_email IN ({$quotedList})");
$pdo->exec("DELETE FROM audit_log WHERE id > {$startAuditId}");
$identList = implode(',', array_map(fn($e) => $pdo->quote('password_reset:' . $e), $createdEmails));
$pdo->exec("DELETE FROM login_attempts WHERE identifier IN ({$identList})");
$loginList = implode(',', array_map(fn($e) => $pdo->quote($e), $createdEmails));
$pdo->exec("DELETE FROM login_attempts WHERE identifier IN ({$loginList})");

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
