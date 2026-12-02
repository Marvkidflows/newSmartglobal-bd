# SSI security fix: private delivery for Registration applicant documents

Last updated: 2 December 2026 (final correction pass 3: migration safety and recovery). Baseline: the accepted integration and private-document implementation. Only the document-storage path changed; all other SSI work is preserved.

**Status: implemented and corrected, NOT yet verified against real Cloudinary.** The privacy issue is not resolved until the staging commands in §5 pass against the real account.

## 1. Root cause (unchanged)

The `cloudinary-labs/cloudinary-laravel` 3.0.2 disk adapter uploads with Cloudinary's default public delivery type (`upload`). Registration documents were encrypted but publicly deliverable. They now use `cloudinary_private`: `resource_type=raw, type=private`, unsigned delivery refused, and signed links fetched server-side only. Documents sit in their own folder, `ssi/registration-documents`, separate from the Applicant Portal folder. Flyers and banners stay public.

## 2. Corrections made in this pass

### 2.1 Migration safety (`app/Console/Commands/RegistrationMigrateFiles.php`)

The command has **three separate operations**, and exactly one must be chosen per run:

| Operation | What it does |
|---|---|
| `--to=cloudinary_private` (copy) | Copies, verifies and repoints records. **It never deletes an original.** The former `--delete-originals` option has been **removed**; no other flag or path deletes during a copy. |
| `--reconcile` | Re-checks unsettled tracking rows against the **actual** database record and storage. |
| `--purge-originals` | Separate and explicit. The only operation that deletes originals. |

`--dry-run` works with the copy, reconcile and purge operations. `--report` prints a table and writes a CSV to `storage/app/`.

**Tracking statuses** (`registration_document_migrations.status`):

| Status | Meaning |
|---|---|
| `failed` | Nothing committed. The record still points at the original. Re-run the copy. |
| `copied` | Committed **and** verified. The record points at a copy that reads back with the recorded SHA-256. Purge-eligible. |
| `verify_failed` | The repoint **committed**, but post-commit verification failed. Original preserved, copy not removed, **purge blocked** until reconciled. |
| `needs_review` | The actual state is unsafe or unknown. Nothing is changed automatically and purge is blocked. |
| `purge_failed` | The copy is fine, but the original was not (or not provably) deleted. Purge can be retried. |
| `original_deleted` | The original was deleted and confirmed inaccessible. |

**Copy, per document:**
1. Read the original and verify its SHA-256.
2. Work out the deterministic target name (from file id, SHA-256 and target). The real client uploads with `overwrite=false`, so whatever already sits at that name matters:
   - a correct copy (right SHA-256) is **reused**, with no upload;
   - a copy with the wrong SHA-256 that **any record references** is **never touched**: the copy stops, the record becomes `failed` and the original is preserved;
   - a wrong copy that **no record references** is deleted and its absence confirmed before retrying. If removal can't be confirmed, the copy stops, nothing is uploaded and the original is preserved.
3. Write the copy, read it back and verify its SHA-256.
4. In one transaction, with the row locked:
   - confirm the row still points at the original;
   - update it, treating a `false` return (a cancelling Eloquent event) as a failure;
   - `refresh()` and confirm the row references the copy;
   - write the tracking row as `copied`.

   Any failure here means **nothing was committed**: the record becomes `failed`, and the unused copy is removed if this run created it and no record references it.
5. **After commit**, re-read the row and read the copy back. A failure here is recorded as **`verify_failed`, never as `failed`**, because the repoint did commit. The copy is not removed, the original is preserved and purge is blocked.

**Reconcile** ignores the tracking status and trusts the actual state:

| Actual state | Result |
|---|---|
| Record points at the recorded copy, and the copy verifies | `copied` |
| Record points at the copy, the copy is bad, and the original still verifies | The record is repointed **back to the original** (locked, update checked, refreshed), then `failed`. The next copy run clears the now-unreferenced bad copy and copies again under the same name. |
| Record points at the original | `failed` |
| Anything else | `needs_review` (nothing changed) |

Every copy run reconciles first, so re-running the copy repairs earlier inconsistent states. It is idempotent: one tracking row per (file, original location), and attempts are counted.

**Purge** only considers `copied` and `purge_failed` rows. It re-runs the same actual-state inspection: the record must point at the recorded copy, the copy must verify against the recorded SHA-256 now, and no record may reference the original. Only then does it delete the original, confirm it is absent, and, if the old disk has public URLs, confirm the old URL no longer answers. A CDN still serving the file leaves the row `purge_failed` for a re-run. Rows that are `failed`, `verify_failed` or `needs_review` are reported as blocked. A valid original is never deleted because of a tracking status.

### 2.2 Health-check cleanup (`app/Services/Forms/StorageHealth.php`)

- `roundTrip()` runs its checks in `try` and does its cleanup in **`finally`**, so every exit path removes the throw-away object and confirms it is gone: success, a failed check, an early return or an exception.
- The object is tracked from just **before** the write, so a failed or partial upload is cleaned up too.
- A cleanup failure turns the result into a **failed** check (`CLEANUP FAILED: …`) and is logged with the object path only.
- The private-delivery, unsigned-access and public-exposure checks are unchanged.

### 2.3 Explicit, fail-closed signed-link expiry

- **Production download path:** `RegistrationDocumentDisk::get()` → `SdkCloudinaryRawClient::download($publicId, $ttl)` → `signedDownloadUrl()`.
- **Explicit expiry:** `expires_at = now + TTL` is passed to the actual `privateDownloadUrl()` call. The TTL comes from `FORM_APPLICATION_SIGNED_URL_TTL` (default 60 s, clamped to 10–300 s).
- **Fail-closed:** the link the **installed SDK** returned is inspected on every call. If it doesn't carry exactly that `expires_at` and a non-empty signature, the download is refused and no request is made.
- **Applicant Portal:** the same client is shared, so Applicant Portal downloads now also carry an explicit expiry (`APPLICANT_DOCUMENTS_SIGNED_URL_TTL`, default 60 s). Their storage code, folder and behaviour are otherwise unchanged, and the redirect-following of real downloads is kept.
- **Same policy in verification:** `registration:verify-document-privacy` builds every link with that same `signedDownloadUrl()` method and the same TTL. Its expired-link check generates a real production link and waits out its real lifetime (TTL + 5 s) before requesting it. It also checks a fresh link (positive control) and a tampered one.
- **Server-side only:** signed URLs never appear in responses, API payloads, console output or logs.

## 3. Database migration change

`2026_12_04_100004_create_registration_document_migrations` (added in correction pass 2, **unchanged in pass 3**) adds one new table. The pass 3 statuses `verify_failed` and `needs_review` fit the existing `status` column (`string(20)`), so no schema change was needed. It is forward-only and additive, and `down()` is a no-op.

- **What it stores:** `file_id`, `from_disk`, `from_path`, `to_disk`, `to_path`, `sha256`, `status` (`failed | copied | verify_failed | needs_review | purge_failed | original_deleted`), `detail`, `attempts`, `copied_at`, `original_deleted_at` and timestamps.
- **Uniqueness:** `UNIQUE(file_id, from_disk, from_path)`.
- **Why it's needed:** after a record is repointed, this is the only record of where the original lived. That's what makes a separate, later, verified deletion and a complete migration report possible.
- **Nothing else changes:** no existing table is altered.

## 4. Files changed in correction pass 2

Correction pass 3 changed: `app/Console/Commands/RegistrationMigrateFiles.php`, `app/Services/Forms/RegistrationDocumentDisk.php` (comment only), `tests/Support/FakeCloudinaryRawClient.php` (uploads now keep an existing id, like the real `overwrite=false`), `tests/Feature/Forms/RegistrationSecurityCorrectionsTest.php`, `tests/Feature/Forms/RegistrationPrivateDeliveryTest.php`, and the two reports. Pass 2 changes are listed below.


- Modified:
  - `.env.example`
  - `app/Console/Commands/RegistrationMigrateFiles.php`
  - `app/Console/Commands/RegistrationVerifyDocumentPrivacy.php`
  - `app/Services/Applicant/Storage/CloudinaryRawClient.php` (optional `$ttlSeconds` on `download`)
  - `app/Services/Applicant/Storage/SdkCloudinaryRawClient.php`
  - `app/Services/Forms/CloudinarySignedDeliveryProbe.php`
  - `app/Services/Forms/RegistrationDocumentDisk.php`
  - `app/Services/Forms/StorageHealth.php`
  - `config/applicant_documents.php`, `config/forms.php`
  - `tests/Support/FakeCloudinaryRawClient.php` (signature only, plus TTL recording)
- New:
  - `app/Models/RegistrationDocumentMigration.php`
  - `database/migrations/2026_12_04_100004_create_registration_document_migrations.php`
  - `tests/Feature/Forms/RegistrationSecurityCorrectionsTest.php`

No frontend change was needed.

## 5. Staging procedure (strict order; never against production data)

```bash
# 1. Back up the staging database AND the Cloudinary assets (or confirm Cloudinary backup is enabled).
# 2. Confirm APP_KEY and CLOUDINARY_URL are the existing values (do not regenerate or replace them).
# 3. .env:
FORM_APPLICATION_DISK=cloudinary_private
FORM_APPLICATION_PRIVATE_FOLDER=ssi/registration-documents
FORM_APPLICATION_SIGNED_URL_TTL=60
APPLICANT_DOCUMENTS_SIGNED_URL_TTL=60
FORM_MEDIA_DISK=cloudinary
FORM_APPLICATION_ENCRYPT=true
FORM_REQUIRE_CLOUDINARY=true

composer install && composer validate --no-check-publish
find app config database routes tests -name '*.php' -print0 | xargs -0 -n1 php -l | grep -v 'No syntax errors'
php artisan config:clear && php artisan route:list > /dev/null
php artisan migrate --pretend && php artisan migrate
php artisan test                                                     # full PHPUnit suite
php artisan registration:verify-storage                              # private round trip + unsigned refused + guaranteed cleanup
php artisan registration:verify-document-privacy                     # the 10 checks against real Cloudinary (takes ~TTL+5 s longer)
php artisan applicant:documents:selftest                             # Applicant Portal storage still private and working

# 4. Migration dry run (reads and verifies every original; writes nothing)
php artisan registration:migrate-files --to=cloudinary_private --dry-run
# 5. Copy WITHOUT deleting originals (the copy operation cannot delete; there is no flag for it)
php artisan registration:migrate-files --to=cloudinary_private
# 6. Settle the actual state and verify every migrated record and SHA-256
php artisan registration:migrate-files --reconcile
php artisan registration:verify-storage --check-rows
php artisan registration:migrate-files --report        # every record must be 'copied'; fix and re-run the copy for any failed / verify_failed / needs_review
# 7-8. Real privacy verification again (authorised users can retrieve, unauthorised users cannot)
php artisan registration:verify-document-privacy
# 9. Old public URLs: the purge step requests each old public URL and refuses to mark a record done while it still answers (CDN cache).
#    Spot-check one or two old URLs by hand from a private browser window as well.
# 10. Only after ALL of the above pass, and with approval: the separately controlled deletion of old public objects
php artisan registration:migrate-files --purge-originals --dry-run
php artisan registration:migrate-files --purge-originals             # safe to re-run; re-run later for 'purge_failed' (CDN) rows
# 11. Migration report (console + CSV: successful, failed, preserved originals, confirmed deletions)
php artisan registration:migrate-files --report

npm ci && npm test && npm run build                                  # frontend (unchanged in this pass)
```

Production repeats the same sequence only after staging has passed and Management has approved it. Do not run `migrate:rollback`.

## 6. Verification results in the build workspace

**Executed and PASSED**
- `php -l` on every backend PHP file: 0 errors (PHP 8.3.6).
- Static route and class check: 669 route actions resolve to existing methods. All `App\` references resolve, except the intentional "must not exist" `ApplicantStaffController` assertion.
- Plain PHP (no framework), 6/6: `SdkCloudinaryRawClient::carriesExpiry()` accepts only links with exactly the requested `expires_at` and a signature, and the deterministic migration target name is stable, unique per file and matches the download path guard. The name check re-implements the formula in the script; it doesn't call the command.

**Executed and FAILED:** none.

**NOT RUN, and why**

| Item | Blocker |
|---|---|
| `composer validate/install`, artisan route/config checks, migrations on a test DB and on a DB copy | package downloads are blocked here, so there is no `vendor/`; no database copy is available |
| Full PHPUnit suite, including `RegistrationSecurityCorrectionsTest` (29 tests for migration safety and recovery, cleanup and expiry), `RegistrationPrivateDeliveryTest`, the integration and regression suites | needs `vendor/` |
| `test_the_real_installed_sdk_signs_private_links_with_exactly_the_requested_expiry` (real SDK, offline) | needs `vendor/` (Cloudinary SDK not installed here) |
| `npm ci`, real Vitest, `npm run build` (Vite) | npm registry not reachable. The earlier esbuild bundle is **not** equivalent to a Vite production build and is not counted. |
| `registration:verify-storage`, `registration:verify-document-privacy`, `applicant:documents:selftest` | no Cloudinary credentials and no network access to Cloudinary |
| Existing-document migration (dry run, copy, purge, report) | no staging database or Cloudinary account |
| End-to-end workflows and regression of investor, financial, programme and portal features | needs a running staging environment |

**Cloudinary checks actually performed:** none. No real Cloudinary request was made from this workspace.

**Migration status:** not run anywhere. No document has been copied, repointed or deleted.

## 7. Remaining risks and limitations
- **Privacy is not proven** until `registration:verify-document-privacy` passes on staging. In particular, check 7 (the expired production link is refused) and check 5 (unsigned access is refused) are only meaningful against the real service.
- **Unverified SDK option:** the 3.1.3 SDK source couldn't be read here. The production code refuses to download if the SDK drops `expires_at` (fail-closed), and the real-SDK PHPUnit test will confirm it in staging. If the SDK doesn't support it, **all private document downloads stop**, for the Applicant Portal too, rather than using a longer-lived link. That is intentional; it would show up immediately in `applicant:documents:selftest` and `registration:verify-document-privacy`.
- **Delete behaviour of the old adapter:** for legacy public objects, the deletion and the old-URL check depend on the old disk adapter. A CDN may keep serving a deleted public object briefly. Such records stay `purge_failed` until a re-run confirms the URL is gone.
- **Purging is permanent:** after purging, the private copy is the only copy. Keep the step 1 backup until the report has been reviewed.
- **No malware scanning:** SHA-256 is an integrity check, not antivirus.
