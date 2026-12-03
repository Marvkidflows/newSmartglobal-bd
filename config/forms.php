<?php
// LOCATION: config/forms.php   (NEW FILE — Central Form Management System)
//
// Everything a Management decision could change is here or in the environment — never in code paths. Nothing in this file defines a programme,
// an eligibility rule, a mandatory field or a consent text: those are written by the Registration Team in the form itself.

return [

    // ── Who may do what (roles from users.role). `admin` is Management and keeps every ability. ───────────────────────────────────────────
    // Default timezone for new forms (IANA name). Each form stores its own; the Registration Team can change it per form.
    'default_timezone' => env('FORMS_DEFAULT_TIMEZONE', 'Africa/Lagos'),

    // ── Investor-dashboard applications that require a RANK (2027 flyers: "Open to only ranked investors") ─────────────────────────────────
    // FALLBACK only: each form now has its own "Ranked investors only" setting (configuration.investor_rank_required). A form listed here is
    // treated as rank-required when its own setting has never been saved. An investor must hold a rank (users.investor_rank_id).
    'ranked_investor_forms' => ['ssi-kids-future-project', 'ssi-business-benefits-project'],

    // ── Registration Team review (Management directive, Dec 2026 — "a mandatory step") ─────────────────────────────────────────────────────
    // For these forms the Registration Team confirms every item below before the form goes live — in the same step when the team publishes
    // directly, or when it asks Management to approve. Management may publish without it as an audited override.
    'team_review' => [
        'required_for' => [
            'ssi-public-profile-recruitment', 'ssi-kids-future-project', 'ssi-family-benefits-project', 'ssi-business-benefits-project',
            'ssi-education-scholarship-project', 'ssi-healthcare-support-project',
        ],
        'reviewer_roles' => ['registration_member', 'registration_lead'],
        'items' => [
            'required_information' => 'The questions ask for exactly the applicant information we need (nothing unnecessary, nothing missing).',
            'eligibility'          => 'The "Who can apply" text states the eligibility Management approved.',
            'documents'            => 'Required supporting documents are decided (upload questions added, or none needed at this stage).',
            'review_criteria'      => 'The review criteria are written and are what the team will apply.',
            'department'           => 'The responsible department is correct and has agreed to review these applications.',
            'assignment'           => 'Assignment rules are agreed (who picks up new applications; written in the review criteria).',
            'workflow'             => 'The approval, rejection and request-for-information workflow is understood (Management makes final approvals).',
        ],
    ],

    // ── Who publishes — Management decision (3 Dec 2026, confirmed): EVERY active Registration Officer and Registration Lead publishes,
    // unpublishes, closes / re-opens / extends application periods and edits live forms. Deliberately NOT configurable (no Lead-only switch):
    // see App\Services\Forms\FormPermissions::PUBLISHER_ROLES. Management (admin) keeps full access, override and suspension.
    'abilities' => [
        'view_forms'              => ['registration_member', 'registration_lead', 'admin'],
        'edit_forms'              => ['registration_member', 'registration_lead', 'admin'],   // create, duplicate, edit drafts / unpublished forms, upload flyers
        'submit_for_approval'     => ['registration_member', 'registration_lead', 'admin'],   // OPTIONAL now: ask Management to look before publishing
        // publish / unpublish / toggle_enabled / edit_published_settings: every Registration Officer and Lead (+ Management), fixed in FormPermissions.
        'archive_forms'           => ['registration_lead', 'admin'],                          // reason required; Management (admin) is notified and can restore
        'restore_forms'           => ['admin'],                                               // Management only; a restored form returns UNPUBLISHED, never live
        'suspend_forms'           => ['admin'],                                               // Management override: take a form offline and lock it until Management lifts it
        'view_applications'       => ['registration_member', 'registration_lead', 'admin'],   // members see unassigned + their own; lead/admin see all
        'review_applications'     => ['registration_member', 'registration_lead', 'admin'],   // notes, request information, mark under review, claim
        'decide_applications'     => ['registration_lead', 'admin'],                          // approve, reject, close, reopen
        'assign_applications'     => ['registration_lead', 'admin'],                          // assign to someone else / unassign
        'export_applications'     => ['registration_lead', 'admin'],                          // CSV export (never includes internal notes or audit details)
    ],

    // ── Per-form configuration (registration_forms.configuration, edited by the Registration Team in the form editor) ────────────────
    // Only the vocabulary lives here; the CONTENT of every requirement is written per form. Missing keys fall back to these defaults.
    'configuration' => [
        'text_keys' => [   // free text, per form (max 5000 characters each)
            'not_eligible'           => ['label' => 'Who is NOT eligible', 'public' => true],
            'required_information'   => ['label' => 'Required applicant information', 'public' => false],
            'supporting_documents'   => ['label' => 'Supporting documents', 'public' => true],
            'approval_requirements'  => ['label' => 'Approval requirements', 'public' => false],
            'rejection_requirements' => ['label' => 'Rejection requirements', 'public' => false],
            'correction_procedure'   => ['label' => 'Applicant correction procedure', 'public' => false],
        ],
        'assignment_rules' => ['manual' => 'Manual (staff claim or a lead assigns)', 'specific' => 'Always assign to one officer', 'round_robin' => 'Share evenly across the Registration Team'],
        'defaults' => [
            'public_listing' => true,   // show the card / flyer / requirements on the public website (separate from who may apply)
            'assignment_rule' => 'manual', 'assign_to_user_id' => null, 'investor_rank_required' => false, 'minimum_rank_level' => null, 'scoring' => [],
            'notifications' => ['notify_team_on_submission' => true, 'notify_assignee' => true],
        ],
        'max_scoring_criteria' => 20,
    ],

    // ── Vocabulary (labels shown in the UI come from the API) ──────────────────────────────────────────────────────────────────────
    'categories' => [
        'recruitment' => 'Profile / Recruitment',
        'programme'   => 'Programme',
        'opportunity' => 'Opportunity',
        'other'       => 'Other',
    ],

    'form_statuses' => ['draft', 'pending_approval', 'published', 'unpublished', 'archived'],

    'field_types' => ['text', 'textarea', 'email', 'phone', 'number', 'date', 'select', 'radio', 'multiselect', 'checkbox', 'file', 'info'],

    // Application statuses. These are NOT investor account statuses and never touch users.status.
    'application_statuses' => ['submitted', 'under_review', 'pending_information', 'approved', 'rejected', 'closed'],

    'transitions' => [
        'submitted'           => ['under_review', 'pending_information', 'approved', 'rejected', 'closed'],
        'under_review'        => ['pending_information', 'approved', 'rejected', 'closed'],
        'pending_information' => ['under_review', 'approved', 'rejected', 'closed'],
        'approved'            => ['closed', 'under_review'],   // under_review = reopen (needs decide_applications + a reason)
        'rejected'            => ['closed', 'under_review'],
        'closed'              => ['under_review'],
    ],

    'export' => ['max_rows' => (int) env('FORMS_EXPORT_MAX_ROWS', 5000)],

    // ── Limits ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    'limits' => [
        'max_fields'        => 60,
        'max_options'       => 250,   // room for a full country list
        'text_max'          => 255,
        'textarea_max'      => 5000,
        'message_max'       => 4000,      // staff notes, information requests, applicant replies
        'min_reason_length' => 5,
    ],

    // ── Public availability ────────────────────────────────────────────────────────────────────────────────────────────────────────
    // Closed (expired) forms are hidden from the public landing page by default; their direct URL still explains that the form is closed.
    'list_closed' => (bool) env('FORMS_LIST_CLOSED', false),

    // ── Applicant documents: PRIVATE disk, never URL-served; only streamed after an authorisation check. ────────────────────────────
    // Set FORM_APPLICATION_DISK to a PERSISTENT private disk in production (the default local disk does not survive a redeploy on hosts
    // with an ephemeral filesystem). Cloudinary is deliberately not the default: these are private documents.
    'files' => [
        // Cloudinary is the required durable destination for registration documents. The old local disk 'registration_applications' stays defined ONLY so
        // documents already stored there remain readable until `registration:migrate-files --to=cloudinary` has moved and verified them.
        // 'cloudinary_private' = Cloudinary PRIVATE delivery (type=private; unsigned access refused; signed retrieval server-side only) — see
        // App\Services\Forms\RegistrationDocumentDisk. The public 'cloudinary' disk is refused for documents in production (it is for flyers only).
        'disk'            => env('FORM_APPLICATION_DISK', 'cloudinary_private'),
        'private_folder'  => env('FORM_APPLICATION_PRIVATE_FOLDER', 'ssi/registration-documents'),   // separate from the Applicant Portal folder
        // Lifetime of the signed Cloudinary link used for ONE server-side document fetch (clamped to 10-300 s). Passed explicitly to
        // privateDownloadUrl(); a download is refused if the installed SDK does not put exactly this expiry on the link.
        'signed_url_ttl_seconds' => (int) env('FORM_APPLICATION_SIGNED_URL_TTL', 60),
        // In production a non-Cloudinary document disk, a missing CLOUDINARY_URL or encryption switched off REFUSES uploads (503) — there is never a silent local fallback.
        'require_cloudinary_in_production' => (bool) env('FORM_REQUIRE_CLOUDINARY', true),
        // Largest single object the Cloudinary account accepts (bytes). Free plan 10 MB = 10485760; Plus 20 MB = 20971520; Advanced 40 MB = 41943040.
        // Encryption makes the stored object ~1.78x larger than the file; FormFileStore::effectiveMaxKb() lowers the allowed upload size so the ENCRYPTED object always fits.
        'max_object_bytes' => (int) env('CLOUDINARY_MAX_OBJECT_BYTES', 10485760),
        // Encrypt every document (AES-256 via the app key) BEFORE it reaches the disk. Then even a disk with publicly reachable object URLs
        // (Cloudinary's default delivery) only ever holds ciphertext; documents are readable only through the authorised download endpoints.
        // KEEP APP_KEY SAFE AND UNCHANGED: encrypted documents cannot be read without it.
        'encrypt'         => (bool) env('FORM_APPLICATION_ENCRYPT', true),
        'max_kb'          => (int) env('FORM_APPLICATION_MAX_KB', 5120),
        'max_files_per_field' => 5,
        'max_files_per_reply' => 5,
        // extension => canonical MIME that is STORED and SERVED (never the client-supplied one). Legacy .doc and macro-enabled formats excluded.
        'types' => [
            'pdf'  => 'application/pdf',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ],
    ],

    // ── Flyers / banners (public marketing images). Selected, replaced and updated by staff in the workspace. ───────────────────────
    'media' => [
        'disk'   => env('FORM_MEDIA_DISK', 'cloudinary'),   // flyers/banners are public marketing images, stored durably in Cloudinary
        'max_kb' => (int) env('FORM_MEDIA_MAX_KB', 5120),
        'types'  => ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'],
        'kinds'  => ['flyer', 'banner', 'image'],
        // Originals supplied by Management (see docs/registration/MANAGEMENT_IMAGE_REVIEW.md) are imported by `php artisan registration:import-flyers`.
        'originals_path' => 'database/assets/registration-flyers',
    ],

    // ── Abuse protection for the public endpoints ──────────────────────────────────────────────────────────────────────────────────
    'throttle' => [
        'list'   => env('FORMS_THROTTLE_LIST',   '60,1'),
        'submit' => env('FORMS_THROTTLE_SUBMIT', '6,1'),
        'status' => env('FORMS_THROTTLE_STATUS', '20,1'),
        'reply'  => env('FORMS_THROTTLE_REPLY',  '10,1'),
        'daily_submissions_per_ip' => (int) env('FORMS_DAILY_SUBMISSIONS_PER_IP', 40),
    ],
];
