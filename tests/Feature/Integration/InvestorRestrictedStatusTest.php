<?php
// Investor account statuses: active | suspended | frozen | restricted (+ deactivated closure, legacy inactive). Enforcement, audit,
// Management-only authority, Financial Team visibility and what the investor is told.

namespace Tests\Feature\Integration;

use App\Models\AccountStatusChange;
use App\Notifications\AccountStatusNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Rank\FinancialTestCase;

class InvestorRestrictedStatusTest extends FinancialTestCase
{
    use RefreshDatabase;

    private function as($user, string $method, string $uri, array $body = [])
    {
        $this->app['auth']->forgetGuards();
        return $this->actingAs($user, 'sanctum')->json($method, $uri, $body);
    }

    public function test_management_restricts_with_a_reason_and_every_detail_is_audited(): void
    {
        Notification::fake();
        $u = $this->investor();

        $this->as($this->admin, 'POST', "/api/admin/users/{$u->id}/restrict")->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->as($this->admin, 'POST', "/api/admin/users/{$u->id}/restrict", ['reason' => 'Source of funds review'])->assertOk()->assertJsonPath('status', 'restricted');

        $this->assertSame('restricted', $u->fresh()->status);
        $c = AccountStatusChange::where('user_id', $u->id)->sole();
        $this->assertSame([$this->admin->id, 'active', 'restricted', 'restrict', 'Source of funds review'], [$c->actor_id, $c->previous_status, $c->new_status, $c->action, $c->reason]);
        $this->assertNotNull($c->created_at);
        Notification::assertSentTo($u, AccountStatusNotification::class);
    }

    public function test_the_financial_team_cannot_change_status_but_can_see_the_restriction(): void
    {
        $u = $this->investor();
        $this->as($this->fin, 'POST', "/api/admin/users/{$u->id}/restrict", ['reason' => 'trying'])->assertStatus(403);
        $this->assertSame('active', $u->fresh()->status);

        $u->forceFill(['status' => 'restricted'])->save();
        $r = $this->as($this->fin, 'GET', "/api/financial/investors/{$u->id}")->assertOk();
        $r->assertJsonPath('account_restrictions.status', 'restricted');
        $this->assertContains('withdrawals', $r->json('account_restrictions.restrictions'));
    }

    public function test_restricted_blocks_withdrawals_and_investments_but_not_deposits_or_profile(): void
    {
        $u = $this->investor();
        $u->forceFill(['status' => 'restricted'])->save();

        $this->as($u, 'POST', '/api/investor-investment/investor/withdrawals', ['amount' => 10])->assertStatus(403)->assertJsonPath('code', 'account_restricted');
        $this->as($u, 'POST', '/api/investor-investment/investor/investments', ['amount' => 10])->assertStatus(403)->assertJsonPath('code', 'account_restricted');
        $this->as($u, 'POST', '/api/investor-investment/investor/withdrawal-pin', ['pin' => '1234'])->assertStatus(403);

        // Not blocked by the status middleware (the controller may still validate the body).
        $this->assertNotSame('account_restricted', $this->as($u, 'POST', '/api/investor-investment/investor/deposits/initiate', [])->json('code'));
        $this->assertNotSame('account_restricted', $this->as($u, 'PUT', '/api/investor-investment/investor/profile', [])->json('code'));
        // Reads stay available.
        $this->as($u, 'GET', '/api/user')->assertOk()->assertJsonPath('account_restrictions.status', 'restricted');
    }

    public function test_existing_suspended_and_frozen_rules_are_unchanged(): void
    {
        $u = $this->investor();
        $u->forceFill(['status' => 'frozen'])->save();
        $this->as($u, 'POST', '/api/investor-investment/investor/deposits/initiate', [])->assertStatus(403)->assertJsonPath('status', 'frozen');
        $this->assertNotSame('account_frozen', $this->as($u, 'PUT', '/api/investor-investment/investor/profile', [])->json('code'));

        $u->forceFill(['status' => 'suspended'])->save();
        $this->as($u, 'PUT', '/api/investor-investment/investor/profile', [])->assertStatus(403)->assertJsonPath('status', 'suspended');
    }

    public function test_legacy_inactive_fails_safe_and_can_no_longer_be_assigned(): void
    {
        $u = $this->investor();
        $this->as($this->admin, 'PUT', "/api/admin/users/{$u->id}", ['status' => 'inactive'])->assertStatus(422);

        $u->forceFill(['status' => 'inactive'])->save();   // an existing legacy row stays valid…
        $this->as($u, 'POST', '/api/investor-investment/investor/deposits/initiate', [])->assertStatus(403);   // …and is enforced like suspended
    }

    public function test_status_set_through_update_is_audited_and_unrestrict_only_lifts_a_restriction(): void
    {
        $u = $this->investor();
        $this->as($this->admin, 'PUT', "/api/admin/users/{$u->id}", ['status' => 'restricted', 'status_reason' => 'Docs pending'])->assertOk();
        $this->assertSame('Docs pending', AccountStatusChange::where('user_id', $u->id)->latest('id')->first()->reason);

        $this->as($this->admin, 'POST', "/api/admin/users/{$u->id}/unrestrict", ['reason' => 'Docs received'])->assertOk();
        $this->assertSame('active', $u->fresh()->status);
        $this->as($this->admin, 'POST', "/api/admin/users/{$u->id}/unrestrict", ['reason' => 'again'])->assertStatus(422);

        $u->forceFill(['status' => 'frozen'])->save();
        $this->as($this->admin, 'POST', "/api/admin/users/{$u->id}/restrict", ['reason' => 'x reason'])->assertStatus(422);   // only from active
        $this->as($this->admin, 'GET', "/api/admin/users/{$u->id}/status-history")->assertOk()->assertJsonCount(2, 'history');   // update->restricted, unrestrict (the forceFill above is not an action)
    }

    public function test_freeze_through_the_balance_endpoint_is_also_audited(): void
    {
        $u = $this->investor();
        $r = $this->as($this->admin, 'POST', "/api/admin/users/{$u->id}/balance", ['type' => 'freeze', 'reason' => 'Fraud check']);
        if ($r->status() === 200) {
            $this->assertSame('freeze', AccountStatusChange::where('user_id', $u->id)->sole()->action);
        } else {
            $this->assertSame(202, $r->status());   // second approver required: nothing changed yet, so nothing is audited as a status change
            $this->assertSame(0, AccountStatusChange::count());
        }
    }
}
