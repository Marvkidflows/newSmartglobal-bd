# Registration go-live runbook — December 2026 window (controlled)

**Nothing below has been run against Railway by the developer.** Every step marked **Management approval** writes to production and must not be
run without it. Run the steps in order and stop at the first output that does not match.

## 0. Before anything touches Railway: tests on the developer machine

Backend (PowerShell, backend folder):
```powershell
php artisan config:clear
php -d memory_limit=-1 vendor/pestphp/pest/bin/pest --colors=never *> test-results.txt
Select-String -Path test-results.txt -Pattern "Tests:|   FAILED " | Select-Object -Last 40
# just the go-live tests (quick re-run):
php -d memory_limit=-1 vendor/pestphp/pest/bin/pest tests/Feature/Forms/PublicRegistrationGoLiveTest.php
```
Expected: the last line reads `Tests:    … passed` with **0 failed** (the 3 skipped tests were skipped before this work too).

Frontend (Git Bash, frontend folder):
```bash
npx vitest run
npm run build
```
Expected: Vitest ends with `Test Files  … passed` and **0 failed** (it includes `PublicRegistrationForms.test.jsx`); the build ends with `✓ built in …`.

Then push / deploy the code the usual way (web and worker show **Active** on Railway).

**One new database migration** (`2026_12_05_100001_create_programme_needs_table`, the needs calendar). It only adds a table. **Before
deploying**, follow the earlier procedure: back up with `php ssi-db-backup.php`, then `php artisan migrate --pretend` (expected: a single
`create table programme_needs …` plus its foreign key and index), then `php artisan migrate --force` against Railway. **Management approval required.**

## 1. Open a shell on the Railway web service

```powershell
railway login
railway link            # choose the SSI project and the production environment
railway ssh --service web
```
Inside the shell:
```bash
cd /var/www && ls artisan
```
Expected: `artisan`. (If your web service has another name, use it after `--service`.)

## 2. Read-only status check (safe at any time)

```bash
php artisan registration:forms-status
```
Expected **before seeding**:
```
Server time: 2026-12-03 07:30 UTC  |  2026-12-03 08:30 Africa/Lagos  |  app.timezone = UTC
No registration forms exist yet (run registration:import-flyers and registration:seed-forms — needs Management approval).
```
(The times are whatever "now" is. `app.timezone` may be another value; the form windows do not depend on it.)

If instead a table is printed, forms already exist: send the output before going further.

## 3. Storage verification (writes and deletes one throw-away test object on Cloudinary only)

```bash
php artisan registration:verify-storage
```
Expected: nine rows, every one **PASS**, and the last line:
```
All checks passed.
```
The rows are: Applicant documents: configuration · Flyers and banners: configuration · Applicant documents use PRIVATE Cloudinary delivery ·
Installed Cloudinary SDK provides the private-delivery methods · Flyers and banners are stored in Cloudinary · Documents are encrypted before
storage · Largest upload fits the Cloudinary limit when encrypted · **Applicant documents: write, read back, delete** · **Flyers and banners: write, read back, delete**.

If any row says **FAIL** (last line `FAILED: registration uploads are NOT safe to use until this is fixed.`), stop: the recruitment form (CV uploads)
must not be published. The five programme forms ask for no uploads, but report the failure before continuing.

## 4. Draft seeding — **Management approval required** (creates drafts only; publishes nothing)

```bash
php artisan registration:import-flyers
```
Expected: `Imported 5, already present 0.` (On a re-run: `Imported 0, already present 5.`)

```bash
php artisan registration:seed-forms --actor=<email of an existing admin or registration_lead user>
```
Expected:
```
created  ssi-public-profile-recruitment (draft, no flyer, 13 questions)
created  ssi-kids-future-project (draft, flyer attached, 17 questions)
created  ssi-family-benefits-project (draft, flyer attached, 12 questions)
created  ssi-business-benefits-project (draft, flyer attached, 17 questions)
created  ssi-education-scholarship-project (draft, flyer attached, 14 questions)
created  ssi-healthcare-support-project (draft, flyer attached, 13 questions)
Done: 6 created. All forms are DRAFTS — none is published or open to applicants.
Next: the Registration Team reviews each form (questions, review criteria, responsible department), submits it for approval, and Management publishes it.
```
A line `flyer for … not found in the library` means step `import-flyers` did not run or failed: stop and report.
(Re-running prints `exists   … (left untouched)` for each form and creates nothing.)

## 5. Confirm (read-only)

```bash
php artisan registration:forms-status
```
Expected: six rows, all `draft`, `Applicants see` = `not listed (not published)`, `Team review` = `not recorded`, `Apps` = 0;
all programme forms open `2026-12-01 00:00 (Africa/Lagos)`; **Kids Future and Business Benefits close `2026-12-11 00:00 (Africa/Lagos)`**
(10 December included, per the 2027 flyers); Family, Education and Healthcare close `2026-12-16 00:00 (Africa/Lagos)` (15 December included);
Kids, Family and Business show audience `public investor`; then a "blocking publication" list for each form, which always includes
`Registration Team review and "Submit for approval" not done yet.` Healthcare additionally lists its missing eligibility.

### 5b. Programme dashboards: dates and benefits from the 2027 flyers — **Management approval required**

```bash
php artisan db:seed --class=Database\\Seeders\\ProgrammeCatalogSeeder --force
```
Expected: `INFO  Seeding database.` with no error. It creates any missing programme settings and benefits. On a database that already has them, it
stops advertising Kids "Back-to-School Support" (the row and any decisions are kept) and renames the untouched Kids "And More…" to "More
Opportunities for a Brighter Future". It does **not** change existing programme dates: if the Kids or Business programme settings already exist,
set their registration close to 10 Dec 2026 23:59 in Programmes admin → *Dates & information*.

```bash
exit
```

## 5c. Where programme participants invest — Management, in the existing Plans admin (no shell)

1. Create (or choose) an **active** investment plan for each programme that takes investments, e.g. *Kids Future 2027* and *Business Benefits 2027*,
   with minimum **100** and maximum **6000** (as on the flyers). Profit, duration and other terms are Management's decision. Nothing is assumed here.
2. Programmes admin → the programme → *Dates & information* → **Investment plan ID** → the plan's ID → Save.
3. An approved participant's dashboard then shows **Invest**: the $100 – $6,000 range, the plan, and the steps *Create investor account → Complete KYC →
   Go to the plan* (`/investor/investments/plans?plan=<id>`, which opens the existing invest flow). Until a plan is linked, the steps show "Plan link coming soon".
   No money passes through the programme account: deposits, wallet and transactions are the existing investor ones, after KYC.

## 6. In the dashboard (no shell)

1. **Registration Team** (Registration → Forms → each form): adjust questions; fill *Who can apply* (Healthcare only after Management confirms), *Review criteria* (include the assignment rule) and *Responsible department*; add upload questions if documents are required; then **Registration Team review & submit** and tick all seven confirmations.
2. **Management**: open the form, read the recorded review and notes, then **Approve & publish** (or *Return with reason*). Healthcare stays a draft until Management and the Registration Team confirm who qualifies, investor/family limits, documents and department.
3. Re-run `registration:forms-status`: published forms show `Applicants see` = `open` (while inside the window).
4. Submit one test application per published form from a phone; check the reference + access code arrive by email, the application appears in Registration → Applications, and `/application-status` opens with them.

## Daily tasks (4 times daily) and needs calendar

- Programmes admin → the programme → **Daily tasks & needs**: tick *Create daily tasks*. Keep or edit the times (default 06:00, 12:00, 16:00 and 20:00 Lagos), write the task title and what participants should do, then Save. The wording is Management's / the Registration Team's; none is assumed.
- The **worker** service's scheduler runs `programme:daily-tasks` every day at 00:05 Lagos. To create today's tasks immediately (idempotent, safe to repeat):
  `php artisan programme:daily-tasks`. Expected: one line per programme, e.g. `kids_future   2026-12-07: 4 task(s) created, N assignment(s) added`; programmes without daily tasks show `0 task(s) created`.
- Participants (public applicants and investors alike, once approved) see **Daily Tasks** and **My Needs & Calendar** on the Kids Future and Business Benefits dashboards. Staff see the needs under the same admin tab.
- Not built: any projected gain / "800%" table, calculator or field. The needs calendar holds descriptions and dates only.

## Ranked investors

Investors apply from **Investor Dashboard → Programmes 2027**. For Kids Future and Business Benefits the server requires a rank
(`users.investor_rank_id` set; **assumption: any rank counts**, change `config/forms.php` → `ranked_investor_forms` or the rule if Management
sets a minimum). Unranked investors see "Ranked investors only". Members of the public apply on the public page with no login.

## What remains unverified until you run it

- The backend and frontend test suites and the production build (not runnable in the developer's workspace).
- Everything on Railway: the live database state, the server timezone, Cloudinary storage on the live server, real email delivery and staff notifications, and the live pages after deployment.
