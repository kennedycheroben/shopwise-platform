<?php

namespace App\Services;

use RuntimeException;

/**
 * Secure Product Image Upload & Processing Service
 */
class ImageUploadService
{
    private string $baseUploadDir;
    private int $maxBytes;
    private int $maxDimension;
    private int $maxWidth;
    private int $thumbWidth;
    private array $allowedExtensions = ['jpg', 'jpeg', 'png', 'webp'];
    private array $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(?string $baseUploadDir = null, ?int $maxBytes = null, ?int $maxDimension = null, ?int $maxWidth = null, ?int $thumbWidth = null)
    {
        $config = require dirname(__DIR__, 2) . '/config/config.php';
        if ($baseUploadDir === null) {
            $defaultPublicDir = function_exists('public_dir') ? public_dir() : (dirname(__DIR__, 3) . '/public');
            $baseUploadDir = $config['uploads']['products_path'] ?? ($defaultPublicDir . '/uploads/products');
        }
        if ($maxBytes === null) {
            // Honour the configurable limit (UPLOAD_MAX_FILE_SIZE_MB) instead of a hardcoded value.
            $maxBytes = (int)($config['uploads']['max_file_size'] ?? 5242880);
        }
        $this->baseUploadDir = $baseUploadDir;
        $this->maxBytes = $maxBytes;
        $this->maxDimension = $maxDimension ?? (int)($config['uploads']['max_dimension'] ?? 6000);
        $this->maxWidth = $maxWidth ?? (int)($config['uploads']['max_width'] ?? 1200);
        $this->thumbWidth = $thumbWidth ?? (int)($config['uploads']['thumb_width'] ?? 400);

        // Defensive bounds: a misconfigured value must never disable validation.
        $this->maxDimension = max(100, $this->maxDimension);
        $this->maxWidth = max(50, $this->maxWidth);
        $this->thumbWidth = max(50, $this->thumbWidth);
    }

    /**
     * The effective maximum upload size in bytes (from configuration unless overridden).
     */
    public function getMaxBytes(): int
    {
        return $this->maxBytes;
    }

    /**
     * Whether the GD extension required for image processing is available.
     */
    public static function isGdAvailable(): bool
    {
        return extension_loaded('gd') && function_exists('imagecreatetruecolor');
    }

    /**
     * Delete an uploaded image and its generated thumbnail.
     *
     * Only paths inside the public uploads directory are ever touched. Deletion is
     * best-effort because the database has already been committed when this runs.
     */
    public static function removeFiles(?string $relativePath): void
    {
        if ($relativePath === null || $relativePath === '') {
            return;
        }

        $relativePath = str_replace('\\', '/', ltrim($relativePath, '/'));
        if (!preg_match('#^uploads(?:_test)?/#', $relativePath) || str_contains($relativePath, '..')) {
            return;
        }

        $publicDir = function_exists('public_dir') ? public_dir() : str_replace('\\', '/', dirname(__DIR__, 3) . '/public');
        $mainPath = $publicDir . '/' . $relativePath;

        // Defence in depth: the resolved path must remain inside public/.
        $normalized = str_replace('\\', '/', $mainPath);
        if (!str_starts_with($normalized, $publicDir . '/')) {
            return;
        }

        if (is_file($mainPath)) {
            @unlink($mainPath);
        }

        $thumbPath = preg_replace('/(\.[a-zA-Z0-9]+)$/', '_thumb$1', $mainPath);
        if ($thumbPath !== null && $thumbPath !== $mainPath && is_file($thumbPath)) {
            @unlink($thumbPath);
        }
    }

    /**
     * Get or create directory for current year and month: public/uploads/products/<yyyy>/<mm>/
     */
    private function getTargetDirectory(): array
    {
        $year = date('Y');
        $month = date('m');
        
        $publicDir = function_exists('public_dir') ? public_dir() : str_replace('\\', '/', dirname(__DIR__, 3) . '/public');
        $normalizedBase = rtrim(str_replace('\\', '/', $this->baseUploadDir), '/');
        if (str_starts_with($normalizedBase, $publicDir)) {
            $relativeBase = ltrim(substr($normalizedBase, strlen($publicDir)), '/');
        } else {
            $relativeBase = 'uploads/products';
        }
        $relativeDir = "{$relativeBase}/{$year}/{$month}";
        $absoluteDir = "{$normalizedBase}/{$year}/{$month}";

        if (!is_dir($absoluteDir)) {
            if (!mkdir($absoluteDir, 0755, true) && !is_dir($absoluteDir)) {
                throw new RuntimeException("Upload directory '{$absoluteDir}' could not be created. Please verify server directory permissions (0755).");
            }
            @chmod($absoluteDir, 0755);
        }

        // Verify directory is not world-writable for security. POSIX permission
        // bits are not meaningful on Windows, where fileperms() always reports
        // broad access, so this check only applies to POSIX filesystems.
        if (PHP_OS_FAMILY !== 'Windows') {
            $perms = fileperms($absoluteDir);
            if ($perms !== false && ($perms & 0002)) {
                @chmod($absoluteDir, 0755);
                clearstatcache(true, $absoluteDir);
                $perms = fileperms($absoluteDir);
                if ($perms !== false && ($perms & 0002)) {
                    throw new RuntimeException("Security violation: Upload directory '{$absoluteDir}' is world-writable. Directory must have restrictive 0755 permissions and be owned by the web server user (e.g. www-data or daemon).");
                }
            }
        }

        if (!is_writable($absoluteDir)) {
            throw new RuntimeException("Upload directory '{$absoluteDir}' is not writable by the web server. Please ensure directory permissions are set to 0755 and owned by the web server user (e.g. chown -R www-data:www-data or daemon:daemon).");
        }

        return [$relativeDir, $absoluteDir];
    }

    /**
     * Process multiple uploaded files (from <input type="file" name="images[]" multiple>)
     * Rejects invalid files individually without failing the whole batch.
     *
     * @param array $files Normalized array of file arrays, or $_FILES['images'] structure
     * @return array [ 'success' => array, 'errors' => array ]
     */
    public function uploadMultiple(array $files, ?int $maxWidth = null, ?int $thumbWidth = null): array
    {
        $maxWidth = $maxWidth ?? $this->maxWidth;
        $thumbWidth = $thumbWidth ?? $this->thumbWidth;
        $normalized = $this->normalizeFilesArray($files);
        $results = [
            'success' => [],
            'errors'  => [],
        ];

        foreach ($normalized as $index => $file) {
            $origName = $file['name'] ?? "File #{$index}";
            try {
                $uploaded = $this->upload($file, $maxWidth, $thumbWidth);
                $uploaded['original_name'] = $origName;
                $results['success'][] = $uploaded;
            } catch (\Throwable $e) {
                $results['errors'][] = [
                    'file'    => $origName,
                    'message' => $e->getMessage(),
                ];
            }
        }

        return $results;
    }

    /**
     * Convert PHP's $_FILES multi-file array into clean array of single file arrays
     */
    public function normalizeFilesArray(array $files): array
    {
        $normalized = [];
        if (!isset($files['name'])) {
            return $files;
        }

        if (is_array($files['name'])) {
            $count = count($files['name']);
            for ($i = 0; $i < $count; $i++) {
                if ($files['error'][$i] === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                $normalized[] = [
                    'name'     => $files['name'][$i],
                    'type'     => $files['type'][$i] ?? '',
                    'tmp_name' => $files['tmp_name'][$i],
                    'error'    => $files['error'][$i],
                    'size'     => $files['size'][$i],
                ];
            }
        } else {
            if ($files['error'] !== UPLOAD_ERR_NO_FILE) {
                $normalized[] = $files;
            }
        }

        return $normalized;
    }

    /**
     * Process an uploaded file and save optimized WebP image and thumbnail
     *
     * @param array $file Single $_FILES array entry
     * @param int $maxWidth Max width for standard display (default 1200)
     * @param int $thumbWidth Width for thumbnail (default 400)
     * @return array [ 'filename' => string, 'path' => string, 'thumb_path' => string ]
     */
    public function upload(array $file, ?int $maxWidth = null, ?int $thumbWidth = null): array
    {
        $maxWidth = $maxWidth ?? $this->maxWidth;
        $thumbWidth = $thumbWidth ?? $this->thumbWidth;

        if (!isset($file['error']) || is_array($file['error'])) {
            throw new RuntimeException("Invalid file upload parameters.");
        }

        switch ($file['error']) {
            case UPLOAD_ERR_OK:
                break;
            case UPLOAD_ERR_NO_FILE:
                throw new RuntimeException("No file was uploaded.");
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                throw new RuntimeException("Uploaded file exceeds allowable size limit.");
            default:
                throw new RuntimeException("An error occurred during file upload (code {$file['error']}).");
        }

        if ($file['size'] > $this->maxBytes) {
            $limitMb = round($this->maxBytes / 1048576, 1);
            throw new RuntimeException("File exceeds maximum allowed size of {$limitMb}MB.");
        }

        // Validate extension against strict allowlist
        $ext = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
        if (!in_array($ext, $this->allowedExtensions, true)) {
            throw new RuntimeException("Invalid file extension (.{$ext}). Only JPG, PNG, and WebP images are permitted.");
        }

        if (empty($file['tmp_name']) || !is_file($file['tmp_name'])) {
            throw new RuntimeException("Uploaded temporary file is not accessible.");
        }

        // Validate genuine MIME type via finfo
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $file['tmp_name']);
        if (PHP_VERSION_ID < 80500 && is_resource($finfo)) {
            @finfo_close($finfo);
        }

        if (!in_array($mime, $this->allowedMimes, true)) {
            throw new RuntimeException("Invalid file type detected ({$mime}). Only genuine JPG, PNG, or WebP images are permitted.");
        }

        // Verify image dimensions with getimagesize
        $imageInfo = getimagesize($file['tmp_name']);
        if ($imageInfo === false) {
            throw new RuntimeException("The uploaded file is not a valid, decodable image.");
        }

        [$origWidth, $origHeight, $imageType] = $imageInfo;

        if ($origWidth <= 0 || $origHeight <= 0) {
            throw new RuntimeException("Invalid image dimensions ({$origWidth}x{$origHeight}).");
        }

        if ($origWidth > $this->maxDimension || $origHeight > $this->maxDimension) {
            throw new RuntimeException("Image dimensions ({$origWidth}x{$origHeight}) exceed maximum allowed limit of {$this->maxDimension}x{$this->maxDimension}px.");
        }

        if (!self::isGdAvailable()) {
            throw new RuntimeException("Image processing is unavailable: the PHP GD extension is not enabled on this server. Enable GD (or ask your host) before uploading product photos.");
        }

        // Load source image into GD
        $decoder = match ($imageType) {
            IMAGETYPE_JPEG => 'imagecreatefromjpeg',
            IMAGETYPE_PNG  => 'imagecreatefrompng',
            IMAGETYPE_WEBP => 'imagecreatefromwebp',
            default        => null,
        };

        if ($decoder === null || !function_exists($decoder)) {
            throw new RuntimeException("This server's GD library cannot decode the uploaded image type. Please upload a JPG, PNG, or WebP image.");
        }

        $sourceImage = $decoder($file['tmp_name']);

        if (!$sourceImage) {
            throw new RuntimeException("Failed to decode image data using GD library.");
        }

        [$relativeDir, $absoluteDir] = $this->getTargetDirectory();

        $canWebp = function_exists('imagewebp');
        $ext = $canWebp ? 'webp' : 'jpg';

        // Generate unique unguessable filename
        $uniqueId = bin2hex(random_bytes(16));
        $mainFilename = "prod_{$uniqueId}.{$ext}";
        $thumbFilename = "prod_{$uniqueId}_thumb.{$ext}";

        $mainDest = rtrim($absoluteDir, '/') . '/' . $mainFilename;
        $thumbDest = rtrim($absoluteDir, '/') . '/' . $thumbFilename;

        try {
            // Re-encode and save main image (strips all EXIF, comments, and embedded scripts)
            $this->resizeAndSaveImage($sourceImage, $origWidth, $origHeight, $maxWidth, $mainDest, 85, $canWebp);

            // Re-encode and save thumbnail
            $this->resizeAndSaveImage($sourceImage, $origWidth, $origHeight, $thumbWidth, $thumbDest, 80, $canWebp);

            // Safety verification: confirm newly written files contain no PHP tags
            $this->assertNoExecutablePayload($mainDest);
            $this->assertNoExecutablePayload($thumbDest);
        } catch (\Throwable $e) {
            // Never leave a half-written upload behind if a later step fails.
            if (is_file($mainDest)) {
                @unlink($mainDest);
            }
            if (is_file($thumbDest)) {
                @unlink($thumbDest);
            }
            throw $e;
        } finally {
            if (PHP_VERSION_ID < 80500) {
                @imagedestroy($sourceImage);
            }
        }

        return [
            'filename'   => $mainFilename,
            'path'       => $relativeDir . '/' . $mainFilename,
            'thumb_path' => $relativeDir . '/' . $thumbFilename,
        ];
    }

    /**
     * Resize and save image as WebP or JPEG
     */
    private function resizeAndSaveImage($source, int $origWidth, int $origHeight, int $targetWidth, string $destPath, int $quality, bool $canWebp): void
    {
        if ($origWidth > $targetWidth) {
            $targetHeight = (int)round(($origHeight / $origWidth) * $targetWidth);
        } else {
            $targetWidth = $origWidth;
            $targetHeight = $origHeight;
        }

        if ($targetWidth <= 0) $targetWidth = 1;
        if ($targetHeight <= 0) $targetHeight = 1;

        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);

        if ($canWebp) {
            // Retain alpha transparency for WebP
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            $transparent = imagecolorallocatealpha($canvas, 255, 255, 255, 127);
            imagefilledrectangle($canvas, 0, 0, $targetWidth, $targetHeight, $transparent);
            imagealphablending($canvas, true);
            imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $origWidth, $origHeight);
            imagewebp($canvas, $destPath, $quality);
        } else {
            // Fill background with white for JPEG
            $white = imagecolorallocate($canvas, 255, 255, 255);
            imagefilledrectangle($canvas, 0, 0, $targetWidth, $targetHeight, $white);
            imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $origWidth, $origHeight);
            imagejpeg($canvas, $destPath, $quality);
        }

        if (PHP_VERSION_ID < 80500) {
            @imagedestroy($canvas);
        }

        if (!file_exists($destPath) || filesize($destPath) === 0) {
            throw new RuntimeException("Failed to write image file to disk: {$destPath}");
        }
        chmod($destPath, 0644);
    }

    /**
     * Ensure the saved file contains absolutely no PHP script tags
     */
    private function assertNoExecutablePayload(string $filePath): void
    {
        if (!file_exists($filePath)) {
            throw new RuntimeException("Generated image file was not found on disk.");
        }

        $content = file_get_contents($filePath);
        if (stripos($content, '<?php') !== false || stripos($content, '<?=') !== false || stripos($content, '<script') !== false) {
            unlink($filePath);
            throw new RuntimeException("Security violation: Malicious payload detected in processed image output.");
        }
    }
}
