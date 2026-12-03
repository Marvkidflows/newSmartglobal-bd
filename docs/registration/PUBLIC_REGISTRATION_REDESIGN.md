# Public registration redesign, flyer forms and go-live — report (December 2026)

Directive: *"Redesign public registration experience, improve homepage visibility and open applications for all SSI flyers."*
Status: **implemented and packaged; NOT deployed; no live registration setting changed.** Opening the forms on the live site needs the
Registration Team's review and Management's approval (section 6).

## 1. Why the public page said "No forms are open"

| Cause | Evidence | Fixed by |
|---|---|---|
| The live database had no form records | The registration tables were created by the 2 Dec 2026 Railway migration; `registration:import-flyers` / `registration:seed-forms` were never run there. | Go-live runbook (section 6) — needs approval. |
| Forms are created as drafts and only Management publishing opens them | `RegistrationSeedForms`: every record is a draft; `PublicFormController@index` lists `status = published` only. | Kept on purpose (Management controls publication). |
| The five programme forms had **no questions** and so could never pass the publish check | Seed: `fields => []`; `FormDefinitionService::readiness` requires questions plus a name and an email field. | Proposed question sets (section 3), still drafts. |
| The page looked unfinished | `/registration-forms`, `/apply/:slug` and `/application-status` were routed outside `PublicLayout` (no header, menu or footer); a plain heading plus a yellow empty-state box. | Routes moved into `PublicLayout`; full redesign. |
| Registration was hard to find on mobile | "REGISTRATION FORM" was the 8th plain nav link; below 900px it existed only inside the hamburger overlay. | Dedicated **Join SSI** button, always visible in the header bar on phones; hero button; homepage community band. |

## 2. Flyers reviewed and the form each one connects to

Sources searched: `database/assets/registration-flyers/` (backend, 5 images + `flyers.json`), `public/programmes/` (frontend, the same 5 images),
`src/assets` (none), and the media library seeded by `registration:import-flyers`. **Five flyers found; all five advertise a programme. No flyer
advertises employment, recruitment, department placement or collaboration.**

| Flyer file | Advertises | Category | Form (slug) | Workflow / team |
|---|---|---|---|---|
| photo_2026-11-22_22-51-42.jpg | SSI Kids Future Project | Programme | `ssi-kids-future-project` | Registration Team review → Management decision → SSI Kids Future programme dashboard enrolment |
| photo_2026-11-22_22-52-04.jpg | SSI Family Benefits Project (Step 2) | Programme | `ssi-family-benefits-project` | same → Family Benefits dashboard |
| photo_2026-11-22_22-51-46_1.jpg | SSI Business Benefits Project (Step 3) | Programme | `ssi-business-benefits-project` | same → Business Benefits dashboard |
| photo_2026-11-22_22-51-57.jpg | SSI Education & Scholarship Project (Step 4) | Programme | `ssi-education-scholarship-project` | same → Education & Scholarship dashboard |
| photo_2026-11-22_22-52-01.jpg | SSI Healthcare Support Project (Step 5) | Programme | `ssi-healthcare-support-project` | same → Healthcare Support dashboard |
| *(no flyer)* | Public Profile / Recruitment (from the original brief) | Recruitment | `ssi-public-profile-recruitment` | Registration Team review → department/opportunity assignment |

All five flyers print the same window, **1 – 15 December 2026**, which is already in effect. The seed stores it as opening 1 Dec 00:00 and closing
16 Dec 00:00 (Africa/Lagos), so 15 December is included.

Items flagged for Management / Registration Team confirmation rather than guessed:
- **Family Benefits**: the flyer says "our investors and their families". Should it be public, investor-dashboard only, or both? (Seeded public, as before.)
- **Healthcare**: the flyer does not say who can apply. *Who can apply* is left empty, which keeps the form blocked until it is filled in. Its description text on the flyer is partly garbled.
- **Kids**: the proposed form deliberately collects no child names or dates of birth (guardian only). Confirm whether more is needed, and how it should be collected.

## 3. Forms: questions, publication status and routes

All six are created by `php artisan registration:seed-forms --actor=<admin email>` as **drafts**. Programme questions are a **proposal** built
only from each flyer (contact details, country, the benefits printed on that flyer, a few programme-context questions, consent). They are not
invented requirements: they go through the existing review → approval workflow, and the Registration Team can change every one of them in the
form editor.

| Form | Questions | Required | Uploads | Status after seeding | Still blocking publication |
|---|---|---|---|---|---|
| Public Profile / Recruitment | 13 (Personal details, Opportunity, Background, Availability, Documents, About you) | name, email | CV (pdf/docx), supporting docs | draft | review criteria, responsible department, eligibility, purpose/audience as applicable |
| Kids Future | 16 | name, email, phone, country, investor?, relationship, number of children, age groups, benefits, consent | none | draft | review criteria, responsible department |
| Family Benefits | 12 | name, email, phone, country, investor?, household size, benefits, consent | none | draft | review criteria, responsible department |
| Business Benefits | 16 | name, email, phone, country, investor?, business stage, description, benefits, consent | none | draft | review criteria, responsible department |
| Education & Scholarship | 14 | name, email, phone, country, investor?, level of study, benefits, consent | none | draft | review criteria, responsible department |
| Healthcare Support | 13 | name, email, phone, country, investor?, who the support is for, benefits, consent | none | draft | review criteria, responsible department, **who can apply** |

Deliberately not asked anywhere: children's names or dates of birth, medical conditions or records, ID numbers, bank details.
The country question is a full list (Nigeria first, "Other" last; 197 options). The option limit was raised from 100 to 250 for this.

Routes (unchanged API, new pages):

| What | Public URL | API |
|---|---|---|
| Registration portal | `/registration-forms` | `GET /api/public/registration-forms` (published + enabled + public only) |
| Application form | `/apply/{slug}` | `GET /api/public/registration-forms/{slug}`, `POST …/{slug}/applications` |
| Tracking | `/application-status` | `POST /api/public/registration-form-applications/status` (+ reply) |
| Staff workspace | `/registration/forms`, `/registration/form-applications` | `/api/registration/forms…`, `/api/registration/form-applications…` |

## 4. What changed

**Frontend**
- `PublicLayout`: header with a gold-outlined **Join SSI** button (always visible on phones, next to the menu button), solid gold *Get Started* kept for investors, Login kept. The links fold into the menu below 1240px. The mobile menu opens with "Join SSI" and "Invest with SSI" cards, then the links, then *Track an application* and *Login*. Escape closes it and the page behind cannot scroll. The footer has a new *Join SSI* column.
- `HomePage`: a *Join SSI* button in the hero next to *Get Started*, and a new **Join the SSI Community** band (Explore Opportunities / Apply Now / Track, plus the five flyers).
- `PublicRegistrationForms`: full redesign — "Join Smart System Investment" hero, a Join-or-Invest explainer, filterable opportunity cards (flyer, status, who can apply, closing date, benefits, Apply Now), How applying works, and a tracking call-out. Flyer programmes the server does not list yet appear as **"Not open yet" with no apply button**. The page never claims a form is open unless the server says so.
- `PublicApplicationForm`: longer forms split into steps by section, with a progress bar, per-step checks, and a jump to the first step that needs attention. Answers (never files) are saved on the device and can be cleared. Mobile-sized inputs and option tiles. The receipt shows the reference and access code with copy buttons and what happens next.
- `PublicApplicationStatus`: restyled; behaviour unchanged.
- `RegistrationFormEditor`: the Eligibility field is labelled *shown publicly as "Who can apply"*.
- New: `src/utils/registrationCatalog.js` (flyer text, presentation only) and `src/pages/public/RegistrationPortal.css`.

**Backend**
- `RegistrationSeedForms`: proposed programme questions, public "who can apply" text taken from the flyers, and an applicant instruction. New option `--fill-empty-drafts` gives the proposal to existing forms that are still drafts with no questions and no applications; it touches nothing else.
- `FormPresenter::publicForm`: adds `who_can_apply` (the eligibility text).
- `App\Support\Countries`; `config/forms.php` `max_options` raised to 250.
- Tests: new `PublicRegistrationGoLiveTest`; `FormStorageAndSeedTest` updated for the new seed rule.

Investor registration, OTP, KYC, dashboards, wallets, deposits and withdrawals, referrals, Financial Team messaging and notifications are untouched. Applying still creates **no** account.

## 5. Registration Team workflow — verification against the directive

| Capability required | Where it exists (already accepted work) |
|---|---|
| View all applications; see the flyer/programme applied through | `GET /api/registration/form-applications` (each row carries form title and programme); workspace list |
| Review applicant information | `GET …/form-applications/{id}` (answers, files, history) |
| Request corrections / more information | `POST …/{id}/request-info` → applicant replies on the tracking page |
| Edit permitted details with an audit trail | `PATCH …/{id}/answers` (`ApplicationCorrectionService`, revision rows with reason) |
| Approve, reject or pend | `POST …/{id}/status`; final approval is Management-only (`recommend` by the Lead) |
| Contact applicants through the platform | request-info messages + email notifications; applicant replies with attachments |
| Assign to a department or opportunity | `POST …/{id}/assign`; programme enrolment via `POST …/{id}/enrol` (Management) |
| Track history and staff activity | submission events timeline; Registration activity page |
| Confirm each form before it goes live | Form editor → *Submit for approval* (Registration Team) → *Publish* (Management only) |

**Not done:** I cannot obtain the Registration Team's confirmation myself. The forms stay drafts until the team reviews them in the
dashboard (section 6).

## 6. Go-live runbook (each step needs the named approval)

1. **Confirm document storage first.** `php artisan registration:verify-storage` must show every line **PASS**. The Cloudinary fix (stored documents now end in `.txt`) has not yet been confirmed on Railway. Only the recruitment form asks for uploads; the five programme forms do not.
2. **Create the drafts** (Management approval; writes draft records only):
   `railway ssh` into the web service, then
   `php artisan registration:import-flyers && php artisan registration:seed-forms --actor=<admin email>`
3. **Registration Team**, in Registration → Forms, for each form: check the proposed questions; fill in *Review criteria* and *Responsible department* (and *Who can apply* for Healthcare); then **Submit for approval**.
4. **Management**, in the same screen: **Publish**. The form appears on `/registration-forms` with an Apply Now button straight away (the window is 1–15 Dec 2026).
5. Smoke test: submit one test application per published form, check that it appears in Registration → Applications and that the tracking page opens with the emailed reference and code.

## 7. Test results

| Test | Result |
|---|---|
| Backend Pest suite (incl. new `PublicRegistrationGoLiveTest`, updated `FormStorageAndSeedTest`) | **NOT RUN here** (PHP dependencies not installed in this workspace). To be run on the developer machine. |
| PHP syntax check of every changed backend file | PASSED |
| Seed command loaded for real (outside Laravel) and its question lists exported | PASSED — 6 forms; 13/16/12/16/14/13 questions; Kids, Family, Business and Education have flyer-based *who can apply*, Healthcare empty |
| Frontend Vitest suite | **NOT RUN here** (vitest / react-router / react-icons not installed; installs blocked). To be run with `npx vitest run`. |
| Frontend production build | **NOT RUN here** (Vite unavailable). To be run with `npm run build`. |
| Syntax check (esbuild) of every changed frontend file | PASSED |
| Rendered pages in Chrome at 360, 375, 390, 430, 768, 1024, 1366 and 1920px — homepage, open mobile menu, portal (forms open / none open), application form, tracking | PASSED — no horizontal scrolling at any width, no script errors |
| Full application walk-through (empty-step errors → 3 steps → submit → receipt) at 360, 390, 768 and 1366px; recruitment CV upload at 360px | PASSED |

How the screenshots were made: the **real page components and CSS** were bundled with esbuild and rendered in Chrome. Small stand-ins replaced
`react-router-dom`, `react-icons` (outline icons drawn to match), the API (returning the exact payload shape and the seeded questions) and the auth
store. Web fonts were not loaded (system fallback fonts). They show the layout and behaviour; they are not captures of the deployed site.


---

# Update — final configuration and go-live preparation (3 December 2026)

Management decisions applied in this round:
- **Family Benefits (correction):** open to the **general public and** to existing SSI investors and their families. No investor login or account is needed. Applications go to the same Registration Team queue. Staff can see when an applicant already has an investor account. Nothing is linked or created automatically, and the form stays separate from investor registration and KYC.
- **Healthcare:** questions prepared but held. It stays unpublished until Management and the Registration Team confirm who qualifies, whether it is limited to investors and families, the required documents, and the responsible department. No medical information is collected.
- **Kids Future:** the applicant is the parent or legal guardian. No children's names, dates of birth or other identity details are collected. Answers to questions that are not on the published form are discarded by the server.
- **Registration Team review is mandatory** for the six seeded forms (five flyer programmes + Public Profile / Recruitment). Management keeps final publishing authority.

## A. Flyer → form mapping (final)

| # | Flyer | Form slug | Shown on | Who can apply (public text) | Questions | Uploads |
|---|---|---|---|---|---|---|
| 1 | SSI Kids Future Project | `ssi-kids-future-project` | public page | Parents and guardians registering their children. | 16 | none |
| 2 | SSI Family Benefits Project | `ssi-family-benefits-project` | public page **and** investor dashboard | Open to members of the public and to existing SSI investors and their families. You do not need an investor account to apply. | 12 (incl. "How are you connected to SSI?" + optional investor-account email) | none |
| 3 | SSI Business Benefits Project | `ssi-business-benefits-project` | public page | Entrepreneurs, small and medium businesses, and aspiring business owners. | 16 | none |
| 4 | SSI Education & Scholarship Project | `ssi-education-scholarship-project` | public page | Students and learners. | 14 | none |
| 5 | SSI Healthcare Support Project | `ssi-healthcare-support-project` | listed as **Not open yet** | *(empty — held)* | 13 | none |
| — | *(no flyer)* Public Profile / Recruitment | `ssi-public-profile-recruitment` | public page, separate card and category | Job seekers, professionals and partners | 13 | CV + supporting documents |

Each programme form is linked to its flyer image (checked by SHA-256 in the tests). Each public card shows the flyer, a **View full flyer**
button, the description, who can apply, the closing date, its status, and **Apply Now** only when the server reports the form as open.

## B. Registration Team review — how it works now

1. The team edits the form: questions, *Who can apply*, upload questions for any required documents, *Review criteria* (including the assignment rule), and *Responsible department*.
2. A Registration Team member (`registration_member` or `registration_lead`) clicks **Registration Team review & submit** and confirms all seven items: required information, eligibility, documents, review criteria, department, assignment rules, and the approval and rejection workflow. They can also add notes for Management.
3. The confirmations, notes, name, role and time are stored in the form's audit history and shown to Management in the editor.
4. **Management publishes.** For these six forms Management cannot publish straight from draft (409) and cannot complete the team's review itself (403). An incomplete checklist is refused (422).

## C. Review and publication status

**Live database: not checked by me.** I have no access to Railway, and nothing was run there. Based on what you reported (tables created on 2 Dec,
forms never seeded), the expected state is **no forms exist**. Confirm with the new **read-only** command:

```
php artisan registration:forms-status
```

It shows the server time (UTC and Lagos), `app.timezone`, and for each form: status, audience, opening and closing time in Lagos time, what applicants see now, Registration Team review recorded or not, and every item blocking publication. It writes nothing.

Expected status after seeding (Management approval needed to seed):

| Form | Status | Registration Team review | Blocking publication |
|---|---|---|---|
| Kids Future | draft | not done | review criteria, responsible department, team checklist, Management publish |
| Family Benefits | draft | not done | review criteria, responsible department, team checklist, Management publish |
| Business Benefits | draft | not done | review criteria, responsible department, team checklist, Management publish |
| Education & Scholarship | draft | not done | review criteria, responsible department, team checklist, Management publish |
| Healthcare Support | draft (**held**) | not done | the four Management/Registration Team confirmations (who qualifies, investor-only or not, documents, department) **plus** all of the above |
| Public Profile / Recruitment | draft | not done | eligibility, review criteria, responsible department, purpose/audience, team checklist, Management publish; and a **PASS** from `registration:verify-storage` (it takes CV uploads) |

No form has been approved or published, and none was marked approved to make it look open.

## D. The December window

- Seeded window: opens **1 Dec 2026 00:00 Africa/Lagos** (30 Nov 23:00 UTC), closes **16 Dec 2026 00:00 Africa/Lagos** (15 Dec 23:00 UTC), so 15 December is included. The form timezone is Africa/Lagos, independent of the server's `app.timezone`.
- Tests confirm the form is open at 15 Dec 23:59 Lagos time, closed at 16 Dec 00:00, and a submission after closing is refused (409). Publishing never moves the dates; nothing extends them.
- A form published during the window accepts applications immediately and until the closing time.

## E. Go-live order (each step needs the stated approval)

1. `php artisan registration:verify-storage` → all **PASS** (required for the recruitment form's CV uploads).
2. Management approves seeding → `php artisan registration:import-flyers && php artisan registration:seed-forms --actor=<admin email>` (creates drafts only).
3. `php artisan registration:forms-status` → confirm six drafts, the dates above, and the blockers.
4. Registration Team: edit each form, then **Registration Team review & submit** (Healthcare stays held).
5. Management: review the recorded checklist → **Approve & publish**.
6. `registration:forms-status` again, then submit one test application per published form and confirm it appears in Registration → Applications and on the tracking page.

## F. Test results for this round

| Test | Result |
|---|---|
| Backend Pest — `PublicRegistrationGoLiveTest`: 9 tests covering proposed questions; fill-empty-drafts; mandatory team review (409/403/422 paths, Management sees the record, only Management publishes); the full public workflow (flyer card → form → submit → reference + access code → staff alerted → staff list → request info → applicant tracks; wrong code refused); Family public + investor (no login, no account created, investor identified by email); Healthcare hold; Kids privacy (extra child fields discarded); window boundaries; status report is read-only | **NOT RUN here** — PHP dependencies (`vendor/`) are not installed in this workspace and packages cannot be installed. Run on the developer machine. |
| PHP syntax check of every changed backend file | PASSED |
| Real seed command loaded and its question lists exported (Family relationship question; Healthcare HOLD text; visibility) | PASSED |
| Frontend Vitest and production build | **NOT RUN here** — Vite, Vitest, react-router-dom and react-icons are not installed in this workspace and cannot be installed. Run `npx vitest run && npm run build`. |
| esbuild syntax check of every changed frontend file | PASSED |
| Chrome render at 360/375/390/430/768/1024/1366/1920 px (home, menu, portal with 5 forms open + Healthcare held, portal with none open, form, tracking) | PASSED — no horizontal scrolling, no script errors |
| Application walk-through (Business) at 360/390/768/1366 px; Family walk-through without login at 390 px (investor-email question appears only for investors and their family members) | PASSED |
| Live database, Railway, Cloudinary, real email and staff notifications | **NOT verified by me** — no access from this workspace. |

---

# Final pre-go-live point (3 December 2026, second update)

1. **Family Benefits investor identification needs no login.**
   - The applicant **declares** their connection ("Member of the public" / "Existing SSI investor" / "Family member of an SSI investor") and may give an investor email.
   - Staff see the declaration, any possible investor accounts (marked as possible matches, not proof), and a status that stays **Unverified** until a staff member acts.
   - Staff then choose **Confirm this account** (only accounts that match the application can be chosen; an optional note says how it was checked) or **Cannot verify** (a reason is required).
   - The outcome, with who and when, is a staff-only event: the applicant never sees it. The investor account, the application's account link and the answers are never changed, and no account is created.
   - Endpoint: `POST /api/registration/form-applications/{id}/investor-verification`.
2. **Healthcare** stays unpublished: *Who can apply* is empty (which blocks submission for approval even with the full checklist), and the form record states the four confirmations still needed.
3. **All five flyers are shown and correctly linked in every state.**
   - With no open forms: five flyer cards (images `/programmes/*.jpg`, each with a *View full flyer* link), plus the separate recruitment card, and **no** Apply Now anywhere.
   - With forms open: each Apply Now goes to `/apply/<that programme's slug>`; Healthcare stays *Not open yet*.
   - Checked in Chrome (output in this round's notes) and covered by the new `src/pages/public/PublicRegistrationForms.test.jsx` (not run here).
4. **Railway commands and the exact expected outputs:** see `docs/registration/GO_LIVE_RUNBOOK.md`. Its quoted seed and status lines are asserted by `test_seeding_prints_the_runbook_output_and_publishes_nothing`.
5. **Test commands:** in the runbook, step 0.

Still unverified: both test suites and the production build (not runnable in this workspace), and everything on Railway (database, timezone, Cloudinary, email, notifications, live pages). The staff investor-verification panel was syntax-checked but not rendered in a browser.


---

# 2027 flyers update (3 December 2026, third update)

New Kids Future and Business Benefits flyers replace the November ones. Each says: investment range $100 – $6,000, "ranked investors", "register via your Investor Dashboard", and registration from 1 to 10 December 2026.

Management decision (3 Dec): these programmes are open to **both the public and ranked investors**. Members of the public **complete KYC too**, and the benefits are shown.

| Item | Implementation |
|---|---|
| Flyers | New images (SHA `c061acc0…` Kids, `657de378…` Business) in `database/assets/registration-flyers` and `public/programmes`. The old two are removed from the manifest. |
| Window | Kids + Business: 1 Dec 00:00 – 11 Dec 00:00 Africa/Lagos (10 Dec inclusive). Others unchanged (to 15 Dec). **Assumption** (not answered): the newer flyers' dates win. |
| Public | Apply on `/registration-forms` with no login. New required question "How much do you plan to invest (US$)?", 100 – 6,000. It is an intention only; nothing is paid on the form. |
| Ranked investors | New **Investor Dashboard → Programmes 2027** page (`/investor/programmes`, apply at `/investor/apply/<slug>`). The server returns 403 `rank_required` for an investor without a rank on these two forms. **Assumption** (not answered): any rank counts. |
| Where to invest | The programme dashboard's new **Invest** tab: range, linked plan, benefits, and the steps *investor account → KYC → invest in the plan* through the existing deposit, wallet and transactions. Management links an existing active plan by ID (`programme_settings.features.investment_plan_id`). **No new money system, and the programme account holds no money.** |
| Kids benefits | 2027 flyer: Educational Support & Learning Resources, School Materials Assistance, Academic Rewards, More Opportunities for a Brighter Future. "Back-to-School Support" is no longer advertised; the row and its history are kept. |
| Family, Education, Healthcare | Unchanged. No updated flyers were supplied. Family stays public + investors with no login and no rank rule. Healthcare stays held. |

Tests added (NOT RUN here):
- **Backend:** `PublicRegistrationGoLiveTest` (public + ranked channel, amount range, 1–10 Dec window, runbook outputs updated to 17 questions); new `ProgrammeInvestmentPathTest` (range shown, money tables untouched, only an active linked plan offered, benefit retirement).
- **Frontend:** `ProgrammeDashboards.test.jsx` (Invest tab + plan link; none for Family); `PublicRegistrationForms.test.jsx` (range + investor link on Kids/Business).

Rendered in Chrome:
- Investor Programmes page (ranked and unranked) and the Invest panel at 360/390/768/1366 px: no horizontal scroll, no script errors.
- Business application walk-through including the amount question at four widths: passed.
- These used stand-in libraries and stand-in icons for some names.

Still needed from Management: updated Family / Education / Healthcare flyers, the minimum rank if not "any", and the two investment plans (terms are Management's decision).


---

# Daily tasks and needs calendar (3 December 2026, fourth update)

Source: Management's combined Kids Future & Business Benefits 2027 flyer ("tasks will be 4 times daily", "plan your needs & share on calendar").
Decision (3 Dec): both programmes stay open to the public **and** ranked investors, using the existing task modules.

| Item | Implementation |
|---|---|
| Daily tasks | Programme settings `features.daily_tasks` {enabled, slots, title, description}. The scheduled `programme:daily-tasks` (00:05 Lagos) creates one programme task per slot per day (default 06:00/12:00/16:00/20:00) and assigns it to every approved enrolment. Idempotent. |
| Needs calendar | New table `programme_needs` (enrolment, title, date, note) — **the only new migration**. Participant add/list/delete; staff read-only list per programme. |
| Settings | Saving one programme feature now merges with the others (previously the whole `features` object was replaced, which would have erased the plan link). |
| Investor tasks module | Untouched (it is the financial task system). |
| **Not built** | The flyer's "Illustrative annual projection 800%" table and any "projected gain" input or calculation. That kind of promised return is a recognised hallmark of investment fraud and a regulatory risk. Management is reviewing the flyer. |

Tests (NOT RUN here):
- **Backend:** `ProgrammeDailyTasksAndNeedsTest` (four slots at the right Lagos times, approved participants only, idempotent, per-programme switch, slot validation, feature merge, needs ownership, staff view, no amount columns).
- **Frontend:** `ProgrammeDashboards.test.jsx` (needs tab, Daily Tasks only when enabled, no projection text).

Rendered in Chrome at 360/390/768/1366 px: the needs calendar and today's tasks, with no horizontal scrolling.
