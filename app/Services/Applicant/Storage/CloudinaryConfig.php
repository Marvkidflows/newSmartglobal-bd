<?php
// LOCATION: app/Services/Applicant/Storage/CloudinaryConfig.php — decides whether Cloudinary is usable. Never returns or logs the credentials themselves.

namespace App\Services\Applicant\Storage;

class CloudinaryConfig
{
    public static function isConfigured(): bool
    {
        // config('cloudinary.cloud_url') is "cloudinary://KEY:SECRET@CLOUD" (or "cloudinary://:@" when nothing is set)
        return (bool) preg_match('#^cloudinary://[^:/@\s]+:[^@\s]+@[^/\s]+$#', (string) config('cloudinary.cloud_url'));
    }

    public static function cloudName(): ?string
    {
        return preg_match('#@([^/\s]+)$#', (string) config('cloudinary.cloud_url'), $m) ? $m[1] : null;
    }
}
