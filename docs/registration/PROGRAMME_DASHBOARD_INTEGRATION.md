# Integration points for the programme-dashboard / Applicant Portal team (NOT implemented here)
Nothing below is connected; no account is ever created by an application.
- **Identity separation**: applications live in `registration_form_submissions` (`channel` = public|investor, `user_id` nullable and unused by public applications). They are never investors, wallets, KYC records or staff.
- **Form catalogue**: `GET /api/public/registration-forms` (open + published + enabled only), `GET /api/public/registration-forms/{slug}`; programme forms have `category = programme` and `programme_name`.
- **Submit**: `POST /api/public/registration-forms/{slug}/applications` (multipart: `answers`, `files[field_key][]`) → `reference` + one-time `access_token`.
- **Tracking (reference + access code, no login)**: `POST /api/public/registration-form-applications/status|reply|files/{id}`. Only the SHA-256 of the code is stored.
- **Form lifecycle**: draft → pending_approval → published → unpublished → archived (archived forms take no applications; their submissions, documents and history stay readable). `GET /api/public/registration-forms` returns only forms that are enabled, published and open in the form's `timezone`.
- **Statuses** (not account statuses): submitted, under_review, pending_information, approved, rejected, closed. `approved` is a decision record only; a later Management-controlled step should create any participant record.
- **Staff API** (Registration Team dashboard): `/api/registration/forms…`, `/form-media…`, `/form-applications…` (+ `-export`).
- **Suggested connection later**: on `approved` + Management action, read the submission by `reference` and create a *participant* record in the dashboard project, storing the `reference` as a foreign key; do not reuse investor `users` rows. Add a dedicated event type rather than changing existing statuses.
- **Documents** are private and encrypted; only the authorised download endpoints can read them. A dashboard that needs a document must call those endpoints (or a new authorised endpoint), never a storage URL.
