<?php
// LOCATION: database/seeders/ProgrammeDemoSeeder.php
//
// DEVELOPMENT / DEMO fixtures for the five programme dashboards and the Applicant Portal, so they can be demonstrated and tested before the registration
// system exists. Refuses to run outside config('seeding.demo_environments'). Creates NO investor, wallet, ledger, transaction or KYC record.
// All addresses are @example.test and the password is a documented development value.
//
//   php artisan db:seed --class=ProgrammeDemoSeeder
//
// Sign-in (programme portal)   demo.kids@example.test / demo.family@ / demo.business@ / demo.education@ / demo.health@   -> approved
//                              demo.pending@example.test (submitted)      demo.rejected@example.test (rejected)
//                              demo.multi@example.test   (Kids approved + Business pending, ONE identity, two applications)
// Sign-in (applicant portal)   applicant.demo@example.test  /  applicant.pending@example.test
// Password for all:            Demo#Passw0rd

namespace Database\Seeders;

use App\Models\Applicant\ApplicantApplication;
use App\Models\Programme\{ProgrammeAnnouncement, ProgrammeBenefit, ProgrammeEnrolment, ProgrammeResource, ProgrammeTask};
use App\Models\User;
use App\Services\Applicant\ApplicantService;
use App\Services\Programme\ProgrammeService;
use App\Support\Programmes\ProgrammeCatalog as C;
use Illuminate\Database\Seeder;

class ProgrammeDemoSeeder extends Seeder
{
    public const PASSWORD = 'Demo#Passw0rd';

    public function run(): void
    {
        if (!app()->environment((array) config('seeding.demo_environments', []))) {
            $this->command?->error('ProgrammeDemoSeeder refused: demo data is only created in ' . implode('/', (array) config('seeding.demo_environments', [])) . ' environments.');
            return;
        }
        $this->call(ProgrammeCatalogSeeder::class);
        $svc = app(ProgrammeService::class);
        $actor = User::where('role', 'registration_lead')->first() ?? User::where('role', 'admin')->first();   // optional: used only to stamp decisions

        $approved = [
            ['demo.kids@example.test', 'Demo Guardian (Kids)', C::KIDS], ['demo.family@example.test', 'Demo Family', C::FAMILY], ['demo.business@example.test', 'Demo Business Owner', C::BUSINESS],
            ['demo.education@example.test', 'Demo Learner', C::EDUCATION], ['demo.health@example.test', 'Demo Wellness Participant', C::HEALTH], ['demo.multi@example.test', 'Demo Multi', C::KIDS],
        ];
        foreach ($approved as [$email, $name, $key]) {
            $e = $this->enrol($svc, $email, $name, $key);
            $e->forceFill(['status' => 'approved', 'decided_at' => now()])->save();
        }
        $multi = $this->enrol($svc, 'demo.multi@example.test', 'Demo Multi', C::BUSINESS);     // same identity, second programme, still pending
        $this->enrol($svc, 'demo.pending@example.test', 'Demo Pending', C::FAMILY);
        $this->enrol($svc, 'demo.rejected@example.test', 'Demo Rejected', C::HEALTH)->forceFill(['status' => 'rejected', 'decided_at' => now()])->save();

        foreach ($this->content() as $key => $c) {
            foreach ($c['tasks'] as [$title, $desc, $cat, $review]) {
                $t = ProgrammeTask::firstOrCreate(['programme_key' => $key, 'title' => $title], ['description' => $desc, 'category' => $cat, 'status' => 'published', 'requires_review' => $review, 'due_at' => null]);
                if ($actor) $svc->assignTask($t, ProgrammeEnrolment::where('programme_key', $key)->where('status', 'approved')->pluck('id')->all(), $actor);
                else foreach (ProgrammeEnrolment::where('programme_key', $key)->where('status', 'approved')->get() as $e) \App\Models\Programme\ProgrammeTaskAssignment::firstOrCreate(['task_id' => $t->id, 'enrolment_id' => $e->id], ['status' => 'assigned']);
            }
            ProgrammeAnnouncement::firstOrCreate(['programme_key' => $key, 'title' => $c['announcement'][0]], ['body' => $c['announcement'][1], 'is_published' => true, 'published_at' => now()]);
            foreach ($c['resources'] as [$title, $desc, $kind]) {
                ProgrammeResource::firstOrCreate(['programme_key' => $key, 'title' => $title], ['description' => $desc, 'kind' => $kind, 'url' => 'https://example.test/resources/' . str($title)->slug(), 'is_published' => true]);
            }
            ProgrammeBenefit::where('programme_key', $key)->whereNull('information')->update(['information' => 'Programme information only. Eligibility, approval and fulfilment are decided by authorised SSI staff once the rules are confirmed by Management.']);
        }

        // ── Applicant Portal fixtures ─────────────────────────────────────────────────────────────────────────────────────────────────────
        $ap = app(ApplicantService::class);
        if (!ApplicantApplication::where('reference', '!=', '')->whereHas('account', fn ($q) => $q->where('email', 'applicant.demo@example.test'))->exists()) {
            $profile = ['personal' => ['full_name' => 'Demo Applicant', 'date_of_birth' => '1995-04-12'], 'contact' => ['phone' => '+234 800 000 0000', 'city' => 'Lagos'],
                'education' => ['highest_qualification' => 'BSc Computer Science', 'institution' => 'Demo University'], 'professional' => ['current_role' => 'Analyst', 'years_experience' => '4']];
            $a = $ap->createApplication(['email' => 'applicant.demo@example.test', 'full_name' => 'Demo Applicant', 'password' => self::PASSWORD], 'Customer Support Department', null, $profile);
            if ($actor) {
                $ap->transition($a, 'under_review', $actor, 'Your application is being reviewed.');
                $ap->requestChange($a->fresh(), 'document', ['cv'], 'Please upload an updated CV.', $actor);
                $ap->message($a->fresh(), 'staff', $actor, 'Hello, please send your updated CV when you can.', 'Welcome');
            }
            $ap->createApplication(['email' => 'applicant.pending@example.test', 'full_name' => 'Pending Applicant', 'password' => self::PASSWORD], 'Marketing Department', null, ['contact' => ['phone' => '+234 800 000 0001']]);
        }
        $this->command?->info('Programme + applicant demo fixtures ready. Password: ' . self::PASSWORD);
    }

    private function enrol(ProgrammeService $svc, string $email, string $name, string $key): ProgrammeEnrolment
    {
        $existing = ProgrammeEnrolment::where('programme_key', $key)->whereHas('participant', fn ($q) => $q->where('email', $email))->first();
        return $existing ?? $svc->createEnrolment(['email' => $email, 'full_name' => $name, 'password' => self::PASSWORD], $key);
    }

    /** Illustrative demo content only. No amounts, thresholds or guarantees. */
    private function content(): array
    {
        return [
            C::KIDS => ['tasks' => [['Reading hour: choose a book together', 'Read together for 20 minutes and note the title.', 'learning', true], ['Back-to-school checklist', 'Review the checklist with your child.', 'activity', false]],
                'announcement' => ['Welcome to Kids Future', 'Tasks and resources will appear here as they are published.'], 'resources' => [['Learning resources starter pack', 'Printable reading and number activities.', 'document']]],
            C::FAMILY => ['tasks' => [['Household needs overview', 'Tell us about your household priorities.', 'activity', true]],
                'announcement' => ['Seasonal assistance updates', 'Any seasonal assistance will be announced here once confirmed.'], 'resources' => [['Family budgeting basics', 'A short guide to planning household spending.', 'document']]],
            C::BUSINESS => ['tasks' => [['Business profile review', 'Review your business profile summary.', 'business', true], ['Complete the marketing basics module', 'Finish the introductory module.', 'training', false]],
                'announcement' => ['Business training schedule', 'Training sessions will be announced here.'], 'resources' => [['Branding fundamentals', 'An introduction to brand basics for small businesses.', 'video']]],
            C::EDUCATION => ['tasks' => [['Study plan', 'Write a short study plan for the next term.', 'learning', true], ['Quiz: study skills', 'A short study-skills quiz.', 'quiz', false]],
                'announcement' => ['Scholarship information', 'Scholarship opportunities will be listed here once published.'], 'resources' => [['Online learning guide', 'How to get the most from online courses.', 'link']]],
            C::HEALTH => ['tasks' => [['Wellness habits survey', 'A short, optional wellness survey (no medical records).', 'survey', false]],
                'announcement' => ['Preventive care reminders', 'General preventive-care information will appear here.'], 'resources' => [['Preventive care basics', 'General wellness information.', 'document']]],
        ];
    }
}
