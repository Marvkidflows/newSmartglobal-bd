<?php
// LOCATION: app/Services/Applicant/Storage/CloudinaryRawClient.php — the ONLY place that talks to the Cloudinary SDK (replaceable in tests).

namespace App\Services\Applicant\Storage;

interface CloudinaryRawClient
{
    /** Names of SDK capabilities this client needs but the INSTALLED SDK does not provide (empty = all present). */
    public function capabilityProblems(): array;
    public function upload(string $realPath, string $publicId): void;
    /**
     * Authorised (signed, server-side) retrieval of the bytes. The signed link carries an EXPLICIT expiry of $ttlSeconds (null = the configured
     * Applicant Portal default); implementations must refuse to download if the expiry cannot be applied. The link never leaves the server.
     */
    public function download(string $publicId, ?int $ttlSeconds = null): string;
    public function exists(string $publicId): bool;
    public function delete(string $publicId): void;
    /**
     * HTTP status of an UNAUTHENTICATED request for this asset on every public delivery form. Must be >= 400 for all of them (anything 2xx/3xx means the asset is public).
     * Throws if the status cannot be determined (callers treat that as a FAILURE, never as "private").
     *
     * @return array<string,int> label => status (labels are generic; URLs are never returned)
     */
    public function unsignedAccessStatuses(string $publicId): array;
}
