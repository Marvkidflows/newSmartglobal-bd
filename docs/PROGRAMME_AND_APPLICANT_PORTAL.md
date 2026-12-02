# SSI Programme Dashboards + Applicant Portal — implementation report (revision 3)

Baseline: revision 2 (`ssi-programmes-applicant-portal-revision2-changed-files.zip` on top of revision 1). Nothing was rebuilt from an older ZIP. The five programme dashboards, their flyers and content, and the separate Applicant Portal were preserved.
Responsibility boundary: this project owns the **five programme dashboards, the Applicant Portal and the interfaces to them**. It does **not** own, and no longer contains, Registration Team applicant management, public forms or form administration — those belong to the Central Registration project.

## 0. Test status in one place (read this first)
**Not one backend test, migration or Cloudinary check has been run.** This authoring environment has no PHP, no Composer, no npm network and no Cloudinary account. Everything listed under "NOT RUN" in §7 is exactly that: not run. Nothing here is a pass for PHP, PHPUnit, migrations, Vitest, the production build or Cloudinary. **Cloudinary has not been verified to work.**

## 1. Corrections made
| # | Requirement | What was done |
|---|---|---|
| 1 | Self-test must fail closed | `applicant:documents:selftest` is now a thin command over `ApplicantDocumentSelfTest`. It returns exit code 0 **only if all 9 checks pass**: driver is `cloudinary`; credentials configured; installed SDK provides the required methods; upload of a file of the **largest accepted size**; asset exists; **authorised** read-back with identical SHA-256; **unsigned public access refused on every delivery form** (`upload`, `private`, `authenticated`; any status < 400 — including redirects — is a **SECURITY FAILURE**; an undeterminable result is a failure); delete removes the asset; asset unreachable after delete. A failed step marks every dependent step failed (nothing is "skipped = fine"); an empty report is never a pass; a cleanup that cannot be confirmed fails and writes the throw-away asset id to the log. Output/logs contain check names and generic details only — never credentials, signatures, URLs or document bytes (SDK exception messages are not propagated). |
| 2 | Cloudinary required, no silent fallback | Default driver is `cloudinary`; revision 2's auto-selection is removed. Missing/invalid credentials → upload fails with HTTP 503, `retryable: true`, message "Nothing was saved…", **no row, no local file, request stays open**. Cloudinary outage → same. `private` local driver works only when explicitly selected and is **refused in production**; `legacy_local` and unknown drivers can never receive new files. A document row is created only after **store → read back → SHA-256 match**, inside a transaction together with the replacement flag. Replacement keeps the previous record and object; a failed replacement leaves the old document current. Failed uploads remove only the object just written; if removal cannot be confirmed (delete threw, or the object remains) a `critical` log entry `applicant_document_cleanup_unconfirmed` (driver, key, application id, reason) is written for reconciliation. Storage failure logs contain operation + driver + exception class only. Applies to initial CVs/supporting documents (integration), applicant uploads, responses to document requests and replacements. The portal shows the server's message plus "your request is still open; choose the file again to retry". |
| 2b | Verify SDK methods | **Not possible here** (no `vendor/`, no network). `composer.lock` pins `cloudinary/cloudinary_php` 3.1.3 (via `cloudinary-labs/cloudinary-laravel` 3.0.2). `SdkCloudinaryRawClient::capabilityProblems()` checks at runtime that `UploadApi::upload/privateDownloadUrl/destroy` and `AdminApi::asset` exist; every operation refuses to run otherwise, and the self-test fails. `php scripts/inspect-cloudinary-sdk.php` prints the installed version and exact signatures. **`privateDownloadUrl`'s existence and behaviour for raw private assets remain UNVERIFIED.** |
| 3 | Audit retention | `applicant_audit_logs.application_id` is no longer a foreign key (no cascade of any kind); `application_reference` snapshot added; actor id/role/name snapshot kept. Revision 2's migration was corrected in place **and** a new idempotent, non-destructive migration `2026_12_03_100001` serves databases that already ran revision 2 (adds the snapshot, back-fills it, drops only the cascading FK by column; deletes/moves nothing; `down()` is intentionally empty). Model refuses update/delete **and** a custom builder refuses bulk `update/delete/truncate/increment`. Deleting an application writes an `application.deleted` audit event; deleting the account (DB-level cascade) leaves audit rows. Audit remains: status, officer, placement, requests, messages (subject + length, **never the body**), document review, **document downloads**, initial uploads, applicant actions. `ApplicantService::auditTrail($applicationId)` reads by id and works after the application is gone. |
| 4 | Overlap with Registration Claude | **Removed** the Applicants list/detail screens, their nav item and routes, `applicantAdminApi.js`, `ApplicantStaffController`, every `/api/applicant-admin/*` route, the `applicant.*` gates, and `POST /api/programmes/staff/enrolments/{id}/status` plus the status buttons (programme application approval/rejection belongs to the Central Registration workflow, which calls `ProgrammeService::transition`). The programme admin "Applications" tab is now **read-only**. Kept (dashboard responsibilities): tasks, announcements, resources, benefit information and rules, programme dates, support requests, programme audit. A test fails if a competing surface reappears. |
| 5/6 | Preserve dashboards and SSI systems | No dashboard, flyer or participant-auth file changed. No investor, OTP, KYC, wallet, ledger, deposit/withdrawal, Financial Team, referral, messaging or Telegram code changed. Tests assert approval creates no user/wallet/ledger/investment account/benefit and that benefits stay inactive. |
| 7 | Security review | Retrieval is authorised before any bytes are read (applicant token → own application → own document). Cross-account access is a **404** (deliberate: no enumeration); staff/investor/participant tokens and missing tokens are **403/401**. `path`, `storage_driver`, `sha256` are `$hidden`. Integrity re-checked on every download; responses are `attachment`-style streams with `nosniff` and `no-store`. **Malware scanning is NOT implemented and SHA-256 is integrity, not scanning. No supported scanner is available in this project, so files are validated for type/size/structure only and must be treated as untrusted. Do not describe them as malware-free.** |

## 2. Required Cloudinary configuration (names only; never commit values)
```
APPLICANT_DOCUMENTS_DRIVER=cloudinary          # default; "private" = explicit local/staging/testing only, refused in production
CLOUDINARY_URL=cloudinary://<key>:<secret>@<cloud>     # or CLOUDINARY_KEY / CLOUDINARY_SECRET / CLOUDINARY_CLOUD_NAME (already used by SSI)
APPLICANT_DOCUMENTS_CLOUDINARY_FOLDER=ssi/applicant-documents      # optional
APPLICANT_DOCUMENT_MAX_KB=5120                 # optional (default 5120)
APPLICANT_DOCUMENTS_SELFTEST_MAX_KB=0          # optional; 0 = self-test uses the largest accepted size
APPLICANT_DOCUMENTS_DISK=applicant_documents   # only for the explicit "private" driver
```
Use a **staging** Cloudinary account/folder for the self-test.

## 3. Self-test instructions and ACTUAL RESULT
```
php scripts/inspect-cloudinary-sdk.php     # shows installed SDK version + method signatures (exit 1 if a required method is missing)
php artisan applicant:documents:selftest   # exit 0 only if ALL 9 checks pass
```
**Actual result: NOT RUN.** No Cloudinary credentials, network access or PHP were available. Applicant document uploads must stay disabled in production until this command exits 0 in staging **and** you have confirmed Cloudinary's raw-file size limit for your plan covers `APPLICANT_DOCUMENT_MAX_KB` (the self-test uploads a file of exactly that size). Actual Cloudinary asset limits for SSI's document sizes: **NOT CONFIRMED.**

## 4. Migration instructions and safe rollback
Use a throw-away database first (never production). Back up the production database before applying.
```
php -l <every new/changed .php file>          # e.g. find app config database routes tests scripts -name '*.php' -newer <baseline> -exec php -l {} \;
php artisan migrate --pretend                 # expected pending (fresh DB): 2026_12_01_100001, 2026_12_01_100002, 2026_12_02_100001, 2026_12_03_100001
php artisan migrate                           # on a DB that already ran revision 2: ONLY 2026_12_03_100001 is pending
php artisan db:seed --class=ProgrammeCatalogSeeder
php artisan test --filter=Programme           # new suite
php artisan test                              # full regression suite
```
`2026_12_03_100001` never deletes audit rows. **Rollback:** `php artisan migrate:rollback --step=1` is a no-op for audit data (its `down()` is empty on purpose). **Do not roll back `2026_12_02_100001` on any database that holds real audit rows** — its `down()` drops `applicant_audit_logs`; export the table first (`CREATE TABLE applicant_audit_logs_backup AS SELECT * FROM applicant_audit_logs;`). Rolling back `2026_12_01_*` drops all programme/applicant tables and is for throw-away databases only.
Moving revision-1 documents: `php artisan applicant:documents:migrate-storage --dry-run`, then without `--dry-run` (requires Cloudinary configured; each document is read → written → read back → hash-compared → then re-pointed; source files are never deleted by SSI code).
Optional extra protection for the audit table (not applied automatically; needs trigger privileges): database-level BEFORE UPDATE/DELETE triggers that raise an error, or revoke UPDATE/DELETE on `applicant_audit_logs` from the application's database user.

## 5. Files
See `CHANGED_FILES_REVISION3.md` (added / changed / removed, backend and frontend). Existing files modified this revision: `config/filesystems.php` was already modified in revision 2 and is unchanged now; revision-3 edits to existing shared files are `routes/programmes.php`, `app/Providers/ProgrammeServiceProvider.php` (this project's own files), frontend `src/App.jsx` and `src/layouts/RegistrationLayout.jsx` (revision-2 additions removed again, back to revision-1 state).

## 6. Integration
`INTEGRATION_FOR_REGISTRATION_TEAM.md` — only the interfaces the Central Registration project needs. This project exposes **no** staff HTTP endpoints for applicants.

## 7. Tests: passed / failed / not run
**Executed here (real runs):**
| Check | Result | Limits |
|---|---|---|
| esbuild parse of every new/changed JS/JSX/test file | passed | syntax only |
| Server render of the five real dashboards (`scripts/programme-smoke`) | **84 / 84 passed** | own flyer per programme, distinct tab sets, no invented eligibility, dates from data, pending view has no tabs, applicant timeline honesty |
| Real Chromium, Playwright (`scripts/browser-check`): five dashboards, Applicant Portal, Programme admin at 1280 / 820 / 390 px | **78 / 78 passed** | no page errors, no failed requests, no horizontal scroll, own flyer loaded, every tab renders; network is **stubbed fixtures** |
| Structural bracket/string scan of 75 PHP files | 0 problems | **not `php -l`**; cannot find undefined symbols or type errors |
| Static route → controller and controller → service method cross-check | 0 missing | static only |
**NOT RUN (blocked by the environment; not passed):**
`php -l` · `php artisan migrate --pretend` · migrations on a test database · PHPUnit — the 110 test methods written in `tests/Feature/Programme/` (ApplicantAuditRetentionMigration 3, ApplicantAudit 11, ApplicantDocumentSelfTest 14, ApplicantDocuments 24, ApplicantPortal 17, NoCompetingRegistrationSurface 4, ProgrammeDashboardAccess 14, ProgrammeStaffPermissions 10, ProgrammeTasksAndContent 13) · the existing backend regression suite (investor, OTP, KYC, financial, referral, deposits/withdrawals, Registration Team, messaging) · Vitest (new and existing; `src/programmes/*.test.js(x)` written) · `npm run build` · existing frontend regression tests (`App.codeSplitting.test.js`, `RegistrationLayout.test.jsx`, `App.registrationAccess.test.jsx` were reviewed by reading only; the nav item added in revision 2 was removed again, restoring the revision-1 layout) · **Cloudinary real-account self-test** · SDK method verification against 3.1.3 · real Cloudinary private-delivery and asset-limit behaviour.
Cloudinary tests that exist run only against an in-memory fake and verify **our** logic (fail-closed, no fallback, verify-before-record, cleanup logging, secret-free logs, self-test pass/fail), not the service.

## 8. Outstanding limitations
1. Everything in "NOT RUN" above. Expect to fix defects when PHPUnit first runs — I cannot know how many.
2. Cloudinary private delivery is unverified; SDK 3.1.3 method names are unconfirmed.
3. No malware scanning (see §1 row 7).
4. Audit immutability is enforced in the application layer (model + builder + no routes) and by the absent FK; database-level triggers/grants are recommended but not applied.
5. Applicant password set/reset, and any staff UI for applicants, are the Central Registration project's to provide.
6. Programme participants have support requests, not free-form chat; no quiz engine; `progress_rule` has no editor.
7. Management decisions from revision 1 remain open (child data/consent, health data, Family flyer "investors" wording).
8. Not deployed; no production configuration or live repository was changed.
