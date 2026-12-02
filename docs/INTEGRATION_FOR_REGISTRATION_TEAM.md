# Integration interfaces for the Central Registration project

This project (programme dashboards + Applicant Portal) exposes **PHP service methods only** — no staff HTTP endpoints. Your Registration Team screens and routes call these methods after **you** have authenticated and authorised the staff user. These methods do **not** check the caller's role: authorisation is entirely the caller's responsibility. None of them reads your tables; none creates investor accounts, employee/staff accounts, wallets, ledgers, KYC or financial records or activates a benefit.

## A. Recruitment applicants — `App\Services\Applicant\ApplicantService`
```php
$svc = app(ApplicantService::class);
$app = $svc->createApplication(identity: ['email','full_name','phone?','password?'], opportunity: 'Customer Support', externalRef: 'REG-1042', profile: ['personal'=>[…],'contact'=>[…],'education'=>[…],'professional'=>[…]],
    documents: [['kind'=>'cv'|'supporting','file'=> UploadedFile | ['path'=>'/abs/path','name'=>'x.pdf']]]);   // atomic; throws DocumentRejected (nothing written) or DocumentStorageFailed (rolled back, retryable)
```
| Staff action (you call) | Method | Notes |
|---|---|---|
| Move status | `transition(ApplicantApplication $app, string $to, User $actor, ?string $note)` | allowed: submitted→under_review; under_review→pending_information\|profile_verification\|rejected; pending_information→under_review; profile_verification→pending_information\|department_assignment\|rejected; department_assignment→pending_information\|approved\|rejected; approved\|rejected→closed. `$note` is shown to the applicant. Throws `InvalidArgumentException` otherwise |
| Assign officer | `assignOfficer($app, User $officer, User $actor)` | officer must be an active registration_member / registration_lead / admin |
| Department placement | `setPlacement($app, string $department, ?string $instructions, User $actor)` | only at department_assignment or approved |
| Correction / document request | `requestChange($app, 'correction'\|'document', array $fields, string $message, User $staff)` | correction `fields` ⊂ {contact, education, professional}; applicant answers in the portal |
| Message the applicant | `message($app, 'staff', User $staff, string $body, ?string $subject)` | applicant replies arrive as `applicant_messages` rows (sender_type `applicant`) — read them with `$app->messages` |
| Review a document | `reviewDocument(ApplicantDocument $doc, 'accepted'\|'rejected', User $staff)` | audited |
| Open a document | `readDocumentForStaff(ApplicantDocument $doc, User $staff): array{bytes,name,mime}` then `app(ApplicantDocumentService::class)->stream($file)` | audited; never produces a URL; throws `DocumentStorageFailed` (return 503) |
| Audit history | `auditTrail(int $applicationId, int $limit = 500)` | staff-only; works after the application row is deleted; read-only (the model refuses updates/deletes) |
| Staff onboarding progress | set `applicant_applications.onboarding_stage` ∈ none\|initiated\|approved\|account_activated from the Management-approved onboarding process | approval alone never creates an account |
Reads you may need: `ApplicantApplication` (`profile`, `history`, `revisions`, `changeRequests`, `messages`, `documents`, `account`, `officer`), `ApplicantService::timeline($app)`. Do not write to `applicant_*` tables directly. Applicant sign-in is `POST /api/applicant-portal/login`; provide your own set/reset-password step.

## B. Programme participants — `App\Services\Programme\ProgrammeService`
```php
$e = app(ProgrammeService::class)->createEnrolment(identity: ['email','full_name','phone?','password?'], programmeKey: 'kids_future'|'family_benefits'|'business_benefits'|'education_scholarship'|'healthcare_support',
    externalRef: 'REG-2077', profile: ['only approved form fields']);
$e = $svc->transition(ProgrammeEnrolment $e, string $to, User $actor, ?string $note = null);
```
Allowed: submitted→under_review; under_review→pending_information\|approved\|rejected; pending_information→under_review; approved\|rejected→closed. **Approval unlocks the full dashboard; nothing else does.** `programmeKey` must come from the published form's programme association and is immutable once stored. One participant per e-mail; one application per programme. Approval creates no investor, staff, wallet, ledger or KYC record and activates no benefit (benefit rules are activated only by Management in `/registration/programmes`).

## C. Document storage contract (what your team must know)
Applicant documents are stored in **Cloudinary private/authenticated delivery** (config `applicant_documents.driver=cloudinary`; required in production; no fallback). Uploads fail with HTTP 503 `retryable` if storage is unavailable. Do not store applicant files elsewhere or expose Cloudinary URLs. Files are not malware-scanned.

## D. Do not
Do not write to `programme_*` / `applicant_*` tables directly; do not create `users` rows or financial records for these people; do not pass the programme from a URL parameter; do not rely on this project for staff applicant management (it has none).
