# SSI security corrections: implementation and verification report

Date: 2 December 2026. **Final correction pass 3: migration safety and recovery.** Full technical detail and the staging procedure are in `docs/SECURITY_FIX_PRIVATE_DOCUMENTS.md`. Pass 2 delivered guaranteed health-check cleanup and the explicit, fail-closed signed-link expiry; both are unchanged.

## Implemented changes (pass 3)

**1. Immediate deletion removed**
- `--delete-originals` no longer exists. The copy operation only copies, verifies and repoints, and no flag or code path inside it deletes an original.
- Originals are deleted only by the separate `--purge-originals` operation. Operations can't be combined in one run.
- Purge re-checks, from the actual state, that the record references the recorded copy, that the copy's SHA-256 matches, and that no other record references the original. It is retry-safe.

**2. Post-commit verification and recovery**
- A failure **before** commit is `failed` (nothing changed).
- A failure **after** the repoint committed is the new status `verify_failed`. It is never recorded as `failed`, the referenced copy is not removed, and the original is preserved.
- New `--reconcile` operation, which also runs automatically before every copy run. It inspects the actual record, copy and original:
  - record on a copy that verifies → `copied`;
  - record on a bad copy while the original still verifies → the record is repointed back to the original (locked and checked) → `failed`, and a plain re-run redoes the copy;
  - record on the original → `failed`;
  - anything else → `needs_review`, with nothing changed.
- Purge only considers `copied` / `purge_failed` rows and reports `failed` / `verify_failed` / `needs_review` as blocked.

**3. Corrupt occupant of the deterministic target name**
- A correct occupant (right SHA-256) is reused.
- A wrong occupant that any record references is never touched: the copy stops and the original is preserved.
- A wrong occupant that no record references is deleted and its absence confirmed, then the copy is written and verified. If removal can't be confirmed, nothing is uploaded and the original is preserved.
- There is one tracking row per (file, original location), and attempts are counted.

**Changed files (pass 3):**
- `app/Console/Commands/RegistrationMigrateFiles.php`
- `app/Services/Forms/RegistrationDocumentDisk.php` (comment only)
- `tests/Support/FakeCloudinaryRawClient.php`: uploads now keep an existing public id, matching the real client's `overwrite=false`. Applicant Portal keys are random UUIDs, so its tests are unaffected.
- `tests/Feature/Forms/RegistrationSecurityCorrectionsTest.php`
- `tests/Feature/Forms/RegistrationPrivateDeliveryTest.php`: no longer uses `--delete-originals`, and now uses the separate purge.
- `docs/SECURITY_FIX_PRIVATE_DOCUMENTS.md`, `docs/SECURITY_CORRECTIONS_REPORT.md`

**Database migrations:** none in pass 3. The pass 2 table `registration_document_migrations` (`2026_12_04_100004`) is unchanged; the new statuses fit its `status` column.

**Preserved and untouched:** every other module, including Management-only approval, programme enrolment and dashboards, the Applicant Portal (storage, authentication and signed downloads), Registration Team management and corrections, investor statuses and audit, investor registration/OTP/KYC, wallets, deposits, withdrawals and ledgers, Financial Team messaging, referrals, public flyers and banners, and private delivery with explicit link expiry. No frontend file changed.

## Tests actually executed and their results

| Check | Result |
|---|---|
| `php -l` on all 1,305 backend PHP files (PHP 8.3.6) | **PASSED**, 0 errors |
| Static route/class resolution (669 route actions) | **PASSED**, 0 problems |
| Plain-PHP execution of `carriesExpiry()` and the deterministic-name format (6 cases) | **PASSED** 6/6 |
| Static search: no `--delete-originals` / immediate-deletion path in `app/` or `tests/` | **PASSED** |

**FAILED:** none.

## Tests NOT executed, and why

Package downloads are blocked in this workspace (no `vendor/`), and there are no Cloudinary credentials and no network.

- **PHPUnit: NOT RUN.** That covers the full suite and these files:
  - `RegistrationSecurityCorrectionsTest`, 29 tests. Pass 3 adds:
    - recovery: no immediate-deletion option; a failure before commit; a cancelled update; a committed update; post-commit failure becomes `verify_failed`; reconcile finds the actual state (verified copy → `copied`, bad copy → reverted, never-repointed → `failed`); a retry repairs without duplicates; purge blocked until verification;
    - occupied target name: correct copy reused; corrupt unreferenced copy replaced; corrupt referenced copy preserved; removal failure blocks replacement; retry after a failed upload; one tracking row.
  - `RegistrationPrivateDeliveryTest` (11 tests).
  - The Applicant Portal storage regression tests (`tests/Feature/Programme/*Applicant*`) and every other suite.

  None of these has been executed; no PHPUnit result is claimed.
- **Composer and artisan: NOT RUN.** `composer validate`, artisan route/config checks and migrations on a test database all need `vendor/`.
- **Frontend: not required.** No frontend file changed, so Vitest and `npm run build` aren't needed for this pass (they were never run in this workspace).

## Cloudinary checks actually performed
**None.** `registration:verify-storage`, `registration:verify-document-privacy` and `applicant:documents:selftest` remain **unverified** and must pass on staging before the privacy issue is considered resolved.

## Migration status
**Not run** anywhere. No document has been copied, repointed, reconciled or purged, and no original file has been deleted. Follow `SECURITY_FIX_PRIVATE_DOCUMENTS.md` §5 on staging only.

## Remaining risks and limitations
- None of the code paths above has executed under PHPUnit or against real Cloudinary. Run the full suite and the three Cloudinary commands on staging.
- `needs_review` rows need a person to look at them. The command never guesses, and their originals are never purged.
- A CDN may briefly keep serving a deleted legacy public object. Those rows stay `purge_failed` until a re-run confirms the URL is gone.
- After a successful purge the private copy is the only copy. Keep the pre-migration backup until the report has been reviewed.
- If the installed SDK does not apply `expires_at`, all private downloads are refused (fail-closed, Applicant Portal included). The staging commands reveal this immediately.
- No malware scanning exists.
