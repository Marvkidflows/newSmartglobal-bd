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
//   * no fee, benefit amount, selection criterion, required document or responsible department is written; review_criteria and
//     responsible_department are left EMPTY on purpose, so the readiness check blocks publication until the Registration Team fills them in;
//   * eligibility_notes (shown publicly as "Who can apply") repeats only the audience the flyer itself prints (its source is recorded in target_audience); where the flyer says nothing
//     (Healthcare) it stays empty and blocks publication;
//   * nothing is published: dates existing does not open a form — only Management publishing it does.
// QUESTIONS (Management directive, Dec 2026: "open a registration for all the flyers — work with the Registration Team"):
//   * every programme form gets a PROPOSED draft question list: contact details, country, the benefits printed on its own flyer, and a few
//     programme-context questions. Every proposed question is marked for Registration Team review in the form's instructions and audit entry.
//   * deliberately NOT asked: children's names or dates of birth (Kids), any medical condition or record (Healthcare/Family), ID numbers,
//     bank details. The Registration Team can add questions in the workspace if Management approves them.
// Idempotent: a form whose slug already exists is left untouched. Flyers are matched by the SHA-256 prefix recorded in MANAGEMENT_IMAGE_REVIEW.md.

namespace App\Console\Commands;

use App\Models\RegistrationForm;
use App\Models\RegistrationFormMedia;
use App\Models\User;
use App\Services\Forms\FormDefinitionService;
use App\Support\Countries;
use Illuminate\Console\Command;

class RegistrationSeedForms extends Command
{
    protected $signature = 'registration:seed-forms {--actor= : e-mail of an existing admin or registration_lead user who will own the audit trail}
        {--fill-empty-drafts : also give the proposed questions to existing forms that are still drafts with NO questions and NO applications (never touches anything else)}';
    protected $description = 'Create the six registration form records as DRAFTS with proposed questions for Registration Team review (idempotent; never publishes).';

    // Management decision: flyer window 1–15 December 2026 is the default; timezone Africa/Lagos (WAT); 15 December is INCLUSIVE, so the closing instant is the
    // start of 16 December in that timezone. Opening = start of 1 December. The Registration Team may change all of these in the workspace.
    private const WINDOW = ['2026-12-01', '2026-12-15'];
    private const TZ = 'Africa/Lagos';
    private const OPENS = '2026-12-01T00:00';
    private const CLOSES = '2026-12-16T00:00';
    private const PROPOSED = 'Please answer every question marked with *. Applying does not create an investor account and does not guarantee a place in the programme: '
        . 'the Registration Team reviews each application and contacts you by email.';

    // New 2027 flyers (3 Dec 2026) for Kids Future and Business Benefits: "Registration opens 01/12/2026 – 10/12/2026".
    private const RANKED_WINDOW = ['end' => '2026-12-10', 'closes' => '2026-12-11T00:00',
        'note' => 'Flyer (3 Dec 2026): "Registration opens 01/12/2026 – 10/12/2026". Opens 1 Dec 00:00, closes 11 Dec 00:00 (so 10 Dec is inclusive), Africa/Lagos.'];
    // Management directive (Dec 2026, "Final refinement" §2): the 2027 flyers say ranked SSI investors, so these forms are shown publicly but applied for
    // only from the Investor Dashboard. The Registration Team can change this per form ("Show on the public website" / "Ranked investors only").
    private const RANKED_ELIGIBILITY = 'Open to ranked SSI investors. Investment range: $100 – $6,000. '
        . 'Log in to your Investor Dashboard to apply. Not an investor yet? Create an investor account and complete KYC first; you can apply once your account holds a rank.';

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
            if ($existing = RegistrationForm::where('slug', $d['slug'])->first()) {
                if ($this->option('fill-empty-drafts') && $existing->status === 'draft' && $existing->fields()->count() === 0
                    && ! $existing->submissions()->exists() && $d['fields']) {
                    $forms->replaceFields($existing, $actor, $d['fields']);
                    $fill = array_filter(['eligibility_notes' => $d['eligibility_notes'] ?? null, 'instructions' => $d['instructions'] ?? null],
                        fn ($v, $k) => $v !== null && blank($existing->{$k}), ARRAY_FILTER_USE_BOTH);
                    if ($fill) { $forms->updateSettings($existing, $actor, $fill); }
                    $forms->audit($existing, 'proposed_questions_added', $actor, 'Proposed questions added by registration:seed-forms --fill-empty-drafts for Registration Team review.');
                    $this->info("filled   {$d['slug']} (draft had no questions; " . count($d['fields']) . ' proposed questions added)');
                } elseif (! empty($d['management_hold']) && $this->hold($existing, $actor, $forms, $d['management_hold'])) {
                    $this->info("held     {$d['slug']} (existing draft placed on Management hold — only Management can lift it)");
                } else {
                    $this->line("exists   {$d['slug']} (left untouched)");
                }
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
                'eligibility_notes' => $d['eligibility_notes'] ?? null, 'instructions' => $d['instructions'] ?? null,
                'flyer_media_id' => $flyerId,
                'window_start_date' => $d['window'] ? self::WINDOW[0] : null, 'window_end_date' => $d['window'] ? ($d['window_end'] ?? self::WINDOW[1]) : null,
                'window_note' => $d['window'] ? ($d['window_note'] ?? self::WINDOW_NOTE) : null,
                'timezone' => self::TZ, 'opens_at' => $d['window'] ? self::OPENS : null, 'closes_at' => $d['window'] ? ($d['closes'] ?? self::CLOSES) : null,
                'visibility_public' => (bool) ($d['visibility_public'] ?? true), 'visibility_investor' => (bool) ($d['visibility_investor'] ?? false),
                'configuration' => $d['configuration'] ?? null,
            ], fn ($v) => $v !== null));

            if ($d['fields']) { $forms->replaceFields($form, $actor, $d['fields']); }
            $forms->audit($form, 'seeded_draft', $actor, 'Created by registration:seed-forms as a draft awaiting Management decisions'
                . ($d['category'] === 'programme' ? '; its questions are a PROPOSAL for Registration Team review.' : '.'));
            $made++;
            if (! empty($d['management_hold'])) { $this->hold($form, $actor, $forms, $d['management_hold']); }
            $this->info("created  {$d['slug']} (draft" . ($flyerId ? ', flyer attached' : ', no flyer') . ', ' . count($d['fields']) . ' questions)');
        }

        $this->newLine();
        $this->info("Done: {$made} created. All forms are DRAFTS — none is published or open to applicants.");
        $this->line('Next: the Registration Team reviews each form (questions, requirements, review criteria, responsible department) and publishes it from the Forms page.');
        return self::SUCCESS;
    }

    /**
     * Management hold (directive item 8): the form is SUSPENDED as a draft, so no Registration Team member can submit, publish or switch it on until
     * Management lifts the suspension in the form editor. Applied once: never to a published form, and never again after Management lifted it.
     */
    private function hold(RegistrationForm $form, User $actor, FormDefinitionService $forms, string $reason): bool
    {
        if ($form->isSuspended() || $form->status === 'published'
            || \App\Models\RegistrationFormEvent::where('form_id', $form->id)->where('type', 'suspension_lifted')->exists()) {
            return false;
        }
        $form->forceFill(['suspended_at' => now(), 'suspended_by' => $actor->id, 'suspension_reason' => $reason])->save();
        $forms->audit($form, 'suspended', $actor, $reason, ['was' => $form->status, 'management_hold' => true, 'source' => 'registration:seed-forms']);
        return true;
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
            $programme(['slug' => 'ssi-kids-future-project', 'title' => 'SSI Kids Future Project', 'programme_name' => 'SSI Kids Future Project', 'flyer_sha' => 'c061acc064adbd37',
                'description' => 'A unique initiative to support the education and bright future of our young ones through investments in their growth and development.',
                'purpose' => 'As printed on the 2027 flyer: support the education and bright future of young ones through investments in their growth and development. Investment range $100 – $6,000.',
                'target_audience' => 'Flyer (3 Dec 2026): "Open to only ranked investors", "Register via your Investor Dashboard". Management directive (Dec 2026): shown on the public website, '
                    . 'applied for from the Investor Dashboard by ranked investors. The applicant is the parent/guardian; no child identity data is collected.',
                'eligibility_notes' => 'Parents and guardians. ' . self::RANKED_ELIGIBILITY, 'visibility_investor' => true, 'visibility_public' => false,
                'configuration' => ['investor_rank_required' => true, 'not_eligible' => 'Investors without a rank, and members of the public without an SSI investor account.'],
                'window_end' => self::RANKED_WINDOW['end'], 'closes' => self::RANKED_WINDOW['closes'], 'window_note' => self::RANKED_WINDOW['note'],
                'instructions' => self::PROPOSED, 'fields' => $this->programmeFields('kids')]),
            $programme(['slug' => 'ssi-family-benefits-project', 'title' => 'SSI Family Benefits Project', 'programme_name' => 'SSI Family Benefits Project', 'flyer_sha' => '5ebbc15ea2aa8724',
                'description' => 'Designed to support the wellbeing of investors and their families with practical and rewarding benefits.',
                'purpose' => 'As printed on the flyer: support the wellbeing of investors and their families with practical and rewarding benefits.',
                'target_audience' => 'Flyer: "our investors and their families". Management decision (Dec 2026): open to the general public AND existing SSI investors and their families; no investor login or account is required to apply.',
                'eligibility_notes' => 'Open to members of the public and to existing SSI investors and their families. You do not need an investor account to apply.',
                'visibility_investor' => true, 'instructions' => self::PROPOSED, 'fields' => $this->programmeFields('family')]),
            $programme(['slug' => 'ssi-business-benefits-project', 'title' => 'SSI Business Benefits Project', 'programme_name' => 'SSI Business Benefits Project', 'flyer_sha' => '657de3786a4dbb70',
                'description' => 'Designed to support entrepreneurs, small and medium businesses, and aspiring business owners.',
                'purpose' => 'As printed on the 2027 flyer: support entrepreneurs, small and medium businesses, and aspiring business owners. Investment range $100 – $6,000.',
                'target_audience' => 'Flyer (3 Dec 2026): "Registration is exclusively for ranked SSI investors", "Register via your Investor Dashboard". Management directive (Dec 2026): shown on the public website, '
                    . 'applied for from the Investor Dashboard by ranked investors.',
                'eligibility_notes' => 'Entrepreneurs, small and medium businesses, and aspiring business owners. ' . self::RANKED_ELIGIBILITY, 'visibility_investor' => true, 'visibility_public' => false,
                'configuration' => ['investor_rank_required' => true, 'not_eligible' => 'Investors without a rank, and members of the public without an SSI investor account.'],
                'window_end' => self::RANKED_WINDOW['end'], 'closes' => self::RANKED_WINDOW['closes'], 'window_note' => self::RANKED_WINDOW['note'],
                'instructions' => self::PROPOSED, 'fields' => $this->programmeFields('business')]),
            $programme(['slug' => 'ssi-education-scholarship-project', 'title' => 'SSI Education & Scholarship Project', 'programme_name' => 'SSI Education & Scholarship Project', 'flyer_sha' => '89b8fafe6c1bb5bc',
                'description' => 'Designed to support students and learners with access to quality education and professional development.',
                'purpose' => 'As printed on the flyer: support students and learners with access to quality education and professional development.',
                'target_audience' => 'As printed on the flyer: students and learners.',
                'eligibility_notes' => 'Students and learners.', 'instructions' => self::PROPOSED, 'fields' => $this->programmeFields('education')]),
            $programme(['slug' => 'ssi-healthcare-support-project', 'title' => 'SSI Healthcare Support Project', 'programme_name' => 'SSI Healthcare Support Project', 'flyer_sha' => 'a1d619927508293c',
                'description' => 'Designed to support health and well-being through practical tasks and healthcare benefits.',
                'purpose' => 'Support health and well-being through practical tasks and healthcare benefits (the flyer text is partly garbled; wording to be confirmed by Management).',
                'target_audience' => 'Not stated on the flyer. HOLD (Management, Dec 2026): stays unpublished until Management and the Registration Team confirm (1) who qualifies, (2) whether it is limited to SSI investors or their families, (3) required supporting documents, (4) the responsible department. No medical information is collected at the initial stage.',
                'instructions' => self::PROPOSED, 'fields' => $this->programmeFields('healthcare'),
                'management_hold' => 'Held until Management confirms who is eligible, the audience, the required documents and the responsible department.']),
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
            ['key' => 'country', 'label' => 'Country of residence', 'type' => 'select', 'options' => Countries::options(), 'required' => false, 'section' => 'Personal details'],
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

    /**
     * PROPOSED question list for a programme form (a draft for the Registration Team; see the header). Contact details + country, the benefits
     * printed on that programme's own flyer, and light programme context. Never: children's names/dates of birth, medical information, ID or bank data.
     */
    private function programmeFields(string $programme): array
    {
        $contact = [
            ['key' => 'full_name', 'label' => 'Full name', 'type' => 'text', 'required' => true, 'maps_to' => 'applicant_name', 'section' => 'Your details'],
            ['key' => 'email', 'label' => 'Email address', 'type' => 'email', 'required' => true, 'maps_to' => 'applicant_email', 'section' => 'Your details',
                'help_text' => 'Your confirmation, reference number and updates are sent here.'],
            ['key' => 'phone', 'label' => 'Phone number', 'type' => 'phone', 'required' => true, 'maps_to' => 'applicant_phone', 'section' => 'Your details', 'placeholder' => '+234 …'],
            ['key' => 'whatsapp', 'label' => 'WhatsApp number', 'type' => 'phone', 'required' => false, 'section' => 'Your details', 'help_text' => 'Leave empty if it is the same as your phone number.'],
            ['key' => 'country', 'label' => 'Country of residence', 'type' => 'select', 'options' => Countries::options(), 'required' => true, 'section' => 'Your details'],
            ['key' => 'state_city', 'label' => 'State / city', 'type' => 'text', 'required' => false, 'section' => 'Your details'],
        ];
        if ($programme === 'family') {
            // Open to the public AND investors' families (Management, Dec 2026): ask the relationship, never require a login.
            $contact[] = ['key' => 'ssi_relationship', 'label' => 'How are you connected to SSI?', 'type' => 'radio', 'required' => true, 'section' => 'Your details',
                'options' => ['Member of the public', 'Existing SSI investor', 'Family member of an SSI investor']];
            $contact[] = ['key' => 'investor_email', 'label' => 'Email address on the SSI investor account', 'type' => 'email', 'required' => false, 'section' => 'Your details',
                'help_text' => 'Optional. Helps the Registration Team find the existing investor account. No new account is created.',
                'show_if' => ['field' => 'ssi_relationship', 'op' => 'in', 'value' => ['Existing SSI investor', 'Family member of an SSI investor']]];
        } else {
            $contact[] = ['key' => 'is_investor', 'label' => 'Are you already an SSI investor?', 'type' => 'radio', 'options' => ['Yes', 'No'], 'required' => true, 'section' => 'Your details'];
            $contact[] = ['key' => 'investor_email', 'label' => 'Email address on your SSI investor account', 'type' => 'email', 'required' => false, 'section' => 'Your details',
                'help_text' => 'Helps the Registration Team link this application to your investor account.', 'show_if' => ['field' => 'is_investor', 'op' => 'equals', 'value' => 'Yes']];
        }
        $benefits = fn (array $list) => ['key' => 'benefits_of_interest', 'label' => 'Which benefits are you most interested in?', 'type' => 'multiselect',
            'options' => $list, 'required' => true, 'validation' => ['min_items' => 1], 'section' => 'Programme', 'help_text' => 'As listed on the programme flyer. Choose all that apply.'];
        // Kids Future + Business Benefits 2027 flyers: investment range $100 – $6,000. Recorded as an intention only — no money moves through this form;
        // investing happens later through the existing investor account, KYC, plan and deposit flow.
        $amount = ['key' => 'planned_investment', 'label' => 'How much do you plan to invest (US$)?', 'type' => 'number', 'required' => true, 'section' => 'Programme',
            'validation' => ['min' => 100, 'max' => 6000], 'help_text' => 'Between $100 and $6,000, as on the flyer. This records your intention only — nothing is paid on this form. '
                . 'After approval you invest through an SSI investor account (sign-up and KYC required).'];
                $why = ['key' => 'motivation', 'label' => 'Tell us briefly why you are applying', 'type' => 'textarea', 'required' => false, 'validation' => ['max_length' => 1500], 'section' => 'Programme'];
        $consent = ['key' => 'consent', 'label' => 'Confirmation', 'type' => 'checkbox', 'required' => true, 'section' => 'Confirmation',
            'help_text' => 'I confirm the information I have given is accurate, and I agree that SSI may contact me about this application.'];

        $specific = match ($programme) {
            'kids' => [
                ['key' => 'privacy_note', 'label' => 'About your children\'s details', 'type' => 'info', 'section' => 'Programme',
                    'help_text' => 'You are applying as the parent or guardian. Please do not enter your children\'s names or dates of birth here — the Registration Team will ask for anything it needs, securely, after review.'],
                ['key' => 'relationship', 'label' => 'Your relationship to the child(ren)', 'type' => 'select', 'options' => ['Parent', 'Guardian', 'Other family member'], 'required' => true, 'section' => 'Programme'],
                ['key' => 'children_count', 'label' => 'Number of children you are registering', 'type' => 'number', 'required' => true, 'validation' => ['min' => 1, 'max' => 10, 'integer' => true], 'section' => 'Programme'],
                ['key' => 'children_ages', 'label' => 'Age group(s) of the children', 'type' => 'multiselect', 'options' => ['Under 5', '5 – 9', '10 – 14', '15 – 17'], 'required' => true, 'section' => 'Programme'],
                ['key' => 'school_levels', 'label' => 'Current school level(s)', 'type' => 'multiselect', 'options' => ['Not yet in school', 'Nursery', 'Primary', 'Junior secondary', 'Senior secondary'], 'required' => false, 'section' => 'Programme'],
                $benefits(['Educational support and learning resources', 'School materials assistance', 'Academic rewards', 'More opportunities for a brighter future']),
            ],
            'family' => [
                ['key' => 'household_size', 'label' => 'Number of people in your household', 'type' => 'number', 'required' => true, 'validation' => ['min' => 1, 'max' => 30, 'integer' => true], 'section' => 'Programme'],
                $benefits(['Grocery support', 'Family welfare packages', 'Household essentials', 'Family health-service vouchers', 'Special seasonal assistance']),
            ],
            'business' => [
                ['key' => 'business_stage', 'label' => 'Which best describes you?', 'type' => 'radio', 'options' => ['Aspiring business owner', 'Small business', 'Medium business'], 'required' => true, 'section' => 'Programme'],
                ['key' => 'business_name', 'label' => 'Business name', 'type' => 'text', 'required' => false, 'section' => 'Programme',
                    'show_if' => ['field' => 'business_stage', 'op' => 'in', 'value' => ['Small business', 'Medium business']]],
                ['key' => 'business_sector', 'label' => 'Industry or sector', 'type' => 'text', 'required' => false, 'section' => 'Programme', 'placeholder' => 'e.g. retail, agriculture, fashion'],
                ['key' => 'years_operating', 'label' => 'How long has the business been operating?', 'type' => 'select', 'options' => ['Less than 1 year', '1 – 3 years', '3 – 5 years', 'More than 5 years'], 'required' => false, 'section' => 'Programme',
                    'show_if' => ['field' => 'business_stage', 'op' => 'in', 'value' => ['Small business', 'Medium business']]],
                ['key' => 'business_description', 'label' => 'Describe your business or business idea', 'type' => 'textarea', 'required' => true, 'validation' => ['max_length' => 1500], 'section' => 'Programme'],
                $benefits(['Business growth support', 'Marketing and advertising credits', 'Business development training', 'Branding support', 'Business equipment assistance']),
            ],
            'education' => [
                ['key' => 'education_level', 'label' => 'Your current level of study', 'type' => 'select', 'options' => ['Secondary school', 'Undergraduate', 'Postgraduate', 'Vocational / technical', 'Working professional', 'Not currently studying'], 'required' => true, 'section' => 'Programme'],
                ['key' => 'institution', 'label' => 'School or institution', 'type' => 'text', 'required' => false, 'section' => 'Programme'],
                ['key' => 'field_of_study', 'label' => 'Course or field of study', 'type' => 'text', 'required' => false, 'section' => 'Programme'],
                $benefits(['Tuition assistance', 'Online learning resources', 'Professional courses and training', 'Scholarship opportunities', 'Certification sponsorship']),
            ],
            'healthcare' => [
                ['key' => 'privacy_note', 'label' => 'Please keep medical details off this form', 'type' => 'info', 'section' => 'Programme',
                    'help_text' => 'Do not share medical conditions, diagnoses or health records here. If they are ever needed, the Registration Team will explain how to provide them securely.'],
                ['key' => 'coverage', 'label' => 'Who would the support be for?', 'type' => 'radio', 'options' => ['Just me', 'Me and my family'], 'required' => true, 'section' => 'Programme'],
                $benefits(['Medical assistance grants', 'Health screening vouchers', 'Health insurance support', 'Family medical support', 'Wellness and preventive care']),
            ],
        };

        return array_merge($contact, $specific, in_array($programme, ['kids', 'business'], true) ? [$amount] : [], [$why, $consent]);
    }
}
