<?php
/**
 * ShopWise Platform - Catalogue Administration Integration Tests
 *
 * Covers the catalogue-management features added alongside the image work:
 *  - featured product filtering
 *  - safe bulk activate/deactivate/feature/unfeature
 *  - bulk soft-delete and restore
 *  - service-level authorization for bulk actions
 *  - category image upload, replacement, removal and delete cleanup
 *  - configurable image dimension limits and stored widths
 *
 * Run with:  SHOPWISE_CONFIG=testing php scripts/test_catalog_admin.php
 * It only ever touches a database whose name ends with "_test".
 */

require_once __DIR__ . '/../app/bootstrap.php';

use App\Database\Database;
use App\Services\CategoryService;
use App\Services\ImageUploadService;
use App\Services\ProductService;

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

function expect_exception(callable $fn, string $needle, string $message): void
{
    try {
        $fn();
        fail($message . ' (no exception thrown)');
    } catch (\Throwable $e) {
        if ($needle === '' || stripos($e->getMessage(), $needle) !== false) {
            pass($message);
        } else {
            fail($message . " (unexpected message: {$e->getMessage()})");
        }
    }
}

function make_image(string $path, int $width = 320, int $height = 240): void
{
    $im = imagecreatetruecolor($width, $height);
    $colour = imagecolorallocate($im, 30, 120, 200);
    imagefilledrectangle($im, 0, 0, $width, $height, $colour);

    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if ($ext === 'png') {
        imagepng($im, $path);
    } elseif ($ext === 'webp') {
        imagewebp($im, $path, 90);
    } else {
        imagejpeg($im, $path, 90);
    }
}

/**
 * @return array{name:string,type:string,tmp_name:string,error:int,size:int}
 */
function file_payload(string $path): array
{
    return [
        'name'     => basename($path),
        'type'     => 'image/jpeg',
        'tmp_name' => $path,
        'error'    => UPLOAD_ERR_OK,
        'size'     => filesize($path),
    ];
}

function db_value(string $sql, array $params = []): mixed
{
    $stmt = Database::getInstance()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
}

$tmpRoot = sys_get_temp_dir() . '/shopwise_catalog_' . bin2hex(random_bytes(6));
if (!mkdir($tmpRoot, 0755, true) && !is_dir($tmpRoot)) {
    fwrite(STDERR, "Could not create temp directory {$tmpRoot}\n");
    exit(1);
}

$createdUserIds = [];
$createdProductIds = [];
$createdCategoryIds = [];

try {
    echo "==============================================================================\n";
    echo " ShopWise Kenya - Catalogue Administration Tests ({$dbName})\n";
    echo "==============================================================================\n\n";

    // -------------------------------------------------------------------------
    // Fixtures
    // -------------------------------------------------------------------------
    $password = 'CatalogTestPass!123';
    $hash = password_hash($password, PASSWORD_DEFAULT);

    $makeUser = static function (string $role, string $label) use ($pdo, $hash, &$createdUserIds): int {
        $email = 'catalog_' . strtolower($label) . '_' . bin2hex(random_bytes(5)) . '@test.local';
        $stmt = $pdo->prepare("INSERT INTO users (role, first_name, last_name, email, password_hash, status, email_verified_at)
                               VALUES (:role, :first, 'Tester', :email, :hash, 'active', NOW())");
        $stmt->execute([
            ':role'  => $role,
            ':first' => $label,
            ':email' => $email,
            ':hash'  => $hash,
        ]);
        $id = (int)$pdo->lastInsertId();
        $createdUserIds[] = $id;
        $pdo->prepare("INSERT INTO user_roles (user_id, role, assigned_at) VALUES (:uid, :role, NOW())")
            ->execute([':uid' => $id, ':role' => $role]);
        return $id;
    };

    $actorId = $makeUser('super_admin', 'Admin');
    $lowActorId = $makeUser('inventory_manager', 'Low');

    $categoryId = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    if ($categoryId <= 0) {
        throw new RuntimeException('No category available in test database.');
    }

    $makeProduct = static function (string $label, int $featured) use ($pdo, $categoryId, &$createdProductIds): int {
        $slug = 'catalog-test-' . strtolower($label) . '-' . bin2hex(random_bytes(4));
        $stmt = $pdo->prepare("INSERT INTO products
            (category_id, name, slug, short_description, description, base_price, is_active, is_featured)
            VALUES (:cat, :name, :slug, 'Catalogue test product', '<p>Catalogue test</p>', 1000.00, 1, :featured)");
        $stmt->execute([
            ':cat'      => $categoryId,
            ':name'     => 'Catalogue Test ' . $label . ' ' . bin2hex(random_bytes(2)),
            ':slug'     => $slug,
            ':featured' => $featured,
        ]);
        $id = (int)$pdo->lastInsertId();
        $createdProductIds[] = $id;
        return $id;
    };

    $featuredId = $makeProduct('featured', 1);
    $plainId = $makeProduct('plain', 0);

    // -------------------------------------------------------------------------
    // 1. Featured filtering
    // -------------------------------------------------------------------------
    echo "1. Featured product filtering\n";
    $featuredName = (string)db_value('SELECT name FROM products WHERE id = :id', [':id' => $featuredId]);
    $filtered = ProductService::paginate(['featured' => 'yes', 'search' => $featuredName], 1, 20);
    check(count($filtered['items']) === 1 && (int)$filtered['items'][0]['id'] === $featuredId,
        'Featured filter returns the featured product.');

    $nonFeatured = ProductService::paginate(['featured' => 'no', 'search' => $featuredName], 1, 20);
    check(count($nonFeatured['items']) === 0,
        'Non-featured filter excludes the featured product.');

    // -------------------------------------------------------------------------
    // 2. Bulk flags
    // -------------------------------------------------------------------------
    echo "\n2. Bulk activate / deactivate / feature / unfeature\n";
    $updated = ProductService::bulkSetFlags([$featuredId, $plainId], 0, 1, $actorId, '127.0.0.1');
    check($updated === 2, 'Bulk update reports both products.');
    check((int)db_value('SELECT is_active FROM products WHERE id = :id', [':id' => $plainId]) === 0,
        'Bulk deactivate sets is_active = 0.');
    check((int)db_value('SELECT is_featured FROM products WHERE id = :id', [':id' => $plainId]) === 1,
        'Bulk feature sets is_featured = 1.');

    ProductService::bulkSetFlags([$plainId], 1, 0, $actorId, '127.0.0.1');
    check((int)db_value('SELECT is_active FROM products WHERE id = :id', [':id' => $plainId]) === 1,
        'Bulk activate restores is_active = 1.');
    check((int)db_value('SELECT is_featured FROM products WHERE id = :id', [':id' => $plainId]) === 0,
        'Bulk unfeature clears is_featured.');

    expect_exception(
        fn() => ProductService::bulkSetFlags([$plainId], 0, null, $lowActorId, '127.0.0.1'),
        'lacks required permission',
        'Low-privilege actor cannot bulk-update products.'
    );
    check((int)db_value('SELECT is_active FROM products WHERE id = :id', [':id' => $plainId]) === 1,
        'Denied bulk update leaves the product unchanged.');

    // -------------------------------------------------------------------------
    // 3. Bulk trash and restore
    // -------------------------------------------------------------------------
    echo "\n3. Bulk trash and restore\n";
    $trashed = ProductService::bulkSoftDelete([$featuredId, $plainId], $actorId, '127.0.0.1');
    check($trashed === 2, 'Bulk soft-delete reports both products.');
    check(db_value('SELECT deleted_at FROM products WHERE id = :id', [':id' => $featuredId]) !== null,
        'Bulk soft-delete stamps deleted_at.');

    $restored = ProductService::bulkRestore([$featuredId, $plainId], $actorId, '127.0.0.1');
    check($restored === 2, 'Bulk restore reports both products.');
    check(db_value('SELECT deleted_at FROM products WHERE id = :id', [':id' => $featuredId]) === null,
        'Bulk restore clears deleted_at.');

    expect_exception(
        fn() => ProductService::bulkSoftDelete([$plainId], $lowActorId, '127.0.0.1'),
        'lacks required permission',
        'Low-privilege actor cannot bulk-delete products.'
    );
    check(db_value('SELECT deleted_at FROM products WHERE id = :id', [':id' => $plainId]) === null,
        'Denied bulk delete leaves the product in place.');

    // -------------------------------------------------------------------------
    // 4. Category images
    // -------------------------------------------------------------------------
    echo "\n4. Category image upload, replace, remove and delete\n";
    $categoryName = 'Catalog Image Category ' . bin2hex(random_bytes(3));
    $newCategoryId = CategoryService::create(['name' => $categoryName, 'is_active' => 1], $actorId, '127.0.0.1');
    $createdCategoryIds[] = $newCategoryId;

    $firstImage = $tmpRoot . '/category-one.jpg';
    $secondImage = $tmpRoot . '/category-two.jpg';
    make_image($firstImage, 400, 300);
    make_image($secondImage, 360, 260);

    $uploaded = CategoryService::uploadImage($newCategoryId, file_payload($firstImage), $actorId, '127.0.0.1');
    $storedPath = (string)db_value('SELECT image FROM categories WHERE id = :id', [':id' => $newCategoryId]);
    check($storedPath !== '' && $storedPath === $uploaded['path'], 'Category image path is stored on the category.');
    check(str_starts_with($storedPath, 'uploads_test/categories/'), 'Category image is stored in the isolated test upload directory.');
    check(is_file(dirname(__DIR__, 1) . '/public/' . $storedPath), 'Uploaded category image exists on disk.');
    $storedUrl = product_image_url($storedPath);
    check(str_contains($storedUrl, basename($storedPath)),
        'product_image_url() resolves an uploaded file instead of the default asset.');
    check(product_image_url('uploads_test/categories/missing-file.jpg') === asset('assets/img/product/product-1.webp'),
        'product_image_url() falls back to the default asset for missing files.');
    check(product_image_url('../app/config/config.php') === asset('assets/img/product/product-1.webp'),
        'product_image_url() refuses to resolve paths outside the public directory.');

    $oldAbsolute = dirname(__DIR__, 1) . '/public/' . $storedPath;
    $replaced = CategoryService::uploadImage($newCategoryId, file_payload($secondImage), $actorId, '127.0.0.1');
    check($replaced['path'] !== $storedPath, 'Replacing a category image stores a new path.');
    check(!is_file($oldAbsolute), 'Replacing a category image removes the old file.');
    check(is_file(dirname(__DIR__, 1) . '/public/' . $replaced['path']), 'Replacement category image exists on disk.');

    CategoryService::removeImage($newCategoryId, $actorId, '127.0.0.1');
    check(db_value('SELECT image FROM categories WHERE id = :id', [':id' => $newCategoryId]) === null,
        'Removing a category image clears the database column.');
    check(!is_file(dirname(__DIR__, 1) . '/public/' . $replaced['path']), 'Removing a category image deletes the file.');

    $deleteImage = $tmpRoot . '/category-delete.jpg';
    make_image($deleteImage, 300, 200);
    $deleteUpload = CategoryService::uploadImage($newCategoryId, file_payload($deleteImage), $actorId, '127.0.0.1');
    $deleteAbsolute = dirname(__DIR__, 1) . '/public/' . $deleteUpload['path'];
    CategoryService::delete($newCategoryId, $actorId, '127.0.0.1');
    $createdCategoryIds = array_values(array_diff($createdCategoryIds, [$newCategoryId]));
    check(!is_file($deleteAbsolute), 'Deleting a category removes its image file.');

    $deniedCategory = CategoryService::create(['name' => 'Denied Image Category ' . bin2hex(random_bytes(3)), 'is_active' => 1], $actorId, '127.0.0.1');
    $createdCategoryIds[] = $deniedCategory;
    expect_exception(
        fn() => CategoryService::uploadImage($deniedCategory, file_payload($firstImage), $lowActorId, '127.0.0.1'),
        'lacks required permission',
        'Low-privilege actor cannot upload a category image.'
    );
    check(db_value('SELECT image FROM categories WHERE id = :id', [':id' => $deniedCategory]) === null,
        'Denied category image upload leaves the category unchanged.');

    // -------------------------------------------------------------------------
    // 5. Configurable image limits
    // -------------------------------------------------------------------------
    echo "\n5. Configurable image dimension limits\n";
    $config = require __DIR__ . '/../app/config/config.php';
    check(isset($config['uploads']['max_dimension'], $config['uploads']['max_width'], $config['uploads']['thumb_width']),
        'Upload configuration exposes dimension and width limits.');

    $largeImage = $tmpRoot . '/too-large.jpg';
    make_image($largeImage, 120, 120);
    $strictUploader = new ImageUploadService($tmpRoot . '/uploads', 5242880, 50);
    expect_exception(
        fn() => $strictUploader->upload(file_payload($largeImage)),
        'exceed maximum allowed limit',
        'Images above the configured dimension limit are rejected.'
    );

    $wideImage = $tmpRoot . '/wide.jpg';
    make_image($wideImage, 400, 200);
    $narrowUploader = new ImageUploadService($tmpRoot . '/uploads', 5242880, 6000, 64, 32);
    $narrow = $narrowUploader->upload(file_payload($wideImage));
    $narrowMatches = glob($tmpRoot . '/uploads/*/*/' . basename($narrow['path']));
    $narrowInfo = !empty($narrowMatches) ? getimagesize($narrowMatches[0]) : false;
    check($narrowInfo !== false && (int)$narrowInfo[0] <= 64,
        'Stored image respects the configured maximum width.');

    // -------------------------------------------------------------------------
    // Summary
    // -------------------------------------------------------------------------
    echo "\n==============================================================================\n";
    echo " Summary: {$GLOBALS['passed']} passed, {$GLOBALS['failed']} failed\n";
    echo "==============================================================================\n";

    if ($GLOBALS['failed'] > 0) {
        echo "\nFailures:\n";
        foreach ($GLOBALS['failures'] as $failure) {
            echo " - {$failure}\n";
        }
    }
} finally {
    // Remove fixtures without disturbing existing catalogue data.
    foreach ($createdProductIds as $id) {
        try {
            $pdo->prepare('DELETE FROM products WHERE id = :id')->execute([':id' => $id]);
        } catch (\Throwable $e) {
        }
    }
    foreach ($createdCategoryIds as $id) {
        try {
            $pdo->prepare('DELETE FROM categories WHERE id = :id')->execute([':id' => $id]);
        } catch (\Throwable $e) {
        }
    }
    foreach ($createdUserIds as $id) {
        try {
            $pdo->prepare('DELETE FROM user_roles WHERE user_id = :id')->execute([':id' => $id]);
            $pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $id]);
        } catch (\Throwable $e) {
        }
    }

    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmpRoot, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $entry) {
        $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
    }
    @rmdir($tmpRoot);
}

exit($GLOBALS['failed'] > 0 ? 1 : 0);
