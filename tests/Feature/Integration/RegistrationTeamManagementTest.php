<?php
// Workflow 5: Management manages Registration Team officers; officers see read-only referral activity (no amounts).

namespace Tests\Feature\Integration;

use App\Models\AccountStatusChange;
use App\Models\Referral;
use App\Models\RegistrationFormSubmission;
use App\Models\StaffManagementLog;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Forms\FormsTestCase;

class RegistrationTeamManagementTest extends FormsTestCase
{
    public function test_management_creates_and_invites_an_officer_and_it_is_audited(): void
    {
        Notification::fake();
        $this->asUser($this->admin)->postJson('/api/admin/registration-team', ['name' => 'New Officer', 'email' => 'officer@example.test', 'role' => 'registration_member'])
            ->assertCreated()->assertJsonPath('user.role', 'registration_member');

        $u = User::where('email', 'officer@example.test')->sole();
        $this->assertSame(['registration_member', 'active'], [$u->role, $u->status]);
        $this->assertEqualsCanonicalizing(['created', 'invited'], StaffManagementLog::where('target_user_id', $u->id)->pluck('action')->all());
    }

    public function test_only_management_can_manage_staff_and_only_registration_roles_can_be_managed(): void
    {
        foreach ([$this->lead, $this->member, $this->financial] as $who) {
            $this->asUser($who)->postJson('/api/admin/registration-team', ['name' => 'X', 'email' => 'x' . $who->id . '@example.test', 'role' => 'registration_lead'])->assertStatus(403);
        }
        $this->asUser($this->admin)->postJson('/api/admin/registration-team', ['name' => 'X', 'email' => 'y@example.test', 'role' => 'admin'])->assertStatus(422);
        $this->asUser($this->admin)->postJson("/api/admin/registration-team/{$this->financial->id}/status", ['status' => 'suspended', 'reason' => 'nope'])->assertNotFound();
        $this->asUser($this->admin)->patchJson("/api/admin/registration-team/{$this->investor->id}/role", ['role' => 'registration_lead', 'reason' => 'nope'])->assertNotFound();
        $this->assertSame('investor', $this->investor->fresh()->role);
    }

    public function test_suspending_an_officer_is_audited_and_their_open_work_can_be_reassigned(): void
    {
        $this->apply($this->publishedForm(), $this->validAnswers())->assertCreated();
        $s = RegistrationFormSubmission::latest('id')->firstOrFail();
        $this->asUser($this->member)->postJson("/api/registration/form-applications/{$s->id}/assign", ['assigned_to' => $this->member->id])->assertOk();

        $this->asUser($this->admin)->getJson('/api/admin/registration-team')->assertOk()
            ->assertJsonFragment(['id' => $this->member->id, 'open_applications' => 1]);

        $this->asUser($this->admin)->postJson("/api/admin/registration-team/{$this->member->id}/status", ['status' => 'suspended', 'reason' => 'Leave of absence'])
            ->assertOk()->assertJsonPath('open_applications', 1);
        $this->assertSame('suspended', $this->member->fresh()->status);
        $this->assertSame('Leave of absence', AccountStatusChange::where('user_id', $this->member->id)->sole()->reason);

        $this->app['auth']->forgetGuards();
        $this->asUser($this->member->fresh())->getJson('/api/registration/form-applications')->assertStatus(403);   // suspended staff are refused

        $this->app['auth']->forgetGuards();
        $this->asUser($this->admin)->postJson("/api/admin/registration-team/{$this->member->id}/reassign", ['to_user_id' => $this->lead->id, 'reason' => 'Cover while away'])
            ->assertOk()->assertJsonPath('moved', 1);
        $this->assertSame($this->lead->id, $s->fresh()->assigned_to);
        $this->asUser($this->admin)->getJson("/api/admin/registration-team/{$this->member->id}/activity")->assertOk()->assertJsonStructure(['assigned', 'actions', 'management_history']);
        $this->asUser($this->admin)->getJson('/api/admin/registration-team-audit')->assertOk()->assertJsonFragment(['action' => 'applications_reassigned']);
    }

    public function test_registration_team_sees_referral_activity_without_amounts(): void
    {
        $referred = User::factory()->create(['role' => 'investor', 'status' => 'active']);
        Referral::create(['referrer_id' => $this->investor->id, 'referred_id' => $referred->id, 'bonus_amount' => 25, 'status' => 'pending']);

        $r = $this->asUser($this->member)->getJson('/api/registration/referral-activity')->assertOk()->assertJsonCount(1, 'data');
        $this->assertStringNotContainsString('bonus', $r->getContent());
        $this->assertStringNotContainsString('balance', $r->getContent());
        $this->app['auth']->forgetGuards();
        $this->asUser($this->investor)->getJson('/api/registration/referral-activity')->assertStatus(403);
    }

    /**
     * Management changes an officer's role in Admin -> Registration Staff; it is audited and the new permissions apply on the next request.
     * Since 4 Dec 2026 Officers and Leads share programme and publishing permissions; the coordination abilities (archive a form, assign
     * applications to others, export) remain Lead-only, so archiving is used to prove the change takes effect.
     */
    public function test_management_changes_an_officers_role_and_the_new_permissions_apply_immediately(): void
    {
        $officer = User::factory()->create(['role' => 'registration_member', 'status' => 'active', 'name' => 'Promoted Officer']);
        $archive = fn ($form) => $this->postJson("/api/registration/forms/{$form->id}/archive", ['reason' => 'Old campaign']);

        $this->asUser($officer); $archive($this->makeForm())->assertStatus(403);

        // A reason is required; an unknown role is refused; a Lead cannot change roles.
        $this->app['auth']->forgetGuards();
        $this->asUser($this->admin)->patchJson("/api/admin/registration-team/{$officer->id}/role", ['role' => 'registration_lead'])->assertStatus(422);
        $this->asUser($this->admin)->patchJson("/api/admin/registration-team/{$officer->id}/role", ['role' => 'admin', 'reason' => 'Promotion'])->assertStatus(422);
        $this->app['auth']->forgetGuards();
        $this->asUser($this->lead)->patchJson("/api/admin/registration-team/{$officer->id}/role", ['role' => 'registration_lead', 'reason' => 'Promotion'])->assertStatus(403);
        $this->assertSame('registration_member', $officer->fresh()->role);

        // Management promotes the Officer to Lead: saved and audited.
        $this->app['auth']->forgetGuards();
        $this->asUser($this->admin)->patchJson("/api/admin/registration-team/{$officer->id}/role", ['role' => 'registration_lead', 'reason' => 'Promotion to Team Lead'])
            ->assertOk()->assertJsonPath('role', 'registration_lead');
        $this->assertSame('registration_lead', $officer->fresh()->role);
        $log = StaffManagementLog::where('target_user_id', $officer->id)->where('action', 'role_changed')->latest('id')->first();
        $this->assertNotNull($log, 'the change is in the staff audit log');
        $this->assertSame($this->admin->id, $log->actor_id);
        $this->assertSame('Promotion to Team Lead', $log->reason);
        $this->assertSame(['from' => 'registration_member', 'to' => 'registration_lead'], $log->details);

        // The new permissions apply straight away, and are removed again when Management changes the role back.
        $this->app['auth']->forgetGuards();
        $this->asUser($officer->fresh()); $archive($this->makeForm())->assertOk();
        $this->app['auth']->forgetGuards();
        $this->asUser($this->admin)->patchJson("/api/admin/registration-team/{$officer->id}/role", ['role' => 'registration_member', 'reason' => 'Back to officer'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->asUser($officer->fresh()); $archive($this->makeForm())->assertStatus(403);
    }
}
