# Registration files in Cloudinary — exact configuration

**Stored in Cloudinary:** programme flyers and banners; applicant CVs and supporting documents; documents uploaded in response to correction requests; staff-attached documents.
**Never stored locally by the new code.** The old local disk (`registration_applications`) stays defined only so documents already stored there remain readable until migrated.

## Environment (backend `.env`) — required in production
```
CLOUDINARY_URL=cloudinary://<API_KEY>:<API_SECRET>@<CLOUD_NAME>   # SSI's existing value; secret stays on the server only
FORM_APPLICATION_DISK=cloudinary      # default in config/forms.php
FORM_MEDIA_DISK=cloudinary            # default in config/forms.php
FORM_APPLICATION_ENCRYPT=true         # default; required in production
FORM_REQUIRE_CLOUDINARY=true          # default; production refuses uploads unless the disk is Cloudinary
CLOUDINARY_MAX_OBJECT_BYTES=10485760  # your plan's single-file limit (see below)
APP_KEY=<existing key>                # DO NOT CHANGE OR LOSE: encrypted documents cannot be read without it
```
No Cloudinary value is ever sent to the frontend, written to a report or logged (log lines pass through `StorageHealth::redact`).

## How privacy works
Documents are AES-256 encrypted with the application key **before** they reach Cloudinary, stored under random names, and only ever served by the authorised download endpoints, which decrypt them and check the SHA-256 recorded at upload. Even if a Cloudinary object URL were guessed, it holds only ciphertext. No URL to an applicant document is ever generated or shown. (Flyers/banners are public marketing images and are stored unencrypted.) The Laravel Cloudinary disk does not expose Cloudinary's "authenticated" delivery type, so encryption — not delivery type — is the privacy control.

## Cloudinary limits and the encryption size increase
Cloudinary's documented maximum single-file size for raw files is **10 MB on the Free plan, 20 MB on Plus, 40 MB on Advanced** (check your own plan in the Cloudinary console).
Laravel encryption stores base64(JSON(base64(ciphertext))), so a stored object is about **1.78×** the file size (a 5 MB file ≈ 8.9 MB). The system therefore lowers the allowed upload size automatically (`FormFileStore::effectiveMaxKb()`): Free ≈ 5,760 KB, Plus ≈ 11,500 KB, Advanced ≈ 23,000 KB before the configured `FORM_APPLICATION_MAX_KB` (default 5,120 KB) applies. Set `CLOUDINARY_MAX_OBJECT_BYTES` to your plan's limit. A file whose encrypted form would not fit is rejected with a clear message.

## Failure behaviour (no silent fallback)
If Cloudinary is unavailable, misconfigured, or an object does not read back identical: the upload is **rejected with HTTP 503** and the message *"Document storage is temporarily unavailable… Nothing was submitted or changed. Please try again in a few minutes."*; the half-created application is rolled back, no file is recorded as stored, the failure is logged (disk, error class, redacted detail), and nothing is written to any other disk. The applicant's answers stay on their screen to retry; staff retry by uploading again. Downloads fail the same way (503, logged) rather than serving from anywhere else. Documents are only deleted by the "discard" step of a failed submission; **nothing existing is deleted by migration**.

## Health check — `php artisan registration:verify-storage`
Exits **non-zero** unless every check passes. Checks: documents and flyers are on a **Cloudinary** disk (`--allow-local` is for local testing only); `CLOUDINARY_URL` present; `APP_KEY` present and encryption on; the largest allowed upload fits the Cloudinary limit once encrypted; then, per disk, with a throw-away object (never a real document): upload → read back → SHA-256 match → (documents) retrieval through the same code the authorised download uses → **public-exposure check** (if the object's URL serves readable content without authorisation the run FAILS; ciphertext only is fine) → delete → confirm it is gone. `--check-rows` additionally proves every stored document still exists and matches its SHA-256. Use it as a deploy gate. The Forms page shows the same result as a banner (`GET /api/registration/forms-storage-health`, cached 5 min; Lead/Management can "Check again").
**Status: written and statically reviewed, NOT RUN against a real Cloudinary account.**

## Retrying a failed submission
The public form creates one `submission_key` per page load and resends it on every retry. If Cloudinary fails the request is rejected (503), nothing is saved and the answers and chosen files stay on the page. A retry that reaches the server twice (lost response, double tap) returns the **same** reference and access code and creates no second application, e-mail or stored document. The daily per-IP limit counts only saved applications.

## Moving existing documents
`php artisan registration:migrate-files --to=cloudinary --dry-run`, then without `--dry-run`. Each file is read, checked against its recorded SHA-256, written to Cloudinary, **read back and compared**, and only then is its database row repointed. Originals are never deleted by the command; remove them by hand after `registration:verify-storage --check-rows` passes.
