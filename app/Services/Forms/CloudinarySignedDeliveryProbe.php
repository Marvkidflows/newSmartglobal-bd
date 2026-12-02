<?php
// LOCATION: app/Services/Forms/CloudinarySignedDeliveryProbe.php
//
// VERIFICATION ONLY (used by `php artisan registration:verify-document-privacy`). It tests the EXACT production download policy: every link is
// produced by SdkCloudinaryRawClient::signedDownloadUrl() — the same method RegistrationDocumentDisk::get() uses for real downloads — with the
// same TTL (forms.files.signed_url_ttl_seconds). It then asks Cloudinary what status that link gets when it is
//   fresh      (positive control — proves the negative results are meaningful),
//   tampered   (signature altered),
//   expired    (the SAME production link, requested only after its real lifetime has passed).
// The signed URL exists only inside this class: it is never returned, printed or logged. Only HTTP status codes leave this class.

namespace App\Services\Forms;

use App\Services\Applicant\Storage\CloudinaryConfig;
use App\Services\Applicant\Storage\CloudinaryRawClient;
use App\Services\Applicant\Storage\SdkCloudinaryRawClient;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class CloudinarySignedDeliveryProbe
{
    public function __construct(private CloudinaryRawClient $client) {}

    /** Only the REAL SDK transport can be probed (a test fake proves nothing about Cloudinary). */
    public function available(): bool
    {
        return $this->client instanceof SdkCloudinaryRawClient && $this->client->capabilityProblems() === [] && CloudinaryConfig::isConfigured();
    }

    public function ttl(): int
    {
        return RegistrationDocumentDisk::signedUrlTtl();
    }

    /** Status of a freshly generated PRODUCTION link (optionally with its signature altered). */
    public function fresh(string $publicId, bool $tamper = false): int
    {
        $url = $this->productionLink($publicId);
        if ($tamper) {
            $url = preg_replace_callback('/([?&]signature=)([^&]+)/', fn ($m) => $m[1] . strrev($m[2]), $url, 1, $n);
            if ($n !== 1) {
                throw new RuntimeException('Signed link has no signature parameter to tamper with.');
            }
        }
        return $this->status((string) $url);
    }

    /** Generate a PRODUCTION link now, wait until its own expiry has passed, then request it. Returns [status, seconds waited]. */
    public function afterExpiry(string $publicId): array
    {
        $url = $this->productionLink($publicId);
        $wait = $this->ttl() + 5;
        sleep($wait);
        return [$this->status($url), $wait];
    }

    private function productionLink(string $publicId): string
    {
        if (! $this->available()) {
            throw new RuntimeException('Signed-delivery probe unavailable (real Cloudinary SDK transport not configured).');
        }
        /** @var SdkCloudinaryRawClient $c */
        $c = $this->client;
        return $c->signedDownloadUrl($publicId, $this->ttl());   // the same call, with the same TTL, as a real document download
    }

    private function status(string $url): int
    {
        try {
            return Http::timeout(20)->get($url)->status();   // follows redirects exactly like a real download
        } catch (\Throwable $e) {
            throw new RuntimeException('Signed link request failed (' . class_basename($e) . ').');
        }
    }
}
