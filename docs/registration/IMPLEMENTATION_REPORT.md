# Central Registration Form Management System — implementation report (revision 3: audited and corrected)
See BUGS_FOUND_AND_FIXED.md for the 14 defects found in revision 2 and corrected here.

## 1. Baseline and scope
Built on `newSmartglobal-bd-main__8_` (backend) and `smartfrontzip-main__5_` (frontend) only; Stage 2's older copies of messaging/deposit/Telegram code were NOT used. Nothing touches the programme dashboards, the Applicant Portal, investor registration/OTP/KYC, investor dashboards, financial operations, deposits, withdrawals, referrals, messaging or Telegram. Stage 2's investor login/register redirects, `InvestorLayout` and `InvestorApplications` were left out. Do not apply the Stage 2 changed-files ZIPs.

## 2. Management's final instruction — what was implemented
| Instruction | Implementation | Verified how |
|---|---|---|
| Registration Team configures everything | Already supported by the form engine: create/edit forms, add/remove/reorder/rename questions, required/optional, field types + validation, conditional questions, required/optional document fields with allowed file types and size limit (capped by the approved technical limit), instructions, flyer/banner attach/replace, dates, **times, timezone** (new), eligibility, review criteria, department, enable/disable (Lead/Management), preview, save draft, submit for approval. Nothing is hardcoded: programme forms have no questions, rules or documents in code. | Code reading; written test `test_registration_team_configures_a_form_end_to_end…` (not executed) |
| Timezone | New `timezone` per form (default **Africa/Lagos**). The editor's date/time inputs are wall-clock time in the selected timezone; the server converts to the exact instant (stored UTC). Offset-bearing values are treated as absolute. Public pages show the window in the form's timezone ("1 December 2026 to the end of 15 December 2026 (Lagos time)"). | 5 frontend logic tests **executed** (Node stand-in); backend conversion + exact open/close boundary tests written, not executed |
| Permissions | Registration Team: create/configure, dates/times/timezone, submit for approval, manage applications. Management (existing `admin`): publish, approve/reject/return, unpublish, restore, archive, enable/disable, audit. **Publishing is admin-only and no longer configurable** (the `FORMS_PUBLISH_APPROVER` option was removed). No new role. | Written tests |
| Six forms + defaults | `registration:seed-forms`: six drafts; programme forms get Management's default window 1 Dec 2026 00:00 → 16 Dec 2026 00:00, Africa/Lagos (15 Dec inclusive); recruitment form keeps the 13 draft questions; Family Benefits starts public; no questions, eligibility, consent or fees invented; **nothing is published**. | Written test; not executed |
| Sensitive defaults | Kids/Healthcare forms have no questions (nothing collected until the team configures approved questions and Management approves). Audience of a **live** form can be changed by Management only; the team changes it by unpublishing → editing → submitting for approval. | Written tests |
| Cloudinary storage | See CLOUDINARY_STORAGE.md: default disks are Cloudinary; production refuses uploads unless Cloudinary + credentials + encryption are in place; encrypt → write → read back → SHA-256 verify before a file counts as stored; 503 with clear message on failure, rollback, redacted logging, no local fallback; retrieval failure = 503 not a fallback; flyers/banners verified the same way; size limit lowered so encrypted objects fit Cloudinary's limit; deploy gate + dashboard banner. | Written tests; **not run against Cloudinary** |
| Archiving | New `archived` status: Lead or Management archive (reason required, Management notified, audited); Management only restores (comes back **unpublished**, never live). Archived forms are offline, take no applications, cannot be edited/toggled/published; hidden from the default list (checkbox "Show archived"). Nothing is deleted: submissions, versions, documents, audit remain; applicants can still track; staff can still work applications and read documents. | Written tests; not executed |

## 3. Interpretations to confirm (not spelled out in the instruction)
1. **Opening time**: only the closing instant was specified; the opening default is the start of 1 December in Africa/Lagos.
2. **Enable/disable**: given to Registration Lead and Management (not ordinary Registration members). One config line (`toggle_enabled` in `config/forms.php`) changes this.
3. **Archive**: Lead + Management may archive; **restore is Management only**.
4. A **live** form's audience can only be changed by Management.
5. "Safely hold the upload": implemented as reject-and-retry (503, nothing saved, answers kept on screen). There is no server-side queue of held uploads.

## 4. Testing — exactly what ran
**Environment:** no PHP, no Composer, no network, no `node_modules`, and no Cloudinary credentials. `composer install`, `npm install` and any outbound request were impossible.

| Check | Result |
|---|---|
| `php -l` on every PHP file | **NOT RUN** (no PHP) |
| `php artisan migrate --pretend` / migrations on a test database | **NOT RUN** |
| `php artisan test` (Stage 2 form tests, `FormStorageAndSeedTest`, `FormDefaultsArchiveStorageTest`, regression suite) | **NOT RUN** — tests are written, never executed |
| Permission, archive/restore, application tracking, correction-request tests | **NOT RUN** (written) |
| Cloudinary upload / read-back / retrieval / exposure check against SSI's real account | **NOT RUN** (no credentials, no network) |
| Vitest | **NOT RUN** (not installed, no network) |
| `npm run build` | **NOT RUN** |
| Responsive layout (mobile/tablet/desktop) and Registration Team / Management workflows in a browser | **NOT RUN** |
| Frontend logic tests (`formEngine.test.js`, 18 tests) in Node 22 through a small stand-in for `describe/it/expect` | **PASSED 18/18** — a stand-in, **not** Vitest |
| `node --check` on `api.js` and `formEngine.js` | **PASSED** (JavaScript syntax only; JSX files cannot be checked this way) |
| Static analysis (scripts): namespaces/imports, route→controller methods, service method calls, config keys, abilities, undefined variables, model properties vs migrations, duplicate classes/commands, frontend API calls vs routes (46/46) | **PASSED after fixes** — these are structural scans, **not** PHP syntax validation |
| Bracket balance on 443 PHP files | **PASSED** (not `php -l`) |
| Flyer files byte-compared to Management's recorded SHA-256 prefixes | **PASSED** (5/5) |
| **FAILED** runtime tests | none were executed, so none failed; the 14 defects were found by reading/static analysis |

## 5. Remaining production blockers
1. **The backend has never been executed.** Run `php -l`, `php artisan migrate --pretend`, migrate a throw-away database and `php artisan test`; expect to fix some failures in code that has only ever been read.
2. **Cloudinary is unproven.** Run `php artisan registration:verify-storage` against SSI's real account on staging; it must exit 0. The Laravel Cloudinary adapter's handling of encrypted `.bin` objects, and whether your account's media-access settings allow read-back, are unknown until then. Confirm the plan's raw-file limit and set `CLOUDINARY_MAX_OBJECT_BYTES`.
3. Run `npm install && npm test && npm run build` and check the pages at mobile/tablet/desktop widths.
4. `APP_KEY` must be kept safe and unchanged.
5. Management decisions listed in MANAGEMENT_DECISIONS.md still hold up individual forms (not the system).
6. Pre-existing and untouched: base `routes/web.php` `/login` and `/register` point at controller methods that do not exist (investor registration; out of scope).
7. `InvestorFormController` (a new, self-contained API under the investor prefix) exists for the form's "investor dashboard visibility" setting; no investor-dashboard UI is wired and no existing investor file was modified.
