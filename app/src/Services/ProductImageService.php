<?php

namespace App\Services;

use App\Database\Database;
use DomainException;
use InvalidArgumentException;
use PDO;
use RuntimeException;

class ProductImageService
{
    /**
     * Get all images for a product ordered by sort_order ASC, id ASC
     */
    public static function getByProductId(int $productId): array
    {
        $pdo = Database::getInstance();
        $stmt = $pdo->prepare("SELECT * FROM product_images WHERE product_id = :product_id ORDER BY sort_order ASC, id ASC");
        $stmt->execute([':product_id' => $productId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Find image by ID
     */
    public static function find(int $imageId): ?array
    {
        $pdo = Database::getInstance();
        $stmt = $pdo->prepare("SELECT * FROM product_images WHERE id = :id");
        $stmt->execute([':id' => $imageId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Ensure a product has exactly one primary image (when it has any images).
     *
     * Keeps the existing primary when one is already set, otherwise promotes the
     * first image by sort order. Clears any accidental duplicate primaries.
     */
    private static function normalizePrimary(PDO $pdo, int $productId): void
    {
        $stmt = $pdo->prepare(
            "SELECT id FROM product_images WHERE product_id = :pid
             ORDER BY is_primary DESC, sort_order ASC, id ASC LIMIT 1"
        );
        $stmt->execute([':pid' => $productId]);
        $keepId = $stmt->fetchColumn();

        if ($keepId === false || $keepId === null) {
            return;
        }

        $update = $pdo->prepare(
            "UPDATE product_images
             SET is_primary = CASE WHEN id = :keep THEN 1 ELSE 0 END
             WHERE product_id = :pid"
        );
        $update->execute([':keep' => (int)$keepId, ':pid' => $productId]);
    }

    /**
     * Add uploaded images to product
     *
     * @param int $productId
     * @param array $files Uploaded files ($_FILES['images'])
     * @param string|null $color Optional variant color association
     * @param string|null $altText Optional fallback alt text
     * @param int $actorId
     * @param string $ip
     * @return array [ 'saved' => array, 'errors' => array ]
     */
    public static function addImages(int $productId, array $files, ?string $color, ?string $altText, int $actorId, string $ip): array
    {
        Permissions::require('products.edit', $actorId);

        $pdo = Database::getInstance();
        $pStmt = $pdo->prepare("SELECT id, name FROM products WHERE id = :id");
        $pStmt->execute([':id' => $productId]);
        $product = $pStmt->fetch(PDO::FETCH_ASSOC);
        if (!$product) {
            throw new DomainException("Product not found.");
        }

        // Verify color exists in product variants if specified
        if (!empty($color)) {
            $cStmt = $pdo->prepare("SELECT 1 FROM product_variants WHERE product_id = :pid AND color = :color LIMIT 1");
            $cStmt->execute([':pid' => $productId, ':color' => $color]);
            if (!$cStmt->fetchColumn()) {
                throw new InvalidArgumentException("Color '{$color}' does not exist in any variant of this product.");
            }
        } else {
            $color = null;
        }

        $uploader = new ImageUploadService();
        $uploadResult = $uploader->uploadMultiple($files);

        // Track every file written to disk so a failed database write can roll it back.
        $uploadedPaths = array_map(
            static fn(array $uploaded): string => (string)$uploaded['path'],
            $uploadResult['success']
        );

        $savedImages = [];
        try {
            $pdo->beginTransaction();

            // Check if product already has a primary image
            $primStmt = $pdo->prepare("SELECT COUNT(*) FROM product_images WHERE product_id = :pid AND is_primary = 1");
            $primStmt->execute([':pid' => $productId]);
            $hasPrimary = ((int)$primStmt->fetchColumn()) > 0;

            // Get max sort_order
            $maxSortStmt = $pdo->prepare("SELECT COALESCE(MAX(sort_order), 0) FROM product_images WHERE product_id = :pid");
            $maxSortStmt->execute([':pid' => $productId]);
            $currentSort = (int)$maxSortStmt->fetchColumn();

            $insertStmt = $pdo->prepare("INSERT INTO product_images 
                (product_id, color, path, alt_text, sort_order, is_primary)
                VALUES (:pid, :color, :path, :alt_text, :sort_order, :is_primary)");

            foreach ($uploadResult['success'] as $idx => $uploaded) {
                $currentSort++;
                $isPrimary = (!$hasPrimary && $idx === 0) ? 1 : 0;
                if ($isPrimary) {
                    $hasPrimary = true;
                }

                $imageAlt = !empty($altText) ? $altText : ($product['name'] . ' - Image ' . $currentSort);

                $insertStmt->execute([
                    ':pid'        => $productId,
                    ':color'      => $color,
                    ':path'       => $uploaded['path'],
                    ':alt_text'   => $imageAlt,
                    ':sort_order' => $currentSort,
                    ':is_primary' => $isPrimary,
                ]);

                $imageId = (int)$pdo->lastInsertId();
                $savedImages[] = [
                    'id'         => $imageId,
                    'path'       => $uploaded['path'],
                    'alt_text'   => $imageAlt,
                    'is_primary' => $isPrimary,
                ];
            }

            // Guarantee exactly one primary whenever the product has images.
            self::normalizePrimary($pdo, $productId);

            if (!empty($savedImages)) {
                AuditLogger::log($actorId, 'upload_images', 'product_images', $productId, [
                    'count'  => count($savedImages),
                    'images' => $savedImages,
                ], $ip);
            }

            $pdo->commit();

            return [
                'saved'  => $savedImages,
                'errors' => $uploadResult['errors'],
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // The database rejected the write: remove the files we just created.
            foreach ($uploadedPaths as $path) {
                ImageUploadService::removeFiles($path);
            }
            throw $e;
        }
    }

    /**
     * Set an image as primary (exactly one primary per product)
     */
    public static function setPrimary(int $productId, int $imageId, int $actorId, string $ip): bool
    {
        Permissions::require('products.edit', $actorId);

        $image = self::find($imageId);
        if (!$image || (int)$image['product_id'] !== $productId) {
            throw new DomainException("Image does not belong to this product.");
        }

        $pdo = Database::getInstance();
        $pdo->beginTransaction();
        try {
            // Set all images of this product to not primary
            $unsetStmt = $pdo->prepare("UPDATE product_images SET is_primary = 0 WHERE product_id = :pid");
            $unsetStmt->execute([':pid' => $productId]);

            // Set target image to primary
            $setStmt = $pdo->prepare("UPDATE product_images SET is_primary = 1 WHERE id = :id AND product_id = :pid");
            $setStmt->execute([':id' => $imageId, ':pid' => $productId]);
            if ($setStmt->rowCount() !== 1) {
                throw new RuntimeException("Could not update the selected image. Please refresh and try again.");
            }

            // Defensive invariant check: exactly one primary must remain.
            $checkStmt = $pdo->prepare("SELECT COUNT(*) FROM product_images WHERE product_id = :pid AND is_primary = 1");
            $checkStmt->execute([':pid' => $productId]);
            if ((int)$checkStmt->fetchColumn() !== 1) {
                throw new RuntimeException("Primary image consistency check failed.");
            }

            AuditLogger::log($actorId, 'set_primary', 'product_images', $imageId, [
                'product_id' => $productId,
                'path'       => $image['path'],
            ], $ip);

            $pdo->commit();
            return true;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Reorder images via an array of image IDs in new order
     */
    public static function reorder(int $productId, array $orderedIds, int $actorId, string $ip): bool
    {
        Permissions::require('products.edit', $actorId);

        $pdo = Database::getInstance();

        $currentStmt = $pdo->prepare("SELECT id FROM product_images WHERE product_id = :pid ORDER BY sort_order ASC, id ASC");
        $currentStmt->execute([':pid' => $productId]);
        $currentIds = array_map('intval', $currentStmt->fetchAll(PDO::FETCH_COLUMN));

        $requested = [];
        foreach ($orderedIds as $id) {
            if (!is_scalar($id) || (int)$id <= 0) {
                throw new InvalidArgumentException("Invalid image order submitted.");
            }
            $requested[] = (int)$id;
        }

        if (count($requested) !== count(array_unique($requested))) {
            throw new InvalidArgumentException("Image order contains duplicate images.");
        }

        // Require a complete, exact set so no image can be silently dropped or
        // left with a duplicate sort position.
        $sortedCurrent = $currentIds;
        $sortedRequested = $requested;
        sort($sortedCurrent);
        sort($sortedRequested);
        if ($sortedCurrent !== $sortedRequested) {
            throw new InvalidArgumentException("Image order must include every image for this product exactly once.");
        }

        $pdo->beginTransaction();
        try {
            $updateStmt = $pdo->prepare("UPDATE product_images SET sort_order = :sort WHERE id = :id AND product_id = :pid");
            foreach ($requested as $index => $id) {
                $updateStmt->execute([
                    ':sort' => $index + 1,
                    ':id'   => $id,
                    ':pid'  => $productId,
                ]);
            }

            AuditLogger::log($actorId, 'reorder', 'product_images', $productId, [
                'ordered_ids' => $requested,
            ], $ip);

            $pdo->commit();
            return true;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Update image metadata (alt_text, color)
     */
    public static function update(int $productId, int $imageId, array $data, int $actorId, string $ip): bool
    {
        Permissions::require('products.edit', $actorId);

        $image = self::find($imageId);
        if (!$image || (int)$image['product_id'] !== $productId) {
            throw new DomainException("Image does not belong to this product.");
        }

        $pdo = Database::getInstance();

        $altText = trim($data['alt_text'] ?? $image['alt_text']);
        if ($altText === '') {
            $altText = 'Product Image';
        }

        $color = array_key_exists('color', $data) ? trim($data['color'] ?? '') : $image['color'];
        if ($color !== '') {
            // Verify color exists in product variants
            $cStmt = $pdo->prepare("SELECT 1 FROM product_variants WHERE product_id = :pid AND color = :color LIMIT 1");
            $cStmt->execute([':pid' => $productId, ':color' => $color]);
            if (!$cStmt->fetchColumn()) {
                throw new InvalidArgumentException("Color '{$color}' does not exist in any variant of this product.");
            }
        } else {
            $color = null;
        }

        $stmt = $pdo->prepare("UPDATE product_images SET alt_text = :alt, color = :color WHERE id = :id AND product_id = :pid");
        $stmt->execute([
            ':alt'   => $altText,
            ':color' => $color,
            ':id'    => $imageId,
            ':pid'   => $productId,
        ]);

        AuditLogger::log($actorId, 'update', 'product_images', $imageId, [
            'product_id' => $productId,
            'alt_text'   => $altText,
            'color'      => $color,
        ], $ip);

        return true;
    }

    /**
     * Delete image and promote next image if primary was deleted
     */
    public static function delete(int $productId, int $imageId, int $actorId, string $ip): bool
    {
        Permissions::require('products.delete', $actorId);

        $image = self::find($imageId);
        if (!$image || (int)$image['product_id'] !== $productId) {
            throw new DomainException("Image does not belong to this product.");
        }

        $pdo = Database::getInstance();
        $pdo->beginTransaction();
        try {
            $wasPrimary = (int)$image['is_primary'] === 1;

            // Delete record
            $delStmt = $pdo->prepare("DELETE FROM product_images WHERE id = :id AND product_id = :pid");
            $delStmt->execute([':id' => $imageId, ':pid' => $productId]);
            if ($delStmt->rowCount() !== 1) {
                throw new RuntimeException("Image could not be deleted. Please refresh and try again.");
            }

            // Promote the next image (or repair a missing/duplicate primary).
            self::normalizePrimary($pdo, $productId);

            AuditLogger::log($actorId, 'delete', 'product_images', $imageId, [
                'product_id'  => $productId,
                'path'        => $image['path'],
                'was_primary' => $wasPrimary,
            ], $ip);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        // Only remove files once the database transaction has committed. If the
        // commit failed above, the row still exists and its files must remain.
        ImageUploadService::removeFiles($image['path']);

        return true;
    }

    /**
     * Replace an existing image's file while preserving its metadata, colour tag,
     * sort position and primary status.
     *
     * The new file is written first. If the database update fails the new file is
     * removed and the original file is left untouched. The old file is only
     * removed after a successful commit.
     */
    public static function replace(int $productId, int $imageId, array $file, int $actorId, string $ip): array
    {
        Permissions::require('products.edit', $actorId);

        $image = self::find($imageId);
        if (!$image || (int)$image['product_id'] !== $productId) {
            throw new DomainException("Image does not belong to this product.");
        }

        $uploader = new ImageUploadService();
        $uploaded = $uploader->upload($file);
        $newPath = (string)$uploaded['path'];

        $pdo = Database::getInstance();
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("UPDATE product_images SET path = :path WHERE id = :id AND product_id = :pid");
            $stmt->execute([
                ':path' => $newPath,
                ':id'   => $imageId,
                ':pid'  => $productId,
            ]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException("Image replacement could not be saved. Please refresh and try again.");
            }

            AuditLogger::log($actorId, 'replace_image', 'product_images', $imageId, [
                'product_id' => $productId,
                'old_path'   => $image['path'],
                'new_path'   => $newPath,
            ], $ip);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Database rejected the change: discard the new file, keep the old one.
            ImageUploadService::removeFiles($newPath);
            throw $e;
        }

        // Commit succeeded: the old file is now safe to remove.
        if ($image['path'] !== $newPath) {
            ImageUploadService::removeFiles($image['path']);
        }

        return [
            'path'       => $newPath,
            'thumb_path' => $uploaded['thumb_path'] ?? null,
        ];
    }
}
