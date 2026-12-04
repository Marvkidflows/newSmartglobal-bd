# Registration refinement — December 2026 (Management directive "Final refinement and implementation")

Status: implemented in code, **not deployed**. No live database, Cloudinary or registration setting has been changed.

## 1. What was inspected first, and the conflicts found

| Area | What existed | Conflict with the directive | Resolution |
|---|---|---|---|
| Publishing | `FormPermissions::can('publish')` hard-coded to admin only; team review recorded at "Submit for approval"; Management then published | §3: the Registration Team must publish directly | Every Registration Officer **and** Lead publishes (Management correction, 3 Dec: fixed in code, no Lead-only setting) + Management |
| Team review | Mandatory before Management could publish; Management could not publish a seeded draft directly | §3 keeps Management's full override | The team confirms the checklist **in the same step** it publishes. Management may publish without it; the audit trail records `management_override` |
| Kids / Business audience | Seeded as public **and** investor (Management decision of 3 Dec) | §2 says these flyers are for ranked investors; the public can view, but applies via the Investor Dashboard | New seeds are investor-only with "Ranked SSI investors only"; the public portal still shows the card, flyer, benefits and requirements, with **Log in to apply**. It is a per-form setting the team can change |
| Requirements | Text columns only; ranked rule hard-coded in config | §5: per-form configuration, nothing hard-coded | New JSON `configuration` per form (see §4) |
| Internal messaging | Admin↔Financial channel (`staff_messages`), MarvFlow→Admin/Financial (`marvflow_messages`), Admin/Financial→MarvFlow requests (`team_requests`). **Nothing** for the Registration Team | §4 + user request: reuse existing messaging; let the Registration Team reach the MarvFlow Team Dashboard | Reused `staff_messages` with a new `channel = 'registration'`; mounted the existing `DevRequestController` for the Registration Team |
| Daily tasks | Created by a scheduled command at 00:05; runbook told Management to run `programme:daily-tasks` | §6: no commands for Management | Tasks are created automatically on approval, on dashboard open and nightly; participants are notified |
| Public design | Approved redesign | §1: keep it | Untouched, except three small functional additions on cards (see §6) and one layout fix for staff pages on phones |

## 2. Roles and permissions (after this release)

`admin` = Management. Nothing new was added to the investor, financial or MarvFlow roles.

| Ability | Registration Officer | Registration Lead | Management |
|---|---|---|---|
| Create, edit, duplicate forms; questions, sections, required/optional; requirements & criteria; dates while draft | ✓ | ✓ | ✓ |
| Preview | ✓ | ✓ | ✓ |
| **Publish** (with the review checklist where required) | ✓* | ✓* | ✓ (override allowed, audited) |
| **Unpublish**, close/re-open applications (switch off/on), extend or bring forward a live form's dates, change who can apply on a live form | ✓* | ✓* | ✓ |
| Ask Management to look first (optional "pending approval" route) | ✓ | ✓ | — |
| Archive a form (reason; Management notified) | — | ✓ | ✓ |
| Restore an archived form | — | — | ✓ |
| **Suspend / lift suspension** (form goes offline; team cannot republish until lifted) | — | — | ✓ |
| View statistics, manage applications, request information, recommend | ✓ | ✓ | ✓ |
| Final approval of an application (approve & enrol, portal access) | — | — | ✓ (unchanged) |
| Programmes admin: tasks, announcements, programme info, investment-plan link, daily tasks, benefit eligible/approved/declined (4 Dec 2026) | ✓ | ✓ | ✓ |
| Programmes admin: mark a benefit *issued*, activate benefit rules; create plans and set amounts (Admin → Plans) | — | — | ✓ |
| Messages with Management (own + team-wide + addressed to them) | ✓ | ✓ (sees all team conversations) | ✓ (sees all) |
| Contact MarvFlow Team (own requests) | ✓ | ✓ | ✓ |

\* Management correction (3 Dec 2026): every authorised Registration Officer and Lead publishes. This is fixed in `FormPermissions::PUBLISHER_ROLES`; there is deliberately no setting or environment variable that restricts it to Leads (a test proves a Lead-only setting has no effect). The seven-item checklist is still required before a team member publishes any of the six SSI forms. Leads additionally archive forms, assign applications to others and export (team coordination).

Every action is written to `registration_form_events` (who, role, when, reason, details) and Management can read it on the form's history. A team publication also sends every active admin an in-app alert "Form published by the Registration Team".

## 3. Management ↔ Registration Team messaging

* Pages: **Registration → Messages** (team) and **Admin → Registration Team Messages** (Management). Unread badge in both menus (refreshes every 60 s).
* Management writes to the **whole Registration Team** or **one officer**, as a *Message, Instruction, Correction* or *Announcement*. The team always writes to Management (the server ignores any other recipient).
* Conversations with replies, timestamps, sender name + role and recipient on every message, unread counts per user, optional link to a form or an application ("Message Management about this form/application" buttons on both pages), one private attachment per message (PDF, Word, Excel, text, JPG/PNG/WebP; the same validation as MarvFlow requests; stored on the private `team_documents` disk and downloaded only through an authorised endpoint).
* Who sees what: Management and Leads see every team conversation; an Officer sees the ones they started, team-wide ones and ones addressed to them; anyone else gets 404. Financial, MarvFlow and investor accounts get 403. Restricted (non-active) accounts get 403.
* Alerts are in-app notifications with the subject only (never the message text).
* The Admin↔Financial channel is unchanged: it now reads only `channel = 'financial'` (every existing row).
* Verified by tests (`RegistrationStaffMessagingTest`): Registration messages and replies never appear in the Financial channel (Admin's or Financial's view); attachments are downloadable only by people who can see the conversation (another officer 404; Financial, MarvFlow, investor 403; signed out 401) and the storage path is never returned; Financial, MarvFlow and investor accounts cannot list or send; restricted accounts are refused.

## 4. Per-form configuration (Registration → Forms → a form → Requirements & criteria)

Stored in `registration_forms.configuration`; every form is independent.

| Setting | Public? | Effect |
|---|---|---|
| Ranked SSI investors only | badge | Investor Dashboard applications require an **active** rank (see §4a) |
| Minimum rank (Bronze … Elite, or any) | shown on the card | Investors below the chosen rank cannot apply |
| Who is NOT eligible | yes | Card + form page |
| Supporting documents | yes | Card + form page ("Documents you will need") |
| Required applicant information, approval requirements, rejection requirements, correction procedure | staff | Shown to reviewers on the application page ("Review guide for this form") |
| Scoring / assessment criteria (up to 20, 1–100 points) | staff | Review guide with total points |
| Assignment rule: manual / always one officer / share evenly (round robin) | staff | Applied automatically to every new application (recorded as a system event) |
| Notifications: alert the team on new applications; alert the auto-assigned officer | staff | Applicants always get their confirmation email (it carries their access code) |

The existing fields remain: who can apply (eligibility), target audience, purpose, responsible department, review criteria, opening/closing date and timezone, public/investor visibility, flyer/banner, questions and document uploads.

## 4a. Rank rule, verified against SSI's ranking system

`users.investor_rank_id` alone is **not** enough: when a rank is suspended or revoked, `RankStatusService` keeps `investor_rank_id` and only sets
`users.rank_status` to `suspended` / `revoked` (the badge is already hidden in that case). The application check now requires **all** of:
1. `investor_rank_id` points to a real rank (Bronze 1, Silver 2, Gold 3, Platinum 4, Diamond 5, Elite 6);
2. `rank_status = 'active'`;
3. the rank's level is at least the form's **Minimum rank**, if the team set one.
With the default `ranks.require_approval = true`, a calculated rank only raises a pending review; `investor_rank_id` is set when the rank is approved/assigned, so pending eligibility does not qualify. Tested in `InvestorFormAudienceTest::test_rank_rule_requires_an_active_rank_and_respects_a_minimum_rank`.

## 4b. Dates (verified)

* Kids Future and Business Benefits forms: open **1 Dec 2026 00:00** and close **11 Dec 2026 00:00 Africa/Lagos** (all of 10 December included), exactly as the 2027 flyers. Publishing never changes the dates (tested). An officer can extend or shorten a live period only by editing the dates, which is recorded in the audit trail.
* Bug fixed: the *programme dashboard* settings (display only) stored the flyer times as if they were UTC, i.e. one hour late in Lagos. The seeder now stores Lagos times and corrects untouched old values (it never moves a date a person changed).

## 4c. Public visibility and application eligibility are separate settings

| Setting (form editor) | Stored in | Controls |
|---|---|---|
| Show this opportunity on the public website | `configuration.public_listing` (default on) | The public card, flyer, description, benefits and requirements. Nothing about who may apply |
| Members of the public apply on the website | `visibility_public` | Public applications without login. **Ignored (always refused) when "Ranked SSI investors only" is on** — enforced in `RegistrationForm::acceptsPublicApplications()` and the public submit endpoint |
| Investors apply from the Investor Dashboard | `visibility_investor` | Investor applications; a ranked-only form cannot be published without it |
| Ranked SSI investors only / Minimum rank | `configuration.investor_rank_required`, `minimum_rank_level` | Backend check on every investor submission: active rank (+ minimum level if set) |

A visitor on a ranked-only card sees **Log in to apply**; after login the investor lands on the Investor Dashboard application, where the backend checks the rank before accepting. Tested in `FormConfigurationTest::test_ranked_only_forms_stay_publicly_visible_but_never_take_public_applications` (written, not yet run).

## 5. Programme operations (automatic)

* A participant approved from Central Registration (or in Programme admin) gets **today's** daily tasks immediately.
* Opening the participant dashboard tops up today's tasks if the nightly run did not happen.
* The nightly schedule (00:05 Lagos) remains for when a scheduler process is running.
* Everything is idempotent (no duplicate tasks or assignments) and each participant gets one "Today's tasks are ready" notification per day.
* Management only decides business matters (plans, amounts, terms). The runbook no longer asks anyone to run commands for tasks.
* **Pre-configured by the developer**: `ProgrammeCatalogSeeder` sets the four daily tasks (06:00, 12:00, 16:00, 20:00 Lagos) for Kids Future and Business Benefits, with neutral wording ("Daily programme check-in"). Applied only when no daily-task settings exist; a Registration Lead (programme administrator) can change the wording or times in Programmes → Daily tasks & needs, and re-seeding never overwrites that.
* Bug fixed: saving only the wording used to clear the time slots. Slots are now replaced only when new slots are sent.

## 6. Public website — original design preserved (pixel comparison, 3 Dec 2026)

The public pages were screenshotted from the pre-refinement code (commit `34fcf0e`) and from this release with the same data, at 360, 390, 768,
1024, 1366 and 1920 px, and compared pixel by pixel (Chrome headless; stand-in icons; same mock data for both builds):

| Page | Result |
|---|---|
| Homepage (header, Gold Join SSI, hero, community section) | identical at all widths |
| Application tracking page | identical at all widths |
| Family Benefits and Education application forms | identical at all widths |
| Registration portal, open cards | identical size and layout at all widths; the only difference is the Kids / Business button text **"Log in to apply"** (was "Apply Now") — same button style. The note under it keeps its original wording ("Ranked SSI investor? Apply from your Investor Dashboard."); its link now goes through login to the dashboard application |
| Registration portal, not-yet-open cards | identical size and layout at all widths; Kids / Business "Who can apply" wording no longer says "members of the public" (rewritten to the same length so no card changes height) |
| Kids / Business direct application link (`/apply/<slug>`) | same page and hero; where the public form was, the panel now shows the existing notice style: "This programme is for ranked SSI investors. Log in to apply from your Investor Dashboard." (functional requirement: the public cannot apply) |

Removed after the comparison: two extra rows ("Not eligible", "Documents you will need") that the earlier refinement had added to the cards.
"Not eligible" and "Supporting documents" appear only on a form page, in the existing "Who can apply" line style, and only when the Registration
Team fills them in (none of the seeded public forms does). Login honours `?next=/investor/...` (no visual change).

## 7. Database migrations (additive; rollback drops only what they add)

| Migration | Change |
|---|---|
| `2026_12_06_100001_add_configuration_and_suspension_to_registration_forms` | `registration_forms`: `configuration` JSON, `suspended_at`, `suspended_by`, `suspension_reason` (all nullable) |
| `2026_12_06_100002_extend_staff_messages_for_registration_channel` | `staff_messages`: `channel` (default `financial` — existing rows unchanged), `conversation_id`, `recipient_scope`, `recipient_id`, `kind`, `context_type`, `context_id`, `attachment_*`; new table `staff_message_reads` |

No data is migrated, rewritten or deleted.

## 8. Tests and verification

### Written
* Backend, new: `RegistrationStaffMessagingTest` (6), `FormConfigurationTest` (6), `DailyTaskAutomationTest` (4).
* Backend, updated for the final rules: `PublicRegistrationGoLiveTest` (adds `test_the_seeded_form_settings_match_the_report`), `FormManagementTest`
  (every Officer publishes; a Lead-only setting has no effect; audit trail), `FormDefaultsArchiveStorageTest`, `FormPublicAccessTest`,
  `InvestorFormAudienceTest` (adds the active-rank / minimum-rank test), `ProgrammeDailyTasksAndNeedsTest`, `ProgrammeTasksAndContentTest`, `ProgrammeTestCase`.
* Frontend, new: `RegistrationMessages.test.jsx`, `PublicRegistrationForms.investorOnly.test.jsx`, `LoginPage.next.test.jsx`; `PublicRegistrationForms.test.jsx` updated (visitor auth state).

### Executed by the author — and what was NOT
| Check | Status |
|---|---|
| PHP syntax (`php -l`) of every changed PHP file | executed, passed |
| JS/JSX syntax of every changed frontend file | executed, passed |
| New Messages page + investor-only card/form page rendered in Chrome, 360–1366 px (stand-in icons) | executed, no horizontal overflow after the layout fix |
| Backend test suite (SQLite) | **NOT RUN** — no `vendor/` in the authoring workspace; Packagist is blocked (HTTP 403) and there is no other network |
| Frontend Vitest + production build | **NOT RUN** — no `node_modules`; the npm registry cannot be resolved from the workspace |
| Migrations / rollback on MySQL | **NOT RUN** — no MySQL server in the workspace |
| Permission tests with real accounts | written as feature tests (real user rows for Officer, Lead, Management, Financial, MarvFlow, investor) — **NOT RUN** |

### How to execute everything (developer machine)
* Backend (PowerShell, backend folder): `powershell -ExecutionPolicy Bypass -File scripts\verify-refinement.ps1` — full SQLite suite (JUnit XML),
  the refinement tests, the regression areas (investor registration/OTP/KYC, wallet, deposits, settlement, Financial and MarvFlow messaging,
  programme dashboards, Applicant Portal), then on a LOCAL scratch MySQL database: `migrate:fresh`, schema check, rollback of the two new
  migrations, schema check, a legacy Admin↔Financial row, re-migrate, schema + legacy-row check, `migrate:status`, and the MySQL concurrency suite.
  It refuses any non-local host or a database name without "test". Output: `verify-results.zip`.
* Frontend (Git Bash, frontend folder): `bash scripts/verify-refinement.sh` — full Vitest suite, the refinement tests, `npm run build`.
  Output: `verify-results-frontend.zip`.

## 9. Decisions for Management

1. **Who publishes**: decided — every Registration Officer and Lead (3 Dec correction). No Lead-only option exists.
2. **Kids Future / Business Benefits** (decided 3 Dec): shown publicly (card, flyer, description, benefits, requirements); only investors with an active qualifying rank may apply, from the Investor Dashboard. Visibility and eligibility are separate settings (§4c). Forms seeded on Railway before this release need no change: their rank rule comes from the built-in default (`forms.ranked_investor_forms`) until the team saves the setting, so public applications are already refused and the cards stay on the website. The team must not hide the cards.
3. **Minimum rank**: default is any *active* rank. If Management wants e.g. Gold and above for Kids / Business, the team selects it on each form.
4. **Final approval of applications** stays with Management (unchanged). Say if Leads should approve some programmes.
5. **Healthcare**: eligibility, audience, documents and department are still to be confirmed. `registration:seed-forms` places it on a **Management hold** (a suspension recorded in the audit trail): no Officer or Lead can submit, publish or switch it on, even with the checklist, until Management clicks *Lift suspension*. Lifting the hold never publishes the form (it stays a draft, version 0, no publication event), and re-seeding never re-applies the hold after Management lifted it — both asserted in `test_healthcare_stays_held_until_eligibility_is_confirmed` (written, not yet run). On a database seeded before this release, re-running `registration:seed-forms` applies the hold to the existing Healthcare draft (output line `held     ssi-healthcare-support-project …`).
6. **Scheduler process on Railway**: not required any more for daily tasks, but recommended (it also runs other scheduled jobs).
7. The 800% projection flyer: no projection was built. That remains Management's compliance review.
