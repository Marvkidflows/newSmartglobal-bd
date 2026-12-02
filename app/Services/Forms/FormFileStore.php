<?php
// LOCATION: app/Services/Forms/FormFileStore.php   (NEW — Central Form Management System)
//
// Applicant documents. SECURITY MODEL
//   * stored under a random name through RegistrationDocumentDisk; in production that is Cloudinary PRIVATE delivery ('cloudinary_private':
//     type=private, unsigned access refused, signed downloads fetched server-side only). No URL is ever generated for a client;
//   * the client's file name/MIME are not trusted: the extension must be on the allow-list AND the leading bytes must match that type;
//   * served only by an authenticated/authorised controller, as an attachment, with the canonical MIME, nosniff and a sandboxing CSP;
//   * private no-store caching; the original file name is kept only as a display/download name (sanitised).

namespace App\Services\Forms;

use App\Models\RegistrationFormFile;
use App\Models\RegistrationFormSubmission;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FormFileStore
{
    public function __construct(private RegistrationDocumentDisk $documents) {}

    public function documents(): RegistrationDocumentDisk
    {
        return $this->documents;
    }

    private const SIGNATURES = ['pdf' => "%PDF-", 'jpg' => "\xFF\xD8\xFF", 'jpeg' => "\xFF\xD8\xFF", 'png' => "\x89PNG\r\n\x1a\n", 'docx' => "PK\x03\x04"];

    public function diskName(): string
    {
        return (string) config('forms.files.disk');
    }

    /**
     * Largest upload (KB) allowed: the configured limit, lowered so the ENCRYPTED object still fits the Cloudinary account's single-object limit
     * (forms.files.max_object_bytes). Laravel's encryption stores base64(JSON{base64(cipher)}), i.e. ~1.78x the file size.
     */
    public function effectiveMaxKb(): int
    {
        $cap = (int) config('forms.files.max_object_bytes');
        if (! config('forms.files.encrypt')) {
            $fit = $cap;
        } else {
            $json   = intdiv($cap, 4) * 3;            // un-base64 the outer layer
            $value  = $json - 160;                    // JSON punctuation + iv + mac + tag
            $cipher = intdiv($value, 4) * 3;          // un-base64 the inner layer
            $fit    = $cipher - 16;                   // PKCS7 padding
        }

        return max(1, min((int) config('forms.files.max_kb'), intdiv(max($fit, 1024), 1024)));
    }

    /** Worst-case size in bytes of the stored (encrypted) object for a file of $n bytes. */
    public static function encryptedSize(int $n): int
    {
        $cipher = intdiv($n, 16) * 16 + 16;
        $value  = 4 * intdiv($cipher + 2, 3);

        return 4 * intdiv($value + 160 + 2, 3);
    }

    /** @return array{0:string,1:string} [extension, canonical mime] — throws a 422 keyed by $errorKey */
    public function inspect(UploadedFile $file, string $errorKey, ?array $allowedExt = null, ?int $maxKb = null): array
    {
        $types   = (array) config('forms.files.types');
        $allowed = $allowedExt ? array_values(array_intersect(array_keys($types), array_map('strtolower', $allowedExt))) : array_keys($types);
        $ext     = strtolower(pathinfo((string) $file->getClientOriginalName(), PATHINFO_EXTENSION));

        $fail = fn (string $m) => throw ValidationException::withMessages([$errorKey => $m]);

        if (! $file->isValid())                { $fail('The upload failed. Please try again.'); }
        if (! in_array($ext, $allowed, true))  { $fail('This file type is not accepted. Allowed: ' . implode(', ', $allowed) . '.'); }

        $size = (int) $file->getSize();
        if ($size <= 0)                        { $fail('The file is empty.'); }
        $limitKb = min($maxKb ?: PHP_INT_MAX, $this->effectiveMaxKb());
        if ($size > $limitKb * 1024)           { $fail("The file is larger than {$limitKb} KB."); }

        $head = (string) @file_get_contents($file->getRealPath(), false, null, 0, 8);
        if (! isset(self::SIGNATURES[$ext]) || ! str_starts_with($head, self::SIGNATURES[$ext])) {
            $fail('The file content does not match its type.');
        }

        return [$ext, $types[$ext]];
    }

    /** Validate AND store. The caller must remove stored files if its surrounding transaction fails (see FormApplicationService). */
    public function store(UploadedFile $file, RegistrationFormSubmission $s, ?string $fieldKey, string $byType, ?int $byId, bool $staffOnly = false, ?int $eventId = null, ?array $allowedExt = null, ?int $maxKb = null, string $errorKey = 'files'): RegistrationFormFile
    {
        [$ext, $mime] = $this->inspect($file, $errorKey, $allowedExt, $maxKb);

        StorageHealth::assertUsable('documents');   // production without Cloudinary/encryption: refuse (503), never fall back to a local disk

        $encrypt = (bool) config('forms.files.encrypt');
        $plain   = (string) @file_get_contents($file->getRealPath());
        $sha     = hash('sha256', $plain);
        $path    = $s->id . '/' . Str::uuid() . '.' . ($encrypt ? 'bin' : $ext);
        $bytes   = $encrypt ? Crypt::encryptString($plain) : $plain;
        if (strlen($bytes) > (int) config('forms.files.max_object_bytes')) {
            throw ValidationException::withMessages([$errorKey => 'The file is too large to be stored securely. Please upload a smaller file.']);
        }

        $why = null; $error = null;
        try {
            if (! $this->documents->put($this->diskName(), $path, $bytes)) {
                $why = 'write returned false';
            } elseif ($this->readBack($this->diskName(), $path, $encrypt) !== $sha) {
                // Never trust "put() returned true": read the object back and prove it round-trips before the row is created.
                $why = 'object did not read back intact';
            }
        } catch (\Throwable $e) {
            $why = 'storage error'; $error = $e;
        }
        if ($why !== null) {
            $this->discard([[$this->diskName(), $path]]);
            Log::error('Registration document storage FAILED: ' . $why, [
                'disk' => $this->diskName(), 'submission_id' => $s->id, 'field' => $fieldKey, 'bytes' => strlen($bytes),
                'exception' => $error ? get_class($error) : null, 'detail' => $error ? StorageHealth::redact($error->getMessage()) : null,
            ]);
            throw new StorageUnavailableException();
        }

        $name = preg_replace('/[^\w .()\-]/u', '_', basename((string) $file->getClientOriginalName())) ?: ('document.' . $ext);

        try {
            return RegistrationFormFile::create([
            'submission_id' => $s->id, 'event_id' => $eventId, 'field_key' => $fieldKey, 'original_name' => mb_substr($name, 0, 200),
            'mime' => $mime, 'size_bytes' => strlen($plain), 'sha256' => $sha,
            'disk' => $this->diskName(), 'path' => $path, 'encrypted' => $encrypt, 'staff_only' => $staffOnly, 'uploaded_by_type' => $byType, 'uploaded_by_id' => $byId,
            'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $this->discard([[$this->diskName(), $path]]);   // the object was written but its record was not: never leave an orphan behind
            throw $e;
        }
    }

    /** Remove stored objects (used only to undo a failed submission; never to delete an accepted document). */
    public function discard(array $paths): void
    {
        foreach ($paths as [$disk, $path]) {
            try { $this->documents->delete($disk, $path); } catch (\Throwable) { /* best effort */ }
        }
    }

    /** The CALLER must already have authorised access to the application and to this file. */
    public function stream(RegistrationFormFile $f)
    {
        if (! preg_match('#^\d+/[0-9a-f\-]{36}\.[a-z0-9]{2,5}$#', (string) $f->path)) {
            abort(404, 'File not found.');
        }
        try {
            $exists = $this->documents->exists($f->disk, $f->path);
            $raw    = $exists ? $this->documents->get($f->disk, $f->path) : '';
        } catch (\Throwable $e) {
            // The storage service itself failed (not "file missing"): say so, log it, let the officer retry. Never serve from anywhere else.
            Log::error('Registration document retrieval FAILED', ['disk' => $f->disk, 'file_id' => $f->id, 'exception' => get_class($e), 'detail' => StorageHealth::redact($e->getMessage())]);
            throw new StorageUnavailableException();
        }
        if (! $exists) {
            abort(404, 'The file is no longer available.');
        }
        try {
            $raw = $f->encrypted ? $this->decryptedBytes($raw) : $raw;
        } catch (DecryptException) {
            abort(404, 'The file is no longer available.');
        }
        if ($raw === '' || hash('sha256', $raw) !== $f->sha256) {   // integrity: refuse to serve anything that is not byte-identical to what was accepted
            abort(404, 'The file is no longer available.');
        }

        return response($raw, 200, [
            'Content-Type'            => $f->mime,
            'Content-Disposition'     => 'attachment; filename="' . str_replace(['"', "\r", "\n", '\\'], '_', $f->original_name) . '"',
            'Content-Length'          => (string) strlen($raw),
            'X-Content-Type-Options'  => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control'           => 'private, no-store',
        ]);
    }

    /** SHA-256 of the PLAINTEXT of a stored object (decrypting when needed); null when it cannot be read back. Also used by registration:verify-storage / migrate-files. */
    public function readBack(string $disk, string $path, bool $encrypted): ?string
    {
        try {
            $raw = $this->documents->get($disk, $path);
            $raw = $encrypted ? $this->decryptedBytes($raw) : $raw;
            return $raw === '' ? null : hash('sha256', $raw);
        } catch (\Throwable) {
            return null;
        }
    }

    private function decryptedBytes(string $cipher): string
    {
        return Crypt::decryptString($cipher);
    }
}
