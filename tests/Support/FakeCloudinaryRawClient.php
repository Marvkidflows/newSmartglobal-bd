<?php
// LOCATION: tests/Support/FakeCloudinaryRawClient.php — in-memory stand-in for the Cloudinary transport so the verification / fail-closed logic can be tested offline.
// It proves NOTHING about the real Cloudinary service. Real behaviour is only established by `php artisan applicant:documents:selftest` against a staging account.

namespace Tests\Support;

use App\Services\Applicant\Storage\CloudinaryRawClient;

class FakeCloudinaryRawClient implements CloudinaryRawClient
{
    public array $objects = [];
    public bool $corrupt = false;                 // authorised download returns different bytes
    public bool $failDownload = false;            // authorised retrieval is refused
    public ?int $failUploadAfter = null;          // fail every upload after the Nth
    public bool $failDelete = false;              // delete throws
    public bool $deleteIsNoop = false;            // delete "succeeds" but the asset stays
    public bool $failExists = false;
    public array $missingCapabilities = [];
    public ?array $unsignedStatuses = null;       // override per delivery form, e.g. ['upload' => 200, ...]
    public bool $unsignedUndeterminable = false;
    public string $leakySecret = '';              // when set, thrown exception messages contain this string (to prove it is never logged)
    public int $uploads = 0;
    public bool $overwriteExisting = false;       // false = real Cloudinary behaviour with overwrite=false
    public array $uploadedSizes = [];
    public array $deleted = [];

    private function boom(string $m): never { throw new \RuntimeException($m . ($this->leakySecret ? " api_secret={$this->leakySecret}" : '')); }

    public function capabilityProblems(): array { return $this->missingCapabilities; }

    public function upload(string $realPath, string $publicId): void
    {
        $this->uploads++;
        if ($this->failUploadAfter !== null && $this->uploads > $this->failUploadAfter) $this->boom('simulated Cloudinary outage');
        // Like the real client (overwrite=false): an existing public id is NOT replaced and no error is raised.
        if (!isset($this->objects[$publicId]) || $this->overwriteExisting) $this->objects[$publicId] = file_get_contents($realPath);
        $this->uploadedSizes[] = strlen($this->objects[$publicId]);
    }

    public array $downloadTtls = [];             // the explicit TTL each download asked for (null = portal default)

    public function download(string $publicId, ?int $ttlSeconds = null): string
    {
        $this->downloadTtls[] = $ttlSeconds;
        if ($this->failDownload) $this->boom('authorised retrieval refused');
        if (!isset($this->objects[$publicId])) $this->boom('not found');
        return $this->corrupt ? 'tampered' : $this->objects[$publicId];
    }

    public function exists(string $publicId): bool
    {
        if ($this->failExists) $this->boom('exists failed');
        return isset($this->objects[$publicId]);
    }

    public function delete(string $publicId): void
    {
        if ($this->failDelete) $this->boom('delete failed');
        $this->deleted[] = $publicId;
        if (!$this->deleteIsNoop) unset($this->objects[$publicId]);
    }

    public function unsignedAccessStatuses(string $publicId): array
    {
        if ($this->unsignedUndeterminable) $this->boom('network unreachable');
        return $this->unsignedStatuses ?? ['upload' => 404, 'private' => 401, 'authenticated' => 401];
    }
}
