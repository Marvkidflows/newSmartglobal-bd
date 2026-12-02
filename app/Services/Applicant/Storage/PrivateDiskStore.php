<?php
// LOCATION: app/Services/Applicant/Storage/PrivateDiskStore.php — a private local disk (config/filesystems.php: applicant_documents, or the legacy `local` disk).

namespace App\Services\Applicant\Storage;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

class PrivateDiskStore implements DocumentStore
{
    public function __construct(private string $name, private string $disk) {}

    public function driver(): string { return $this->name; }

    public function put(string $realPath, string $key): void
    {
        $in = fopen($realPath, 'rb');
        if ($in === false) throw new RuntimeException('Cannot read the upload.');
        try { if (!Storage::disk($this->disk)->put($key, $in)) throw new RuntimeException('The private disk refused the write.'); }
        finally { if (is_resource($in)) fclose($in); }
    }

    public function get(string $key): string
    {
        $bytes = Storage::disk($this->disk)->get($key);
        if ($bytes === null || $bytes === false) throw new RuntimeException('Document not found in storage.');
        return $bytes;
    }

    public function exists(string $key): bool { return Storage::disk($this->disk)->exists($key); }
    public function delete(string $key): void { Storage::disk($this->disk)->delete($key); }
}
