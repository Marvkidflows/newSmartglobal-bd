<?php
// LOCATION: tests/Feature/Programme/ProgrammeInvestmentPathTest.php   (NEW — 2027 flyers, 3 Dec 2026)
// Kids Future + Business Benefits 2027: investment $100 – $6,000. The programme dashboard SHOWS where to invest (flyer range, the linked existing
// plan, the investor sign-up + KYC path) but never holds money: no wallet, deposit, ledger or transaction is created from the programme side.

namespace Tests\Feature\Programme;

use App\Models\InvestmentPlan;
use App\Models\Programme\ProgrammeBenefit;
use Database\Seeders\ProgrammeCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProgrammeInvestmentPathTest extends ProgrammeTestCase
{
    private function moneyRowCounts(): array
    {
        return collect(['deposits', 'transactions', 'wallets', 'investment_accounts', 'investments', 'ledger_entries'])
            ->filter(fn ($t) => Schema::hasTable($t))->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    }

    public function test_kids_and_business_show_the_flyer_range_and_the_kyc_path_without_any_money_tables(): void
    {
        $before = $this->moneyRowCounts();
        foreach (['kids_future' => 'k@example.test', 'business_benefits' => 'b@example.test'] as $key => $email) {
            $e = $this->enrol($email, $key);
            $inv = $this->asParticipant($e)->getJson($this->url($e))->assertOk()->json('programme.investment');
            $this->assertSame(['min' => 100, 'max' => 6000, 'currency' => 'USD'], $inv['flyer_range']);
            $this->assertNull($inv['plan'], 'no plan until Management links one');
            $this->assertSame(['investor_account', 'kyc'], $inv['requires']);
        }
        $f = $this->enrol('f@example.test', 'family_benefits');
        $this->assertNull($this->asParticipant($f)->getJson($this->url($f))->assertOk()->json('programme.investment'), 'no investment shown where no flyer advertises one');
        $this->assertSame($before, $this->moneyRowCounts());
    }

    public function test_management_links_an_existing_active_plan_and_only_that_plan_is_offered(): void
    {
        $plan = InvestmentPlan::create(['name' => 'Kids Future 2027', 'min_amount' => 100, 'max_amount' => 6000, 'status' => 'active']);
        $this->asStaff($this->admin)->putJson('/api/programmes/staff/settings/kids_future', ['features' => ['investment_plan_id' => 999999]])->assertStatus(422);
        $this->asStaff($this->admin)->putJson('/api/programmes/staff/settings/kids_future', ['features' => ['investment_plan_id' => $plan->id]])->assertOk();

        $e = $this->enrol('k@example.test', 'kids_future');
        $p = $this->asParticipant($e)->getJson($this->url($e))->assertOk()->json('programme.investment.plan');
        $this->assertSame($plan->id, $p['id']);
        $this->assertEquals(100, $p['min_amount']);
        $this->assertEquals(6000, $p['max_amount']);

        $plan->update(['status' => 'inactive']);
        $this->assertNull($this->asParticipant($e)->getJson($this->url($e))->json('programme.investment.plan'), 'an inactive plan is never offered');
    }

    public function test_a_lead_picks_the_plan_by_name_from_the_active_plans_management_created(): void
    {
        $kids = InvestmentPlan::create(['name' => 'Kids Future 2027', 'min_amount' => 100, 'max_amount' => 6000, 'status' => 'active']);
        InvestmentPlan::create(['name' => 'Old plan', 'min_amount' => 50, 'max_amount' => 500, 'status' => 'inactive']);

        $r = $this->asStaff($this->lead)->getJson('/api/programmes/staff/investment-plans')->assertOk();
        $this->assertSame(['Kids Future 2027'], collect($r->json('plans'))->pluck('name')->all(), 'only ACTIVE plans are offered');
        $this->assertSame($kids->id, $r->json('plans.0.id'));
        $this->assertNull($r->json('linked.kids_future'));

        $this->asStaff($this->lead)->putJson('/api/programmes/staff/settings/kids_future', ['features' => ['investment_plan_id' => $kids->id]])->assertOk();
        $this->assertSame($kids->id, $this->asStaff($this->lead)->getJson('/api/programmes/staff/investment-plans')->json('linked.kids_future'));

        // Registration Officers manage programmes like Leads (4 Dec 2026); nobody outside the Registration Team / Management can list plans here.
        $this->app['auth']->forgetGuards();
        $this->asStaff($this->member)->getJson('/api/programmes/staff/investment-plans')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->asStaff($this->financial)->getJson('/api/programmes/staff/investment-plans')->assertStatus(403);
    }

    public function test_the_2027_kids_flyer_benefits_replace_the_old_ones_without_losing_history(): void
    {
        // Simulate a database seeded from the November flyer, then re-seed from the 2027 catalog.
        ProgrammeBenefit::firstOrCreate(['programme_key' => 'kids_future', 'benefit_key' => 'back_to_school'], ['title' => 'Back-to-School Support', 'advertised_on_flyer' => true, 'rules_active' => false]);
        ProgrammeBenefit::where('programme_key', 'kids_future')->where('benefit_key', 'and_more')->update(['title' => 'And More…']);
        $this->seed(ProgrammeCatalogSeeder::class);

        $this->assertFalse((bool) ProgrammeBenefit::where('programme_key', 'kids_future')->where('benefit_key', 'back_to_school')->value('advertised_on_flyer'));
        $e = $this->enrol('k@example.test', 'kids_future');
        $titles = collect($this->asParticipant($e)->getJson($this->url($e, 'benefits'))->assertOk()->json('benefits'))->pluck('title')->all();
        $this->assertContains('More Opportunities for a Brighter Future', $titles);
        $this->assertNotContains('Back-to-School Support', $titles);
        $this->assertCount(4, $titles);
    }
}
