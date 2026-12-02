<?php
/**
 * ShopWise Platform - Staff Multi-Role Preservation Tests
 *
 * Reproduces and guards against B2: editing a staff member through the
 * single-primary-role admin form must not silently delete that user's other
 * roles (users.role + user_roles must stay consistent).
 *
 * Run with:  SHOPWISE_CONFIG=testing php scripts/test_staff_role_preservation.php
 * It only ever touches a database whose name ends with "_test".
 */

require_once __DIR__ . '/../app/bootstrap.php';

use App\Database\Database;
use App\Services\StaffService;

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
$startAuditId = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM audit_log')->fetchColumn();
$createdEmails = [];
$actorIsSeeded = false;

$actorId = (int)$pdo->query("
    SELECT id FROM users
    WHERE role IN ('super_admin', 'admin') AND status = 'active'
    ORDER BY (role = 'super_admin') DESC, id ASC
    LIMIT 1
")->fetchColumn();
$actorIsSeeded = false;
if ($actorId <= 0) {
    // Test databases may contain only customers; seed a throwaway super_admin actor.
    $actorEmail = 'staff_actor_' . bin2hex(random_bytes(4)) . '@test.local';
    $createdEmails[] = $actorEmail;
    $pdo->prepare("
        INSERT INTO users (role, first_name, last_name, email, password_hash, status, created_at, updated_at)
        VALUES ('super_admin', 'Temp', 'Actor', :email, :hash, 'active', NOW(), NOW())
    ")->execute([':email' => $actorEmail, ':hash' => password_hash('ActorPass123!', PASSWORD_DEFAULT)]);
    $actorId = (int)$pdo->lastInsertId();
    $actorIsSeeded = true;
    $pdo->prepare("
        INSERT INTO user_roles (user_id, role, assigned_at, assigned_by)
        VALUES (:id, 'super_admin', NOW(), NULL)
    ")->execute([':id' => $actorId]);
}
if ($actorId <= 0) {
    fwrite(STDERR, "FATAL: no active super_admin/admin actor found in test database.\n");
    exit(1);
}

$getRoles = static function (int $userId) use ($pdo): array {
    $stmt = $pdo->prepare('SELECT role FROM user_roles WHERE user_id = :id ORDER BY role');
    $stmt->execute([':id' => $userId]);
    return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
};

$getPrimary = static function (int $userId) use ($pdo): string {
    $stmt = $pdo->prepare('SELECT role FROM users WHERE id = :id');
    $stmt->execute([':id' => $userId]);
    return (string)$stmt->fetchColumn();
};

echo "==============================================================================\n";
echo " Staff Multi-Role Preservation Tests (database: {$dbName})\n";
echo "==============================================================================\n";

/* ---------------------------------------------------------------------------
 * Seed a staff member holding TWO roles
 * ------------------------------------------------------------------------- */
echo "\nScenario: single-role-form edit of a multi-role staff member\n";

$staffEmail = 'staff_roles_' . bin2hex(random_bytes(4)) . '@test.local';
$pdo->prepare("
    INSERT INTO users (role, first_name, last_name, email, password_hash, status, created_at, updated_at)
    VALUES ('orders_manager', 'Multi', 'Role', :email, :hash, 'active', NOW(), NOW())
")->execute([':email' => $staffEmail, ':hash' => password_hash('StaffPass123!', PASSWORD_DEFAULT)]);
$staffId = (int)$pdo->lastInsertId();

$pdo->prepare("
    INSERT INTO user_roles (user_id, role, assigned_at, assigned_by)
    VALUES (:id, 'orders_manager', NOW(), :actor)
")->execute([':id' => $staffId, ':actor' => $actorId]);
$pdo->prepare("
    INSERT INTO user_roles (user_id, role, assigned_at, assigned_by)
    VALUES (:id, 'inventory_manager', NOW(), :actor)
")->execute([':id' => $staffId, ':actor' => $actorId]);

check(
    $getRoles($staffId) === ['inventory_manager', 'orders_manager'],
    'Seeded staff member holds both roles'
);

/* ---------------------------------------------------------------------------
 * Edit via the single primary-role field (what the admin form submits)
 * ------------------------------------------------------------------------- */
try {
    StaffService::update(
        $staffId,
        ['first_name' => 'Multi', 'last_name' => 'Role', 'role' => 'orders_manager'],
        $actorId,
        $ip
    );
} catch (\Throwable $e) {
    fail('StaffService::update() threw: ' . $e->getMessage());
}

$rolesAfterEdit = $getRoles($staffId);
check(
    $rolesAfterEdit === ['inventory_manager', 'orders_manager'],
    'Secondary role preserved when editing with the single-role form (pre-fix: collapsed to [' .
        implode(', ', $rolesAfterEdit) . '])'
);
check($getPrimary($staffId) === 'orders_manager', 'Primary role column still correct after edit');

/* ---------------------------------------------------------------------------
 * Change the primary role; secondaries must survive the swap
 * ------------------------------------------------------------------------- */
try {
    StaffService::update(
        $staffId,
        ['first_name' => 'Multi', 'last_name' => 'Role', 'role' => 'finance_manager'],
        $actorId,
        $ip
    );
} catch (\Throwable $e) {
    fail('StaffService::update() (primary swap) threw: ' . $e->getMessage());
}

$rolesAfterSwap = $getRoles($staffId);
check(
    $rolesAfterSwap === ['finance_manager', 'inventory_manager'],
    'Primary swapped to finance_manager while inventory_manager survives (got [' .
        implode(', ', $rolesAfterSwap) . '])'
);
check($getPrimary($staffId) === 'finance_manager', 'users.role updated to the new primary role');

/* ---------------------------------------------------------------------------
 * Full role replacement via the explicit roles[] field must still work
 * ------------------------------------------------------------------------- */
try {
    StaffService::update(
        $staffId,
        ['first_name' => 'Multi', 'last_name' => 'Role', 'roles' => ['support_agent']],
        $actorId,
        $ip
    );
} catch (\Throwable $e) {
    fail('StaffService::update() (explicit roles[]) threw: ' . $e->getMessage());
}

$rolesAfterReplace = $getRoles($staffId);
check(
    $rolesAfterReplace === ['support_agent'],
    'Explicit roles[] submission still replaces the full role set (got [' .
        implode(', ', $rolesAfterReplace) . '])'
);

/* ---------------------------------------------------------------------------
 * Cleanup
 * ------------------------------------------------------------------------- */
$pdo->exec("DELETE FROM user_roles WHERE user_id = {$staffId}");
$pdo->exec("DELETE FROM users WHERE id = {$staffId}");
if ($actorIsSeeded) {
    $pdo->exec("DELETE FROM user_roles WHERE user_id = {$actorId}");
    $pdo->exec("DELETE FROM users WHERE id = {$actorId}");
}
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
