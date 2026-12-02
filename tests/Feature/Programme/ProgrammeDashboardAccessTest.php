<?php
// LOCATION: tests/Feature/Programme/ProgrammeDashboardAccessTest.php
// Covers: five programme routes, flyer per programme, application->programme association, approved / pending / rejected / closed access,
// multiple applications under one e-mail, cross-programme and cross-participant access, URL parameters never choosing the programme.
// STATUS: written, NOT EXECUTED.

namespace Tests\Feature\Programme;

use App\Models\Programme\{ProgrammeEnrolment, ProgrammeParticipant};
use App\Support\Programmes\ProgrammeCatalog;
use InvalidArgumentException;

class ProgrammeDashboardAccessTest extends ProgrammeTestCase
{
    public function test_each_of_the_five_programmes_resolves_its_own_enrolment_and_flyer(): void
    {
        foreach (ProgrammeCatalog::keys() as $i => $key) {
            $e = $this->enrol("p{$i}@example.test", $key);
            $this->asParticipant($e)->getJson("/api/programme-portal/by-programme/{$key}")->assertOk()->assertJsonPath('enrolment.programme_key', $key);
            $res = $this->getJson($this->url($e))->assertOk();
            $res->assertJsonPath('programme.key', $key)->assertJsonPath('programme.flyer', "/programmes/{$key}.jpg")->assertJsonPath('access', 'full');
        }
        $this->assertSame(['kids_future', 'family_benefits', 'business_benefits', 'education_scholarship', 'healthcare_support'], ProgrammeCatalog::keys());
    }

    public function test_flyer_files_exist_in_the_frontend_contract(): void
    {
        foreach (ProgrammeCatalog::all() as $key => $c) $this->assertSame("/programmes/{$key}.jpg", $c['flyer']);   // frontend ships public/programmes/{key}.jpg
    }

    public function test_the_programme_comes_from_the_stored_application_not_the_url(): void
    {
        $kids = $this->enrol('a@example.test', 'kids_future');
        $this->asParticipant($kids)->getJson($this->url($kids) . '?programme_key=business_benefits&programme=business_benefits')->assertOk()->assertJsonPath('programme.key', 'kids_future');
        $this->expectException(\LogicException::class);
        $kids->forceFill(['programme_key' => 'business_benefits'])->save();   // an application can never be moved to another programme
    }

    public function test_a_kids_participant_cannot_open_the_business_dashboard(): void
    {
        $kids = $this->enrol('a@example.test', 'kids_future');
        $biz = $this->enrol('b@example.test', 'business_benefits');
        $this->asParticipant($kids)->getJson("/api/programme-portal/by-programme/business_benefits")->assertNotFound();
        $this->getJson($this->url($biz, 'tasks'))->assertNotFound();           // someone else's reference is indistinguishable from a missing one
        $this->getJson($this->url($biz))->assertNotFound();
    }

    public function test_pending_applicant_sees_status_only(): void
    {
        foreach (['submitted', 'under_review', 'pending_information'] as $s) {
            $e = $this->enrol("{$s}@example.test", 'family_benefits', $s);
            $this->asParticipant($e)->getJson($this->url($e))->assertOk()->assertJsonPath('access', 'application_only')->assertJsonMissingPath('counts');
            foreach (['tasks', 'benefits', 'announcements', 'resources', 'activity', 'support', 'profile'] as $p) {
                $this->getJson($this->url($e, $p))->assertForbidden()->assertJsonPath('code', 'enrolment_not_approved');
            }
        }
    }

    public function test_rejected_and_closed_applications_lose_participation_access(): void
    {
        foreach (['rejected', 'closed'] as $s) {
            $e = $this->enrol("{$s}@example.test", 'healthcare_support', $s);
            $this->asParticipant($e)->getJson($this->url($e))->assertOk()->assertJsonPath('access', 'none');
            $this->getJson($this->url($e, 'tasks'))->assertForbidden()->assertJsonPath('code', 'enrolment_closed');
        }
    }

    public function test_one_email_can_hold_applications_for_several_programmes_each_judged_separately(): void
    {
        $kids = $this->enrol('multi@example.test', 'kids_future', 'approved');
        $biz  = $this->svc->createEnrolment(['email' => 'MULTI@example.test', 'full_name' => 'Multi', 'password' => 'x'], 'business_benefits');
        $this->assertSame(1, ProgrammeParticipant::where('email', 'multi@example.test')->count());
        $this->assertSame(2, ProgrammeEnrolment::where('participant_id', $kids->participant_id)->count());
        $this->asParticipant($kids)->getJson('/api/programme-portal/enrolments')->assertOk()->assertJsonCount(2, 'enrolments');
        $this->getJson($this->url($kids, 'tasks'))->assertOk();                                   // approved programme: open
        $this->getJson($this->url($biz->fresh(), 'tasks'))->assertForbidden();                    // pending programme: still restricted
        $this->assertNotSame($kids->reference, $biz->reference);
    }

    public function test_a_second_application_for_the_same_programme_is_refused(): void
    {
        $this->enrol('dup@example.test', 'kids_future');
        $this->expectException(InvalidArgumentException::class);
        $this->svc->createEnrolment(['email' => 'dup@example.test', 'full_name' => 'D'], 'kids_future');
    }

    public function test_unknown_programme_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->svc->createEnrolment(['email' => 'x@example.test', 'full_name' => 'X'], 'not_a_programme');
    }

    public function test_investor_staff_and_applicant_tokens_cannot_use_the_participant_api(): void
    {
        $e = $this->enrol('a@example.test', 'kids_future');
        foreach ([$this->investor, $this->lead, $this->admin, $this->financial] as $u) {
            $this->asStaff($u)->getJson($this->url($e))->assertForbidden();
            $this->getJson('/api/programme-portal/enrolments')->assertForbidden();
        }
    }

    public function test_a_participant_token_is_refused_by_every_existing_role_gate(): void
    {
        $e = $this->enrol('a@example.test', 'kids_future');
        $this->asParticipant($e);
        foreach (['/api/registration/dashboard', '/api/investor-investment/dashboard', '/api/investor-investment/investor/profile', '/api/programmes/staff/summary'] as $path) {
            $this->assertContains($this->getJson($path)->getStatusCode(), [401, 403], $path);
        }
    }

    public function test_programme_participation_never_creates_investor_wallet_ledger_or_transaction_rows(): void
    {
        $before = [\App\Models\User::count(), \App\Models\WalletLedgerEntry::count(), \App\Models\Transaction::count(), \App\Models\InvestmentAccount::count()];
        foreach (ProgrammeCatalog::keys() as $i => $k) $this->enrol("n{$i}@example.test", $k);
        $this->assertSame($before, [\App\Models\User::count(), \App\Models\WalletLedgerEntry::count(), \App\Models\Transaction::count(), \App\Models\InvestmentAccount::count()]);
    }

    public function test_login_issues_a_participant_only_token(): void
    {
        $this->enrol('login@example.test', 'kids_future');
        $res = $this->postJson('/api/programme-portal/login', ['email' => 'login@example.test', 'password' => 'Passw0rd!x'])->assertOk();
        $this->assertNotEmpty($res->json('token'));
        $this->postJson('/api/programme-portal/login', ['email' => 'login@example.test', 'password' => 'wrong'])->assertStatus(401);
        // The same credentials do NOT work on the investor login: no `users` row exists for this person.
        $this->postJson('/api/login', ['email' => 'login@example.test', 'password' => 'Passw0rd!x'])->assertStatus(401);
    }

    public function test_suspended_participant_is_refused(): void
    {
        $e = $this->enrol('s@example.test', 'kids_future');
        $e->participant->forceFill(['status' => 'suspended'])->save();
        $this->asParticipant($e)->getJson($this->url($e))->assertForbidden();
    }
}
