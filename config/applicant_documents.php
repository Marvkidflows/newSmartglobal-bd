<?php
// LOCATION: config/applicant_documents.php
//
// SSI Applicant Portal documents (CV + supporting documents). PRIVATE by construction: no disk here has a public URL; every read goes through an
// authenticated controller that checks ownership / staff role first.
//
// STORAGE DRIVER (APPLICANT_DOCUMENTS_DRIVER) — Cloudinary is the REQUIRED driver.
//   cloudinary  (default) durable PRIVATE Cloudinary delivery (type=private, raw). Bytes are fetched server-side through a signed request and streamed to an
//               authorised caller; no Cloudinary URL is ever returned to a browser.
//   private     private local disk `applicant_documents`. ONLY for an explicitly chosen local/staging/testing setup. Refused in production.
// There is NO automatic selection and NO fallback: if the driver is `cloudinary` and credentials are missing, or Cloudinary cannot store AND read back the
// file, the upload fails (503, retryable) and NOTHING is recorded. `legacy_local` exists only to READ documents written by revision 1.

return [
    'driver'       => env('APPLICANT_DOCUMENTS_DRIVER', 'cloudinary'),
    'private_disk' => env('APPLICANT_DOCUMENTS_DISK', 'applicant_documents'),
    'legacy_disk'  => 'local',                 // where documents uploaded by the first release were written (storage_driver = legacy_local); still readable
    'max_kb'       => (int) env('APPLICANT_DOCUMENT_MAX_KB', 5120),

    // Whitelist: extension => canonical MIME that is STORED and SERVED (never the client-supplied one). Legacy .doc and macro-enabled OOXML are refused.
    'types' => [
        'pdf'  => 'application/pdf',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
    ],
    // Content-sniffed (finfo) MIME types accepted per extension.
    'detected_mimes' => [
        'pdf'  => ['application/pdf'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/x-zip-compressed'],
        'png'  => ['image/png'],
        'jpg'  => ['image/jpeg'], 'jpeg' => ['image/jpeg'],
    ],
    'ooxml' => ['max_entries' => 2000, 'max_uncompressed_bytes' => 100 * 1024 * 1024],

    // Lifetime of the signed Cloudinary link used for one server-side fetch (clamped to 10-300 s); applied explicitly, fail-closed.
    'signed_url_ttl_seconds' => (int) env('APPLICANT_DOCUMENTS_SIGNED_URL_TTL', 60),
    'selftest_max_kb' => (int) env('APPLICANT_DOCUMENTS_SELFTEST_MAX_KB', 0),   // 0 = use max_kb: the self-test round-trips a file of the largest accepted size

    'cloudinary_folder' => env('APPLICANT_DOCUMENTS_CLOUDINARY_FOLDER', 'ssi/applicant-documents'),
];
