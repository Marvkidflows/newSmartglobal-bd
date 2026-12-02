<?php
// LOCATION: app/Services/Forms/StorageUnavailableException.php   (NEW — Central Form Management System)
//
// Thrown when registration file storage (Cloudinary) cannot be used: misconfigured, unreachable, or the object did not read back intact.
// There is NEVER a fallback to local disk. The request is rejected with HTTP 503, nothing is reported as uploaded, database rows of the
// failed operation are rolled back, and the applicant's / officer's other data is untouched so they can simply retry.

namespace App\Services\Forms;

use Illuminate\Http\JsonResponse;

class StorageUnavailableException extends \RuntimeException
{
    public const MESSAGE = 'Document storage is temporarily unavailable, so the file could not be saved. Nothing was submitted or changed. Please try again in a few minutes.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => self::MESSAGE, 'code' => 'storage_unavailable'], 503);
    }
}
