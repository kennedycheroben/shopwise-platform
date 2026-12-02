<?php
/**
 * ShopWise Platform - Regression tests for the additional quality fixes.
 *
 * Covers:
 *  - the cart exposes the applied coupon code so orders keep the discount
 *  - the wishlist query uses real variant columns and returns view keys
 *  - admin password recovery accepts every administrative role
 *  - editing staff details no longer invalidates their session
 *  - an order with an in-flight M-Pesa request cannot start a second STK push
 *
 * Run with:  SHOPWISE_CONFIG=testing php scripts/test_regression_fixes.php
 * It only ever touches a database whose name ends with "_test".
 */

require_once __DIR__ . '/../app/bootstrap.php';

use App\Database\Database;
use App\Services\AccountService;
use App\Services\CartService;
use App\Services\MpesaService;
use App\Services\PasswordResetService;
use App\Services\StaffService;
use App\Services\WishlistService;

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

$userIds = [];
$orderIds = [];
$cartIds = [];
$resetEmails = [];

$makeUser = static function (string $role, string $label, ?string $passwordChangedAt = null) use ($pdo, &$userIds): array {
    $email = strtolower($label) . '_reg_' . bin2hex(random_bytes(4)) . '@test.local';
    $stmt = $pdo->prepare("INSERT INTO users (role, first_name, last_name, email, password_hash, status, email_verified_at, password_changed_at)
                           VALUES (:role, :fn, 'Tester', :email, :hash, 'active', NOW(), :pca)");
    $stmt->execute([
        ':role'  => $role,
        ':fn'    => $label,
        ':email' => $email,
        ':hash'  => password_hash('Regression!2026', PASSWORD_DEFAULT),
        ':pca'   => $passwordChangedAt,
    ]);
    $id = (int)$pdo->lastInsertId();
    $userIds[] = $id;
    $pdo->prepare('INSERT INTO user_roles (user_id, role, assigned_at) VALUES (:uid, :role, NOW())')
        ->execute([':uid' => $id, ':role' => $role]);
    return ['id' => $id, 'email' => $email];
};

try {
    echo "==============================================================================\n";
    echo " ShopWise Kenya - Regression Fix Tests ({$dbName})\n";
    echo "==============================================================================\n\n";

    $customer = $makeUser('customer', 'Customer');
    $superAdmin = $makeUser('super_admin', 'Super');
    $finance = $makeUser('finance_manager', 'Finance');
    $staff = $makeUser('staff', 'Staff', '2020-01-01 00:00:00');

    // ---------------------------------------------------------------------
    // 1. Coupon survives from cart preview to order creation
    // ---------------------------------------------------------------------
    echo "1. Coupon propagation\n";
    $variant = $pdo->query("
        SELECT pv.id, pv.product_id, pv.stock_qty, COALESCE(pv.price_override, p.base_price) AS price
        FROM product_variants pv
        JOIN products p ON p.id = pv.product_id
        WHERE pv.is_active = 1 AND pv.stock_qty > 0 AND p.is_active = 1
        ORDER BY pv.id ASC
        LIMIT 1
    ")->fetch(PDO::FETCH_ASSOC);
    if (!$variant) {
        throw new RuntimeException('No purchasable variant found in test database.');
    }

    $token = bin2hex(random_bytes(32));
    $pdo->prepare("INSERT INTO carts (user_id, session_token, coupon_code, created_at, updated_at) VALUES (:uid, :token, 'WELCOME10', NOW(), NOW())")
        ->execute([':uid' => $customer['id'], ':token' => $token]);
    $cartId = (int)$pdo->lastInsertId();
    $cartIds[] = $cartId;
    $pdo->prepare('INSERT INTO cart_items (cart_id, variant_id, quantity, created_at, updated_at) VALUES (:cid, :vid, 5, NOW(), NOW())')
        ->execute([':cid' => $cartId, ':vid' => (int)$variant['id']]);

    $cart = (new CartService($pdo, $token))->getCartDetails();
    check(($cart['coupon_code'] ?? null) === 'WELCOME10', 'Cart details expose the applied coupon_code.');
    check((float)($cart['discount'] ?? 0) > 0, 'Cart preview still applies the coupon discount.');
    check(($cart['coupon']['code'] ?? null) === 'WELCOME10', 'Cart preview keeps the coupon metadata.');

    // An invalid coupon must not leak into order creation.
    $pdo->prepare("UPDATE carts SET coupon_code = 'DOES-NOT-EXIST' WHERE id = :id")->execute([':id' => $cartId]);
    $invalidCart = (new CartService($pdo, $token))->getCartDetails();
    check(($invalidCart['coupon_code'] ?? null) === null, 'Invalid coupon is cleared instead of being passed to the order.');
    check((float)($invalidCart['discount'] ?? 0) === 0.0, 'Invalid coupon contributes no discount.');

    // ---------------------------------------------------------------------
    // 2. Wishlist query + view keys
    // ---------------------------------------------------------------------
    echo "\n2. Wishlist data shape\n";
    $productId = (int)$variant['product_id'];
    $pdo->prepare('INSERT INTO wishlists (user_id, product_id, created_at) VALUES (:uid, :pid, NOW())')
        ->execute([':uid' => $customer['id'], ':pid' => $productId]);

    $wishlist = WishlistService::getWishlist((int)$customer['id']);
    check(count($wishlist) === 1, 'Wishlist query executes without an unknown-column error.');
    if (!empty($wishlist)) {
        $item = $wishlist[0];
        check((int)($item['product_id'] ?? 0) === $productId, 'Wishlist item exposes product_id.');
        check(array_key_exists('in_stock', $item), 'Wishlist item exposes in_stock.');
        check(array_key_exists('variant_count', $item), 'Wishlist item exposes variant_count.');
        check(array_key_exists('first_variant_id', $item), 'Wishlist item exposes first_variant_id.');
        check((float)($item['min_variant_price'] ?? 0) > 0, 'Wishlist pricing uses the variant price fallback.');
    }

    // ---------------------------------------------------------------------
    // 3. Admin password recovery role coverage
    // ---------------------------------------------------------------------
    echo "\n3. Admin password recovery\n";
    $resetEmails[] = $superAdmin['email'];
    PasswordResetService::request($superAdmin['email'], '127.0.0.1');
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM password_resets WHERE user_id = :id');
    $stmt->execute([':id' => $superAdmin['id']]);
    check((int)$stmt->fetchColumn() === 1, 'super_admin receives a password reset token.');

    $resetEmails[] = $finance['email'];
    PasswordResetService::request($finance['email'], '127.0.0.1');
    $stmt->execute([':id' => $finance['id']]);
    check((int)$stmt->fetchColumn() === 1, 'Departmental roles (finance_manager) receive a password reset token.');

    PasswordResetService::request($customer['email'], '127.0.0.1');
    $resetEmails[] = $customer['email'];
    $stmt->execute([':id' => $customer['id']]);
    check((int)$stmt->fetchColumn() === 0, 'Customer accounts do not receive an admin password reset token.');

    // ---------------------------------------------------------------------
    // 4. Staff edit does not invalidate sessions
    // ---------------------------------------------------------------------
    echo "\n4. Staff edits and session invalidation\n";
    StaffService::update((int)$staff['id'], [
        'first_name' => 'Renamed',
        'last_name'  => 'Staff',
        'role'       => 'staff',
    ], (int)$superAdmin['id'], '127.0.0.1');

    $stmt = $pdo->prepare('SELECT first_name, password_changed_at FROM users WHERE id = :id');
    $stmt->execute([':id' => $staff['id']]);
    $updated = $stmt->fetch(PDO::FETCH_ASSOC);
    check(($updated['first_name'] ?? '') === 'Renamed', 'Staff profile update still persists the new name.');
    check((string)($updated['password_changed_at'] ?? '') === '2020-01-01 00:00:00', 'Editing staff details leaves password_changed_at untouched (no forced logout).');

    // ---------------------------------------------------------------------
    // 5. M-Pesa STK push idempotency
    // ---------------------------------------------------------------------
    echo "\n5. M-Pesa STK push idempotency\n";
    $makeOrder = static function (string $status) use ($pdo, &$orderIds): int {
        $number = 'REG' . strtoupper(bin2hex(random_bytes(4)));
        $stmt = $pdo->prepare("
            INSERT INTO orders
                (order_number, user_id, status, payment_status, subtotal, delivery_fee, discount, total,
                 recipient_name, phone, idempotency_token, expires_at, created_at)
            VALUES
                (:num, NULL, :status, 'pending', 1000.00, 0.00, 0.00, 1000.00,
                 'Regression Tester', '0712345678', :token, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())
        ");
        $stmt->execute([
            ':num'    => $number,
            ':status' => $status,
            ':token'  => bin2hex(random_bytes(16)),
        ]);
        $id = (int)$pdo->lastInsertId();
        $orderIds[] = $id;
        return $id;
    };

    $pendingOrder = $makeOrder('pending_payment');
    $pdo->prepare("INSERT INTO payments (order_id, method, status, amount, phone, merchant_request_id, checkout_request_id, created_at, updated_at)
                   VALUES (:oid, 'mpesa', 'pending', 1000.00, '0712345678', 'MRID123', 'CRID123', NOW(), NOW())")
        ->execute([':oid' => $pendingOrder]);

    $duplicate = MpesaService::initiateStkPush($pendingOrder, '0712345678', 1000, 'REGORDER');
    check(($duplicate['success'] ?? false) === true, 'A second STK push request reports the existing prompt as successful.');
    check(($duplicate['duplicate'] ?? false) === true, 'A second STK push request is detected as a duplicate.');
    check(($duplicate['checkout_request_id'] ?? '') === 'CRID123', 'The existing checkout request id is returned instead of creating a new payment.');

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM payments WHERE order_id = :oid');
    $stmt->execute([':oid' => $pendingOrder]);
    check((int)$stmt->fetchColumn() === 1, 'No extra payment row is created for the duplicate request.');

    $paidOrder = $makeOrder('paid');
    $paidResult = MpesaService::initiateStkPush($paidOrder, '0712345678', 1000, 'REGPAID');
    check(($paidResult['success'] ?? true) === false, 'An order that is no longer awaiting payment cannot start an STK push.');

    // ---------------------------------------------------------------------
    // 6. Account order payload supports the account view
    // ---------------------------------------------------------------------
    echo "\n6. Account order detail payload\n";
    $detail = AccountService::getOrderDetails((int)$customer['id'], (int)$pendingOrder);
    check($detail === null, 'Account order lookup still enforces customer ownership (other user cannot read the order).');

    $stmt = $pdo->prepare('UPDATE orders SET user_id = :uid WHERE id = :id');
    $stmt->execute([':uid' => $customer['id'], ':id' => $pendingOrder]);
    $detail = AccountService::getOrderDetails((int)$customer['id'], (int)$pendingOrder);
    check(is_array($detail) && isset($detail['order'], $detail['items'], $detail['history']), 'Account order detail returns order/items/history for its owner.');
    check(isset($detail['order']['total']) && !isset($detail['order']['total_amount']), 'Order row exposes the real total column used by the views.');

} catch (Throwable $e) {
    fail('Unexpected test error: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($orderIds as $id) {
        try {
            $pdo->prepare('DELETE FROM payments WHERE order_id = :id')->execute([':id' => $id]);
            $pdo->prepare('DELETE FROM order_status_history WHERE order_id = :id')->execute([':id' => $id]);
            $pdo->prepare('DELETE FROM orders WHERE id = :id')->execute([':id' => $id]);
        } catch (Throwable $e) {
            // ignore
        }
    }
    foreach ($cartIds as $id) {
        try {
            $pdo->prepare('DELETE FROM cart_items WHERE cart_id = :id')->execute([':id' => $id]);
            $pdo->prepare('DELETE FROM carts WHERE id = :id')->execute([':id' => $id]);
        } catch (Throwable $e) {
            // ignore
        }
    }
    foreach ($userIds as $id) {
        try {
            $pdo->prepare('DELETE FROM wishlists WHERE user_id = :id')->execute([':id' => $id]);
            $pdo->prepare('DELETE FROM password_resets WHERE user_id = :id')->execute([':id' => $id]);
            $pdo->prepare('DELETE FROM audit_log WHERE actor_user_id = :id')->execute([':id' => $id]);
            $pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $id]);
        } catch (Throwable $e) {
            // ignore
        }
    }
    foreach (array_unique($resetEmails) as $email) {
        try {
            $pdo->prepare('DELETE FROM email_queue WHERE to_email = :email')->execute([':email' => $email]);
            $pdo->prepare('DELETE FROM login_attempts WHERE identifier = :identifier')->execute([':identifier' => 'password_reset:' . $email]);
        } catch (Throwable $e) {
            // ignore
        }
    }
}

echo "\n==============================================================================\n";
echo " Summary: {$passed} passed, {$failed} failed\n";
if ($failed > 0) {
    echo " Failures:\n";
    foreach ($failures as $failure) {
        echo "  - {$failure}\n";
    }
}
echo "==============================================================================\n";

exit($failed === 0 ? 0 : 1);
