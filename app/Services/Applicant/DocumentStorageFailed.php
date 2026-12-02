<?php
// LOCATION: app/Services/Applicant/DocumentStorageFailed.php — storage could not store AND read back the file. Mapped to HTTP 503; nothing is recorded.

namespace App\Services\Applicant;

class DocumentStorageFailed extends \RuntimeException {}
