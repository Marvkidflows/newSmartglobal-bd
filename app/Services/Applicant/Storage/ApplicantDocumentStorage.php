<?php
// LOCATION: app/Services/Applicant/Storage/ApplicantDocumentStorage.php — chooses the store for NEW documents and the right store to READ an existing one.
//
// forNew() NEVER falls back: wrong/missing configuration throws DocumentStorageFailed (the caller returns a retryable 503 and records nothing).

namespace App\Services\Applicant\Storage;

use App\Services\Applicant\DocumentStorageFailed;
use InvalidArgumentException;

class ApplicantDocumentStorage
{
    public function __construct(private CloudinaryRawClient $cloudinary) {}

    public function forNew(): DocumentStore
    {
        $driver = (string) config('applicant_documents.driver', 'cloudinary');
        if ($driver === 'cloudinary') {
            if (!CloudinaryConfig::isConfigured()) throw new DocumentStorageFailed('Document storage is not available right now. Nothing was saved. Please try again later.');
            return $this->forDriver('cloudinary');
        }
        if ($driver === 'private') {
            // Explicit local/staging/testing choice only. Never in production, never as an automatic fallback.
            if (app()->environment('production')) throw new DocumentStorageFailed('Document storage is not available right now. Nothing was saved. Please try again later.');
            return $this->forDriver('private');
        }
        throw new DocumentStorageFailed('Document storage is not available right now. Nothing was saved. Please try again later.');
    }

    /** Store that actually holds an existing document (its recorded storage_driver) so old documents stay readable. */
    public function forDriver(string $driver): DocumentStore
    {
        return match ($driver) {
            'cloudinary'   => new CloudinaryPrivateStore($this->cloudinary, (string) config('applicant_documents.cloudinary_folder', 'ssi/applicant-documents')),
            'private'      => new PrivateDiskStore('private', (string) config('applicant_documents.private_disk', 'applicant_documents')),
            'legacy_local' => new PrivateDiskStore('legacy_local', (string) config('applicant_documents.legacy_disk', 'local')),   // read-only legacy; never chosen for new files
            default        => throw new InvalidArgumentException("Unknown applicant document storage driver [$driver]."),
        };
    }
}
