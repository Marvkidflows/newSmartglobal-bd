<?php
// LOCATION: app/Services/Applicant/Storage/SdkCloudinaryRawClient.php
//
// Real Cloudinary transport (cloudinary/cloudinary_php; composer.lock pins 3.1.3 via cloudinary-labs/cloudinary-laravel 3.0.2). Assets are uploaded as
// resource_type=raw, type=private. Reads use a SIGNED private-download URL that is fetched SERVER-SIDE and discarded.
//
// VERIFICATION STATUS: the SDK source was NOT available when this was written (no vendor/, no network), so the method names below are NOT verified against
// 3.1.3. capabilityProblems() checks at RUNTIME that every SDK method used here exists, and `php artisan applicant:documents:selftest` fails if any is missing
// or if any behaviour differs. Do not enable the driver until that command passes against a real staging account.
//
// Errors thrown from here never contain URLs, signatures or credentials (messages are generic; the SDK's own message is not propagated).

namespace App\Services\Applicant\Storage;

use Cloudinary\Cloudinary;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class SdkCloudinaryRawClient implements CloudinaryRawClient
{
    private const OPTS = ['resource_type' => 'raw', 'type' => 'private'];

    private function cld(): Cloudinary
    {
        if (!CloudinaryConfig::isConfigured()) throw new RuntimeException('Cloudinary is not configured.');
        return new Cloudinary((string) config('cloudinary.cloud_url'));
    }

    public function capabilityProblems(): array
    {
        $problems = [];
        if (!class_exists(Cloudinary::class)) return ['Cloudinary\\Cloudinary class'];
        $upload = \Cloudinary\Api\Upload\UploadApi::class; $admin = \Cloudinary\Api\Admin\AdminApi::class;
        foreach (['upload', 'privateDownloadUrl', 'destroy'] as $m) if (!class_exists($upload) || !method_exists($upload, $m)) $problems[] = "UploadApi::$m";
        if (!class_exists($admin) || !method_exists($admin, 'asset')) $problems[] = 'AdminApi::asset';
        return $problems;
    }

    private function guard(): void
    {
        if ($this->capabilityProblems() !== []) throw new RuntimeException('The installed Cloudinary SDK does not provide the required methods.');
    }

    public function upload(string $realPath, string $publicId): void
    {
        $this->guard();
        // Cloudinary appends the SOURCE file's extension to a raw public id (a Windows temp file "ssi1A2B.tmp" turned "x.bin" into "x.bin.tmp",
        // so the document could never be found again). Upload from an extension-less copy, then insist the stored id is exactly the one asked for.
        $src = $realPath; $copy = null;
        if (str_contains(basename($realPath), '.')) {
            $copy = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'ssi-cld-' . bin2hex(random_bytes(12));
            if (!@copy($realPath, $copy)) throw new RuntimeException('Cloudinary upload failed (could not stage the file).');
            $src = $copy;
        }
        try { $res = $this->cld()->uploadApi()->upload($src, self::OPTS + ['public_id' => $publicId, 'overwrite' => false, 'unique_filename' => false, 'use_filename' => false]); }
        catch (\Throwable $e) { throw new RuntimeException('Cloudinary upload failed (' . class_basename($e) . ': ' . self::safeMessage($e) . ').'); }
        finally { if ($copy !== null) @unlink($copy); }

        $stored = (string) ($res['public_id'] ?? '');
        if ($stored !== $publicId) {
            // Fail closed: never keep an object the app cannot find again. Remove what was stored (best effort) and report the upload as failed.
            if ($stored !== '') { try { $this->cld()->uploadApi()->destroy($stored, self::OPTS + ['invalidate' => true]); } catch (\Throwable) {} }
            throw new RuntimeException('Cloudinary stored the file under an unexpected name; upload refused and the object removed.');
        }
    }

    /** Cloudinary's own refusal text (e.g. "resources with extension bin are not allowed"), stripped of anything credential-like. */
    private static function safeMessage(\Throwable $e): string
    {
        $m = preg_replace('#cloudinary://\S+#i', '[redacted]', $e->getMessage());
        $m = preg_replace('#(api_key|api_secret|signature)\W+\S+#i', '$1=[redacted]', (string) $m);
        return trim(substr(preg_replace('/[^\x20-\x7E]/', '', (string) $m), 0, 200));
    }

    /** Bounds for any signed-link lifetime: long enough for one server-side fetch, never long-lived. */
    public const MIN_TTL = 10;
    public const MAX_TTL = 300;

    public static function ttl(?int $seconds): int
    {
        $s = $seconds ?? (int) config('applicant_documents.signed_url_ttl_seconds', 60);
        return max(self::MIN_TTL, min(self::MAX_TTL, $s));
    }

    /**
     * SERVER-SIDE ONLY. The short-lived signed download link that download() fetches (also used, unchanged, by the Registration privacy
     * verification so it tests the exact production policy). It is never returned to a browser, put in a response or logged.
     * FAIL-CLOSED: the expiry is passed explicitly, and the link the INSTALLED SDK produced is inspected — if it does not carry exactly that
     * expires_at and a signature, nothing is downloaded.
     */
    public function signedDownloadUrl(string $publicId, ?int $ttlSeconds = null): string
    {
        $this->guard();
        $expiresAt = time() + self::ttl($ttlSeconds);
        try { $url = $this->rawPrivateDownloadUrl($publicId, self::OPTS + ['expires_at' => $expiresAt]); }
        catch (\Throwable $e) { throw new RuntimeException('Cloudinary could not sign the download (' . class_basename($e) . ').'); }
        if (!self::carriesExpiry($url, $expiresAt)) {
            throw new RuntimeException('The installed Cloudinary SDK did not apply the requested link expiry; download refused.');
        }
        return $url;
    }

    /** The single SDK call that signs a private download link (isolated so tests can simulate an SDK that ignores an option). */
    protected function rawPrivateDownloadUrl(string $publicId, array $options): string
    {
        return (string) $this->cld()->uploadApi()->privateDownloadUrl($publicId, '', $options);
    }

    /** True only when the signed link carries expires_at === $expiresAt and a non-empty signature. */
    public static function carriesExpiry(string $url, int $expiresAt): bool
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        return isset($q['expires_at'], $q['signature']) && (string) $q['expires_at'] === (string) $expiresAt && $q['signature'] !== '';
    }

    public function download(string $publicId, ?int $ttlSeconds = null): string
    {
        $url = $this->signedDownloadUrl($publicId, $ttlSeconds);
        $res = Http::timeout(30)->get($url);                                   // $url (contains a signature) is never logged or returned
        if (!$res->successful()) {
            // Cloudinary explains refusals in the X-Cld-Error header (e.g. "Resource not found - <public id>"); it carries no URL, signature or secret.
            $why = trim(substr(preg_replace('/[^\x20-\x7E]/', '', (string) $res->header('X-Cld-Error')), 0, 200));
            throw new RuntimeException('Cloudinary download failed (HTTP ' . $res->status() . ($why !== '' ? ': ' . $why : '') . ').');
        }
        return $res->body();
    }

    public function exists(string $publicId): bool
    {
        $this->guard();
        try { $this->cld()->adminApi()->asset($publicId, self::OPTS); return true; }
        catch (\Throwable $e) {
            if ((int) $e->getCode() === 404 || str_contains(strtolower($e->getMessage()), 'not found')) return false;
            throw new RuntimeException('Cloudinary existence check failed (' . class_basename($e) . ').');   // unknown error is NOT "does not exist"
        }
    }

    public function delete(string $publicId): void
    {
        $this->guard();
        try { $this->cld()->uploadApi()->destroy($publicId, self::OPTS + ['invalidate' => true]); }
        catch (\Throwable $e) { throw new RuntimeException('Cloudinary delete failed (' . class_basename($e) . ').'); }
    }

    public function unsignedAccessStatuses(string $publicId): array
    {
        $cloud = CloudinaryConfig::cloudName();
        if (!$cloud) throw new RuntimeException('Cloud name unavailable.');
        $out = [];
        // The same asset on every public delivery form: an unsigned request must never succeed.
        foreach (['upload' => "raw/upload/$publicId", 'private' => "raw/private/$publicId", 'authenticated' => "raw/authenticated/$publicId"] as $label => $path) {
            try { $out[$label] = Http::timeout(15)->withoutRedirecting()->get("https://res.cloudinary.com/$cloud/$path")->status(); }
            catch (\Throwable) { throw new RuntimeException("Could not determine unsigned access for delivery form [$label]."); }
        }
        return $out;
    }
}
