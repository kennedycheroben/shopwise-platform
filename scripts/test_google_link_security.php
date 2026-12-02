<?php
/**
 * ShopWise Platform - Google Account Linking Security Tests
 *
 * Reproduces and guards against the account pre-hijacking defect:
 *  - A local account registered with an attacker-chosen password must not keep
 *    that password after the real mailbox owner links Google sign-in.
 *  - Accounts linked before the fix (google_id set, password retained) have the
 *    retained password removed on their next Google sign-in.
 *  - Linking still establishes a working customer session (no regression).
 *  - Invalid OAuth state is refused without touching the account.
 *
 * The Google token/JWKS endpoints are replaced with a local mock (testing mode
 * only) so no external requests are ever made.
 *
 * Run with:  SHOPWISE_CONFIG=testing php scripts/test_google_link_security.php
 * It only ever touches a database whose name ends with "_test".
 */

require_once __DIR__ . '/../app/bootstrap.php';

use App\Database\Database;
use App\Services\CustomerAuthService;
use App\Services\GoogleAuthService;
use App\Services\HttpClientInterface;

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

// XAMPP's PHP has no default openssl.cnf; RSA key generation fails without it.
// Re-exec once with OPENSSL_CONF pointed at XAMPP's bundled config if needed.
if (!getenv('OPENSSL_CONF') && !getenv('SHOPWISE_OPENSSL_REEXEC')) {
    foreach ([
        dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf',
        dirname(PHP_BINARY) . '/extras/openssl/openssl.cnf',
    ] as $cnf) {
        if (is_file($cnf)) {
            $env = array_merge(getenv(), [
                'OPENSSL_CONF' => $cnf,
                'SHOPWISE_OPENSSL_REEXEC' => '1',
            ]);
            $cmd = [PHP_BINARY, __FILE__];
            $proc = proc_open($cmd, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, null, $env);
            if (is_resource($proc)) {
                exit(proc_close($proc));
            }
            break;
        }
    }
}

// The test signs its own ID tokens, so resolvable client credentials are required.
if (GoogleAuthService::getClientId() === '') {
    putenv('GOOGLE_CLIENT_ID=shopwise-test-client-id');
    $_ENV['GOOGLE_CLIENT_ID'] = 'shopwise-test-client-id';
}
if (GoogleAuthService::getClientSecret() === '') {
    putenv('GOOGLE_CLIENT_SECRET=shopwise-test-client-secret');
    $_ENV['GOOGLE_CLIENT_SECRET'] = 'shopwise-test-client-secret';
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

// ---------------------------------------------------------------------------
// Local RSA key + JWKS/ID-token mock (no network I/O ever leaves the machine)
// ---------------------------------------------------------------------------

$b64url = static function (string $bin): string {
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
};

$privateKey = openssl_pkey_new([
    'private_key_bits' => 2048,
    'private_key_type' => OPENSSL_KEYTYPE_RSA,
]);
if ($privateKey === false) {
    fwrite(STDERR, "FATAL: unable to generate RSA key for test.\n");
    exit(1);
}
$keyDetails = openssl_pkey_get_details($privateKey);
$testJwk = [
    'kty' => 'RSA',
    'kid' => 'shopwise-test-key',
    'n'   => $b64url($keyDetails['rsa']['n']),
    'e'   => $b64url($keyDetails['rsa']['e']),
];

$makeIdToken = static function (array $claims) use ($privateKey, $testJwk, $b64url): string {
    $header = $b64url(json_encode(['alg' => 'RS256', 'kid' => $testJwk['kid']]));
    $payload = $b64url(json_encode($claims));
    $signed = "{$header}.{$payload}";
    if (!openssl_sign($signed, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('openssl_sign failed');
    }
    return $signed . '.' . $b64url($signature);
};

class GoogleOAuthMockClient implements HttpClientInterface
{
    public static array $jwk = [];
    public static string $idToken = '';
    public static string $sub = '';

    public function get(string $url, array $headers = []): array
    {
        if ($url === GoogleAuthService::JWKS_ENDPOINT) {
            return [
                'status'  => 200,
                'body'    => json_encode(['keys' => [self::$jwk]]),
                'headers' => [],
            ];
        }
        return ['status' => 404, 'body' => 'not found', 'headers' => []];
    }

    public function post(string $url, array|string $data = [], array $headers = []): array
    {
        if ($url === GoogleAuthService::TOKEN_ENDPOINT) {
            return [
                'status'  => 200,
                'body'    => json_encode(['id_token' => self::$idToken, 'access_token' => 'mock-access-token']),
                'headers' => [],
            ];
        }
        return ['status' => 400, 'body' => 'bad request', 'headers' => []];
    }
}

GoogleOAuthMockClient::$jwk = $testJwk;
GoogleAuthService::setHttpClient(new GoogleOAuthMockClient());

/**
 * Seed the OAuth state exactly the way generateAuthUrl() does, then return it.
 */
function seed_oauth_state(): string
{
    GoogleAuthService::generateAuthUrl('/account');
    return (string)$_SESSION[GoogleAuthService::STATE_SESSION_KEY]['state'];
}

$runCallback = static function (string $state, array $claims) use ($makeIdToken): array {
    GoogleOAuthMockClient::$idToken = $makeIdToken($claims);
    return GoogleAuthService::handleCallback(['state' => $state, 'code' => 'mock-auth-code'], '127.0.0.1');
};

$makeClaims = static function (string $sub, string $email): array {
    return [
        'iss'            => 'https://accounts.google.com',
        'aud'            => GoogleAuthService::getClientId(),
        'sub'            => $sub,
        'email'          => $email,
        'email_verified' => true,
        'given_name'     => 'Test',
        'family_name'    => 'User',
        'nonce'          => (string)$_SESSION[GoogleAuthService::STATE_SESSION_KEY]['nonce'],
        'iat'            => time(),
        'exp'            => time() + 3600,
    ];
};

$fetchUser = static function (int $id) use ($pdo): ?array {
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
};

$createdUserIds = [];
$createdEmails = [];
$startAuditId = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM audit_log')->fetchColumn();

echo "==============================================================================\n";
echo " Google Account Linking Security Tests (database: {$dbName})\n";
echo "==============================================================================\n";

// ---------------------------------------------------------------------------
// Scenario 1: unverified local account with an attacker-known password
//             (account pre-hijacking)
// ---------------------------------------------------------------------------
echo "\nScenario 1: Google link of an unverified local account\n";

$victimEmail = 'glink_victim_' . bin2hex(random_bytes(4)) . '@example.com';
$attackerPassword = 'AttackerKnownPass1!';
$pdo->prepare("
    INSERT INTO users (role, first_name, last_name, email, phone, password_hash, status, created_at, updated_at)
    VALUES ('customer', 'Pre', 'Hijack', :email, NULL, :hash, 'active', NOW(), NOW())
")->execute([':email' => $victimEmail, ':hash' => password_hash($attackerPassword, PASSWORD_DEFAULT)]);
$victimId = (int)$pdo->lastInsertId();
$createdUserIds[] = $victimId;
$createdEmails[] = $victimEmail;

$state = seed_oauth_state();
$claims = $makeClaims('sub-victim-google-1', $victimEmail);
$result = $runCallback($state, $claims);

check(($result[0] ?? false) === true, 'Google sign-in/link succeeds for the mailbox owner (' . ($result[1]['message'] ?? $result[1] ?? 'unknown error') . ')');

$victim = $fetchUser($victimId);
check($victim !== null, 'Linked account row still exists');
check((string)$victim['google_id'] === 'sub-victim-google-1', 'google_id was linked to the account');
check(!empty($victim['email_verified_at']), 'email_verified_at was established via Google verification');
check(
    $victim['password_hash'] === null,
    'Attacker-known local password was REMOVED on Google link (pre-fix: password retained)'
);
check(
    $victim['password_hash'] === null || !password_verify($attackerPassword, (string)$victim['password_hash']),
    'Old local password no longer verifies against the account'
);
check(
    isset($_SESSION[CustomerAuthService::SESSION_KEY]) &&
        (int)$_SESSION[CustomerAuthService::SESSION_KEY]['id'] === $victimId,
    'Mailbox owner was signed in with a regenerated session'
);

// ---------------------------------------------------------------------------
// Scenario 2: account linked BEFORE the fix (google_id set, password retained)
// ---------------------------------------------------------------------------
echo "\nScenario 2: next Google sign-in of a pre-fix linked account with a retained password\n";

unset($_SESSION[CustomerAuthService::SESSION_KEY]);
$legacyEmail = 'glink_legacy_' . bin2hex(random_bytes(4)) . '@example.com';
$legacyPassword = 'LegacyRetainedPass1!';
$pdo->prepare("
    INSERT INTO users (role, first_name, last_name, email, phone, password_hash, google_id, email_verified_at, status, created_at, updated_at)
    VALUES ('customer', 'Legacy', 'Linked', :email, NULL, :hash, 'sub-legacy-google-1', NOW(), 'active', NOW(), NOW())
")->execute([':email' => $legacyEmail, ':hash' => password_hash($legacyPassword, PASSWORD_DEFAULT)]);
$legacyId = (int)$pdo->lastInsertId();
$createdUserIds[] = $legacyId;
$createdEmails[] = $legacyEmail;

$state = seed_oauth_state();
$claims = $makeClaims('sub-legacy-google-1', $legacyEmail);
$result = $runCallback($state, $claims);

check(($result[0] ?? false) === true, 'Existing Google-linked account signs in successfully');
$legacy = $fetchUser($legacyId);
check($legacy !== null, 'Pre-fix linked account row still exists');
check(
    $legacy['password_hash'] === null,
    'Retained password from pre-fix linking was REMOVED on next Google sign-in'
);
check(
    isset($_SESSION[CustomerAuthService::SESSION_KEY]) &&
        (int)$_SESSION[CustomerAuthService::SESSION_KEY]['id'] === $legacyId,
    'Pre-fix linked user received a valid session'
);

// ---------------------------------------------------------------------------
// Scenario 3: invalid OAuth state must be refused without account changes
// ---------------------------------------------------------------------------
echo "\nScenario 3: invalid OAuth state\n";

unset($_SESSION[CustomerAuthService::SESSION_KEY]);
$refuseEmail = 'glink_refused_' . bin2hex(random_bytes(4)) . '@example.com';
$refusePassword = 'RefusedPass1!';
$pdo->prepare("
    INSERT INTO users (role, first_name, last_name, email, phone, password_hash, status, created_at, updated_at)
    VALUES ('customer', 'State', 'Refused', :email, NULL, :hash, 'active', NOW(), NOW())
")->execute([':email' => $refuseEmail, ':hash' => password_hash($refusePassword, PASSWORD_DEFAULT)]);
$refuseId = (int)$pdo->lastInsertId();
$createdUserIds[] = $refuseId;
$createdEmails[] = $refuseEmail;

$state = seed_oauth_state();
$claims = $makeClaims('sub-refused-google-1', $refuseEmail);
$result = GoogleAuthService::handleCallback(['state' => 'tampered-state-value', 'code' => 'mock-auth-code'], '127.0.0.1');

check(($result[0] ?? true) === false, 'Callback with tampered state is refused');
$refused = $fetchUser($refuseId);
check((string)$refused['google_id'] === '', 'Refused attempt did not link google_id');
check(!empty($refused['password_hash']) && password_verify($refusePassword, (string)$refused['password_hash']),
    'Refused attempt left the password untouched');

// ---------------------------------------------------------------------------
// Cleanup
// ---------------------------------------------------------------------------
$inIds = implode(',', array_map('intval', $createdUserIds));
if ($inIds !== '') {
    $pdo->exec("DELETE FROM email_queue WHERE to_email IN ('" . implode("','", $createdEmails) . "')");
    $pdo->exec("DELETE FROM users WHERE id IN ({$inIds})");
}
$pdo->exec("DELETE FROM audit_log WHERE id > {$startAuditId}");
$pdo->exec("DELETE FROM login_attempts WHERE identifier IN ('" . implode("','", $createdEmails) . "')");
GoogleAuthService::resetHttpClient();
unset($_SESSION[GoogleAuthService::STATE_SESSION_KEY], $_SESSION[CustomerAuthService::SESSION_KEY]);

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
