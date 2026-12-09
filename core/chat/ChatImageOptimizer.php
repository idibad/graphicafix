<?php
/**
 * core/chat/ChatImageOptimizer.php
 * Server-side image optimization, EXIF auto-orientation & metadata stripping,
 * animated-GIF preservation, and cached WebP thumbnail/preview generation for Team Chat.
 */

class ChatImageOptimizer {
    public const MAX_FULL_EDGE    = 1920; // Max longest edge for stored full-size chat images
    public const THUMB_MAX_EDGE   = 520;  // 2x Retina thumbnail for 260px chat bubbles
    public const VIEW_MAX_EDGE    = 1600; // Crisp fast-loading Lightbox view
    public const WEBP_QUALITY     = 82;
    public const THUMB_QUALITY    = 76;
    public const JPEG_QUALITY     = 82;
    public const PNG_COMPRESSION  = 7;
    public const MAX_PIXELS       = 40000000; // 40 MP OOM guard

    /**
     * Checks whether a GIF file contains multiple animation frames.
     * Animated GIFs are preserved intact without flattening.
     */
    public static function isAnimatedGif(string $filePath): bool {
        $fh = @fopen($filePath, 'rb');
        if (!$fh) {
            return false;
        }
        $count = 0;
        $tail  = '';
        while (!feof($fh) && $count < 2) {
            $chunk = fread($fh, 1024 * 64);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $buf = $tail . $chunk;
            $count += preg_match_all('#\x00\x21\xF9\x04.{4}\x00[\x2C\x21]#s', $buf);
            $tail = substr($chunk, -16);
        }
        fclose($fh);
        return $count > 1;
    }

    /**
     * Reads image dimensions (width, height), accounting for JPEG EXIF orientation.
     * Returns ['width' => ?int, 'height' => ?int].
     */
    public static function detectDimensions(string $filePath, string $mime = ''): array {
        if (!is_file($filePath)) {
            return ['width' => null, 'height' => null];
        }
        $info = @getimagesize($filePath);
        if (!$info || empty($info[0]) || empty($info[1])) {
            return ['width' => null, 'height' => null];
        }
        $w = (int)$info[0];
        $h = (int)$info[1];

        $isJpeg = ($info[2] === IMAGETYPE_JPEG) || ($mime === 'image/jpeg');
        if ($isJpeg && function_exists('exif_read_data')) {
            $exif = @exif_read_data($filePath);
            $orient = (int)($exif['Orientation'] ?? 1);
            if (in_array($orient, [5, 6, 7, 8], true)) {
                [$w, $h] = [$h, $w];
            }
        }

        return ['width' => $w > 0 ? $w : null, 'height' => $h > 0 ? $h : null];
    }

    /**
     * Loads a supported raster image into a GD resource, applying EXIF rotation for JPEGs
     * and ensuring truecolor + alpha preservation.
     */
    private static function loadGdImage(string $filePath, int $imageType, bool &$wasOriented = false) {
        if (!extension_loaded('gd')) {
            return null;
        }
        $img = null;
        switch ($imageType) {
            case IMAGETYPE_JPEG:
                if (function_exists('imagecreatefromjpeg')) {
                    $img = @imagecreatefromjpeg($filePath);
                }
                break;
            case IMAGETYPE_PNG:
                if (function_exists('imagecreatefrompng')) {
                    $img = @imagecreatefrompng($filePath);
                }
                break;
            case IMAGETYPE_WEBP:
                if (function_exists('imagecreatefromwebp')) {
                    $img = @imagecreatefromwebp($filePath);
                }
                break;
            case IMAGETYPE_GIF:
                if (function_exists('imagecreatefromgif')) {
                    $img = @imagecreatefromgif($filePath);
                }
                break;
            case IMAGETYPE_BMP:
                if (function_exists('imagecreatefrombmp')) {
                    $img = @imagecreatefrombmp($filePath);
                }
                break;
            default:
                if (defined('IMAGETYPE_AVIF') && $imageType === IMAGETYPE_AVIF && function_exists('imagecreatefromavif')) {
                    $img = @imagecreatefromavif($filePath);
                }
                break;
        }

        if (!$img) {
            return null;
        }

        // Convert palette images (8-bit PNG/GIF) to truecolor so imagewebp/resampling never fails
        if (function_exists('imageistruecolor') && !imageistruecolor($img)) {
            if (function_exists('imagepalettetotruecolor')) {
                @imagepalettetotruecolor($img);
            }
        }
        @imagealphablending($img, true);
        @imagesavealpha($img, true);

        // Apply EXIF auto-orientation for JPEG images
        if ($imageType === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($filePath);
            $orientation = (int)($exif['Orientation'] ?? 1);
            if ($orientation >= 2 && $orientation <= 8) {
                $wasOriented = true;
                $img = self::applyExifOrientation($img, $orientation);
            }
        }

        return $img;
    }

    private static function applyExifOrientation($img, int $orientation) {
        switch ($orientation) {
            case 2:
                @imageflip($img, IMG_FLIP_HORIZONTAL);
                break;
            case 3:
                $rot = @imagerotate($img, 180, 0);
                if ($rot) { imagedestroy($img); $img = $rot; }
                break;
            case 4:
                @imageflip($img, IMG_FLIP_VERTICAL);
                break;
            case 5:
                @imageflip($img, IMG_FLIP_HORIZONTAL);
                $rot = @imagerotate($img, -90, 0);
                if ($rot) { imagedestroy($img); $img = $rot; }
                break;
            case 6:
                $rot = @imagerotate($img, -90, 0);
                if ($rot) { imagedestroy($img); $img = $rot; }
                break;
            case 7:
                @imageflip($img, IMG_FLIP_HORIZONTAL);
                $rot = @imagerotate($img, 90, 0);
                if ($rot) { imagedestroy($img); $img = $rot; }
                break;
            case 8:
                $rot = @imagerotate($img, 90, 0);
                if ($rot) { imagedestroy($img); $img = $rot; }
                break;
        }
        return $img;
    }

    /**
     * Resizes a GD image proportionally so its longest edge is <= $maxEdge.
     * Never upscales smaller images. Preserves transparency.
     */
    private static function resizeIfNeeded($srcImg, int $maxEdge, bool &$wasResized = false) {
        $srcW = imagesx($srcImg);
        $srcH = imagesy($srcImg);
        if ($srcW <= 0 || $srcH <= 0) {
            return $srcImg;
        }

        $longest = max($srcW, $srcH);
        if ($longest <= $maxEdge) {
            $wasResized = false;
            return $srcImg;
        }

        $scale = $maxEdge / $longest;
        $dstW  = max(1, (int)round($srcW * $scale));
        $dstH  = max(1, (int)round($srcH * $scale));

        $dst = imagecreatetruecolor($dstW, $dstH);
        if (!$dst) {
            return $srcImg;
        }
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
        imagefilledrectangle($dst, 0, 0, $dstW, $dstH, $transparent);

        if (@imagecopyresampled($dst, $srcImg, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH)) {
            $wasResized = true;
            return $dst;
        }

        imagedestroy($dst);
        return $srcImg;
    }

    /**
     * Checks whether a GD image actually uses any non-opaque alpha pixels.
     */
    private static function hasTransparency($img): bool {
        $w = imagesx($img);
        $h = imagesy($img);
        if ($w <= 0 || $h <= 0) {
            return false;
        }
        // Sample grid up to 40x40 points for O(1) fast alpha detection
        $stepX = max(1, (int)floor($w / 40));
        $stepY = max(1, (int)floor($h / 40));
        for ($y = 0; $y < $h; $y += $stepY) {
            for ($x = 0; $x < $w; $x += $stepX) {
                $rgba = imagecolorat($img, $x, $y);
                $alpha = ($rgba >> 24) & 0x7F;
                if ($alpha > 0) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Optimizes an uploaded inline chat image from $tmpPath directly into $destPath.
     * - Preserves animated GIFs untouched.
     * - Strips EXIF metadata & auto-orients JPEGs.
     * - Downscales oversized images to MAX_FULL_EDGE (1920px).
     * - Converts/compresses to WebP when smaller (or progressive JPEG fallback) and
     *   keeps filename extension aligned with the stored MIME type.
     *
     * Returns metadata array:
     *   ['ok' => bool, 'mime_type' => string, 'original_name' => string,
     *    'file_size' => int, 'width' => ?int, 'height' => ?int, 'optimized' => bool]
     */
    public static function storeOptimizedUpload(
        string $tmpPath,
        string $destPath,
        string $originalName,
        string $ext,
        string $mime
    ): array {
        $fallbackMove = static function () use ($tmpPath, $destPath, $originalName, $mime): array {
            $moved = @move_uploaded_file($tmpPath, $destPath) || @rename($tmpPath, $destPath) || @copy($tmpPath, $destPath);
            if (!$moved || !is_file($destPath)) {
                return ['ok' => false];
            }
            $dims = self::detectDimensions($destPath, $mime);
            return [
                'ok'            => true,
                'mime_type'     => $mime,
                'original_name' => $originalName,
                'file_size'     => (int)@filesize($destPath),
                'width'         => $dims['width'],
                'height'        => $dims['height'],
                'optimized'     => false,
            ];
        };

        if (!extension_loaded('gd')) {
            return $fallbackMove();
        }

        // Preserve animated GIFs untouched
        if ($ext === 'gif' && self::isAnimatedGif($tmpPath)) {
            return $fallbackMove();
        }

        $info = @getimagesize($tmpPath);
        if (!$info || empty($info[0]) || empty($info[1])) {
            return $fallbackMove();
        }

        $origW = (int)$info[0];
        $origH = (int)$info[1];
        $imgType = (int)$info[2];
        if (($origW * $origH) > self::MAX_PIXELS) {
            return $fallbackMove();
        }

        $origSize = (int)@filesize($tmpPath);
        $wasOriented = false;
        $srcImg = self::loadGdImage($tmpPath, $imgType, $wasOriented);
        if (!$srcImg) {
            return $fallbackMove();
        }

        $wasResized = false;
        $outImg = self::resizeIfNeeded($srcImg, self::MAX_FULL_EDGE, $wasResized);
        if ($outImg !== $srcImg) {
            imagedestroy($srcImg);
        }

        $finalW = imagesx($outImg);
        $finalH = imagesy($outImg);

        // Encode to temporary file in same directory so rename is atomic
        $tmpOut = $destPath . '.opt_' . bin2hex(random_bytes(4));
        $encoded = false;
        $newMime = $mime;
        $newExt  = $ext;

        $canWebp = function_exists('imagewebp');
        if ($canWebp) {
            imagesavealpha($outImg, true);
            $encoded = @imagewebp($outImg, $tmpOut, self::WEBP_QUALITY);
            if ($encoded && is_file($tmpOut) && filesize($tmpOut) > 0) {
                $newMime = 'image/webp';
                $newExt  = 'webp';
            } else {
                $encoded = false;
                @unlink($tmpOut);
            }
        }

        // Fallback if WebP encoding wasn't available or failed
        if (!$encoded) {
            $hasAlpha = ($imgType === IMAGETYPE_PNG || $imgType === IMAGETYPE_WEBP || $imgType === IMAGETYPE_GIF)
                ? self::hasTransparency($outImg)
                : false;
            if ($hasAlpha && function_exists('imagepng')) {
                imagesavealpha($outImg, true);
                $encoded = @imagepng($outImg, $tmpOut, self::PNG_COMPRESSION);
                $newMime = 'image/png';
                $newExt  = 'png';
            } elseif (function_exists('imagejpeg')) {
                @imageinterlace($outImg, true); // Progressive JPEG
                $encoded = @imagejpeg($outImg, $tmpOut, self::JPEG_QUALITY);
                $newMime = 'image/jpeg';
                $newExt  = 'jpg';
            }
        }

        imagedestroy($outImg);

        if (!$encoded || !is_file($tmpOut)) {
            @unlink($tmpOut);
            return $fallbackMove();
        }

        $optSize = (int)@filesize($tmpOut);
        $mustKeepOptimized = $wasResized || $wasOriented || ($ext === 'bmp') || ($optSize > 0 && $optSize < $origSize);

        if ($mustKeepOptimized && $optSize > 0 && @rename($tmpOut, $destPath)) {
            // Remove source temp file if still present
            if (is_file($tmpPath) && !is_uploaded_file($tmpPath)) {
                @unlink($tmpPath);
            }
            $updatedName = self::swapExtension($originalName, $newExt);
            return [
                'ok'            => true,
                'mime_type'     => $newMime,
                'original_name' => $updatedName,
                'file_size'     => $optSize,
                'width'         => $finalW,
                'height'        => $finalH,
                'optimized'     => true,
            ];
        }

        // Original was already smaller and needed no resize/orientation fix — keep original
        @unlink($tmpOut);
        return $fallbackMove();
    }

    /**
     * Generates and caches an optimized WebP (or JPEG fallback) variant on disk
     * for inline chat thumbnails (520px) or fast lightbox views (1600px).
     * Works seamlessly for both newly uploaded and legacy existing attachments.
     *
     * Returns ['path' => string, 'mime' => string] or null to fall back to the original file.
     */
    public static function getOrCreateVariant(
        string $sourcePath,
        string $sourceMime,
        int $attachmentId,
        string $variant,
        string $cacheDir
    ): ?array {
        if (!extension_loaded('gd') || !is_file($sourcePath)) {
            return null;
        }

        $maxEdge = ($variant === 'thumb') ? self::THUMB_MAX_EDGE : self::VIEW_MAX_EDGE;
        $quality = ($variant === 'thumb') ? self::THUMB_QUALITY : self::WEBP_QUALITY;

        // Animated GIFs should always stream intact so animations continue playing
        if ($sourceMime === 'image/gif' && self::isAnimatedGif($sourcePath)) {
            return null;
        }

        $canWebp = function_exists('imagewebp');
        $outExt  = $canWebp ? 'webp' : 'jpg';
        $outMime = $canWebp ? 'image/webp' : 'image/jpeg';

        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0755, true);
        }

        $cachePath = rtrim($cacheDir, '/\\') . DIRECTORY_SEPARATOR . $attachmentId . '_' . $variant . '.' . $outExt;
        $srcMtime  = (int)@filemtime($sourcePath);
        if (is_file($cachePath) && (int)@filemtime($cachePath) >= $srcMtime && filesize($cachePath) > 0) {
            return ['path' => $cachePath, 'mime' => $outMime];
        }

        $info = @getimagesize($sourcePath);
        if (!$info || empty($info[0]) || empty($info[1])) {
            return null;
        }
        $w = (int)$info[0];
        $h = (int)$info[1];
        $imgType = (int)$info[2];

        if (($w * $h) > self::MAX_PIXELS) {
            return null;
        }

        // If source is already WebP and fits within $maxEdge, serve source directly without duplicating disk files
        if ($sourceMime === 'image/webp' && max($w, $h) <= $maxEdge) {
            return null;
        }

        $wasOriented = false;
        $srcImg = self::loadGdImage($sourcePath, $imgType, $wasOriented);
        if (!$srcImg) {
            return null;
        }

        $wasResized = false;
        $outImg = self::resizeIfNeeded($srcImg, $maxEdge, $wasResized);
        if ($outImg !== $srcImg) {
            imagedestroy($srcImg);
        }

        $tmpCache = $cachePath . '.' . bin2hex(random_bytes(4));
        $ok = false;
        if ($canWebp) {
            imagesavealpha($outImg, true);
            $ok = @imagewebp($outImg, $tmpCache, $quality);
        } elseif (function_exists('imagejpeg')) {
            @imageinterlace($outImg, true);
            $ok = @imagejpeg($outImg, $tmpCache, self::JPEG_QUALITY);
        }
        imagedestroy($outImg);

        if (!$ok || !is_file($tmpCache) || filesize($tmpCache) <= 0) {
            @unlink($tmpCache);
            return null;
        }

        // If not resized and variant ended up larger than source (for already-small files), skip cache
        $srcSize = (int)@filesize($sourcePath);
        if (!$wasResized && !$wasOriented && filesize($tmpCache) >= $srcSize && in_array($sourceMime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            @unlink($tmpCache);
            return null;
        }

        if (@rename($tmpCache, $cachePath)) {
            return ['path' => $cachePath, 'mime' => $outMime];
        }

        @unlink($tmpCache);
        return null;
    }

    /**
     * Replaces the file extension on $filename cleanly when format changes (e.g. photo.png -> photo.webp).
     */
    private static function swapExtension(string $filename, string $newExt): string {
        $newExt = strtolower(trim($newExt, '.'));
        if ($newExt === '') {
            return $filename;
        }
        $curExt = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($curExt === $newExt) {
            return $filename;
        }
        $base = pathinfo($filename, PATHINFO_FILENAME);
        if ($base === '') {
            $base = 'image';
        }
        return $base . '.' . $newExt;
    }
}
