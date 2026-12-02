<?php
// LOCATION: app/Console/Commands/RegistrationSeedForms.php   (NEW — Central Form Management System)
//
//   php artisan registration:import-flyers                    # first: put Management's original flyers in the library
//   php artisan registration:seed-forms --actor=admin@example # then: create the six form RECORDS as DRAFTS
//
// Creates the six separate form records through the SAME FormDefinitionService the workspace uses (so every rule and audit entry applies):
//   1 SSI Public Profile / Recruitment Registration   2 SSI Kids Future Project   3 SSI Family Benefits Project
//   4 SSI Business Benefits Project                   5 SSI Education & Scholarship Project   6 SSI Healthcare Support Project
//
// Defaults set by Management: timezone Africa/Lagos; opens 1 Dec 2026 00:00 and closes 16 Dec 2026 00:00 (15 Dec inclusive) for the five programme forms;
// Family Benefits starts as a PUBLIC draft (audience stays configurable). The Registration Team can change every one of these in the workspace.
//
// WHAT IT DOES NOT DO (Management has not decided these, so nothing is invented):
//   * it never publishes, approves or submits a form for approval — every record stays a DRAFT;
//   * no eligibility rule, fee, benefit amount, consent wording, required document, selection criterion or programme question is written;
//     eligibility_notes, review_criteria and responsible_department are left EMPTY on purpose, so the approval check blocks the form until
//     Management/the Registration Team fill them in;
//   * nothing is published: dates existing does not open a form — only Management publishing it does;
//   * the five programme forms have NO questions. Only the recruitment form gets a question list, taken from the headings in the brief
//     for that form; labels/optionality are a draft for review (departments/opportunities are free text: no list was approved).
// Idempotent: a form whose slug already exists is left untouched. Flyers are matched by the SHA-256 prefix recorded in MANAGEMENT_IMAGE_REVIEW.md.

namespace App\Console\Commands;

use App\Models\RegistrationForm;
use App\Models\RegistrationFormMedia;
use App\Models\User;
use App\Services\Forms\FormDefinitionService;
use Illuminate\Console\Command;

class RegistrationSeedForms extends Command
{
    protected $signature = 'registration:seed-forms {--actor= : e-mail of an existing admin or registration_lead user who will own the audit trail}';
    protected $description = 'Create the six registration form records as DRAFTS (idempotent; never publishes; invents no questions, rules or dates-times).';

    // Management decision: flyer window 1–15 December 2026 is the default; timezone Africa/Lagos (WAT); 15 December is INCLUSIVE, so the closing instant is the
    // start of 16 December in that timezone. Opening = start of 1 December. The Registration Team may change all of these in the workspace.
    private const WINDOW = ['2026-12-01', '2026-12-15'];
    private const TZ = 'Africa/Lagos';
    private const OPENS = '2026-12-01T00:00';
    private const CLOSES = '2026-12-16T00:00';
    private const WINDOW_NOTE = 'Flyer: "Registration window 1 – 15 December 2026". Default times (Management): opens 1 Dec 00:00, closes 16 Dec 00:00 (so 15 Dec is inclusive), Africa/Lagos. Editable by the Registration Team.';

    public function handle(FormDefinitionService $forms): int
    {
        $actor = User::where('email', (string) $this->option('actor'))->whereIn('role', ['admin', 'registration_lead'])->first();
        if (! $actor) {
            $this->error('--actor must be the e-mail of an existing admin or registration_lead user.');
            return self::FAILURE;
        }

        $made = 0;
        foreach ($this->definitions() as $d) {
            if (RegistrationForm::where('slug', $d['slug'])->exists()) {
                $this->line("exists   {$d['slug']} (left untouched)");
                continue;
            }

            $flyerId = null;
            if (! empty($d['flyer_sha'])) {
                $flyerId = RegistrationFormMedia::where('sha256', 'like', $d['flyer_sha'] . '%')->whereNull('archived_at')->value('id');
                if (! $flyerId) { $this->warn("flyer for {$d['slug']} not found in the library — run registration:import-flyers first; form created without a flyer."); }
            }

            $form = $forms->create($actor, array_filter([
                'slug' => $d['slug'], 'title' => $d['title'], 'category' => $d['category'], 'programme_name' => $d['programme_name'] ?? null,
                'description' => $d['description'] ?? null, 'purpose' => $d['purpose'] ?? null, 'target_audience' => $d['target_audience'] ?? null,
                'flyer_media_id' => $flyerId,
                'window_start_date' => $d['window'] ? self::WINDOW[0] : null, 'window_end_date' => $d['window'] ? self::WINDOW[1] : null,
                'window_note' => $d['window'] ? self::WINDOW_NOTE : null,
                'timezone' => self::TZ, 'opens_at' => $d['window'] ? self::OPENS : null, 'closes_at' => $d['window'] ? self::CLOSES : null,
                'visibility_public' => true, 'visibility_investor' => false,
            ], fn ($v) => $v !== null));

            if ($d['fields']) { $forms->replaceFields($form, $actor, $d['fields']); }
            $forms->audit($form, 'seeded_draft', $actor, 'Created by registration:seed-forms as a draft awaiting Management decisions.');
            $made++;
            $this->info("created  {$d['slug']} (draft" . ($flyerId ? ', flyer attached' : ', no flyer') . ', ' . count($d['fields']) . ' questions)');
        }

        $this->newLine();
        $this->info("Done: {$made} created. All forms are DRAFTS — none is published or open to applicants.");
        return self::SUCCESS;
    }

    private function definitions(): array
    {
        $programme = fn (array $x) => $x + ['category' => 'programme', 'window' => true, 'fields' => []];

        return [
            [
                'slug' => 'ssi-public-profile-recruitment', 'title' => 'SSI Public Profile / Recruitment Registration', 'category' => 'recruitment', 'window' => false,
                'description' => 'Register your profile with SSI to be considered for opportunities.', 'flyer_sha' => null,
                'fields' => $this->recruitmentFields(),
            ],
            $programme(['slug' => 'ssi-kids-future-project', 'title' => 'SSI Kids Future Project', 'programme_name' => 'SSI Kids Future Project', 'flyer_sha' => '3f4a2ae07b677086',
                'description' => 'Designed to support the educational growth and bright future of young ones through engaging tasks and rewarding benefits.',
                'purpose' => 'As printed on the flyer: support the educational growth and bright future of young ones through engaging tasks and rewarding benefits.',
                'target_audience' => 'As printed on the flyer: children (young learners); the text addresses parents/guardians. Whether child or guardian data is collected is undecided.']),
            $programme(['slug' => 'ssi-family-benefits-project', 'title' => 'SSI Family Benefits Project', 'programme_name' => 'SSI Family Benefits Project', 'flyer_sha' => '5ebbc15ea2aa8724',
                'description' => 'Designed to support the wellbeing of investors and their families with practical and rewarding benefits.',
                'purpose' => 'As printed on the flyer: support the wellbeing of investors and their families with practical and rewarding benefits.',
                'target_audience' => 'As printed on the flyer: "our investors and their families". Whether this is investor-only (and so investor-dashboard-visible) is undecided.']),
            $programme(['slug' => 'ssi-business-benefits-project', 'title' => 'SSI Business Benefits Project', 'programme_name' => 'SSI Business Benefits Project', 'flyer_sha' => '9bfb592e1276c5bd',
                'description' => 'Designed to support entrepreneurs, small and medium businesses, and aspiring business owners.',
                'purpose' => 'As printed on the flyer: support entrepreneurs, small and medium businesses, and aspiring business owners.',
                'target_audience' => 'As printed on the flyer: entrepreneurs, small and medium businesses, aspiring business owners.']),
            $programme(['slug' => 'ssi-education-scholarship-project', 'title' => 'SSI Education & Scholarship Project', 'programme_name' => 'SSI Education & Scholarship Project', 'flyer_sha' => '89b8fafe6c1bb5bc',
                'description' => 'Designed to support students and learners with access to quality education and professional development.',
                'purpose' => 'As printed on the flyer: support students and learners with access to quality education and professional development.',
                'target_audience' => 'As printed on the flyer: students and learners.']),
            $programme(['slug' => 'ssi-healthcare-support-project', 'title' => 'SSI Healthcare Support Project', 'programme_name' => 'SSI Healthcare Support Project', 'flyer_sha' => 'a1d619927508293c',
                'description' => 'Designed to support health and well-being through practical tasks and healthcare benefits.',
                'purpose' => 'Support health and well-being through practical tasks and healthcare benefits (the flyer text is partly garbled; wording to be confirmed by Management).',
                'target_audience' => 'Not stated on the flyer. Health information is sensitive: none is collected unless Management approves.']),
        ];
    }

    /** Draft question list for the recruitment form: headings from the brief; only name and email are required (the system needs them). */
    private function recruitmentFields(): array
    {
        return [
            ['key' => 'full_name', 'label' => 'Full name', 'type' => 'text', 'required' => true, 'maps_to' => 'applicant_name', 'section' => 'Personal details'],
            ['key' => 'email', 'label' => 'Email address', 'type' => 'email', 'required' => true, 'maps_to' => 'applicant_email', 'section' => 'Personal details'],
            ['key' => 'phone', 'label' => 'Phone number', 'type' => 'phone', 'required' => false, 'maps_to' => 'applicant_phone', 'section' => 'Personal details'],
            ['key' => 'whatsapp', 'label' => 'WhatsApp number', 'type' => 'phone', 'required' => false, 'section' => 'Personal details'],
            ['key' => 'country', 'label' => 'Country', 'type' => 'text', 'required' => false, 'section' => 'Personal details'],
            ['key' => 'opportunity', 'label' => 'Opportunity or department of interest', 'type' => 'text', 'required' => false, 'section' => 'Opportunity'],
            ['key' => 'education', 'label' => 'Education', 'type' => 'textarea', 'required' => false, 'section' => 'Background'],
            ['key' => 'skills_experience', 'label' => 'Skills and experience', 'type' => 'textarea', 'required' => false, 'section' => 'Background'],
            ['key' => 'work_history', 'label' => 'Work history', 'type' => 'textarea', 'required' => false, 'section' => 'Background'],
            ['key' => 'availability', 'label' => 'Availability and schedule', 'type' => 'textarea', 'required' => false, 'section' => 'Availability'],
            ['key' => 'cv', 'label' => 'CV', 'type' => 'file', 'required' => false, 'validation' => ['allowed_ext' => ['pdf', 'docx'], 'max_files' => 1], 'section' => 'Documents'],
            ['key' => 'supporting_documents', 'label' => 'Supporting documents', 'type' => 'file', 'required' => false, 'validation' => ['allowed_ext' => ['pdf', 'jpg', 'jpeg', 'png', 'docx'], 'max_files' => 5], 'section' => 'Documents'],
            ['key' => 'introduction', 'label' => 'Personal introduction', 'type' => 'textarea', 'required' => false, 'section' => 'About you'],
        ];
    }
}
