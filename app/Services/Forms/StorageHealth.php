<?php
// LOCATION: app/Services/Forms/StorageHealth.php   (NEW — Central Form Management System)
//
// One place that knows whether registration file storage is safe to use. Used by:
//   * FormFileStore / FormMediaService (assertUsable) — refuse uploads in production when Cloudinary is not correctly configured;
//   * `php artisan registration:verify-storage` — run on every deploy; exits non-zero when misconfigured;
//   * GET /api/registration/forms-storage-health — the workspace banner that tells Management at a glance.
// It never returns or logs secrets: only whether CLOUDINARY_URL is present.

namespace App\Services\Forms;

use App\Models\RegistrationFormFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class StorageHealth
{
    /** Config-only check run before every upload (no network). Throws StorageUnavailableException after logging WHY. */
    public static function assertUsable(string $purpose): void
    {
        $why = self::configProblem($purpose);
        if ($why !== null) {
            self::log('Registration storage refused an upload: ' . $why, ['purpose' => $purpose]);
            throw new StorageUnavailableException();
        }
    }

    /**
     * Driver of a Laravel disk: from config/filesystems.php, else 'local' when the disk was registered at runtime (Storage::fake() in tests has
     * no config entry). null = the disk does not exist.
     */
    public static function driverOf(string $disk): ?string
    {
        if ($disk === '') { return null; }
        $driver = config("filesystems.disks.$disk.driver");
        if ($driver !== null) { return (string) $driver; }
        // No config entry: is it a disk registered at runtime (Storage::fake / Storage::set)? Ask the manager WITHOUT opening the disk, so a
        // broken disk is still reported where it is used (upload / read-back), not hidden behind "not defined".
        $root = Storage::getFacadeRoot();
        if ($root instanceof \Mockery\MockInterface) {
            return 'local';   // Storage facade mocked in a test (the mock extends FilesystemManager): the mock decides what the disk does
        }
        if ($root instanceof \Illuminate\Filesystem\FilesystemManager) {
            try {
                $registered = (new \ReflectionProperty($root, 'disks'))->getValue($root);
                return array_key_exists($disk, (array) $registered) ? 'local' : null;
            } catch (\Throwable) {
                return null;
            }
        }
        return 'local';   // some other test double replaced the Storage facade
    }

    public static function configProblem(string $purpose): ?string
    {
        $disk   = (string) config($purpose === 'media' ? 'forms.media.disk' : 'forms.files.disk');
        $prod   = app()->environment('production') && config('forms.files.require_cloudinary_in_production');

        // Applicant documents: PRIVATE Cloudinary delivery (RegistrationDocumentDisk). The public 'cloudinary' disk is never acceptable for
        // documents in production — encrypted-but-publicly-deliverable objects do not meet the privacy requirement.
        if ($purpose !== 'media' && RegistrationDocumentDisk::isPrivate($disk)) {
            if (! \App\Services\Applicant\Storage\CloudinaryConfig::isConfigured()) {
                return 'CLOUDINARY_URL is not set (required for private document delivery)';
            }
            if ($prod && ! config('forms.files.encrypt')) {
                return 'document encryption is switched off but is required in production';
            }
            if (config('forms.files.encrypt') && ! config('app.key')) {
                return 'APP_KEY is not set, so documents cannot be encrypted';
            }
            return null;
        }

        $driver = self::driverOf($disk);
        if ($disk === '' || $driver === null) {
            return "disk '$disk' is not defined";
        }
        if ($purpose !== 'media' && $prod) {
            return "disk '$disk' does not provide private delivery: applicant documents must use FORM_APPLICATION_DISK=" . RegistrationDocumentDisk::PRIVATE . ' in production';
        }
        if ($prod && $driver !== 'cloudinary') {
            return "disk '$disk' is not Cloudinary but Cloudinary is required in production";
        }
        if ($driver === 'cloudinary' && ! config('filesystems.disks.cloudinary.url')) {
            return 'CLOUDINARY_URL is not set';
        }
        if ($purpose !== 'media' && $prod && ! config('forms.files.encrypt')) {
            return 'document encryption is switched off but is required in production';
        }
        if ($purpose !== 'media' && config('forms.files.encrypt') && ! config('app.key')) {
            return 'APP_KEY is not set, so documents cannot be encrypted';
        }

        return null;
    }

    /** Never put a secret in a log line: strip Cloudinary URLs and the configured secret. */
    public static function redact(string $message): string
    {
        $message = (string) preg_replace('#cloudinary://[^\s"\']+#i', 'cloudinary://[redacted]', $message);
        $message = (string) preg_replace('#(api_secret|secret|signature)["\'=:\s]+[A-Za-z0-9_\-]{8,}#i', '$1=[redacted]', $message);
        foreach ([(string) config('filesystems.disks.cloudinary.url'), (string) config('cloudinary.cloud_url')] as $url) {   // public disk + private transport
            if ($url !== '' && ($p = @parse_url($url)) && ! empty($p['pass'])) {
                $message = str_replace($p['pass'], '[redacted]', $message);
            }
        }

        return Str::limit($message, 300);
    }

    public static function log(string $message, array $context = []): void
    {
        Log::error($message, $context);
    }

    /** @return array{status:string, ok:bool, checked_at:string, checks:list<array{key:string,label:string,ok:bool,detail:string}>} */
    public static function report(bool $roundTrip = true, bool $logFailure = false, bool $allowLocal = false): array
    {
        $store  = app(FormFileStore::class);
        $checks = [];
        $add = function (string $key, string $label, bool $ok, string $detail) use (&$checks) { $checks[] = compact('key', 'label', 'ok', 'detail'); };

        foreach (['documents' => 'Applicant documents', 'media' => 'Flyers and banners'] as $purpose => $label) {
            $disk = (string) config($purpose === 'media' ? 'forms.media.disk' : 'forms.files.disk');
            $problem = self::configProblem($purpose);
            $add("{$purpose}_config", "$label: configuration", $problem === null, $problem ?? "disk '$disk' (" . self::driverOf($disk) . ')');
        }
        // Cloudinary is the REQUIRED destination for registration files. The command is strict everywhere; the dashboard banner is strict only in production.
        $docDisk = (string) config('forms.files.disk');
        $docPrivate = RegistrationDocumentDisk::isPrivate($docDisk);
        $docPublicCloud = self::driverOf($docDisk) === 'cloudinary';
        $add('documents_private_delivery', 'Applicant documents use PRIVATE Cloudinary delivery', $docPrivate || ($allowLocal && ! $docPublicCloud),
            $docPrivate ? "'" . RegistrationDocumentDisk::PRIVATE . "' (type=private, signed server-side retrieval, folder " . RegistrationDocumentDisk::folder() . ')'
                : ($docPublicCloud ? "disk '$docDisk' uses PUBLIC Cloudinary delivery — set FORM_APPLICATION_DISK=" . RegistrationDocumentDisk::PRIVATE . ' and run registration:migrate-files'
                    : "disk '$docDisk' is not Cloudinary" . ($allowLocal ? ' (allowed for local testing)' : '')));
        if ($docPrivate) {
            $problems = app(RegistrationDocumentDisk::class)->client()->capabilityProblems();
            $add('documents_sdk', 'Installed Cloudinary SDK provides the private-delivery methods', $problems === [], $problems ? 'missing: ' . implode(', ', $problems) : 'upload, privateDownloadUrl, destroy, asset');
        }
        foreach (['media' => ['forms.media.disk', 'Flyers and banners']] as $purpose => [$cfg, $label]) {
            $disk = (string) config($cfg); $driver = self::driverOf($disk);
            $add("{$purpose}_is_cloudinary", "$label are stored in Cloudinary", $driver === 'cloudinary' || $allowLocal, $driver === 'cloudinary' ? "disk '$disk' is Cloudinary" : "disk '$disk' uses driver '" . ($driver ?? 'undefined') . "', not Cloudinary" . ($allowLocal ? ' (allowed for local testing)' : ''));
        }
        $encrypt = (bool) config('forms.files.encrypt');
        $add('encryption', 'Documents are encrypted before storage', $encrypt, $encrypt ? 'on (AES-256, APP_KEY) — keep APP_KEY safe and unchanged' : 'OFF');

        $maxKb = $store->effectiveMaxKb();
        $cap   = (int) config('forms.files.max_object_bytes');
        $worst = $encrypt ? FormFileStore::encryptedSize($maxKb * 1024) : $maxKb * 1024;
        $add('size_limit', 'Largest upload fits the Cloudinary limit when encrypted', $worst <= $cap, "uploads up to {$maxKb} KB; worst-case stored size " . round($worst / 1048576, 2) . ' MB of ' . round($cap / 1048576, 2) . ' MB allowed');

        if ($roundTrip) {
            foreach (['documents' => true, 'media' => false] as $purpose => $isDoc) {
                if (self::configProblem($purpose) !== null) {
                    $add("{$purpose}_roundtrip", ($isDoc ? 'Applicant documents' : 'Flyers and banners') . ': write, read back, delete', false, 'skipped: configuration problem above');
                    continue;
                }
                [$ok, $detail] = self::roundTrip($store, (string) config($isDoc ? 'forms.files.disk' : 'forms.media.disk'), $isDoc && $encrypt, $isDoc);
                $add("{$purpose}_roundtrip", ($isDoc ? 'Applicant documents' : 'Flyers and banners') . ': write, read back, delete', $ok, $detail);
            }
        }

        $ok = collect($checks)->every(fn ($c) => $c['ok']);
        if (! $ok && $logFailure) {
            self::log('Registration storage health check FAILED', ['failed' => collect($checks)->where('ok', false)->pluck('key')->all()]);
        }

        return ['status' => $ok ? 'ok' : 'misconfigured', 'ok' => $ok, 'checked_at' => now()->toIso8601String(), 'checks' => $checks];
    }

    /**
     * Live proof on ONE disk, using a throw-away object (never a real document):
     *   write -> read back -> SHA-256 -> (documents) retrieve through the same code the authorised download uses -> public-URL exposure check -> delete -> confirm gone.
     * Any failed step returns [false, reason]; the test object is always removed again.
     * @return array{0:bool,1:string}
     */
    public static function roundTrip(FormFileStore $store, string $disk, bool $encrypt, bool $isDocument = false): array
    {
        $marker = 'SSI-VERIFY-' . bin2hex(random_bytes(8));
        // Documents: random bytes in a real document-shaped path. Flyers/banners: a genuine (1x1) PNG, because that disk stores images and
        // Cloudinary refuses non-image files there ("resources with extension bin are not allowed"); the marker rides in a PNG text chunk.
        $plain  = $isDocument ? $marker . random_bytes(2048) : self::tinyPng($marker . '-' . bin2hex(random_bytes(16)));
        $sha    = hash('sha256', $plain);
        $path   = '0/' . Str::uuid() . ($isDocument ? '.txt' : '.png');   // a folder no real submission uses
        $attempted = false;                       // set BEFORE the write: a failed/partial upload may still have left an object behind

        try {
            [$ok, $detail] = self::roundTripSteps($store, $disk, $path, $plain, $sha, $marker, $encrypt, $isDocument, $attempted);
        } catch (\Throwable $e) {
            [$ok, $detail] = [false, 'error: ' . self::redact($e->getMessage())];
        } finally {
            // EVERY exit path (success, failed check, early return, exception) removes the throw-away object and confirms it is gone.
            $cleanup = $attempted ? self::cleanupTestObject($disk, $path, $isDocument) : null;
        }

        if ($cleanup !== null) {   // a health check never passes when its own test object may have been left behind
            return [false, ($ok ? 'all checks passed, but ' : $detail . '; ') . 'CLEANUP FAILED: ' . $cleanup];
        }
        return [$ok, $ok ? $detail . ', test object removed and confirmed absent' : $detail . ' (test object removed)'];
    }

    /** @return array{0:bool,1:string} the verification itself; cleanup is the caller's job (always, in finally). */
    private static function roundTripSteps(FormFileStore $store, string $disk, string $path, string $plain, string $sha, string $marker, bool $encrypt, bool $isDocument, bool &$attempted): array
    {
        $docs  = app(RegistrationDocumentDisk::class);
        $bytes = $encrypt ? Crypt::encryptString($plain) : $plain;
        $attempted = true;
        $written = $isDocument ? $docs->put($disk, $path, $bytes) : \App\Support\DiskWriter::put($disk, $path, $bytes);
        if (! $written) { return [false, 'upload failed (write returned false)']; }

        if ($isDocument) {
            // Surface WHY a read fails (HTTP status / Cloudinary's own error text — never a URL, signature or secret).
            try { $docs->get($disk, $path); }
            catch (\Throwable $e) { return [false, 'uploaded but could not be read back: ' . self::redact($e->getMessage())]; }
        }
        $got = $store->readBack($disk, $path, $encrypt);
        if ($got === null) { return [false, 'uploaded but could not be read back']; }
        if ($got !== $sha) { return [false, 'SHA-256 of the object read back differs from what was written']; }

        if ($isDocument) {
            $f = new RegistrationFormFile(['disk' => $disk, 'path' => $path, 'encrypted' => $encrypt, 'sha256' => $sha, 'mime' => 'application/octet-stream', 'original_name' => 'verify.bin']);
            $served = $store->stream($f);
            if ($served->getContent() !== $plain) { return [false, 'authorised retrieval did not return the original bytes']; }
        }

        $exposure = self::publicExposure($disk, $path, $plain, $marker, $isDocument);
        if ($exposure !== null) { return [false, $exposure]; }

        return [true, 'upload, read-back, SHA-256' . ($isDocument ? ', authorised retrieval' : '') . ', exposure check'];
    }

    /** A valid 1x1 RGBA PNG carrying $text in a tEXt chunk (no GD needed). */
    private static function tinyPng(string $text): string
    {
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        return "\x89PNG\r\n\x1a\n"
            . $chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 6, 0, 0, 0))
            . $chunk('tEXt', 'Comment' . "\0" . $text)
            . $chunk('IDAT', (string) gzcompress("\0\xff\xff\xff\xff"))
            . $chunk('IEND', '');
    }

    /** Delete the throw-away object and confirm it is gone. @return string|null null = removed and confirmed; otherwise why not (no secrets). */
    private static function cleanupTestObject(string $disk, string $path, bool $isDocument): ?string
    {
        try {
            if ($isDocument) {
                $docs = app(RegistrationDocumentDisk::class);
                $docs->delete($disk, $path);
                $still = $docs->exists($disk, $path);
            } else {
                Storage::disk($disk)->delete($path);
                $still = Storage::disk($disk)->exists($path);
            }
        } catch (\Throwable $e) {
            self::log('Registration storage health check could not remove its test object', ['disk' => $disk, 'path' => $path, 'error' => class_basename($e)]);
            return 'the test object could not be deleted (' . class_basename($e) . '); remove "' . $path . '" manually';
        }
        if ($still) {
            self::log('Registration storage health check test object still present after delete', ['disk' => $disk, 'path' => $path]);
            return 'the test object is still present after delete; remove "' . $path . '" manually';
        }
        return null;
    }

    /**
     * Could someone WITHOUT the application read this object straight from the storage service? Only meaningful when the disk can produce an http(s) URL
     * (Cloudinary). Documents must never be readable there (they are ciphertext); flyers are public by design so they are not checked.
     * @return string|null a failure reason, or null when fine / not applicable
     */
    private static function publicExposure(string $disk, string $path, string $plain, string $marker, bool $isDocument): ?string
    {
        if (! $isDocument) { return null; }
        if (RegistrationDocumentDisk::isPrivate($disk)) {
            // Unsigned delivery must be REFUSED on every URL form; a status that cannot be determined is a failure, never "private".
            try {
                $st = app(RegistrationDocumentDisk::class)->client()->unsignedAccessStatuses(RegistrationDocumentDisk::publicId($path));
            } catch (\Throwable $e) {
                return 'unsigned-access check could not run: ' . class_basename($e);
            }
            $open = array_keys(array_filter($st, fn ($c) => $c < 400));
            return ($st !== [] && $open === []) ? null : 'PUBLIC ACCESS POSSIBLE: unsigned delivery succeeded via ' . implode(', ', $open);
        }
        try {
            $url = Storage::disk($disk)->url($path);
        } catch (\Throwable) {
            return null;   // the disk has no URL form: nothing can be fetched publicly
        }
        if (! is_string($url) || ! preg_match('#^https?://#i', $url)) { return null; }

        try {
            $r = Http::timeout(15)->get($url);
        } catch (\Throwable $e) {
            return 'public-exposure check could not run: ' . self::redact($e->getMessage());
        }
        if ($r->successful() && (str_contains($r->body(), $marker) || hash('sha256', $r->body()) === hash('sha256', $plain))) {
            return 'PUBLIC ACCESS POSSIBLE: the stored object can be downloaded without authorisation as readable (unencrypted) content';
        }
        if ($r->successful()) {
            // Encryption alone does not meet the privacy requirement: a publicly deliverable document object is a failure even if it is ciphertext.
            return 'PUBLIC ACCESS POSSIBLE: the stored (encrypted) object can be downloaded without authorisation — use FORM_APPLICATION_DISK=' . RegistrationDocumentDisk::PRIVATE;
        }

        return null;   // 401/403/404
    }
}
