<?php
// LOCATION: app/Services/Applicant/ApplicantDocumentService.php
//
// All applicant-document handling: validation, durable private storage with read-back verification, authorised retrieval, replacement and review.
// Rules enforced here (not in controllers):
//   * extension whitelist + size limit + content sniffing (finfo) + OOXML/zip-bomb limits + macro-container refusal; the stored MIME is OUR canonical one
//   * a document row is created ONLY after the bytes were stored AND read back with an identical SHA-256
//   * a replacement never deletes the previous document: the old row stays (is_current = false) and its object stays in storage
//   * no URL is ever produced; retrieval returns bytes for an authenticated route to stream

namespace App\Services\Applicant;

use App\Models\Applicant\{ApplicantApplication, ApplicantChangeRequest, ApplicantDocument};
use App\Models\User;
use App\Services\Applicant\Storage\ApplicantDocumentStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ApplicantDocumentService
{
    public function __construct(private ApplicantDocumentStorage $storage) {}

    /**
     * @param  UploadedFile|array{path:string,name:string}  $file  an HTTP upload, or a server-side file handed over by the (future) registration integration
     * @return array{path:string,name:string,ext:string,mime:string,size:int,sha256:string}
     */
    public function inspect(UploadedFile|array $file): array
    {
        $path = $file instanceof UploadedFile ? (string) $file->getRealPath() : (string) ($file['path'] ?? '');
        $name = $file instanceof UploadedFile ? $file->getClientOriginalName() : (string) ($file['name'] ?? basename($path));
        if ($path === '' || !is_file($path) || !is_readable($path)) throw new DocumentRejected('The file could not be read.');
        if ($file instanceof UploadedFile && !$file->isValid()) throw new DocumentRejected('The upload did not complete. Please try again.');

        $size = (int) filesize($path);
        if ($size <= 0) throw new DocumentRejected('The file is empty.');
        $max = (int) config('applicant_documents.max_kb', 5120);
        if ($size > $max * 1024) throw new DocumentRejected('The file is too large (maximum ' . round($max / 1024, 1) . ' MB).');

        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $types = (array) config('applicant_documents.types');
        if (!isset($types[$ext])) throw new DocumentRejected('This file type is not accepted. Allowed: ' . implode(', ', array_keys($types)) . '.');

        $detected = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (!in_array($detected, (array) config("applicant_documents.detected_mimes.$ext", []), true)) throw new DocumentRejected('The file content does not match its type.');
        if ($ext === 'pdf' && file_get_contents($path, false, null, 0, 5) !== '%PDF-') throw new DocumentRejected('The file is not a valid PDF.');
        if (in_array($ext, ['png', 'jpg', 'jpeg'], true) && @getimagesize($path) === false) throw new DocumentRejected('The image is not valid.');
        if ($ext === 'docx') $this->assertSafeOoxml($path);

        return ['path' => $path, 'name' => Str::limit(preg_replace('/[^\w .\-()]+/u', '_', basename($name)), 180, ''), 'ext' => $ext, 'mime' => $types[$ext], 'size' => $size, 'sha256' => hash_file('sha256', $path)];
    }

    private function assertSafeOoxml(string $path): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) throw new DocumentRejected('The document is not a valid Word file.');
        try {
            if ($zip->numFiles > (int) config('applicant_documents.ooxml.max_entries', 2000)) throw new DocumentRejected('The document structure is not acceptable.');
            $total = 0; $hasContentTypes = false;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $st = $zip->statIndex($i); $n = strtolower((string) ($st['name'] ?? ''));
                $total += (int) ($st['size'] ?? 0);
                if ($n === '[content_types].xml') $hasContentTypes = true;
                if (str_contains($n, 'vbaproject.bin') || str_ends_with($n, '.exe') || str_ends_with($n, '.dll')) throw new DocumentRejected('Documents containing macros or executables are not accepted.');
            }
            if (!$hasContentTypes || $total > (int) config('applicant_documents.ooxml.max_uncompressed_bytes', 100 * 1024 * 1024)) throw new DocumentRejected('The document structure is not acceptable.');
        } finally { $zip->close(); }
    }

    /**
     * Store one inspected file for an application. Order matters: store -> read back -> compare hash -> only then insert the row.
     * A replacement keeps the previous document (row AND stored object) and flags it non-current only in the same transaction that records the verified new one.
     *
     * @param  array  $info        result of inspect()
     * @param  string $uploadedBy  applicant | integration
     * @throws DocumentRejected|DocumentStorageFailed
     */
    public function store(ApplicantApplication $app, array $info, string $kind, ?ApplicantChangeRequest $request, ?ApplicantDocument $replaces, string $uploadedBy = 'applicant'): ApplicantDocument
    {
        if (!in_array($kind, ['cv', 'supporting'], true)) throw new DocumentRejected('Unknown document kind.');
        if ($replaces && $replaces->application_id !== $app->id) throw new DocumentRejected('That document does not belong to this application.');

        $store = $this->storage->forNew();                                  // throws DocumentStorageFailed when not configured: no fallback
        $key = 'applicant-documents/' . $app->id . '/' . Str::uuid() . '.' . $info['ext'];
        try {
            $store->put($info['path'], $key);
            if (!hash_equals($info['sha256'], hash('sha256', $store->get($key)))) throw new DocumentStorageFailed('Stored copy did not match the upload.');
        } catch (\Throwable $e) {
            $this->logFailure('store', $store->driver(), $e, ['application_id' => $app->id]);
            $this->cleanupOrLog($store, $key, $app->id);
            throw $e instanceof DocumentStorageFailed ? $e : new DocumentStorageFailed('The document could not be stored safely. Nothing was saved. Please try again.', 0, $e);
        }

        try {
            return DB::transaction(function () use ($app, $info, $kind, $request, $replaces, $uploadedBy, $store, $key) {
                $doc = ApplicantDocument::create(['application_id' => $app->id, 'kind' => $kind, 'original_name' => $info['name'], 'path' => $key, 'storage_driver' => $store->driver(),
                    'mime' => $info['mime'], 'size' => $info['size'], 'sha256' => $info['sha256'], 'replaces_id' => $replaces?->id, 'change_request_id' => $request?->id, 'uploaded_by' => $uploadedBy]);
                if ($replaces) $replaces->forceFill(['is_current' => false])->save();     // previous record/file is flagged, never removed
                return $doc;
            });
        } catch (\Throwable $e) {
            $this->logFailure('record', $store->driver(), $e, ['application_id' => $app->id]);
            $this->cleanupOrLog($store, $key, $app->id);                    // verified object that never got a row: remove it, or log it for reconciliation
            throw new DocumentStorageFailed('The document could not be saved. Nothing was saved. Please try again.', 0, $e);
        }
    }

    /** Remove an object THIS call just wrote (never an existing document). If removal cannot be confirmed, log a reconciliation entry (ids only, no secrets). */
    public function cleanupOrLog(Storage\DocumentStore $store, string $key, ?int $applicationId = null): void
    {
        try {
            $store->delete($key);
            if (!$store->exists($key)) return;
            $reason = 'still_present_after_delete';
        } catch (\Throwable $e) { $reason = 'delete_failed:' . class_basename($e); }
        Log::critical('applicant_document_cleanup_unconfirmed', ['driver' => $store->driver(), 'key' => $key, 'application_id' => $applicationId, 'reason' => $reason]);
    }

    /** Sanitised failure log: operation + driver + exception CLASS only. Exception messages can carry URLs/signatures, so they are never logged. */
    private function logFailure(string $operation, string $driver, \Throwable $e, array $context = []): void
    {
        Log::error('applicant_document_storage_failure', ['operation' => $operation, 'driver' => $driver, 'exception' => get_class($e)] + $context);
    }

    /** @return array{bytes:string,name:string,mime:string} verified bytes for an authenticated route to stream (never a URL) */
    public function read(ApplicantDocument $doc): array
    {
        try { $bytes = $this->storage->forDriver($doc->storage_driver)->get($doc->path); }
        catch (\Throwable $e) { $this->logFailure('read', (string) $doc->storage_driver, $e, ['document_id' => $doc->id]); throw new DocumentStorageFailed('The document is temporarily unavailable.', 0, $e); }
        if ($doc->sha256 && !hash_equals($doc->sha256, hash('sha256', $bytes))) {
            Log::error('applicant_document_integrity_mismatch', ['document_id' => $doc->id, 'driver' => $doc->storage_driver]);
            throw new DocumentStorageFailed('The document failed its integrity check.');
        }
        return ['bytes' => $bytes, 'name' => $doc->original_name, 'mime' => $doc->mime ?: 'application/octet-stream'];
    }

    public function review(ApplicantDocument $doc, string $status, User $staff): ApplicantDocument
    {
        $doc->forceFill(['review_status' => $status, 'reviewed_by' => $staff->id, 'reviewed_at' => now()])->save();
        return $doc;
    }

    public function stream(array $file)
    {
        return response()->streamDownload(fn () => print($file['bytes']), $file['name'], ['Content-Type' => $file['mime'], 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store', 'Content-Length' => (string) strlen($file['bytes'])]);
    }
}
