<?php
// LOCATION: app/Services/Applicant/Storage/DocumentStore.php — a PRIVATE byte store for applicant documents. No method ever returns a URL.

namespace App\Services\Applicant\Storage;

interface DocumentStore
{
    public function driver(): string;
    /** Store the file at $realPath under $key. Throws on failure. */
    public function put(string $realPath, string $key): void;
    /** Raw bytes. Throws if missing or unreadable. */
    public function get(string $key): string;
    public function exists(string $key): bool;
    /** Used ONLY to clean up an object this request just wrote and could not confirm. Never used on existing documents. */
    public function delete(string $key): void;
}
