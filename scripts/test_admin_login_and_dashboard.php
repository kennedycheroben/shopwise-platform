<?php
/**
 * ShopWise Platform - Admin Blank Page, Login, Session & Dashboard Regression Tests
 *
 * Verifies over real HTTP (with output_buffering=0 to match production):
 *  - bootstrap emits zero bytes (no stray whitespace before <?php)
 *  - unauthenticated /admin/ redirects (302) to /admin/login.php
 *  - unauthenticated /admin/login.php returns HTTP 200 with valid HTML, CSRF token, and asset URLs
 *  - invalid credentials are rejected
 *  - inactive administrators and non-admin customers cannot log in or access admin pages
 *  - valid administrator credentials authenticate, persist session cookies, and reach /admin/
 *  - authorized administrators can navigate to protected admin pages (/admin/orders/, /admin/products/)
 *  - login redirects (return param + open-redirect protection) work correctly
 *  - fatal/uncaught errors render a non-empty 500 error page rather than a blank screen
 *
 * Run with: SHOPWISE_CONFIG=testing php scripts/test_admin_login_and_dashboard.php
 * Only ever touches a database whose name ends with "_test".
 */

putenv('SHOPWISE_CONFIG=testing');
$_SERVER['SHOPWISE_CONFIG'] = 'testing';

ob_start();
require_once __DIR__ . '/../app/bootstrap.php';
$bootstrapOutput = ob_get_clean();

use App\Database\Database;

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

$passed = 0;
$failed = 0;
$failures = [];

function pass(string $m): void
{
    global $passed;
    $passed++;
    echo "  [PASS] {$m}\n";
}

function fail(string $m): void
{
    global $failed, $failures;
    $failed++;
    $failures[] = $m;
    echo "  [FAIL] {$m}\n";
}

function check(bool $ok, string $m): void
{
    $ok ? pass($m) : fail($m);
}

/**
 * Find an available TCP port on 127.0.0.1.
 */
function find_free_port(): int
{
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock === false) {
        return 18099;
    }
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    $parts = explode(':', (string)$name);
    return (int)end($parts);
}

/**
 * Perform an HTTP request using cURL without following redirects.
 *
 * @return array{status:int, headers:string, body:string, error:string}
 */
function http_request(string $method, string $url, string $jar, array $fields = []): array
{
    $ch = curl_init($url);
    $respHeaders = '';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEJAR      => $jar,
        CURLOPT_COOKIEFILE     => $jar,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HEADERFUNCTION => static function ($ch, $header) use (&$respHeaders) {
            $respHeaders .= $header;
            return strlen($header);
        },
    ]);
    if (strtoupper($method) === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
    }
    $body = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    return ['status' => $status, 'headers' => $respHeaders, 'body' => $body, 'error' => $err];
}

function extract_csrf(string $html): ?string
{
    if (preg_match('/name=["\']_csrf_token["\']\s+value=["\']([a-f0-9]+)["\']/i', $html, $m)) {
        return $m[1];
    }
    return null;
}

function extract_header(string $headers, string $name): ?string
{
    if (preg_match('/^' . preg_quote($name, '/') . ':\s*(.+)$/im', $headers, $m)) {
        return trim($m[1]);
    }
    return null;
}

/**
 * Rewrite an absolute redirect Location back to our ephemeral 127.0.0.1:PORT server.
 */
function normalize_local_url(string $location, string $base): string
{
    $parsed = parse_url($location);
    $path = $parsed['path'] ?? '/';
    $publicPos = strpos($path, '/public');
    if ($publicPos !== false) {
        $path = substr($path, $publicPos + 7) ?: '/';
    }
    $query = isset($parsed['query']) ? ('?' . $parsed['query']) : '';
    return rtrim($base, '/') . $path . $query;
}

echo "==============================================================================\n";
echo " ShopWise Kenya - Admin Login & Dashboard Regression Tests ({$dbName})\n";
echo "==============================================================================\n\n";

// 1. Bootstrap stray-output check
echo "1. Bootstrap & stray-output isolation\n";
check($bootstrapOutput === '', 'app/bootstrap.php emits 0 bytes of output when included');
$autoloadRaw = (string)file_get_contents(__DIR__ . '/../vendor/autoload.php');
check(str_starts_with($autoloadRaw, '<?php'), 'vendor/autoload.php starts cleanly with <?php (no leading whitespace or BOM)');

// Start an isolated PHP built-in server with output_buffering=0 (matching production)
$port = find_free_port();
$base = "http://127.0.0.1:{$port}";
$publicDir = realpath(__DIR__ . '/../public');
$phpBin = PHP_BINARY;
$cmd = [
    $phpBin,
    '-d', 'output_buffering=0',
    '-d', 'display_errors=0',
    '-S', "127.0.0.1:{$port}",
    '-t', $publicDir,
];
$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
];
$serverProc = proc_open($cmd, $descriptors, $pipes, dirname(__DIR__));
if (!is_resource($serverProc)) {
    fwrite(STDERR, "FATAL: Unable to start PHP built-in server.\n");
    exit(1);
}
register_shutdown_function(static function () use ($serverProc, $pipes): void {
    foreach ($pipes as $p) {
        if (is_resource($p)) {
            @fclose($p);
        }
    }
    if (is_resource($serverProc)) {
        @proc_terminate($serverProc);
        @proc_close($serverProc);
    }
});

// Wait briefly for server socket to listen
$ready = false;
for ($i = 0; $i < 30; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($fp !== false) {
        fclose($fp);
        $ready = true;
        break;
    }
    usleep(100000);
}
check($ready, "Ephemeral PHP server (output_buffering=0) is listening on {$base}");

$tmpDir = sys_get_temp_dir() . '/shopwise_admin_test_' . bin2hex(random_bytes(6));
@mkdir($tmpDir, 0755, true);

// Create disposable test users in shopwise_test
$runId = bin2hex(random_bytes(4));
$password = 'TestAdmin!Pass2026';
$hash = password_hash($password, PASSWORD_DEFAULT);

$adminEmail = "admin_test_{$runId}@shopwise.test";
$inactiveEmail = "inactive_admin_{$runId}@shopwise.test";
$customerEmail = "customer_test_{$runId}@shopwise.test";

$insertUser = $pdo->prepare('
    INSERT INTO users (role, first_name, last_name, email, password_hash, status)
    VALUES (:role, :first, :last, :email, :hash, :status)
');

$insertUser->execute([
    ':role' => 'super_admin', ':first' => 'Test', ':last' => 'Admin',
    ':email' => $adminEmail, ':hash' => $hash, ':status' => 'active',
]);
$adminId = (int)$pdo->lastInsertId();

$insertUser->execute([
    ':role' => 'super_admin', ':first' => 'Inactive', ':last' => 'Admin',
    ':email' => $inactiveEmail, ':hash' => $hash, ':status' => 'inactive',
]);
$inactiveId = (int)$pdo->lastInsertId();

$insertUser->execute([
    ':role' => 'customer', ':first' => 'Regular', ':last' => 'Customer',
    ':email' => $customerEmail, ':hash' => $hash, ':status' => 'active',
]);
$customerId = (int)$pdo->lastInsertId();

// Ensure user_roles rows exist if table exists
$hasUserRoles = (bool)$pdo->query("SHOW TABLES LIKE 'user_roles'")->fetchColumn();

register_shutdown_function(static function () use ($pdo, $adminId, $inactiveId, $customerId, $adminEmail, $inactiveEmail, $customerEmail, $hasUserRoles, $tmpDir): void {
    if ($hasUserRoles) {
        $pdo->prepare('DELETE FROM user_roles WHERE user_id IN (?, ?, ?)')->execute([$adminId, $inactiveId, $customerId]);
    }
    $pdo->prepare('DELETE FROM login_attempts WHERE identifier IN (?, ?, ?)')->execute([$adminEmail, $inactiveEmail, $customerEmail]);
    $pdo->prepare('DELETE FROM users WHERE id IN (?, ?, ?)')->execute([$adminId, $inactiveId, $customerId]);
    @array_map('unlink', glob($tmpDir . '/*') ?: []);
    @rmdir($tmpDir);
});

if ($hasUserRoles) {
    $pdo->prepare('INSERT IGNORE INTO user_roles (user_id, role) VALUES (:uid, :role)')
        ->execute([':uid' => $adminId, ':role' => 'super_admin']);
    $pdo->prepare('INSERT IGNORE INTO user_roles (user_id, role) VALUES (:uid, :role)')
        ->execute([':uid' => $inactiveId, ':role' => 'super_admin']);
    $pdo->prepare('INSERT IGNORE INTO user_roles (user_id, role) VALUES (:uid, :role)')
        ->execute([':uid' => $customerId, ':role' => 'customer']);
}

// 2. Unauthenticated /admin/ redirect & /admin/login.php rendering
echo "\n2. Unauthenticated admin & login page rendering (output_buffering=0)\n";
$anonJar = $tmpDir . '/anon.cookies';
$resAdmin = http_request('GET', "{$base}/admin/", $anonJar);
check($resAdmin['status'] === 302, 'Unauthenticated GET /admin/ returns HTTP 302 (not 200 blank page)');
$loc = extract_header($resAdmin['headers'], 'Location') ?? '';
check(str_contains($loc, '/admin/login.php'), 'Unauthenticated GET /admin/ redirects to /admin/login.php');

$resLogin = http_request('GET', "{$base}/admin/login.php", $anonJar);
check($resLogin['status'] === 200, 'Unauthenticated GET /admin/login.php returns HTTP 200');
check(str_starts_with($resLogin['body'], '<!DOCTYPE html>'), 'Login page starts cleanly with <!DOCTYPE html> (no leading whitespace)');
check(str_contains($resLogin['body'], '<form') && str_contains($resLogin['body'], 'name="email"') && str_contains($resLogin['body'], 'name="password"'), 'Login page renders email and password form fields');
$csrf = extract_csrf($resLogin['body']);
check($csrf !== null && strlen($csrf) >= 32, 'Login page generates a valid CSRF token');
check(stripos($resAdmin['headers'], 'Set-Cookie: PHPSESSID=') !== false, 'Session initialization sets PHPSESSID cookie on first request');
check(
    str_contains($resLogin['body'], 'admin/assets/css/main.css') &&
    str_contains($resLogin['body'], 'assets/brand/shopwise-platform-mark.svg'),
    'Login page generates expected asset URLs'
);

// 3. Invalid credentials, inactive admin, and customer rejection
echo "\n3. Authentication security controls\n";
$resBad = http_request('POST', "{$base}/admin/login.php", $anonJar, [
    '_csrf_token' => $csrf,
    'email'       => $adminEmail,
    'password'    => 'WrongPassword!123',
    'return'      => '/admin/',
]);
check($resBad['status'] === 200 && str_contains($resBad['body'], 'do not grant access'), 'Invalid password is rejected with safe error message');

$csrf2 = extract_csrf($resBad['body']) ?? $csrf;
$resInactive = http_request('POST', "{$base}/admin/login.php", $anonJar, [
    '_csrf_token' => $csrf2,
    'email'       => $inactiveEmail,
    'password'    => $password,
    'return'      => '/admin/',
]);
check($resInactive['status'] === 200 && str_contains($resInactive['body'], 'do not grant access'), 'Inactive administrator cannot log in');

$csrf3 = extract_csrf($resInactive['body']) ?? $csrf2;
$resCust = http_request('POST', "{$base}/admin/login.php", $anonJar, [
    '_csrf_token' => $csrf3,
    'email'       => $customerEmail,
    'password'    => $password,
    'return'      => '/admin/',
]);
check($resCust['status'] === 200 && str_contains($resCust['body'], 'do not grant access'), 'Customer without administrative role cannot log in to admin');

// 4. Valid administrator login, session persistence, and dashboard access
echo "\n4. Valid administrator login, session persistence & dashboard access\n";
$adminJar = $tmpDir . '/admin.cookies';
$loginPage = http_request('GET', "{$base}/admin/login.php?return=%2Fadmin%2F", $adminJar);
$adminCsrf = extract_csrf($loginPage['body']) ?? '';
$resLoginOk = http_request('POST', "{$base}/admin/login.php", $adminJar, [
    '_csrf_token' => $adminCsrf,
    'email'       => $adminEmail,
    'password'    => $password,
    'return'      => '/admin/',
]);
check($resLoginOk['status'] === 302, 'Valid administrator login returns HTTP 302 redirect');
$loginRedirectLoc = extract_header($resLoginOk['headers'], 'Location') ?? '';
check(str_contains($loginRedirectLoc, '/admin/'), 'Valid administrator login redirects to /admin/');

$resDash = http_request('GET', normalize_local_url($loginRedirectLoc, $base), $adminJar);
check($resDash['status'] === 200, 'Authenticated administrator reaches /admin/ dashboard with HTTP 200');
check(str_contains($resDash['body'], 'Dashboard') && str_contains($resDash['body'], '<!DOCTYPE html>'), 'Dashboard renders full HTML layout');

$resOrders = http_request('GET', "{$base}/admin/orders/", $adminJar);
check($resOrders['status'] === 200 && str_contains($resOrders['body'], 'Orders'), 'Authenticated administrator can access /admin/orders/');

$resProducts = http_request('GET', "{$base}/admin/products/", $adminJar);
check($resProducts['status'] === 200 && str_contains($resProducts['body'], 'Products'), 'Authenticated administrator can access /admin/products/');

// 5. Open-redirect protection on return parameter
echo "\n5. Open-redirect protection & error handling\n";
$evilJar = $tmpDir . '/evil.cookies';
$evilLogin = http_request('GET', "{$base}/admin/login.php?return=" . rawurlencode('https://evil.example/phish'), $evilJar);
$evilCsrf = extract_csrf($evilLogin['body']) ?? '';
$resEvilPost = http_request('POST', "{$base}/admin/login.php", $evilJar, [
    '_csrf_token' => $evilCsrf,
    'email'       => $adminEmail,
    'password'    => $password,
    'return'      => 'https://evil.example/phish',
]);
$evilLoc = extract_header($resEvilPost['headers'], 'Location') ?? '';
check($resEvilPost['status'] === 302 && !str_contains($evilLoc, 'evil.example'), 'External return URL is rejected and falls back safely to /admin/');

// 6. Fatal/exception error page handling (non-empty 500 response)
$probeScript = $publicDir . '/_error_probe_' . $runId . '.php';
file_put_contents($probeScript, "<?php\nrequire dirname(__DIR__) . '/app/bootstrap.php';\nthrow new RuntimeException('Simulated dashboard failure');\n");
register_shutdown_function(static function () use ($probeScript): void {
    @unlink($probeScript);
});
$resErr = http_request('GET', "{$base}/" . basename($probeScript), $anonJar);
@unlink($probeScript);
check($resErr['status'] === 500 && strlen(trim($resErr['body'])) > 0, 'Uncaught exception returns HTTP 500 with diagnostic/fallback HTML (never a blank 200 page)');

echo "\n==============================================================================\n";
echo " Summary: {$passed} passed, {$failed} failed\n";
echo "==============================================================================\n";

if ($failed > 0) {
    foreach ($failures as $f) {
        echo "  FAILED: {$f}\n";
    }
    exit(1);
}
exit(0);
