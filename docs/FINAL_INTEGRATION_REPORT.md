# SSI final integration — merge into main + outstanding requirements

Date: 2 December 2026 · Scope: backend `newSmartglobal-bd-main` + frontend `smartfrontzip-main`, merged with the integrated Dashboard rev 3 + Central Registration rev 3 packages, then the outstanding items of the "Final integration completion" instruction.

## 1. Merge into your main repositories (conflict analysis)

| | Backend | Frontend |
|---|---|---|
| Files in your main | 1,307 | 298 |
| Files only in your main (would be lost) | **0** | **0** |
| Files added by the integrated package | 132 | 59 |
| Files in both but different | 7 | 4 |
| Of those, lines in main removed by integration | **0** | 1 (an icon import line that was *extended*) |

Your main repos are an exact subset of the integrated packages. Every differing file only **adds** lines (route `require`s, middleware aliases, provider, config keys, `.env.example`, nav items, API services). There were no real conflicts, so the merged result is your main repo plus the integration additions. Nothing was re-applied blindly from the overlay ZIPs. Original copies of both main repos were kept untouched.

## 2. What this pass implemented

### A. Management-controlled approval and portal linking (§3)
- **Final approval is now Management only.** `approved` requires the hard-coded `approve_applications` ability (admin), in the same way `publish` already worked. Leads keep reject/close/reopen. Officers record a **recommendation** (approve / reject / further review, with a reason for non-approve). Management is notified in-app.
- **Approve & enrol** (`POST /api/registration/form-applications/{id}/enrol`, admin only):
  - Programme applications only, and only into the programme the form belongs to. Another programme is refused.
  - Uses the existing `ProgrammeService::createEnrolment()` and `transition()`, so the enrolment ends up `approved` and the dashboard opens.
  - Links the application through `registration_portal_links` with `UNIQUE(submission, target)`. A repeat returns the existing link and creates no second enrolment, participant or invitation.
  - Audits to the programme audit log, the application history and the link row (actor, time, outcome).
  - E-mails the applicant and alerts the team.
  - On failure, the enrolment work rolls back, the link is marked `failed:<code>`, and Management gets a clear message to retry.
- **Approve & grant Applicant Portal access** (`POST …/{id}/applicant-portal`, admin only):
  - Recruitment applications only. Uses the existing `ApplicantService::createApplication()`, with `external_application_ref` set to the Registration reference.
  - Creates **no `users` row, investor account, wallet, KYC or financial record**.
  - Duplicates are prevented the same way as enrolment.
- **Portal sign-in:** a one-time, expiring (168 h, `PORTAL_INVITATION_TTL_HOURS`), SHA-256-hashed set-password invitation.
  - The link uses the URL fragment, so the token is never logged.
  - A new invitation is not issued while one is still pending.
  - New endpoints: `POST /api/programme-portal/activate` and `POST /api/applicant-portal/activate`. New pages: `/programmes/activate` and `/applicant/activate`.
- Registration documents are **not copied** into the Applicant Portal. They stay encrypted in the Registration system, and the portal application carries the Registration reference.

### B. Investor account statuses (§4)
- The status policy is defined once in `config/account_status.php` and read through `App\Support\AccountStatusPolicy`. It is used by `check.account`, the Management endpoints, the Financial Team view, `/api/user` and notifications.

  | Status | Write actions refused (reads always allowed) |
  |---|---|
  | active | none |
  | suspended | deposits, withdrawals, investments, profile/KYC, PIN (unchanged) |
  | frozen | deposits, withdrawals, investments, PIN (unchanged) |
  | **restricted (new)** | withdrawals, new investments, PIN. Deposits, profile/KYC and support messages stay open so the issue can be resolved. |
  | deactivated | sign-in blocked (unchanged account closure) |
  | inactive (legacy) | kept valid for existing rows, can no longer be assigned, enforced like suspended (fail-safe) |

- New endpoints: `POST /admin/users/{id}/restrict` and `/unrestrict` (reason required, Management only), plus `GET /admin/users/{id}/status-history`.
- `PUT /admin/users/{id}` validation now uses the policy, so `restricted` is accepted and `inactive` is rejected.
- **Every status change** is written to the new append-only `account_status_changes` table with actor, previous status, new status, reason, source, IP and time. This covers suspend, activate, freeze/unfreeze (including the approval-aware balance path), restrict, deactivate, update and Registration staff status.
- **Financial Team:** the investor detail page shows a read-only restrictions panel and the last change. Financial users get 403 on status changes. The email centres gained a "Restricted" filter.
- **Investor:** a banner on every dashboard page explains the status, lists what is unavailable and links to in-dashboard support messaging (not Telegram). New notification subjects were added for restricted/unrestricted.

### C. Registration Team (§5)
- **Corrections:** `PATCH …/{id}/answers` takes a reason and re-validates with the same rules as the public form. The first correction stores `original_answers`, which are kept permanently. Each field gets an append-only revision row. Mapped name/e-mail/phone columns are updated. No corrections are allowed after a decision.
- **Staff management (Management only)** at `/admin/registration-team` (API and page):
  - Create & invite (through the existing password-reset link), change role (member ↔ lead), activate / suspend / deactivate (reason required, tokens revoked).
  - Workload (open applications), per-officer assigned applications and actions, bulk reassignment.
  - Audit history in `staff_management_logs`.
  - Only `registration_member` / `registration_lead` accounts can be touched, so no financial or wallet privilege can be granted. No new role was created.
- **Referrals:** a new read-only `GET /api/registration/referral-activity` and page for the Registration Team (and admin) showing who referred whom and registration/KYC progress, with **no amounts**. Financial Team / Management access through `financial.view-referrals` is unchanged. No referral calculation, balance or ledger code was touched.

### D. Broken registration fallback routes (§6)
`routes/web.php` called `RegisterController::showStage1-4`, which did not exist (direct visits returned 500). The Blade stage views post to routes that were never registered, so they are obsolete. These GETs, and `GET /login`, now go through the existing `App\Support\FrontendRedirect` helper (config-only target, staging guard, no open redirect). A valid `ref` referral code is forwarded. If `FRONTEND_URL` is not explicitly set outside production, `/register*` returns 404 and `/login` serves the old Blade page. Route names used by Blade links still resolve. The React `/register`, OTP, KYC and account creation are unchanged. This also makes the existing `FormsRegressionTest::test_the_legacy_redirects…` assertions true.

## 3. Defects found and corrected

1. `RegisterController::showStage1-4` were missing, so `/register*` returned 500. Fixed (§2D).
2. `GET /login` rendered Blade although an existing test expected a redirect. Fixed (§2D).
3. `restricted` investor status was missing from the database, validation, middleware, UI and notifications. Fixed (§2B).
4. The `inactive`/`deactivated` mismatch was reconciled: `inactive` is kept as legacy, can't be assigned and fails safe.
5. Investor status changes had **no audit trail** at all. Fixed with `account_status_changes`.
6. A Registration **Lead could give final approval**, contrary to the Management-authority rule. Fixed. Four existing tests were updated to have Management approve, and one now asserts that a lead gets 403.
7. Approval never reached programme enrolment or the Applicant Portal. Fixed (§2A).
8. Programme participants and portal accounts were created with random passwords and had no way to sign in. Fixed with invitations.
9. The Registration Team had no website staff management ("awaiting a Management decision"). Fixed, scoped to registration roles only.
10. Staff corrections had no path and no preserved original. Fixed.

## 4. Migrations and deployment

New migrations, all forward-only and additive. Each create is guarded by `hasTable`/`hasColumn`, and every `down()` is a no-op so audit data is never dropped:

1. `2026_12_04_100001_add_restricted_status_and_account_status_changes`: **widens** `users.status` to `active, suspended, inactive, frozen, deactivated, restricted` (no row changes) and creates `account_status_changes`.
2. `2026_12_04_100002_registration_approval_links_and_applicant_edits`: adds recommendation columns and `original_answers` to `registration_form_submissions`, and creates `registration_form_submission_revisions`, `registration_portal_links` and `portal_invitations`.
3. `2026_12_04_100003_create_staff_management_logs`

They run after the integration's `2026_11_26_*` → `2026_12_03_*` migrations. Foreign keys point only at `users` and the Registration tables. No investor, wallet, ledger, KYC or financial table is altered.

**Staging steps:**

```bash
# 1. Back up the database and both repos. Keep the production APP_KEY and .env unchanged.
composer install --no-dev -o            # (with dev deps on staging to run tests)
php artisan migrate --pretend           # review SQL, then:
php artisan migrate
php artisan config:clear && php artisan route:list --path=registration && php artisan route:list --path=admin/registration-team
php artisan test                        # full suite, incl. tests/Feature/Integration/*
php artisan registration:verify-storage --check-rows
php artisan applicant:documents:selftest
npm ci && npm test && npm run build     # frontend
```

Add `PORTAL_INVITATION_TTL_HOURS=168` to `.env` (optional, it is the default). Do **not** run `migrate:rollback` in production.

## 5. Cloudinary

> **Superseded by `docs/SECURITY_FIX_PRIVATE_DOCUMENTS.md` (2 Dec 2026):** Registration documents now use Cloudinary private delivery (`FORM_APPLICATION_DISK=cloudinary_private`), and production refuses the public disk for documents. The table below describes the state before that fix.

Storage code was **not changed**. Both systems keep their separate services, folders and tables.

| Requirement | Registration (`registration:verify-storage`) | Applicant Portal (`applicant:documents:selftest`) |
|---|---|---|
| Upload / asset exists / read-back / SHA-256 | checked | checked |
| Authorised retrieval returns original bytes | checked | checked |
| Unsigned public access denied | **partial:** fails only if *readable plaintext* is reachable. Objects are AES-encrypted, but ciphertext may still be publicly fetchable depending on the disk adapter's delivery type. | checked (private raw type, signed downloads) |
| Delete removes asset | checked | checked, plus "unreachable after delete" |
| Unauthorised user denied | enforced by `authorizeAccess` (covered by existing feature tests) | enforced by portal middleware (existing tests) |

**Not verified against real Cloudinary in this pass:** this workspace has no credentials and no network. Run the two commands above on staging.

**Malware scanning:** none exists in the codebase. SHA-256 is an integrity check, not antivirus. No file is described anywhere as malware-scanned.

## 6. Test results

**PASSED (actually executed here)**
- `php -l` on all 1,298 backend PHP files: 0 errors (PHP 8.3.6).
- Static route check: all 669 route actions resolve to an existing controller method. The same check on your original main reports the four missing `showStage` methods.
- Every `App\…::class` / `use App\…` reference resolves. The only exception is the intentional "class must NOT exist" assertion for `ApplicantStaffController`.
- Frontend: esbuild 0.28 bundle of `src/main.jsx` including all lazy pages. 245 modules, 0 errors, all local named imports resolve.
- Every `react-icons/fi` name used exists in react-icons 5.7.
- `accountStatus.test.js` 4/4 and `formEngine.test.js` 18/18, run under a small Node stand-in for Vitest (**not real Vitest**).
- Merge safety: 0 main files lost. The only main lines removed are the deliberate rewrites listed in §2.

**FAILED:** none.

**NOT RUN (blocker: package downloads are blocked in this workspace, so there is no `vendor/` and no `node_modules/`)**
- `composer validate/install`, `php artisan` route/config checks, migrations on a fresh database or a copy of the live one, and the full PHPUnit suite. That includes the 4 new files in `tests/Feature/Integration/`, written for this pass: `InvestorRestrictedStatusTest`, `RegistrationApprovalBridgeTest`, `RegistrationTeamManagementTest` and `LegacyRegisterRoutesTest`.
- `npm ci`, real Vitest (including the existing component tests), `vite build`, and mobile/tablet/desktop browser checks.
- End-to-end workflows 1–6 and real Cloudinary. The new feature tests cover workflows 1, 2, 4 and 5 at API level, and part of 6.
- Live investor / deposit / Telegram regression.

## 7. Outstanding blockers and limitations
- Nothing above is staging-verified until PHPUnit, Vitest and the build pass in a real environment.
- Registration documents: fixed in code by the private-delivery change (`docs/SECURITY_FIX_PRIVATE_DOCUMENTS.md`). It is **not verified** until `registration:verify-document-privacy` passes on staging. Previously, public delivery of **ciphertext** was possible (see §5). If Management requires "denied" rather than "unreadable", move the Registration disk to private/authenticated delivery. That is a storage change and was deliberately not made blind.
- The "restricted" scope is an explicit policy decision in `config/account_status.php`. Adjust it there if Management defines it differently. Loan applications are not blocked for restricted accounts (they were never in any status list).
- The Financial Team sees status-change history without the free-text reason, which stays visible to Management only.
- No malware scanning exists.
