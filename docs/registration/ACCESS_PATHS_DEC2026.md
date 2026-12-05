# Programme access paths and application audiences (4 Dec 2026)

## Who can apply (per form, set by Registration Officers and Leads)
| Audience | Where they apply | Checked by the server |
|---|---|---|
| Ranked SSI investors only | Investor Portal | active investor account, KYC approved (`kyc_status = approved` and `kyc_verified`), ACTIVE rank, at or above the minimum rank if one is set |
| All eligible SSI investors | Investor Portal | active investor account, KYC approved |
| General public applicants | Public website | nothing (no account, no KYC) |
| Eligible investors and the public | both | investors as above; public as above |

* Showing the flyer or card on the website is a separate switch ("Show this opportunity on the public website").
* The Public Profile / Recruitment Registration is locked to "General public applicants".
* A change applies to **new** applications only. Each application stores the rules it was sent under (`eligibility_snapshot`). Every change is logged as `eligibility_changed` on the form history, with the staff member, the time, and the previous and new settings.

## How an approved applicant opens the programme (decided by how they applied, never by e-mail)
* **Applied while signed in to the Investor Portal** → Investor Portal → **My Programmes** → **Open Programme Dashboard**.
  * No new password and no set-password e-mail.
  * The dashboard shows "Back to Investor Portal".
  * The dashboard session lasts at most 2 hours, never outlives the investor session, and ends on Close or investor sign-out.
* **Applied on the public website** (programmes) → e-mail with **Set Your Password** and **Log in to Your Programme Dashboard**.
  * After the password is set: "Your programme account is ready" → **Go to My Programme Dashboard**.
* **Public Profile / Recruitment** → e-mail with **Set Your Password** and **Log in to Your Applicant Portal**.
* **One applicant sign-in page** for public applicants: `/applicant/login`. `/programmes/login` shows the same page.
  * Each account is checked with its own password.
  * A person with both a recruitment application and a programme sees both after signing in.

## Deploy (only with Management approval)
```
php artisan migrate --pretend      # review: 1 additive migration (2026_12_07_100001)
php artisan migrate --force
php artisan programmes:reconcile-access          # DRY RUN: lists earlier Investor Portal approvals still on the e-mail/password path
php artisan programmes:reconcile-access --apply --notify   # only after reviewing the list
```
`reconcile-access` moves those enrolments to the investor's own Investor Portal access. It keeps the reference, tasks, needs and history. It revokes unused set-password links and e-mails the correct instructions. Nothing is deleted. Public applications are never touched.

## Tests added
* `tests/Feature/Forms/FormAudienceEligibilityTest.php`
* `tests/Feature/Integration/ProgrammeAccessPathsTest.php`
* Frontend:
  * `src/portal/publicSession.test.js`
  * `src/programmes/ProgrammeShell.access.test.jsx`
  * `src/pages/investor/InvestorMyProgrammes.test.jsx`
  * `src/components/portal/PortalActivatePage.test.jsx`
