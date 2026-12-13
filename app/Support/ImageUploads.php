<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;

/**
 * H-I1 ("image upload messy"): the shared wording for image-upload refusals, used by BannerStore,
 * ArtworkStore and the upload controllers alike, so a failed upload, an oversize file, a wrong
 * format and bad dimensions are all named the same way wherever the refusal happens — and no raw
 * PHP error or bare field name ever reaches the uploader.
 */
final class ImageUploads
{
    /**
     * The message for a file whose upload itself failed (PHP-level), or null when the upload is
     * fine and the bytes can be judged. A failed upload is not a size problem, so it is never
     * reported as one.
     */
    public static function uploadErrorMessage(UploadedFile $file, int $maxKb): ?string
    {
        return match ($file->getError()) {
            UPLOAD_ERR_OK => null,
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => "The image is too large for the server to accept — it must be at most {$maxKb} KB. Try a smaller file.",
            UPLOAD_ERR_PARTIAL => 'The upload was interrupted before the whole image arrived. Please try uploading it again.',
            UPLOAD_ERR_NO_FILE => 'No image was received. Choose a PNG, JPEG or WebP image and try again.',
            default => 'The image could not be uploaded. Please try again.',
        };
    }

    /** "3 MB" / "812 KB" — the size named in an upload error. */
    public static function humanSize(int $bytes): string
    {
        if ($bytes >= 1024 * 1024) {
            return rtrim(rtrim(number_format($bytes / (1024 * 1024), 1), '0'), '.').' MB';
        }

        return max(1, (int) round($bytes / 1024)).' KB';
    }

    /** "GIF", "BMP", "AVIF", "PNG", "JPEG", "WebP", or "unknown" for a getimagesize type. */
    public static function formatName(int $type): string
    {
        $ext = image_type_to_extension($type, false);

        return $ext === false ? 'unknown' : strtoupper($ext);
    }
}
