<?php
/**
 * ShopWise Platform - Product Image Management Integration Tests
 *
 * Covers the image-management defects fixed in this branch:
 *  - configurable upload size limit
 *  - GD availability guard
 *  - upload + database rollback removes orphan files
 *  - delete keeps files until the database commits
 *  - replace preserves metadata and removes the old file only after commit
 *  - reorder validates the complete image set and preserves the primary image
 *  - exactly one primary image per product (application + database guard)
 *  - hard-delete removes files only after the database commits
 *  - service-level authorization for low-privilege actors
 *
 * Run with:  SHOPWISE_CONFIG=testing php scripts/test_image_management.php
 * It only ever touches a database whose name ends with "_test".
 */

require_once __DIR__ . '/../app/bootstrap.php';

use App\Database\Database;
use App\Services\ImageUploadService;
use App\Services\ProductImageService;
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

function make_image(string $path, int $width = 320, int $height = 240, array $rgb = [30, 120, 200]): void
{
    $im = imagecreatetruecolor($width, $height);
    $colour = imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]);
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
function file_payload(string $path, ?string $name = null, string $mime = 'image/jpeg'): array
{
    return [
        'name'     => $name ?? basename($path),
        'type'     => $mime,
        'tmp_name' => $path,
        'error'    => UPLOAD_ERR_OK,
        'size'     => filesize($path),
    ];
}

function upload_files(string $dir): array
{
    if (!is_dir($dir)) {
        return [];
    }
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->isFile() && $file->getFilename() !== '.gitkeep') {
            $files[] = str_replace('\\', '/', $file->getPathname());
        }
    }
    sort($files);
    return $files;
}

function image_row(int $id): ?array
{
    $stmt = Database::getInstance()->prepare('SELECT * FROM product_images WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function primary_count(int $productId): int
{
    $stmt = Database::getInstance()->prepare('SELECT COUNT(*) FROM product_images WHERE product_id = :pid AND is_primary = 1');
    $stmt->execute([':pid' => $productId]);
    return (int)$stmt->fetchColumn();
}

$tmpRoot = sys_get_temp_dir() . '/shopwise_img_mgmt_' . bin2hex(random_bytes(6));
if (!mkdir($tmpRoot, 0755, true) && !is_dir($tmpRoot)) {
    fwrite(STDERR, "Could not create temp directory {$tmpRoot}\n");
    exit(1);
}

$createdUserIds = [];
$createdProductIds = [];
$createdFilePaths = [];
$triggers = [];
$uploadDir = '';

try {
    echo "==============================================================================\n";
    echo " ShopWise Kenya - Product Image Management Integration Tests ({$dbName})\n";
    echo "==============================================================================\n\n";

    // -------------------------------------------------------------------------
    // Fixtures
    // -------------------------------------------------------------------------
    $email = 'image_test_' . bin2hex(random_bytes(5)) . '@test.local';
    $hash = password_hash('ImageTestPass!123', PASSWORD_DEFAULT);
    $stmt = $pdo->prepare("INSERT INTO users (role, first_name, last_name, email, password_hash, status, email_verified_at)
                           VALUES ('super_admin', 'Image', 'Tester', :email, :hash, 'active', NOW())");
    $stmt->execute([':email' => $email, ':hash' => $hash]);
    $actorId = (int)$pdo->lastInsertId();
    $createdUserIds[] = $actorId;
    $pdo->prepare("INSERT INTO user_roles (user_id, role, assigned_at) VALUES (:uid, 'super_admin', NOW())")
        ->execute([':uid' => $actorId]);

    $lowEmail = 'image_low_' . bin2hex(random_bytes(5)) . '@test.local';
    $stmt = $pdo->prepare("INSERT INTO users (role, first_name, last_name, email, password_hash, status, email_verified_at)
                           VALUES ('inventory_manager', 'Low', 'Privilege', :email, :hash, 'active', NOW())");
    $stmt->execute([':email' => $lowEmail, ':hash' => $hash]);
    $lowActorId = (int)$pdo->lastInsertId();
    $createdUserIds[] = $lowActorId;
    $pdo->prepare("INSERT INTO user_roles (user_id, role, assigned_at) VALUES (:uid, 'inventory_manager', NOW())")
        ->execute([':uid' => $lowActorId]);

    $categoryId = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    if ($categoryId <= 0) {
        throw new RuntimeException('No category available in test database.');
    }

    $makeProduct = static function (string $label) use ($pdo, $categoryId, &$createdProductIds): int {
        $slug = 'img-test-' . strtolower($label) . '-' . bin2hex(random_bytes(4));
        $stmt = $pdo->prepare("INSERT INTO products (category_id, name, slug, short_description, description, base_price, is_active)
                               VALUES (:cat, :name, :slug, 'Image test product', '<p>Image test</p>', 1000.00, 1)");
        $stmt->execute([
            ':cat'  => $categoryId,
            ':name' => 'Image Test ' . $label,
            ':slug' => $slug,
        ]);
        $id = (int)$pdo->lastInsertId();
        $createdProductIds[] = $id;
        return $id;
    };

    $productId = $makeProduct('primary');
    $appConfig = require __DIR__ . '/../app/config/config.php';
    $uploadDir = (string)($appConfig['uploads']['products_path'] ?? '');

    $filesBefore = upload_files($uploadDir);

    // -------------------------------------------------------------------------
    // 1. Configurable limit + GD availability
    // -------------------------------------------------------------------------
    echo "\n1. Upload configuration and runtime guards\n";
    $defaultUploader = new ImageUploadService($tmpRoot);
    $configuredMax = (int)($appConfig['uploads']['max_file_size'] ?? 0);
    check($configuredMax > 0, 'Configuration defines uploads.max_file_size.');
    check($defaultUploader->getMaxBytes() === $configuredMax, 'ImageUploadService honours uploads.max_file_size instead of a hardcoded 5MB.');
    $overrideUploader = new ImageUploadService($tmpRoot, 123456);
    check($overrideUploader->getMaxBytes() === 123456, 'Explicit maxBytes override still works for callers/tests.');
    check(ImageUploadService::isGdAvailable(), 'GD image processing is available (clear guard exists when it is not).');

    // -------------------------------------------------------------------------
    // 2. Add images: primary assignment, files, thumbnails
    // -------------------------------------------------------------------------
    echo "\n2. Upload and primary-image assignment\n";
    $img1 = $tmpRoot . '/one.jpg';
    make_image($img1, 320, 240, [200, 40, 40]);

    $res1 = ProductImageService::addImages($productId, file_payload($img1), null, 'Front view', $actorId, '127.0.0.1');
    check(count($res1['saved']) === 1, 'First upload saved one image row.');
    $firstId = (int)($res1['saved'][0]['id'] ?? 0);
    $firstRow = image_row($firstId);
    check($firstRow !== null, 'First image row exists.');
    check((int)($firstRow['is_primary'] ?? 0) === 1, 'First image becomes primary automatically.');
    check(primary_count($productId) === 1, 'Product has exactly one primary after first upload.');

    $firstPath = (string)($firstRow['path'] ?? '');
    $createdFilePaths[] = $firstPath;
    $publicRoot = dirname(__DIR__) . '/public';
    check($firstPath !== '' && is_file($publicRoot . '/' . $firstPath), 'Uploaded main image file exists on disk.');
    $thumbPath = preg_replace('/(\.[a-zA-Z0-9]+)$/', '_thumb$1', $firstPath);
    check($thumbPath !== null && is_file($publicRoot . '/' . $thumbPath), 'Generated thumbnail exists on disk.');

    $img2 = $tmpRoot . '/two.png';
    make_image($img2, 300, 300, [40, 200, 40]);
    $res2 = ProductImageService::addImages($productId, file_payload($img2, 'two.png', 'image/png'), null, 'Side view', $actorId, '127.0.0.1');
    $secondId = (int)($res2['saved'][0]['id'] ?? 0);
    $createdFilePaths[] = (string)($res2['saved'][0]['path'] ?? '');

    $img3 = $tmpRoot . '/three.jpg';
    make_image($img3, 280, 260, [40, 40, 200]);
    $res3 = ProductImageService::addImages($productId, file_payload($img3), null, 'Back view', $actorId, '127.0.0.1');
    $thirdId = (int)($res3['saved'][0]['id'] ?? 0);
    $createdFilePaths[] = (string)($res3['saved'][0]['path'] ?? '');

    check(primary_count($productId) === 1, 'Adding more images does not create a second primary.');
    check((int)(image_row($firstId)['is_primary'] ?? 0) === 1, 'The original primary is preserved when more images are added.');

    // -------------------------------------------------------------------------
    // 3. Reorder
    // -------------------------------------------------------------------------
    echo "\n3. Reordering\n";
    ProductImageService::reorder($productId, [$thirdId, $firstId, $secondId], $actorId, '127.0.0.1');
    $rows = ProductImageService::getByProductId($productId);
    $orderMap = [];
    foreach ($rows as $row) {
        $orderMap[(int)$row['id']] = (int)$row['sort_order'];
    }
    check($orderMap[$thirdId] === 1 && $orderMap[$firstId] === 2 && $orderMap[$secondId] === 3, 'Reorder applies the requested sort positions.');
    check((int)(image_row($firstId)['is_primary'] ?? 0) === 1, 'Reordering does not change the primary image.');

    $beforeInvalid = array_map(static fn(array $r): int => (int)$r['sort_order'], ProductImageService::getByProductId($productId));
    expect_exception(
        fn() => ProductImageService::reorder($productId, [$thirdId, $firstId], $actorId, '127.0.0.1'),
        'every image',
        'Incomplete reorder is rejected instead of silently dropping images.'
    );
    $afterInvalid = array_map(static fn(array $r): int => (int)$r['sort_order'], ProductImageService::getByProductId($productId));
    check($beforeInvalid === $afterInvalid, 'Rejected reorder leaves sort order unchanged.');

    // -------------------------------------------------------------------------
    // 4. Set primary
    // -------------------------------------------------------------------------
    echo "\n4. Primary-image consistency\n";
    ProductImageService::setPrimary($productId, $secondId, $actorId, '127.0.0.1');
    check(primary_count($productId) === 1, 'Set primary leaves exactly one primary image.');
    check((int)(image_row($secondId)['is_primary'] ?? 0) === 1, 'Set primary switches to the selected image.');

    $indexExists = (bool)$pdo->query("SHOW INDEX FROM product_images WHERE Key_name = 'uq_product_images_one_primary'")->fetch();
    check($indexExists, 'Database unique guard for one primary per product is installed.');
    if ($indexExists) {
        expect_exception(
            fn() => $pdo->prepare('UPDATE product_images SET is_primary = 1 WHERE id = :id')->execute([':id' => $firstId]),
            'Duplicate entry',
            'Database rejects a second primary image for the same product.'
        );
        check(primary_count($productId) === 1, 'Failed duplicate-primary update leaves the original primary intact.');
    }

    // -------------------------------------------------------------------------
    // 5. Replace
    // -------------------------------------------------------------------------
    echo "\n5. Replace image file\n";
    $beforeReplace = image_row($firstId);
    $oldPath = (string)$beforeReplace['path'];
    $oldAlt = (string)$beforeReplace['alt_text'];
    $oldSort = (int)$beforeReplace['sort_order'];
    $oldPrimary = (int)$beforeReplace['is_primary'];

    $replacement = $tmpRoot . '/replacement.png';
    make_image($replacement, 360, 360, [220, 180, 20]);
    $replaceResult = ProductImageService::replace($productId, $firstId, file_payload($replacement, 'replacement.png', 'image/png'), $actorId, '127.0.0.1');
    $afterReplace = image_row($firstId);
    $newPath = (string)$afterReplace['path'];
    $createdFilePaths[] = $newPath;

    check($newPath !== $oldPath, 'Replace updates the stored path.');
    check($replaceResult['path'] === $newPath, 'Replace returns the new path.');
    check(is_file($publicRoot . '/' . $newPath), 'Replacement file exists on disk.');
    check(!is_file($publicRoot . '/' . $oldPath), 'Old file is removed only after the replacement commits.');
    check((string)$afterReplace['alt_text'] === $oldAlt, 'Replace preserves alt text.');
    check((int)$afterReplace['sort_order'] === $oldSort, 'Replace preserves gallery position.');
    check((int)$afterReplace['is_primary'] === $oldPrimary, 'Replace preserves primary status.');

    $beforeInvalidReplace = (string)image_row($firstId)['path'];
    $badFile = $tmpRoot . '/bad.jpg';
    file_put_contents($badFile, 'not an image');
    expect_exception(
        fn() => ProductImageService::replace($productId, $firstId, file_payload($badFile), $actorId, '127.0.0.1'),
        '',
        'Invalid replacement file is rejected.'
    );
    check((string)image_row($firstId)['path'] === $beforeInvalidReplace, 'Failed replacement leaves the original path intact.');
    check(is_file($publicRoot . '/' . $beforeInvalidReplace), 'Failed replacement leaves the original file on disk.');

    // -------------------------------------------------------------------------
    // 6. Add rollback (database failure)
    // -------------------------------------------------------------------------
    echo "\n6. Upload rollback\n";
    $filesBeforeRollback = upload_files($uploadDir);
    $rowsBeforeRollback = (int)$pdo->query('SELECT COUNT(*) FROM product_images')->fetchColumn();

    $pdo->exec("CREATE TRIGGER test_fail_image_insert BEFORE INSERT ON product_images FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced image insert failure'");
    $triggers[] = 'test_fail_image_insert';
    expect_exception(
        fn() => ProductImageService::addImages($productId, file_payload($img1), null, 'Rollback test', $actorId, '127.0.0.1'),
        'forced image insert failure',
        'Database failure during upload is surfaced to the caller.'
    );
    $pdo->exec('DROP TRIGGER test_fail_image_insert');
    $triggers = array_values(array_diff($triggers, ['test_fail_image_insert']));

    check(upload_files($uploadDir) === $filesBeforeRollback, 'Failed upload leaves no orphan image files on disk.');
    check((int)$pdo->query('SELECT COUNT(*) FROM product_images')->fetchColumn() === $rowsBeforeRollback, 'Failed upload leaves no image rows behind.');

    // -------------------------------------------------------------------------
    // 7. Delete rollback and success
    // -------------------------------------------------------------------------
    echo "\n7. Delete rollback and file cleanup\n";
    $deleteId = $firstId;
    $deletePath = (string)image_row($deleteId)['path'];

    $pdo->exec("CREATE TRIGGER test_fail_image_delete BEFORE DELETE ON product_images FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced image delete failure'");
    $triggers[] = 'test_fail_image_delete';
    expect_exception(
        fn() => ProductImageService::delete($productId, $deleteId, $actorId, '127.0.0.1'),
        'forced image delete failure',
        'Database failure during delete is surfaced to the caller.'
    );
    $pdo->exec('DROP TRIGGER test_fail_image_delete');
    $triggers = array_values(array_diff($triggers, ['test_fail_image_delete']));

    check(image_row($deleteId) !== null, 'Failed delete leaves the image row in the database.');
    check(is_file($publicRoot . '/' . $deletePath), 'Failed delete leaves the image file on disk.');

    ProductImageService::delete($productId, $deleteId, $actorId, '127.0.0.1');
    check(image_row($deleteId) === null, 'Successful delete removes the image row.');
    check(!is_file($publicRoot . '/' . $deletePath), 'Successful delete removes the image file.');
    check(primary_count($productId) === 1, 'Deleting the primary promotes another image and keeps exactly one primary.');

    // -------------------------------------------------------------------------
    // 8. Hard delete rollback and file cleanup
    // -------------------------------------------------------------------------
    echo "\n8. Product hard-delete file cleanup\n";
    $hardProductId = $makeProduct('harddelete');
    $hardUpload = ProductImageService::addImages($hardProductId, file_payload($img2, 'hard.png', 'image/png'), null, 'Hard delete image', $actorId, '127.0.0.1');
    $hardImageId = (int)($hardUpload['saved'][0]['id'] ?? 0);
    $hardPath = (string)image_row($hardImageId)['path'];
    $createdFilePaths[] = $hardPath;
    check(is_file($publicRoot . '/' . $hardPath), 'Hard-delete fixture image exists before deletion.');

    $pdo->exec("CREATE TRIGGER test_fail_product_delete BEFORE DELETE ON products FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced product delete failure'");
    $triggers[] = 'test_fail_product_delete';
    expect_exception(
        fn() => ProductService::hardDelete($hardProductId, $actorId, '127.0.0.1'),
        'forced product delete failure',
        'Database failure during hard delete is surfaced to the caller.'
    );
    $pdo->exec('DROP TRIGGER test_fail_product_delete');
    $triggers = array_values(array_diff($triggers, ['test_fail_product_delete']));
    check(is_file($publicRoot . '/' . $hardPath), 'Failed hard delete leaves the product image file on disk.');

    ProductService::hardDelete($hardProductId, $actorId, '127.0.0.1');
    check(!is_file($publicRoot . '/' . $hardPath), 'Successful hard delete removes the product image file.');
    $createdProductIds = array_values(array_diff($createdProductIds, [$hardProductId]));

    // -------------------------------------------------------------------------
    // 9. Service-level authorization
    // -------------------------------------------------------------------------
    echo "\n9. Service-level authorization\n";
    $filesBeforeLow = upload_files($uploadDir);
    expect_exception(
        fn() => ProductImageService::addImages($productId, file_payload($img3), null, 'Unauthorized', $lowActorId, '127.0.0.1'),
        'lacks required permission',
        'Low-privilege actor cannot upload images through the service.'
    );
    check(upload_files($uploadDir) === $filesBeforeLow, 'Unauthorized upload writes no files.');

    $survivor = ProductImageService::getByProductId($productId);
    $survivorId = (int)($survivor[0]['id'] ?? 0);
    $survivorPath = (string)($survivor[0]['path'] ?? '');
    expect_exception(
        fn() => ProductImageService::delete($productId, $survivorId, $lowActorId, '127.0.0.1'),
        'lacks required permission',
        'Low-privilege actor cannot delete images through the service.'
    );
    check(image_row($survivorId) !== null && is_file($publicRoot . '/' . $survivorPath), 'Unauthorized delete leaves the row and file intact.');

} catch (\Throwable $e) {
    fail('Unexpected test error: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    // Drop any trigger left behind by a failed assertion.
    foreach ($triggers as $trigger) {
        try {
            $pdo->exec('DROP TRIGGER IF EXISTS ' . $trigger);
        } catch (\Throwable $e) {
            // ignore cleanup errors
        }
    }

    // Remove uploaded files created by this test.
    foreach (array_unique($createdFilePaths) as $path) {
        if ($path !== '') {
            ImageUploadService::removeFiles($path);
        }
    }

    // Remove test products (cascades images/variants), then audit rows and users.
    foreach (array_unique($createdProductIds) as $id) {
        try {
            $pdo->prepare('DELETE FROM products WHERE id = :id')->execute([':id' => $id]);
        } catch (\Throwable $e) {
            // ignore
        }
    }
    foreach ($createdUserIds as $id) {
        try {
            $pdo->prepare('DELETE FROM audit_log WHERE actor_user_id = :id')->execute([':id' => $id]);
            $pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $id]);
        } catch (\Throwable $e) {
            // ignore
        }
    }

    // Remove temp images and directory.
    if (is_dir($tmpRoot)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tmpRoot, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($tmpRoot);
    }
}

echo "\n==============================================================================\n";
echo " Summary: {$GLOBALS['passed']} passed, {$GLOBALS['failed']} failed\n";
if ($GLOBALS['failed'] > 0) {
    echo " Failures:\n";
    foreach ($GLOBALS['failures'] as $failure) {
        echo "  - {$failure}\n";
    }
}
echo "==============================================================================\n";

exit($GLOBALS['failed'] === 0 ? 0 : 1);
