-- ==============================================================================
-- 008: Enforce at most one primary image per product
--
-- Application logic keeps exactly one primary image for every product that has
-- images. This migration adds a database-level guard so a duplicate primary can
-- never be introduced by a bug or a direct query.
--
-- The generated column is NULL for non-primary rows, so the UNIQUE index permits
-- any number of non-primary images while rejecting a second primary per product.
-- ==============================================================================

-- 1. Collapse duplicate primaries: keep the lowest image id per product.
UPDATE product_images pi
JOIN (
    SELECT product_id, MIN(id) AS keep_id
    FROM product_images
    WHERE is_primary = 1
    GROUP BY product_id
) keepers ON keepers.product_id = pi.product_id
SET pi.is_primary = 0
WHERE pi.is_primary = 1 AND pi.id <> keepers.keep_id;

-- 2. Repair products that have images but no primary at all.
UPDATE product_images pi
JOIN (
    SELECT product_id, MIN(id) AS keep_id
    FROM product_images
    GROUP BY product_id
) firsts ON firsts.product_id = pi.product_id AND firsts.keep_id = pi.id
LEFT JOIN (
    SELECT DISTINCT product_id
    FROM product_images
    WHERE is_primary = 1
) primaries ON primaries.product_id = pi.product_id
SET pi.is_primary = 1
WHERE primaries.product_id IS NULL;

-- 3. Add the guard (idempotent on MariaDB 10.5+).
ALTER TABLE product_images
    ADD COLUMN IF NOT EXISTS `primary_product_id` BIGINT UNSIGNED
        GENERATED ALWAYS AS (CASE WHEN `is_primary` = 1 THEN `product_id` ELSE NULL END) STORED,
    ADD UNIQUE KEY IF NOT EXISTS `uq_product_images_one_primary` (`primary_product_id`);
