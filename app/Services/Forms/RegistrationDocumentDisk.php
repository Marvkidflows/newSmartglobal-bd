<?php
// LOCATION: app/Services/Forms/RegistrationDocumentDisk.php
//
// Where Registration applicant documents physically live. Every write / read / existence check / delete of a document goes through here.
//
// PRIVATE DELIVERY (production): forms.files.disk = 'cloudinary_private'
//   The cloudinary-labs/cloudinary-laravel disk adapter uploads with Cloudinary's default delivery type "upload", which is PUBLIC: anyone holding the
//   asset URL can download the object (only AES ciphertext, but encryption alone does not meet SSI's privacy requirement). 'cloudinary_private' instead
//   uses the same private transport as the Applicant Portal (App\Services\Applicant\Storage\CloudinaryRawClient): resource_type=raw, type=private.
//     * unsigned delivery on every URL form (upload / private / authenticated) is refused by Cloudinary;
//     * reads use a short-lived SIGNED download URL generated and fetched SERVER-SIDE only (never returned, never logged);
//     * documents are still encrypted with APP_KEY before upload and SHA-256-verified on every read (FormFileStore).
//   Registration documents use their OWN folder (forms.files.private_folder), separate from the Applicant Portal folder and from public flyers.
//
// Any other value is a Laravel disk name (local test disks, and LEGACY rows still on the public 'cloudinary' disk until
// `registration:migrate-files --to=cloudinary_private` has copied them; originals are deleted only by the separate `--purge-originals`). Production refuses new uploads to anything but
// 'cloudinary_private' (StorageHealth::configProblem) — there is no silent fallback to public delivery or local storage.

namespace App\Services\Forms;

use App\Services\Applicant\Storage\CloudinaryRawClient;
use App\Support\DiskWriter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class RegistrationDocumentDisk
{
    public const PRIVATE = 'cloudinary_private';

    public function __construct(private CloudinaryRawClient $client) {}

    public static function isPrivate(?string $disk): bool
    {
        return $disk === self::PRIVATE;
    }

    public function client(): CloudinaryRawClient
    {
        return $this->client;
    }

    public static function signedUrlTtl(): int
    {
        return \App\Services\Applicant\Storage\SdkCloudinaryRawClient::ttl((int) config('forms.files.signed_url_ttl_seconds', 60));
    }

    public static function folder(): string
    {
        return trim((string) config('forms.files.private_folder', 'ssi/registration-documents'), '/');
    }

    /** Cloudinary public id of a stored document. Paths are "{submission}/{uuid}.txt" (the ciphertext is base64 text; .bin is blocked by Cloudinary) (validated by every caller that streams). */
    public static function publicId(string $path): string
    {
        return self::folder() . '/' . ltrim($path, '/');
    }

    public function put(string $disk, string $path, string $bytes): bool
    {
        if (! self::isPrivate($disk)) {
            return DiskWriter::put($disk, $path, $bytes);
        }
        // The SDK uploads from a real file path (an in-memory stream has no filename and is rejected — see DiskWriter).
        $tmp = tempnam(sys_get_temp_dir(), 'ssi-reg');
        if ($tmp === false) {
            return false;
        }
        try {
            if (file_put_contents($tmp, $bytes) !== strlen($bytes)) {
                return false;
            }
            $this->client->upload($tmp, self::publicId($path));   // throws on failure (message carries no URL or secret)
            return true;
        } finally {
            @unlink($tmp);
        }
    }

    public function get(string $disk, string $path): string
    {
        // Explicit short-lived signed link (forms.files.signed_url_ttl_seconds), fetched server-side; the SDK client refuses if it cannot apply it.
        return self::isPrivate($disk) ? $this->client->download(self::publicId($path), self::signedUrlTtl()) : (string) Storage::disk($disk)->get($path);
    }

    public function exists(string $disk, string $path): bool
    {
        return self::isPrivate($disk) ? $this->client->exists(self::publicId($path)) : Storage::disk($disk)->exists($path);
    }

    public function delete(string $disk, string $path): void
    {
        if (self::isPrivate($disk)) {
            $this->client->delete(self::publicId($path));
            return;
        }
        if (! Storage::disk($disk)->delete($path) && Storage::disk($disk)->exists($path)) {
            throw new RuntimeException('The storage disk did not delete the object.');
        }
    }
}
