<?php
/**
 * ShopWise Platform - Product Image Management HTTP Tests
 *
 * Verifies, over real HTTP against the local Apache/PHP stack:
 *  - image controls are visible only to roles that hold products.edit
 *  - delete controls require products.delete
 *  - direct POST requests from a view-only role are rejected with 403
 *  - the storefront renders the product's primary image and gallery
 *
 * Requests deliberately target 127.0.0.1 so the strict testing guard in
 * app/config/config.php loads config.testing.php (shopwise_test only).
 * Redirects are never followed, so generated absolute URLs cannot leak the
 * session to a different host/config.
 *
 * Run with:  php scripts/test_image_web.php
 */

require_once __DIR__ . '/../app/bootstrap.php';

use App\Database\Database;
use App\Services\CategoryService;
use App\Services\ProductImageService;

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
$TMP = sys_get_temp_dir() . '/shopwise_img_web_' . bin2hex(random_bytes(6));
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

/**
 * Multipart POST used to exercise the real upload endpoint.
 *
 * @param array<string,mixed> $fields
 * @param array<string,string> $files field name => local path
 * @return array{status:int, headers:string, body:string, error:string}
 */
function http_multipart_post(string $url, string $jar, array $fields, array $files): array
{
    foreach ($files as $field => $path) {
        $fields[$field] = new CURLFile($path, mime_content_type($path) ?: 'image/jpeg', basename($path));
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEJAR      => $jar,
        CURLOPT_COOKIEFILE     => $jar,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $fields,
        CURLOPT_HTTPHEADER     => ['Host: 127.0.0.1', 'X-Requested-With: XMLHttpRequest'],
    ]);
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

function csrf_from(string $html): string
{
    if (preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $html, $m)) {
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

function login(string $jar, string $email, string $password): bool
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

$createdUserIds = [];
$createdProductIds = [];

try {
    echo "==============================================================================\n";
    echo " ShopWise Kenya - Product Image Management HTTP Tests ({$dbName})\n";
    echo "==============================================================================\n\n";

    // Fixtures -------------------------------------------------------------
    $password = 'WebImageTest!2026';
    $hash = password_hash($password, PASSWORD_DEFAULT);

    $makeAdmin = static function (string $role, string $label) use ($pdo, $hash, $password, &$createdUserIds): array {
        $email = strtolower($label) . '_web_' . bin2hex(random_bytes(4)) . '@test.local';
        $stmt = $pdo->prepare("INSERT INTO users (role, first_name, last_name, email, password_hash, status, email_verified_at)
                               VALUES (:role, :fn, 'Tester', :email, :hash, 'active', NOW())");
        $stmt->execute([':role' => $role, ':fn' => $label, ':email' => $email, ':hash' => $hash]);
        $id = (int)$pdo->lastInsertId();
        $createdUserIds[] = $id;
        $pdo->prepare('INSERT INTO user_roles (user_id, role, assigned_at) VALUES (:uid, :role, NOW())')
            ->execute([':uid' => $id, ':role' => $role]);
        return ['id' => $id, 'email' => $email, 'password' => $password];
    };

    $catalog = $makeAdmin('catalog_manager', 'Catalog');
    $staff = $makeAdmin('staff', 'Staff');
    $viewer = $makeAdmin('inventory_manager', 'Inventory');

    // Pick a product that has at least two images so all controls render.
    $stmt = $pdo->query('SELECT product_id, COUNT(*) c FROM product_images GROUP BY product_id HAVING c >= 2 ORDER BY c DESC LIMIT 1');
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('No product with at least two images exists in the test database.');
    }
    $productId = (int)$row['product_id'];
    $stmt = $pdo->prepare('SELECT id, path FROM product_images WHERE product_id = :pid ORDER BY sort_order, id LIMIT 1');
    $stmt->execute([':pid' => $productId]);
    $firstImage = $stmt->fetch(PDO::FETCH_ASSOC);
    $imageId = (int)$firstImage['id'];

    $stmt = $pdo->prepare('SELECT slug FROM products WHERE id = :id');
    $stmt->execute([':id' => $productId]);
    $slug = (string)$stmt->fetchColumn();

    // 1. Editor UI ---------------------------------------------------------
    echo "1. Image controls for a role with products.edit\n";
    $editorJar = $TMP . '/editor.cookies';
    check(login($editorJar, $catalog['email'], $catalog['password']), 'catalog_manager can sign in to the admin panel.');
    $page = http_request('GET', $BASE . '/admin/products/edit.php?id=' . $productId . '&tab=images', $editorJar);
    $html = $page['body'];
    check($page['status'] === 200, 'Image tab renders for catalog_manager (HTTP 200).');
    check(str_contains($html, 'Upload New Product Photos'), 'Upload card is visible to a role with products.edit.');
    check(str_contains($html, 'data-max-bytes='), 'Upload input exposes the configured maximum file size.');
    check(str_contains($html, 'replace-image-btn'), 'Replace-image control is visible to a role with products.edit.');
    check(str_contains($html, 'id="replaceImageModal"'), 'Replace-image modal is rendered.');
    check(str_contains($html, 'id="reorderImagesForm"'), 'Reordering form is rendered.');
    check(str_contains($html, 'name="ordered_ids[]"'), 'Reordering form carries the ordered image ids.');
    check(str_contains($html, 'id="saveImageOrderBtn"'), 'Reordering form has a visible save button.');
    check(str_contains($html, 'value="set_primary_image"'), 'Set-primary control is visible to a role with products.edit.');
    check(str_contains($html, 'value="delete_image"'), 'Delete control is visible to a role that also holds products.delete.');
    check(str_contains($html, 'id="imagePreviewGrid"'), 'Upload form exposes a local preview container.');
    check(str_contains($html, 'id="uploadProgressWrap"'), 'Upload form exposes a progress indicator.');
    check(str_contains($html, 'id="replace_image_preview_wrap"'), 'Replace modal exposes a local preview container.');

    // 2. Edit without delete ----------------------------------------------
    echo "\n2. Image controls for a role with products.edit but not products.delete\n";
    $staffJar = $TMP . '/staff.cookies';
    check(login($staffJar, $staff['email'], $staff['password']), 'staff can sign in to the admin panel.');
    $page = http_request('GET', $BASE . '/admin/products/edit.php?id=' . $productId . '&tab=images', $staffJar);
    $staffHtml = $page['body'];
    check($page['status'] === 200, 'Image tab renders for staff (HTTP 200).');
    check(str_contains($staffHtml, 'Upload New Product Photos'), 'staff with products.edit still sees the upload card.');
    check(str_contains($staffHtml, 'class="btn btn-outline-secondary btn-sm p-1 replace-image-btn"'), 'staff with products.edit still sees the replace control.');
    check(str_contains($staffHtml, 'id="reorderImagesForm"'), 'staff with products.edit still sees the reordering form.');
    check(!str_contains($staffHtml, 'value="delete_image"'), 'Delete control is hidden from a role without products.delete.');

    // 3. Read-only UI ------------------------------------------------------
    echo "\n3. Image controls for a view-only role\n";
    $viewerJar = $TMP . '/viewer.cookies';
    check(login($viewerJar, $viewer['email'], $viewer['password']), 'inventory_manager can sign in to the admin panel.');
    $page = http_request('GET', $BASE . '/admin/products/edit.php?id=' . $productId . '&tab=images', $viewerJar);
    $viewerHtml = $page['body'];
    check($page['status'] === 200, 'Image tab still renders read-only for inventory_manager (HTTP 200).');
    check(str_contains($viewerHtml, 'Read-only photo gallery.'), 'View-only role sees an explicit read-only notice.');
    check(!str_contains($viewerHtml, 'Upload New Product Photos'), 'Upload card is hidden without products.edit.');
    check(!str_contains($viewerHtml, 'class="btn btn-outline-secondary btn-sm p-1 replace-image-btn"'), 'Replace control is hidden without products.edit.');
    check(!str_contains($viewerHtml, 'id="replaceImageModal"'), 'Replace-image modal is not rendered without products.edit.');
    check(!str_contains($viewerHtml, 'id="reorderImagesForm"'), 'Reordering form is hidden without products.edit.');
    check(!str_contains($viewerHtml, 'value="set_primary_image"'), 'Set-primary control is hidden without products.edit.');
    check(!str_contains($viewerHtml, 'value="delete_image"'), 'Delete control is hidden without products.delete.');

    // 4. Direct POST denial ------------------------------------------------
    echo "\n4. Unauthorized direct POST requests\n";
    $viewerToken = csrf_from($viewerHtml);
    check($viewerToken !== '', 'Read-only page still issues a CSRF token for legitimate forms.');
    $endpoint = $BASE . '/admin/products/edit.php?id=' . $productId;

    $denials = [
        'upload_images'     => ['action' => 'upload_images'],
        'replace_image'     => ['action' => 'replace_image', 'image_id' => $imageId],
        'set_primary_image' => ['action' => 'set_primary_image', 'image_id' => $imageId],
        'reorder_images'    => ['action' => 'reorder_images', 'ordered_ids' => [$imageId]],
        'update_image'      => ['action' => 'update_image', 'image_id' => $imageId, 'alt_text' => 'hacked'],
        'delete_image'      => ['action' => 'delete_image', 'image_id' => $imageId],
    ];
    foreach ($denials as $label => $fields) {
        $fields['_csrf_token'] = $viewerToken;
        $fields['product_id'] = $productId;
        $res = http_request('POST', $endpoint, $viewerJar, $fields);
        check($res['status'] === 403, "Direct '{$label}' POST from a view-only role is rejected with 403.");
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM product_images WHERE product_id = :pid AND id = :id');
    $stmt->execute([':pid' => $productId, ':id' => $imageId]);
    check((int)$stmt->fetchColumn() === 1, 'Denied requests left the image row untouched.');

    // 5. Authorized AJAX upload -------------------------------------------
    echo "\n5. Authorized asynchronous upload\n";
    $editorToken = csrf_from($html);
    check($editorToken !== '', 'Editor page issues a CSRF token for the upload form.');

    $uploadFixture = $TMP . '/ajax-upload.jpg';
    $im = imagecreatetruecolor(240, 180);
    $colour = imagecolorallocate($im, 200, 60, 40);
    imagefilledrectangle($im, 0, 0, 240, 180, $colour);
    imagejpeg($im, $uploadFixture, 90);

    $beforeCount = (int)$pdo->query('SELECT COUNT(*) FROM product_images WHERE product_id = ' . $productId)->fetchColumn();
    $upload = http_multipart_post($endpoint, $editorJar, [
        '_csrf_token' => $editorToken,
        'action'      => 'upload_images',
        'product_id'  => $productId,
        'image_alt'   => 'AJAX upload fixture',
    ], ['images' => $uploadFixture]);

    $uploadPayload = json_decode($upload['body'], true);
    check($upload['status'] === 200 && is_array($uploadPayload) && !empty($uploadPayload['ok']),
        'Authorized AJAX upload returns a successful JSON response.');

    $afterCount = (int)$pdo->query('SELECT COUNT(*) FROM product_images WHERE product_id = ' . $productId)->fetchColumn();
    check($afterCount === $beforeCount + 1, 'Authorized AJAX upload creates exactly one image row.');

    $newImageStmt = $pdo->prepare('SELECT id, path FROM product_images WHERE product_id = :pid ORDER BY id DESC LIMIT 1');
    $newImageStmt->execute([':pid' => $productId]);
    $newImage = $newImageStmt->fetch(PDO::FETCH_ASSOC);
    $newImageAbsolute = dirname(__DIR__) . '/public/' . ($newImage['path'] ?? '');
    check(!empty($newImage['path']) && is_file($newImageAbsolute), 'AJAX-uploaded image file exists on disk.');

    $afterUploadPage = http_request('GET', $BASE . '/admin/products/edit.php?id=' . $productId . '&tab=images', $editorJar);
    check($afterUploadPage['status'] === 200 && !empty($newImage['path'])
            && str_contains($afterUploadPage['body'], basename($newImage['path'])),
        'Uploaded image is rendered in the admin image gallery.');

    if (!empty($newImage['id'])) {
        try {
            ProductImageService::delete($productId, (int)$newImage['id'], (int)$catalog['id'], '127.0.0.1');
        } catch (Throwable $e) {
            // Cleanup is best-effort; the assertion above already ran.
        }
    }
    check(!is_file($newImageAbsolute), 'Test cleanup removed the AJAX-uploaded image file.');

    // 6. Catalogue administration UI --------------------------------------
    echo "\n6. Catalogue administration UI\n";
    $productsPage = http_request('GET', $BASE . '/admin/products/', $editorJar);
    check($productsPage['status'] === 200, 'Products list renders for catalog_manager (HTTP 200).');
    check(str_contains($productsPage['body'], 'id="bulkProductsForm"'), 'Products list exposes the bulk-action form.');
    check(str_contains($productsPage['body'], 'id="selectAllProducts"'), 'Products list exposes a select-all control.');
    check(str_contains($productsPage['body'], 'name="featured"'), 'Products list exposes a featured filter.');

    $categoriesPage = http_request('GET', $BASE . '/admin/categories/', $editorJar);
    check($categoriesPage['status'] === 200, 'Categories page renders for catalog_manager (HTTP 200).');
    check(str_contains($categoriesPage['body'], 'enctype="multipart/form-data"'), 'Category forms accept file uploads.');
    check(str_contains($categoriesPage['body'], 'name="image"'), 'Category forms expose an image input.');

    // 6b. Bulk action endpoint ---------------------------------------------
    echo "\n6b. Bulk product actions\n";
    $bulkCategoryId = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $bulkSlug = 'web-bulk-' . bin2hex(random_bytes(4));
    $pdo->prepare("INSERT INTO products (category_id, name, slug, short_description, description, base_price, is_active, is_featured)
                   VALUES (:cat, :name, :slug, 'Bulk test product', '<p>Bulk test</p>', 1000.00, 1, 0)")
        ->execute([':cat' => $bulkCategoryId, ':name' => 'Web Bulk ' . $bulkSlug, ':slug' => $bulkSlug]);
    $bulkProductId = (int)$pdo->lastInsertId();
    $createdProductIds[] = $bulkProductId;

    $bulkToken = csrf_from($productsPage['body']);
    $bulkPost = http_request('POST', $BASE . '/admin/products/', $editorJar, [
        '_csrf_token'   => $bulkToken,
        'action'        => 'bulk',
        'bulk_action'   => 'deactivate',
        'ids'           => [$bulkProductId],
        'redirect_query' => '',
    ]);
    check($bulkPost['status'] === 302, 'Bulk action POST redirects after processing.');
    $bulkActive = (int)$pdo->query('SELECT is_active FROM products WHERE id = ' . $bulkProductId)->fetchColumn();
    check($bulkActive === 0, 'Bulk deactivate updates the selected product.');

    http_request('POST', $BASE . '/admin/products/', $editorJar, [
        '_csrf_token'   => $bulkToken,
        'action'        => 'bulk',
        'bulk_action'   => 'feature',
        'ids'           => [$bulkProductId],
        'redirect_query' => '',
    ]);
    $bulkFeatured = (int)$pdo->query('SELECT is_featured FROM products WHERE id = ' . $bulkProductId)->fetchColumn();
    check($bulkFeatured === 1, 'Bulk feature updates the selected product.');

    http_request('POST', $BASE . '/admin/products/', $editorJar, [
        '_csrf_token'   => $bulkToken,
        'action'        => 'bulk',
        'bulk_action'   => 'activate',
        'ids'           => [$bulkProductId],
        'redirect_query' => '',
    ]);
    $bulkActive = (int)$pdo->query('SELECT is_active FROM products WHERE id = ' . $bulkProductId)->fetchColumn();
    check($bulkActive === 1, 'Bulk activate restores the selected product.');

    // 7. Category image on the storefront ---------------------------------
    echo "\n7. Category image storefront integration\n";
    $categoryName = 'Web Category ' . bin2hex(random_bytes(4));
    $categoryId = CategoryService::create(['name' => $categoryName, 'is_active' => 1], (int)$catalog['id'], '127.0.0.1');
    try {
        $categoryImagePath = $TMP . '/category-banner.jpg';
        $categoryIm = imagecreatetruecolor(300, 160);
        $categoryColour = imagecolorallocate($categoryIm, 40, 90, 160);
        imagefilledrectangle($categoryIm, 0, 0, 300, 160, $categoryColour);
        imagejpeg($categoryIm, $categoryImagePath, 90);

        $categoryUpload = CategoryService::uploadImage($categoryId, [
            'name'     => basename($categoryImagePath),
            'type'     => 'image/jpeg',
            'tmp_name' => $categoryImagePath,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($categoryImagePath),
        ], (int)$catalog['id'], '127.0.0.1');

        $categoryRow = CategoryService::find($categoryId);
        $categoryPage = http_request('GET', $BASE . '/category/' . rawurlencode((string)$categoryRow['slug']), $editorJar);
        check($categoryPage['status'] === 200, 'Storefront category page renders (HTTP 200).');
        check(str_contains($categoryPage['body'], basename($categoryUpload['path'])),
            'Storefront category page renders the uploaded category image.');
    } finally {
        try {
            CategoryService::delete($categoryId, (int)$catalog['id'], '127.0.0.1');
        } catch (Throwable $e) {
            // Best-effort cleanup.
        }
    }

    // 8. Storefront rendering ---------------------------------------------
    echo "\n8. Storefront rendering\n";
    $storeJar = $TMP . '/store.cookies';
    $store = http_request('GET', $BASE . '/product/' . rawurlencode($slug), $storeJar);
    $storeHtml = $store['body'];
    check($store['status'] === 200, 'Storefront product page renders (HTTP 200).');
    check(str_contains($storeHtml, 'id="main-product-image"'), 'Storefront renders the main product image element.');
    $primaryStmt = $pdo->prepare('SELECT path FROM product_images WHERE product_id = :pid AND is_primary = 1 LIMIT 1');
    $primaryStmt->execute([':pid' => $productId]);
    $primaryPath = (string)$primaryStmt->fetchColumn();
    check($primaryPath !== '' && str_contains($storeHtml, basename($primaryPath)), 'Storefront main image uses the primary image file.');
    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM product_images WHERE product_id = :pid');
    $countStmt->execute([':pid' => $productId]);
    $imageCount = (int)$countStmt->fetchColumn();
    check(substr_count($storeHtml, 'thumbnail-item') >= min($imageCount, 2), 'Storefront renders the product image gallery thumbnails.');

} catch (Throwable $e) {
    fail('Unexpected test error: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    foreach ($createdUserIds as $id) {
        try {
            $pdo->prepare('DELETE FROM audit_log WHERE actor_user_id = :id')->execute([':id' => $id]);
            $pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $id]);
        } catch (Throwable $e) {
            // ignore cleanup failures
        }
    }
    foreach ($createdProductIds as $id) {
        try {
            $pdo->prepare('DELETE FROM products WHERE id = :id')->execute([':id' => $id]);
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
