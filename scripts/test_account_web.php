<?php
/**
 * ShopWise Platform - Customer account and order-view HTTP tests.
 *
 * Verifies over real HTTP:
 *  - the customer order list shows the real order total (not KES 0)
 *  - the order detail page shows totals, delivery address, item variant,
 *    status timeline and payment reference
 *  - the order confirmation page shows the real total (not KES 0)
 *  - invoice/packing-slip endpoints enforce their dedicated permissions
 *
 * Requests target 127.0.0.1 only, so the strict testing guard loads
 * config.testing.php (shopwise_test). Redirects are never followed.
 *
 * Run with:  php scripts/test_account_web.php
 */

require_once __DIR__ . '/../app/bootstrap.php';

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

$BASE = 'http://127.0.0.1/shopwise-platform/public';
$TMP = sys_get_temp_dir() . '/shopwise_account_web_' . bin2hex(random_bytes(6));
@mkdir($TMP, 0755, true);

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
 * @return array{status:int, headers:string, body:string, error:string}
 */
function http_request(string $method, string $url, string $jar, array $fields = []): array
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
    $err = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);

    return [
        'status'  => $status,
        'headers' => $raw === false ? '' : substr($raw, 0, $headerSize),
        'body'    => $raw === false ? '' : substr($raw, $headerSize),
        'error'   => $err,
    ];
}

function csrf_from(string $html, string $field = '_csrf_token'): string
{
    if (preg_match('/name="' . preg_quote($field, '/') . '"\s+value="([^"]+)"/', $html, $m)) {
        return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
    }
    return '';
}

function location_of(string $headers): string
{
    if (preg_match('/^Location:\s*(.+)$/mi', $headers, $m)) {
        return trim($m[1]);
    }
    return '';
}

function login_customer(string $jar, string $email, string $password): bool
{
    global $BASE;
    $page = http_request('GET', $BASE . '/login', $jar);
    $token = csrf_from($page['body'], 'csrf_token');
    if ($token === '') {
        return false;
    }
    $res = http_request('POST', $BASE . '/login', $jar, [
        'csrf_token' => $token,
        'email'      => $email,
        'password'   => $password,
        'next'       => '/account',
    ]);
    return $res['status'] === 302 && !str_contains(location_of($res['headers']), 'login');
}

function login_admin(string $jar, string $email, string $password): bool
{
    global $BASE;
    $page = http_request('GET', $BASE . '/admin/login.php', $jar);
    $token = csrf_from($page['body']);
    if ($token === '') {
        return false;
    }
    $res = http_request('POST', $BASE . '/admin/login.php', $jar, [
        '_csrf_token' => $token,
        'email'       => $email,
        'password'    => $password,
        'return'      => '/admin/',
    ]);
    return $res['status'] === 302 && !str_contains(location_of($res['headers']), 'login.php');
}

$userIds = [];
$orderIds = [];

try {
    echo "==============================================================================\n";
    echo " ShopWise Kenya - Account & Order View HTTP Tests ({$dbName})\n";
    echo "==============================================================================\n\n";

    $password = 'AccountWeb!2026';
    $hash = password_hash($password, PASSWORD_DEFAULT);

    $makeUser = static function (string $role, string $label) use ($pdo, $hash, &$userIds): array {
        $email = strtolower($label) . '_acct_' . bin2hex(random_bytes(4)) . '@test.local';
        $stmt = $pdo->prepare("INSERT INTO users (role, first_name, last_name, email, password_hash, status, email_verified_at)
                               VALUES (:role, :fn, 'Tester', :email, :hash, 'active', NOW())");
        $stmt->execute([':role' => $role, ':fn' => $label, ':email' => $email, ':hash' => $hash]);
        $id = (int)$pdo->lastInsertId();
        $userIds[] = $id;
        $pdo->prepare('INSERT INTO user_roles (user_id, role, assigned_at) VALUES (:uid, :role, NOW())')
            ->execute([':uid' => $id, ':role' => $role]);
        return ['id' => $id, 'email' => $email];
    };

    $customer = $makeUser('customer', 'Buyer');
    $ordersManager = $makeUser('orders_manager', 'Orders');
    $supportAgent = $makeUser('support_agent', 'Support');
    $financeManager = $makeUser('finance_manager', 'Finance');

    $variant = $pdo->query("
        SELECT pv.id, pv.product_id, pv.sku, pv.size, pv.color, p.name,
               COALESCE(pv.price_override, p.base_price) AS price
        FROM product_variants pv
        JOIN products p ON p.id = pv.product_id
        WHERE pv.is_active = 1 AND p.is_active = 1
        ORDER BY pv.id ASC
        LIMIT 1
    ")->fetch(PDO::FETCH_ASSOC);
    if (!$variant) {
        throw new RuntimeException('No active variant found in test database.');
    }

    $orderNumber = 'ACCT' . strtoupper(bin2hex(random_bytes(4)));
    $stmt = $pdo->prepare("
        INSERT INTO orders
            (order_number, user_id, status, payment_status, subtotal, delivery_fee, discount, total,
             delivery_method, delivery_pricing_method, recipient_name, phone, county, area, street_details,
             idempotency_token, expires_at, created_at)
        VALUES
            (:num, :uid, 'paid', 'paid', 2000.00, 200.00, 100.00, 2100.00,
             'delivery', 'zone', 'Jane Buyer', '0712345678', 'Nairobi', 'Westlands', '12 Test Lane',
             :token, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())
    ");
    $stmt->execute([
        ':num'   => $orderNumber,
        ':uid'   => $customer['id'],
        ':token' => bin2hex(random_bytes(16)),
    ]);
    $orderId = (int)$pdo->lastInsertId();
    $orderIds[] = $orderId;

    $pdo->prepare("
        INSERT INTO order_items (order_id, product_id, variant_id, product_name, size, color, sku, unit_price, quantity, line_total, created_at)
        VALUES (:oid, :pid, :vid, :name, :size, :color, :sku, 700.00, 3, 2100.00, NOW())
    ")->execute([
        ':oid'   => $orderId,
        ':pid'   => (int)$variant['product_id'],
        ':vid'   => (int)$variant['id'],
        ':name'  => (string)$variant['name'],
        ':size'  => $variant['size'],
        ':color' => $variant['color'],
        ':sku'   => (string)$variant['sku'],
    ]);

    $pdo->prepare("INSERT INTO order_status_history (order_id, from_status, to_status, note, created_at)
                   VALUES (:oid, 'pending_payment', 'paid', 'Payment received', NOW())")
        ->execute([':oid' => $orderId]);
    $pdo->prepare("INSERT INTO payments (order_id, method, status, amount, phone, mpesa_receipt, created_at, updated_at)
                   VALUES (:oid, 'mpesa', 'success', 2100.00, '0712345678', :receipt, NOW(), NOW())")
        ->execute([':oid' => $orderId, ':receipt' => 'R' . strtoupper(bin2hex(random_bytes(5)))]);

    // 1. Customer order list ----------------------------------------------
    echo "1. Customer order list\n";
    $customerJar = $TMP . '/customer.cookies';
    check(login_customer($customerJar, $customer['email'], $password), 'Customer can sign in to the storefront.');
    $list = http_request('GET', $BASE . '/account/orders', $customerJar);
    $listHtml = $list['body'];
    check($list['status'] === 200, 'Order list renders (HTTP 200).');
    check(str_contains($listHtml, $orderNumber), 'Order list shows the order number.');
    check(str_contains($listHtml, '2,100'), 'Order list shows the real order total (not KES 0).');

    // 2. Customer order detail --------------------------------------------
    echo "\n2. Customer order detail\n";
    $detail = http_request('GET', $BASE . '/account/orders/' . rawurlencode($orderNumber), $customerJar);
    $detailHtml = $detail['body'];
    check($detail['status'] === 200, 'Order detail renders (HTTP 200).');
    check(str_contains($detailHtml, $orderNumber), 'Order detail shows the order number.');
    check(str_contains($detailHtml, '2,100'), 'Order detail shows the real total.');
    check(str_contains($detailHtml, '12 Test Lane'), 'Order detail shows the delivery street address.');
    check(str_contains($detailHtml, 'Jane Buyer'), 'Order detail shows the recipient name.');
    if (!empty($variant['size'])) {
        check(str_contains($detailHtml, 'Size: ' . $variant['size']), 'Order detail shows the item size.');
    }
    if (!empty($variant['color'])) {
        check(str_contains($detailHtml, 'Color: ' . $variant['color']), 'Order detail shows the item colour.');
    }
    check(str_contains($detailHtml, 'Payment received'), 'Order detail shows the status timeline note.');
    check(str_contains($detailHtml, 'Mpesa'), 'Order detail shows the payment method.');

    // 3. Order confirmation ------------------------------------------------
    echo "\n3. Order confirmation\n";
    $confirm = http_request('GET', $BASE . '/checkout/confirmation/' . rawurlencode($orderNumber), $customerJar);
    $confirmHtml = $confirm['body'];
    check($confirm['status'] === 200, 'Order confirmation renders (HTTP 200).');
    check(str_contains($confirmHtml, '2,100'), 'Order confirmation shows the real total.');
    check(str_contains($confirmHtml, '12 Test Lane'), 'Order confirmation shows the delivery address.');

    // 4. Invoice / packing-slip permissions --------------------------------
    echo "\n4. Invoice and packing-slip permissions\n";
    $ordersJar = $TMP . '/orders.cookies';
    check(login_admin($ordersJar, $ordersManager['email'], $password), 'orders_manager can sign in.');
    $invoice = http_request('GET', $BASE . '/admin/orders/invoice.php?id=' . $orderId, $ordersJar);
    $slip = http_request('GET', $BASE . '/admin/orders/packing-slip.php?id=' . $orderId, $ordersJar);
    check($invoice['status'] === 200, 'orders_manager (orders.invoice) can open the invoice.');
    check($slip['status'] === 200, 'orders_manager (orders.packing_slip) can open the packing slip.');

    $supportJar = $TMP . '/support.cookies';
    check(login_admin($supportJar, $supportAgent['email'], $password), 'support_agent can sign in.');
    $invoice = http_request('GET', $BASE . '/admin/orders/invoice.php?id=' . $orderId, $supportJar);
    $slip = http_request('GET', $BASE . '/admin/orders/packing-slip.php?id=' . $orderId, $supportJar);
    check($invoice['status'] === 403, 'support_agent without orders.invoice is denied the invoice.');
    check($slip['status'] === 403, 'support_agent without orders.packing_slip is denied the packing slip.');

    $financeJar = $TMP . '/finance.cookies';
    check(login_admin($financeJar, $financeManager['email'], $password), 'finance_manager can sign in.');
    $invoice = http_request('GET', $BASE . '/admin/orders/invoice.php?id=' . $orderId, $financeJar);
    $slip = http_request('GET', $BASE . '/admin/orders/packing-slip.php?id=' . $orderId, $financeJar);
    check($invoice['status'] === 200, 'finance_manager (orders.invoice) can open the invoice.');
    check($slip['status'] === 403, 'finance_manager without orders.packing_slip is denied the packing slip.');

    // 5. Detail page controls ---------------------------------------------
    echo "\n5. Order detail controls\n";
    $detail = http_request('GET', $BASE . '/admin/orders/detail.php?id=' . $orderId, $financeJar);
    check($detail['status'] === 200, 'finance_manager can open the order detail page.');
    check(str_contains($detail['body'], 'Print Invoice'), 'Invoice link is shown to a role that can open it.');
    check(!str_contains($detail['body'], 'Packing Slip'), 'Packing-slip link is hidden without orders.packing_slip.');

} catch (Throwable $e) {
    fail('Unexpected test error: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($orderIds as $id) {
        try {
            $pdo->prepare('DELETE FROM order_status_history WHERE order_id = :id')->execute([':id' => $id]);
            $pdo->prepare('DELETE FROM payments WHERE order_id = :id')->execute([':id' => $id]);
            $pdo->prepare('DELETE FROM order_items WHERE order_id = :id')->execute([':id' => $id]);
            $pdo->prepare('DELETE FROM orders WHERE id = :id')->execute([':id' => $id]);
        } catch (Throwable $e) {
            // ignore
        }
    }
    foreach ($userIds as $id) {
        try {
            $pdo->prepare('DELETE FROM audit_log WHERE actor_user_id = :id')->execute([':id' => $id]);
            $pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $id]);
        } catch (Throwable $e) {
            // ignore
        }
    }
    foreach (glob($TMP . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($TMP);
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
