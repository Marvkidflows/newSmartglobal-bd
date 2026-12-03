<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\TelegramWebhookController;
// Auth
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\EmailVerificationController;

// Shared
use App\Http\Controllers\MessageController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\DevRequestController;
use App\Http\Controllers\StaffMessageController;

// MarvFlow Team Dashboard
use App\Http\Controllers\Marvflow\MarvflowDashboardController;
use App\Http\Controllers\Marvflow\MarvflowRequestController;
use App\Http\Controllers\Marvflow\MarvflowTeamController;
use App\Http\Controllers\Marvflow\MarvflowProfileController;
use App\Http\Controllers\Marvflow\MarvflowMessageController;
use App\Http\Controllers\MarvflowInboxController;
use App\Http\Middleware\EnsureMessagingAccountActive;

// Admin
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminInvestmentPlanController;
use App\Http\Controllers\Admin\AdminDepositController;
use App\Http\Controllers\Admin\AdminWithdrawalController;
use App\Http\Controllers\Admin\AdminAnnouncementController;
use App\Http\Controllers\Admin\AdminAnalyticsController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\RankManagementController;
use App\Http\Controllers\Admin\RankCriteriaController;
use App\Http\Controllers\Admin\RankEvaluationRunController;
use App\Http\Controllers\Admin\RankApprovalController;
use App\Http\Controllers\Admin\RankAdditionalCriteriaController;
use App\Http\Controllers\Admin\RankStandingController;
use App\Http\Controllers\Investor\InvestorRankController;
use App\Http\Controllers\Investor\InvestorBenefitController;
use App\Http\Controllers\Admin\RankBenefitController;
use App\Http\Controllers\Admin\LoanAdminController;
use App\Http\Controllers\Admin\AdminInvestmentController;
use App\Http\Controllers\Admin\AdminEmailVerificationController;
use App\Http\Controllers\Admin\AdminSectorController;
use App\Http\Controllers\Admin\AdminGlobalManagementController;
use App\Http\Controllers\Admin\AdminKycController;
use App\Http\Controllers\Registration\RegistrationTrackingController;
use App\Http\Controllers\Registration\RegistrationDashboardController;
use App\Http\Controllers\Registration\RegistrationApplicationController;
use App\Http\Controllers\Admin\AdminEmailController;
use App\Http\Controllers\Admin\AdminTaskController;
use App\Http\Controllers\Admin\AdminTaskTypeController;
use App\Http\Controllers\Investor\InvestorEmailController;
use App\Http\Controllers\Investor\InvestorTaskController;
 
// Investor
use App\Http\Controllers\Investor\InvestorDashboardController;
use App\Http\Controllers\Investor\InvestorInvestmentController;
use App\Http\Controllers\Investor\InvestorDepositController;
use App\Http\Controllers\Investor\InvestorWithdrawalController;
use App\Http\Controllers\Investor\InvestorReferralController;
use App\Http\Controllers\Investor\InvestorProfileController;
use App\Http\Controllers\Investor\InvestorAnnouncementController;
use App\Http\Controllers\Investor\WithdrawalPinController;

// Financial Team
use App\Http\Controllers\Financial\FinancialInvestorController;
use App\Http\Controllers\Financial\CurrencyVerificationController;
use App\Http\Controllers\Financial\CurrencyPolicyController;
use App\Http\Controllers\Financial\FinancialTransactionController;
use App\Http\Controllers\Financial\FinancialMessageController;
use App\Http\Controllers\Financial\FinancialNoticeController;
use App\Http\Controllers\Financial\FinancialEmailController;

/*
|--------------------------------------------------------------------------
| PUBLIC AUTH
|--------------------------------------------------------------------------
| Phase 13 security fix: none of these had any rate limiting before —
| login had no lockout at all (unlike OTP verification, which already
| had its own attempt cap), and forgot-password could be used to spam a
| victim's inbox with reset emails at unlimited rate. Throttle keys
| default to requester IP; limits are intentionally generous enough not
| to lock out someone who mistypes their password a couple of times.
|--------------------------------------------------------------------------
*/
Route::post('/register/stage1', [RegisterController::class, 'submitStage1'])->middleware('throttle:10,1');
// Task 2 security correction: resuming an unfinished registration requires the emailed one-time code (see RegistrationResumeService).
Route::post('/register/verify',        [RegisterController::class, 'verify'])->middleware('throttle:10,1');          // prove email control, then create / resume the account
Route::post('/register/resume/verify', [RegisterController::class, 'verify'])->middleware('throttle:10,1');          // kept for compatibility (same handler)
// Task 5: write-only referral-link visit beacon (throttled; identical response for unknown codes).
Route::post('/referrals/visit', [\App\Http\Controllers\PublicReferralController::class, 'visit'])->middleware('throttle:30,1');
// Task 2 — registration tracking (public). Off unless enabled in config; stores nothing without the visitor's consent.
Route::get('/public/registration-tracking/notice', [RegistrationTrackingController::class, 'notice'])->middleware('throttle:60,1');
Route::post('/public/registration-tracking/visit', [RegistrationTrackingController::class, 'visit'])->middleware('throttle:30,1');
Route::get('/privacy-policy', [\App\Http\Controllers\PrivacyPolicyController::class, 'show'])->middleware('throttle:60,1');
Route::post('/login',           [LoginController::class, 'login'])->middleware('throttle:8,1');
Route::post('/forgot-password', [PasswordResetController::class, 'forgotPassword'])->middleware('throttle:3,1');
Route::post('/reset-password', [PasswordResetController::class, 'resetPassword'])->middleware('throttle:5,1');
 Route::post('/public/contact-support', [MessageController::class, 'publicContactSupport'])->middleware('throttle:5,1');

/*
|--------------------------------------------------------------------------
| MARKET INFORMATION (Phase 3) — public, read-only. No trade execution
| lives behind these routes; see MarketController's header comment.
| Throttled separately from the general API since it fans out to a
| third-party provider on a cache miss.
|--------------------------------------------------------------------------
*/
// Telegram → us. PUBLIC by necessity (Telegram's servers cannot log in), so it is protected by Telegram's secret-token
// header and disabled unless TELEGRAM_WEBHOOK_SECRET is set. It only forwards investor messages to staff; it can
// never approve or change a deposit. (It used to sit inside the authenticated investor group, where Telegram could not reach it.)
Route::post('/telegram/webhook', [TelegramWebhookController::class, 'handle'])
    ->middleware([\App\Http\Middleware\VerifyTelegramWebhook::class, 'throttle:120,1'])->name('telegram.webhook');

Route::middleware('throttle:60,1')->prefix('market')->name('market.')->group(function () {
    Route::get('/overview',      [\App\Http\Controllers\MarketController::class, 'overview'])->name('overview');
    Route::get('/assets',        [\App\Http\Controllers\MarketController::class, 'index'])->name('assets.index');
    Route::get('/assets/{asset}',[\App\Http\Controllers\MarketController::class, 'show'])->name('assets.show');
});

/*
|--------------------------------------------------------------------------
| PUBLIC INVESTMENT PLANS
|--------------------------------------------------------------------------
| Phase 5/8 fix — public marketing pages previously hardcoded fictional
| plan data that didn't match what admins actually configure. This
| exposes the real, live InvestmentPlan records (public-safe subset) so
| /plans and the homepage can never show numbers that contradict what an
| investor actually gets after registering. See PublicPlanController.
|--------------------------------------------------------------------------
*/
Route::get('/plans', [\App\Http\Controllers\PublicPlanController::class, 'index'])->middleware('throttle:60,1');

/*
|--------------------------------------------------------------------------
| AUTHENTICATED (Bearer token required)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'staff.active'])->group(function () {   // R9: non-active staff are refused on EVERY authenticated endpoint

    Route::get('/user', function (Request $request) {
        $user = $request->user();
        return response()->json([
            'id'                 => $user->id,
            'name'               => $user->name ?? $user->full_name,
            'email'              => $user->email,
            'role'               => $user->role,
            'balance'            => (float) ($user->balance ?? 0),
            'referral_code'      => $user->referral_code ?? null,
            'status'             => $user->status ?? 'active',
            // What the current status limits, in plain language, plus where to get help (in-dashboard messaging). Shown on the investor dashboard.
            'account_restrictions' => \App\Support\AccountStatusPolicy::describe($user),
            // Gaming & Prediction / dashboard routing depends on this:
            // 1 = account created, 2 = KYC done, 3 = investor profile done,
            // 4 = fully registered. Admins are always effectively "done"
            // since they never go through this flow.
            'registration_stage' => $user->role === 'admin' ? 4 : ($user->registration_stage ?? 1),
            // registration_stage alone can't tell "just created, OTP not
            // sent yet" apart from "OTP verified, stuck before Stage 2" —
            // both sit at stage 1. RegisterPage uses this to resume at
            // the OTP screen vs the Stage 2 form correctly.
            'email_verified' => (bool) $user->email_verified_at,
            // Investor rank badge (null = unranked). Backend-authoritative.
            'rank'           => $user->role === 'investor' ? $user->rankBadge() : null,
            'account_id'     => $user->role === 'investor' ? $user->account_id : null,
        ]);
    });

    Route::post('/logout', [LoginController::class, 'logout']);

    // Registration continuation
    // Email OTP verification (between stage 1 and stage 2)
    // OtpService already enforces its own attempt cap + expiry — this
    // route throttle is defense-in-depth on top of that, and specifically
    // covers resend (which OtpService doesn't rate-limit beyond a 9-min cooldown).
    Route::post('/register/verify-otp', [EmailVerificationController::class, 'verify'])->middleware('throttle:10,1');
    Route::post('/register/resend-otp', [EmailVerificationController::class, 'resend'])->middleware('throttle:3,1');
    Route::post('/register/stage2', [RegisterController::class, 'submitStage2']);
    Route::post('/register/stage3', [RegisterController::class, 'submitStage3']);
    Route::post('/register/stage4', [RegisterController::class, 'submitStage4']);

    // Sectors — readable by any authenticated user (investor or admin)
    Route::get('/sectors/active', function () {
        return response()->json([
            'sectors' => \App\Models\Sector::with('activeCategories')->active()->ordered()->get(),
        ]);
    });

    /*
    |----------------------------------------------------------------------
    | INVESTOR ROUTES
    |----------------------------------------------------------------------
    */
    Route::middleware(['investor', 'check.account'])
        ->prefix('investor-investment')
        ->name('investor-investment.')
        ->group(function () {

        Route::get('/dashboard', [InvestorDashboardController::class, 'dashboard'])
            ->name('dashboard');
        
        Route::get('/rank', [InvestorRankController::class, 'show'])->name('rank.show');
        Route::get('/rank/criteria', [InvestorRankController::class, 'criteria'])->name('rank.criteria');
        // Rank benefits & privileges, consent, loan pathway (own data only).
        Route::get('/rank/benefits', [InvestorBenefitController::class, 'show'])->name('rank.benefits');
        Route::get('/rank/report', [InvestorBenefitController::class, 'report'])->name('rank.report');
        Route::get('/rank/plan-terms', [InvestorBenefitController::class, 'allPlanTerms'])->name('rank.plan-terms.all');
        Route::get('/rank/plan-terms/{plan}', [InvestorBenefitController::class, 'planTerms'])->whereNumber('plan')->name('rank.plan-terms');
        Route::put('/rank/consent', [InvestorBenefitController::class, 'consent'])->middleware('throttle:30,1')->name('rank.consent');
        Route::get('/loans', [InvestorBenefitController::class, 'loans'])->name('loans.index');
        Route::post('/loans', [InvestorBenefitController::class, 'apply'])->middleware('throttle:10,1')->name('loans.apply');
        Route::post('/loans/{application}/withdraw', [InvestorBenefitController::class, 'withdraw'])->whereNumber('application')->middleware('throttle:10,1')->name('loans.withdraw');
        Route::get('/notifications',                      [NotificationController::class, 'index'])
            ->name('notifications.index');
        Route::post('/notifications/{notification}/read', [NotificationController::class, 'markAsRead'])
            ->name('notifications.read');
        Route::delete('/notifications/{notification}',    [NotificationController::class, 'destroy'])
            ->name('notifications.destroy');

        Route::get('/announcements', [InvestorAnnouncementController::class, 'investorIndex'])
            ->name('announcements.index');
        Route::get('/announcements/{slug}', [InvestorAnnouncementController::class, 'show'])
            ->name('announcements.show');

        Route::get('/messages',           [MessageController::class, 'investorIndex'])->name('messages.index');
        Route::get('/messages/create',    [MessageController::class, 'investorCreate'])->name('messages.create');
        Route::get('/messages/unread-count', [MessageController::class, 'investorUnreadCount'])->name('messages.unread-count');
        // 60 posts/minute per user (approved): investors can now submit formatted HTML, so unbounded posting is not acceptable.
        Route::post('/messages',          [MessageController::class, 'investorStore'])->middleware('throttle:60,1')->name('messages.store');
        Route::get('/messages/{message}', [MessageController::class, 'investorShow'])->name('messages.show');
        
        
Route::get('/emails',               [InvestorEmailController::class, 'index'])->name('emails.index');
Route::get('/emails/{sentEmail}',   [InvestorEmailController::class, 'show'])->name('emails.show');

        Route::get('/investor/profile',      [InvestorProfileController::class, 'show'])->name('profile.show');
        Route::get('/investor/profile/edit', [InvestorProfileController::class, 'edit'])->name('profile.edit');
        Route::put('/investor/profile',      [InvestorProfileController::class, 'update'])->name('profile.update');
        
Route::post('/investor/profile/kyc', [InvestorProfileController::class, 'submitKyc'])->name('profile.kyc');
 
      // ── Investments ──
Route::get('/investor/investments',                     [InvestorInvestmentController::class, 'index'])->name('investments.index');
Route::get('/investor/investments/plans',               [InvestorInvestmentController::class, 'plans'])->name('investments.plans');
Route::get('/investor/investments/create/{plan}',       [InvestorInvestmentController::class, 'create'])->name('investments.create');
Route::post('/investor/investments',                    [InvestorInvestmentController::class, 'store'])->name('investments.store');
Route::get('/investor/investments/{investmentAccount}', [InvestorInvestmentController::class, 'show'])->name('investments.show');

// ── Deposits ──
Route::get('/investor/deposits',                    [InvestorDepositController::class, 'index'])->name('deposits.index');
Route::get('/investor/deposits/currencies',          [InvestorDepositController::class, 'currencies'])->name('deposits.currencies');
Route::get('/investor/deposits/create',             [InvestorDepositController::class, 'create'])->name('deposits.create');
Route::post('/investor/deposits/initiate',          [InvestorDepositController::class, 'initiate'])->name('deposits.initiate');
Route::put('/investor/deposits/{deposit}/confirm',  [InvestorDepositController::class, 'confirm'])->name('deposits.confirm');
Route::post('/investor/deposits',                   [InvestorDepositController::class, 'store'])->name('deposits.store'); // backward-compat alias → initiate
Route::get('/investor/deposits/{deposit}',          [InvestorDepositController::class, 'show'])->name('deposits.show');

        Route::get('/investor/withdrawals',        [InvestorWithdrawalController::class, 'index'])->name('withdrawals.index');
        Route::get('/investor/withdrawals/create', [InvestorWithdrawalController::class, 'create'])->name('withdrawals.create');
        Route::get('/investor/withdrawals/quote',  [InvestorWithdrawalController::class, 'quote'])->middleware('throttle:60,1')->name('withdrawals.quote');   // Task 5: fee disclosure
        Route::post('/investor/withdrawals',       [InvestorWithdrawalController::class, 'store'])->middleware('throttle:10,1')->name('withdrawals.store');


        Route::get('/investor/withdrawal-pin/status', [WithdrawalPinController::class, 'status'])->name('withdrawal-pin.status');
        Route::post('/investor/withdrawal-pin',        [WithdrawalPinController::class, 'store'])->name('withdrawal-pin.store');
        Route::get('/investor/referrals', [InvestorReferralController::class, 'index'])->name('referrals.index');
        // Wallet summary + unified transaction history (READ-ONLY, own records; the frontend never computes a balance).
        Route::get('/investor/wallet',       [\App\Http\Controllers\Investor\InvestorWalletController::class, 'summary'])->name('wallet.summary');
        Route::get('/investor/transactions', [\App\Http\Controllers\Investor\InvestorWalletController::class, 'transactions'])->name('wallet.transactions');

        /*
        |----------------------------------------------------------------------
        | INVESTOR TASK MANAGEMENT (investor side)
        |----------------------------------------------------------------------
        */
        Route::get('/tasks',                          [InvestorTaskController::class, 'index'])->name('tasks.index');
        Route::post('/tasks/submit-code',              [InvestorTaskController::class, 'submitCode'])->name('tasks.submit-code');
        Route::get('/tasks/{taskAssignment}',            [InvestorTaskController::class, 'show'])->name('tasks.show');
        Route::post('/tasks/{taskAssignment}/submit',    [InvestorTaskController::class, 'submitActivity'])->name('tasks.submit');
        Route::get('/tasks/{taskAssignment}/logs',       [InvestorTaskController::class, 'logs'])->name('tasks.logs');

        /*
        |----------------------------------------------------------------------
        | PREDICTION / ACTIVITY MODULE (Phase 4, investor side)
        | Points-based, non-wagering — see InvestorPredictionController.
        |----------------------------------------------------------------------
        */
        Route::get('/predictions',                    [\App\Http\Controllers\Investor\InvestorPredictionController::class, 'index'])->name('predictions.index');
        Route::post('/predictions/{round}/enter',     [\App\Http\Controllers\Investor\InvestorPredictionController::class, 'enter'])->name('predictions.enter');

        /*
        |----------------------------------------------------------------------
        | GAMING & PREDICTION — FINAL SPEC (sports fixtures)
        | Replaces the crypto up/down module above as the platform's one
        | Gaming & Prediction section (that module's routes are left in
        | place, non-destructive, but unlinked from navigation).
        |----------------------------------------------------------------------
        */
        Route::get('/fixtures',  [\App\Http\Controllers\Investor\InvestorFixtureController::class, 'index'])->name('fixtures.index');
        Route::post('/fixtures/markets/{market}/predict', [\App\Http\Controllers\Investor\InvestorFixtureController::class, 'predict'])->name('fixtures.predict');

    });

    /*
    |----------------------------------------------------------------------
    | REGISTRATION TEAM ROUTES (Task 2)
    |----------------------------------------------------------------------
    | Onboarding + KYC review ONLY. Gated by 'registration.team' (registration_member, registration_lead, admin). None of these endpoints
    | read or return balances, deposits, withdrawals, disbursements or any financial control, and the registration roles are refused by the
    | admin / financial / investor / marvflow middleware, so those areas remain unreachable regardless of the UI.
    */
    Route::middleware('registration.team')
        ->prefix('registration')
        ->name('registration.')
        ->group(function () {

        Route::get('/dashboard',  [RegistrationDashboardController::class, 'summary'])->name('dashboard');
        Route::get('/activity',   [RegistrationDashboardController::class, 'activity'])->name('activity');
        Route::get('/team',       [RegistrationApplicationController::class, 'team'])->name('team');
        Route::get('/referral-activity', [\App\Http\Controllers\Registration\RegistrationReferralActivityController::class, 'index'])->name('referral-activity');   // read-only, no amounts
        Route::get('/profile',            [\App\Http\Controllers\Registration\RegistrationProfileController::class, 'show'])->name('profile.show');
        Route::post('/profile/password',  [\App\Http\Controllers\Registration\RegistrationProfileController::class, 'changePassword'])->middleware('throttle:5,1')->name('profile.password');

        Route::get('/applications/export',                         [RegistrationApplicationController::class, 'export'])->middleware('throttle:5,1')->name('applications.export');   // registered BEFORE {application}
        Route::get('/applications',                                [RegistrationApplicationController::class, 'index'])->name('applications.index');
        Route::get('/applications/{application}',                  [RegistrationApplicationController::class, 'show'])->whereNumber('application')->name('applications.show');
        Route::post('/applications/{application}/status',          [RegistrationApplicationController::class, 'status'])->whereNumber('application')->middleware('throttle:60,1')->name('applications.status');
        Route::post('/applications/{application}/notes',           [RegistrationApplicationController::class, 'note'])->whereNumber('application')->middleware('throttle:60,1')->name('applications.note');
        Route::post('/applications/{application}/request-info',    [RegistrationApplicationController::class, 'requestInfo'])->whereNumber('application')->middleware('throttle:30,1')->name('applications.request-info');
        Route::post('/applications/{application}/follow-up',       [RegistrationApplicationController::class, 'followUp'])->whereNumber('application')->middleware('throttle:20,1')->name('applications.follow-up');
        Route::post('/applications/{application}/assign',          [RegistrationApplicationController::class, 'assign'])->whereNumber('application')->middleware('throttle:60,1')->name('applications.assign');
        Route::post('/applications/{application}/follow-up-opt-out', [RegistrationApplicationController::class, 'followUpOptOut'])->whereNumber('application')->middleware('throttle:30,1')->name('applications.opt-out');

        // Notifications — same shared controller/table every other role uses (Auth::user()->notifications()).
        Route::get('/notifications',                      [NotificationController::class, 'index'])->name('notifications.index');
        Route::post('/notifications/{notification}/read', [NotificationController::class, 'markAsRead'])->name('notifications.read');
        Route::delete('/notifications/{notification}',    [NotificationController::class, 'destroy'])->name('notifications.destroy');
    });

    /*

    |----------------------------------------------------------------------
    | ADMIN ROUTES
    |----------------------------------------------------------------------
    */
    Route::middleware('admin')
        ->prefix('admin')
        ->name('admin.')
        ->group(function () {

        // Policy & Configuration Centre + staff visibility (READ-ONLY; no setting can be changed here).
        // Public contact-support requests already stored in `messages`: list/detail/search + open/closed + read, every change audited. Admin only.
        Route::post('/investment-plan-preview', [\App\Http\Controllers\Financial\PolicyPreviewController::class, 'plan'])->middleware('throttle:30,1')->name('investment-plan-preview');   // READ-ONLY
        Route::get('/support-requests',          [\App\Http\Controllers\Admin\SupportRequestController::class, 'index'])->name('support-requests.index');
        Route::get('/support-requests/{id}',     [\App\Http\Controllers\Admin\SupportRequestController::class, 'show'])->whereNumber('id')->name('support-requests.show');
        Route::patch('/support-requests/{id}',   [\App\Http\Controllers\Admin\SupportRequestController::class, 'update'])->whereNumber('id')->middleware('throttle:60,1')->name('support-requests.update');
        Route::get('/policy-centre', [\App\Http\Controllers\Admin\PolicyCentreController::class, 'index'])->name('policy-centre');
        Route::get('/staff',         [\App\Http\Controllers\Admin\PolicyCentreController::class, 'staff'])->name('staff.index');

        Route::get('/dashboard', [AdminDashboardController::class, 'dashboard'])
            ->name('dashboard');

        // ── Investor Rank & Badge management ───────────────────────────────
        // Authorization is enforced by Gates (ranks.*) inside the controllers.
        Route::prefix('ranks')->name('ranks.')->group(function () {
            Route::get('/',                          [RankManagementController::class, 'overview'])->name('overview');
            Route::get('/investors',                 [RankManagementController::class, 'investors'])->name('investors');
            Route::get('/investors/{user}',          [RankManagementController::class, 'show'])->whereNumber('user')->name('investors.show');
            Route::post('/investors/{user}/assign',  [RankManagementController::class, 'assign'])->whereNumber('user')->middleware('throttle:30,1')->name('investors.assign');
            Route::post('/investors/{user}/downgrade', [RankManagementController::class, 'downgrade'])->whereNumber('user')->middleware('throttle:30,1')->name('investors.downgrade');

            Route::get('/reviews',                   [RankManagementController::class, 'reviews'])->name('reviews');
            Route::post('/reviews/{review}/retain',  [RankManagementController::class, 'retainReview'])->whereNumber('review')->middleware('throttle:30,1')->name('reviews.retain');

            // Currency policy — the confirmation that unlocks money-based criteria (Financial reviews, Admin confirms).
            Route::get('/currency-policy',           [CurrencyPolicyController::class, 'show'])->name('currency-policy.show');
            Route::get('/currency-policy/history',   [CurrencyPolicyController::class, 'history'])->name('currency-policy.history');
            Route::post('/currency-policy/review',   [CurrencyPolicyController::class, 'review'])->middleware('throttle:10,1')->name('currency-policy.review');
            Route::post('/currency-policy/confirm',  [CurrencyPolicyController::class, 'confirm'])->middleware('throttle:10,1')->name('currency-policy.confirm');
            Route::post('/currency-policy/revoke',   [CurrencyPolicyController::class, 'revoke'])->middleware('throttle:10,1')->name('currency-policy.revoke');

            Route::get('/audit',                     [RankManagementController::class, 'audit'])->name('audit');
            Route::get('/alerts',                    [RankManagementController::class, 'alerts'])->name('alerts');
            Route::post('/alerts/retry',             [RankManagementController::class, 'retryAlerts'])->middleware('throttle:10,1')->name('alerts.retry');

            // Criteria (static paths BEFORE the {criterion} wildcard routes)
            Route::get('/criteria/schema',           [RankCriteriaController::class, 'schema'])->name('criteria.schema');
            Route::get('/criteria/history',          [RankCriteriaController::class, 'history'])->name('criteria.history');
            Route::post('/criteria/validate',        [RankCriteriaController::class, 'validateOnly'])->middleware('throttle:60,1')->name('criteria.validate');
            Route::post('/criteria/preview',         [RankCriteriaController::class, 'preview'])->middleware('throttle:20,1')->name('criteria.preview');
            Route::get('/criteria',                  [RankCriteriaController::class, 'index'])->name('criteria.index');
            Route::post('/criteria',                 [RankCriteriaController::class, 'store'])->middleware('throttle:30,1')->name('criteria.store');
            Route::put('/criteria/{criterion}',      [RankCriteriaController::class, 'update'])->whereNumber('criterion')->middleware('throttle:30,1')->name('criteria.update');
            Route::post('/criteria/{criterion}/activate',   [RankCriteriaController::class, 'activate'])->whereNumber('criterion')->middleware('throttle:30,1')->name('criteria.activate');
            Route::post('/criteria/{criterion}/deactivate', [RankCriteriaController::class, 'deactivate'])->whereNumber('criterion')->middleware('throttle:30,1')->name('criteria.deactivate');
            Route::delete('/criteria/{criterion}',   [RankCriteriaController::class, 'destroy'])->whereNumber('criterion')->middleware('throttle:30,1')->name('criteria.destroy');

            // ── Spec-compliance additions: approval workflow, additional criteria, status, export ──
            Route::get('/approvals',                       [RankApprovalController::class, 'index'])->name('approvals.index');
            Route::post('/approvals/{review}/approve',     [RankApprovalController::class, 'approve'])->whereNumber('review')->middleware('throttle:60,1')->name('approvals.approve');
            Route::post('/approvals/{review}/reject',      [RankApprovalController::class, 'reject'])->whereNumber('review')->middleware('throttle:60,1')->name('approvals.reject');

            Route::get('/additional-criteria',                         [RankAdditionalCriteriaController::class, 'index'])->name('additional.index');
            Route::put('/additional-criteria/{key}/thresholds',        [RankAdditionalCriteriaController::class, 'thresholds'])->where('key', '[a-z_]+')->middleware('throttle:30,1')->name('additional.thresholds');
            Route::put('/additional-criteria/{key}/policy',            [RankAdditionalCriteriaController::class, 'policy'])->where('key', '[a-z_]+')->middleware('throttle:30,1')->name('additional.policy');
            Route::post('/additional-criteria/{key}/enable',           [RankAdditionalCriteriaController::class, 'enable'])->where('key', '[a-z_]+')->middleware('throttle:30,1')->name('additional.enable');
            Route::post('/additional-criteria/{key}/disable',          [RankAdditionalCriteriaController::class, 'disable'])->where('key', '[a-z_]+')->middleware('throttle:30,1')->name('additional.disable');
            Route::post('/criteria/load-spec-drafts',                  [RankAdditionalCriteriaController::class, 'loadCoreDrafts'])->middleware('throttle:5,1')->name('criteria.load-spec-drafts');

            Route::get('/investors/{user}/eligibility',    [RankStandingController::class, 'eligibility'])->whereNumber('user')->name('investors.eligibility');
            Route::post('/investors/{user}/suspend',       [RankStandingController::class, 'suspend'])->whereNumber('user')->middleware('throttle:30,1')->name('investors.suspend');
            Route::post('/investors/{user}/revoke',        [RankStandingController::class, 'revoke'])->whereNumber('user')->middleware('throttle:30,1')->name('investors.revoke');
            Route::post('/investors/{user}/reinstate',     [RankStandingController::class, 'reinstate'])->whereNumber('user')->middleware('throttle:30,1')->name('investors.reinstate');
            Route::get('/export',                          [RankStandingController::class, 'export'])->middleware('throttle:10,1')->name('export');

            // ── Benefits catalogue, incentive terms, lending programme (Gates ranks.* / loans.* re-checked in each action) ──
            Route::get('/benefits',                          [RankBenefitController::class, 'index'])->name('benefits.index');
            Route::get('/benefits/history',                  [RankBenefitController::class, 'history'])->name('benefits.history');
            Route::get('/benefits/export',                   [RankBenefitController::class, 'export'])->middleware('throttle:10,1')->name('benefits.export');
            Route::post('/benefits',                         [RankBenefitController::class, 'store'])->middleware('throttle:30,1')->name('benefits.store');
            Route::put('/benefits/{benefit}',                [RankBenefitController::class, 'update'])->whereNumber('benefit')->middleware('throttle:30,1')->name('benefits.update');
            Route::post('/benefits/{benefit}/status',        [RankBenefitController::class, 'status'])->whereNumber('benefit')->middleware('throttle:30,1')->name('benefits.status');
            Route::post('/principal-policy',                 [RankBenefitController::class, 'policyRecord'])->middleware('throttle:10,1')->name('principal-policy.record');
            Route::post('/incentives',                       [RankBenefitController::class, 'incentiveStore'])->middleware('throttle:30,1')->name('incentives.store');
            Route::put('/incentives/{term}',                 [RankBenefitController::class, 'incentiveUpdate'])->whereNumber('term')->middleware('throttle:30,1')->name('incentives.update');
            Route::post('/incentives/{term}/submit',         [RankBenefitController::class, 'incentiveSubmit'])->whereNumber('term')->middleware('throttle:30,1')->name('incentives.submit');
            Route::post('/incentives/{term}/approve',        [RankBenefitController::class, 'incentiveApprove'])->whereNumber('term')->middleware('throttle:30,1')->name('incentives.approve');
            Route::post('/incentives/{term}/activate',       [RankBenefitController::class, 'incentiveActivate'])->whereNumber('term')->middleware('throttle:30,1')->name('incentives.activate');
            Route::post('/incentives/{term}/disable',        [RankBenefitController::class, 'incentiveDisable'])->whereNumber('term')->middleware('throttle:30,1')->name('incentives.disable');
            Route::get('/loans/settings',                    [LoanAdminController::class, 'settings'])->name('loans.settings');
            Route::put('/loans/settings',                    [LoanAdminController::class, 'configure'])->middleware('throttle:20,1')->name('loans.configure');
            Route::get('/loans/applications',                [LoanAdminController::class, 'index'])->name('loans.applications');
            Route::post('/loans/applications/{application}/review',  [LoanAdminController::class, 'review'])->whereNumber('application')->middleware('throttle:30,1')->name('loans.review');
            Route::post('/loans/applications/{application}/approve', [LoanAdminController::class, 'approve'])->whereNumber('application')->middleware('throttle:30,1')->name('loans.approve');
            Route::post('/loans/applications/{application}/reject',  [LoanAdminController::class, 'reject'])->whereNumber('application')->middleware('throttle:30,1')->name('loans.reject');

            Route::get('/runs',                      [RankEvaluationRunController::class, 'index'])->name('runs.index');
            Route::post('/runs',                     [RankEvaluationRunController::class, 'store'])->middleware('throttle:5,1')->name('runs.store');
            Route::get('/runs/{run}',                [RankEvaluationRunController::class, 'show'])->whereNumber('run')->name('runs.show');
            Route::post('/runs/{run}/resume',        [RankEvaluationRunController::class, 'resume'])->whereNumber('run')->middleware('throttle:10,1')->name('runs.resume');
        });

        // Admin notification centre — reuses the SAME controller + `notifications`
        // table the investor / financial / marvflow dashboards already use.
        Route::get('/notifications',                      [NotificationController::class, 'index'])->name('notifications.index');
        Route::post('/notifications/{notification}/read', [NotificationController::class, 'markAsRead'])->name('notifications.read');
        Route::delete('/notifications/{notification}',    [NotificationController::class, 'destroy'])->name('notifications.destroy');

        // MarvFlow Team Dashboard — "Contact Development Team" from the
        // admin side. Own requests only (DevRequestController scopes
        // every query to sender_id = auth user).
        Route::get('/dev-requests',              [DevRequestController::class, 'index'])->name('dev-requests.index');
        Route::post('/dev-requests',              [DevRequestController::class, 'store'])->name('dev-requests.store');
        Route::get('/dev-requests/{id}',          [DevRequestController::class, 'show'])->name('dev-requests.show');
        Route::post('/dev-requests/{id}/reply',   [DevRequestController::class, 'reply'])->name('dev-requests.reply');
        Route::get('/dev-requests/{id}/attachments/{attachment}', [DevRequestController::class, 'downloadAttachment'])->whereNumber(['id', 'attachment'])->middleware('throttle:120,1')->name('dev-requests.attachments.download');

        // Messages FROM the MarvFlow team to the SSI Admin inbox (the inbox is fixed by the route, not by the client).
        Route::get('/marvflow-messages',               [MarvflowInboxController::class, 'index'])->defaults('inbox', 'admin')->middleware(EnsureMessagingAccountActive::class)->name('marvflow-messages.index');
        Route::get('/marvflow-messages/unread-count',  [MarvflowInboxController::class, 'unreadCount'])->defaults('inbox', 'admin')->middleware(EnsureMessagingAccountActive::class)->name('marvflow-messages.unread');
        Route::get('/marvflow-messages/{id}',          [MarvflowInboxController::class, 'show'])->whereNumber('id')->defaults('inbox', 'admin')->middleware(EnsureMessagingAccountActive::class)->name('marvflow-messages.show');
        Route::post('/marvflow-messages/{id}/reply',   [MarvflowInboxController::class, 'reply'])->whereNumber('id')->defaults('inbox', 'admin')->middleware('throttle:30,1')->middleware(EnsureMessagingAccountActive::class)->name('marvflow-messages.reply');

        // Admin <-> Financial shared channel — one conversation, both
        // sides post and read the same thread.
        Route::get('/staff-messages',  [StaffMessageController::class, 'index'])->name('staff-messages.index');
        Route::post('/staff-messages', [StaffMessageController::class, 'store'])->name('staff-messages.store');

        Route::get('/analytics', [AdminAnalyticsController::class, 'index'])
            ->name('analytics');

        Route::get('/users',                  [AdminUserController::class, 'index'])->name('users.index');
        Route::get('/users/{user}',           [AdminUserController::class, 'show'])->name('users.show');
        Route::put('/users/{user}',           [AdminUserController::class, 'update'])->name('users.update');
        Route::post('/users/{user}/suspend',  [AdminUserController::class, 'suspend'])->name('users.suspend');
        Route::post('/users/{user}/activate', [AdminUserController::class, 'activate'])->name('users.activate');
        Route::post('/users/{user}/balance',  [AdminUserController::class, 'adjustBalance'])->name('users.balance');     
Route::post('/users/{user}/freeze',     [AdminUserController::class, 'freeze'])->name('users.freeze');
Route::post('/users/{user}/unfreeze',   [AdminUserController::class, 'unfreeze'])->name('users.unfreeze');
Route::post('/users/{user}/deactivate', [AdminUserController::class, 'deactivate'])->name('users.deactivate');
        // Investor 'restricted' status (explicit policy in config/account_status.php) + full status audit trail. Management (admin) only.
        Route::post('/users/{user}/restrict',       [AdminUserController::class, 'restrict'])->name('users.restrict');
        Route::post('/users/{user}/unrestrict',     [AdminUserController::class, 'unrestrict'])->name('users.unrestrict');
        Route::get('/users/{user}/status-history',  [AdminUserController::class, 'statusHistory'])->name('users.status-history');

        // Registration Team staff management (Management only; registration_member / registration_lead accounts only).
        Route::get('/registration-team',                         [\App\Http\Controllers\Admin\AdminRegistrationTeamController::class, 'index'])->name('registration-team.index');
        Route::post('/registration-team',                        [\App\Http\Controllers\Admin\AdminRegistrationTeamController::class, 'store'])->middleware('throttle:20,1')->name('registration-team.store');
        Route::get('/registration-team-audit',                   [\App\Http\Controllers\Admin\AdminRegistrationTeamController::class, 'audit'])->name('registration-team.audit');
        Route::post('/registration-team/{user}/invite',          [\App\Http\Controllers\Admin\AdminRegistrationTeamController::class, 'resendInvitation'])->whereNumber('user')->middleware('throttle:10,1')->name('registration-team.invite');
        Route::patch('/registration-team/{user}/role',           [\App\Http\Controllers\Admin\AdminRegistrationTeamController::class, 'role'])->whereNumber('user')->name('registration-team.role');
        Route::post('/registration-team/{user}/status',          [\App\Http\Controllers\Admin\AdminRegistrationTeamController::class, 'status'])->whereNumber('user')->name('registration-team.status');
        Route::post('/registration-team/{user}/reassign',        [\App\Http\Controllers\Admin\AdminRegistrationTeamController::class, 'reassign'])->whereNumber('user')->name('registration-team.reassign');
        Route::get('/registration-team/{user}/activity',         [\App\Http\Controllers\Admin\AdminRegistrationTeamController::class, 'activity'])->whereNumber('user')->name('registration-team.activity');
 

        // Email OTP verification — admin controls
        Route::get('/users/{user}/verification-status', [AdminEmailVerificationController::class, 'status'])->name('users.verification-status');
        Route::post('/users/{user}/resend-otp',          [AdminEmailVerificationController::class, 'resend'])->name('users.resend-otp');
        Route::post('/users/{user}/manual-verify',       [AdminEmailVerificationController::class, 'manualVerify'])->name('users.manual-verify');

     Route::post('/global/profit-adjustments', [AdminGlobalManagementController::class, 'adjustProfit'])->name('global.profit-adjust');
Route::get('/global/profit-adjustments',  [AdminGlobalManagementController::class, 'profitAdjustmentHistory'])->name('global.profit-history');
Route::post('/global/balance-bulk',       [AdminGlobalManagementController::class, 'bulkBalance'])->name('global.balance-bulk');
        // F-04: per-investment before/after record + reversal (second approval applies)
        Route::get('/global/profit-adjustments/{adjustment}/items',    [AdminGlobalManagementController::class, 'profitAdjustmentItems'])->whereNumber('adjustment')->name('global.profit-items');
        Route::post('/global/profit-adjustments/{adjustment}/reverse', [AdminGlobalManagementController::class, 'reverseProfit'])->whereNumber('adjustment')->name('global.profit-reverse');
 

        Route::apiResource('investment-plans', AdminInvestmentPlanController::class);   // API only: resource() also registered create/edit view routes that returned 500 (missing views)

        // Sectors & categories
        Route::get('/sectors',                      [AdminSectorController::class, 'index'])->name('sectors.index');
        Route::post('/sectors',                      [AdminSectorController::class, 'store'])->name('sectors.store');
        Route::put('/sectors/{sector}',               [AdminSectorController::class, 'update'])->name('sectors.update');
        Route::delete('/sectors/{sector}',            [AdminSectorController::class, 'destroy'])->name('sectors.destroy');
        Route::post('/sectors/{sector}/activate',     [AdminSectorController::class, 'activate'])->name('sectors.activate');
        Route::post('/sectors/{sector}/deactivate',   [AdminSectorController::class, 'deactivate'])->name('sectors.deactivate');

        Route::post('/sectors/{sector}/categories',              [AdminSectorController::class, 'storeCategory'])->name('sectors.categories.store');
        Route::put('/sector-categories/{category}',               [AdminSectorController::class, 'updateCategory'])->name('sector-categories.update');
        Route::delete('/sector-categories/{category}',            [AdminSectorController::class, 'destroyCategory'])->name('sector-categories.destroy');
        Route::post('/sector-categories/{category}/activate',     [AdminSectorController::class, 'activateCategory'])->name('sector-categories.activate');
        Route::post('/sector-categories/{category}/deactivate',   [AdminSectorController::class, 'deactivateCategory'])->name('sector-categories.deactivate');

        Route::get('/investments',                        [AdminInvestmentController::class, 'index'])->name('investments.index');
        Route::get('/investments/{investment}',           [AdminInvestmentController::class, 'show'])->name('investments.show');
        Route::post('/investments/{investment}/complete', [AdminInvestmentController::class, 'complete'])->name('investments.complete');

        Route::post('/investments/{investment}/countdown/extend',  [AdminInvestmentController::class, 'extendCountdown'])->name('investments.countdown.extend');
Route::post('/investments/{investment}/countdown/reduce',  [AdminInvestmentController::class, 'reduceCountdown'])->name('investments.countdown.reduce');
Route::post('/investments/{investment}/countdown/set-date',[AdminInvestmentController::class, 'setCountdownDate'])->name('investments.countdown.set-date');
Route::post('/investments/{investment}/countdown/override',[AdminInvestmentController::class, 'overrideCountdown'])->name('investments.countdown.override');
Route::get('/investments/{investment}/countdown/logs',     [AdminInvestmentController::class, 'countdownLogs'])->name('investments.countdown.logs');

        Route::get('/deposits',                    [AdminDepositController::class, 'index'])->name('deposits.index');
        Route::get('/deposits/{deposit}',          [AdminDepositController::class, 'show'])->name('deposits.show');
        Route::post('/deposits/{deposit}/approve', [AdminDepositController::class, 'approve'])->name('deposits.approve');
        Route::post('/deposits/{deposit}/reject',  [AdminDepositController::class, 'reject'])->name('deposits.reject');
        Route::post('/deposits/{deposit}/hold',  [AdminDepositController::class, 'hold'])->name('deposits.hold');
        Route::post('/deposits/{deposit}/payment-details', [AdminDepositController::class, 'recordPayment'])->name('deposits.payment');
        Route::post('/deposits/{deposit}/notes', [AdminDepositController::class, 'addNote'])->name('deposits.notes');

        
Route::get('/kyc',                    [AdminKycController::class, 'index'])->name('kyc.index');
Route::get('/kyc/{user}',             [AdminKycController::class, 'show'])->name('kyc.show');
Route::post('/kyc/{user}/approve',    [AdminKycController::class, 'approve'])->name('kyc.approve');
Route::post('/kyc/{user}/reject',     [AdminKycController::class, 'reject'])->name('kyc.reject');
 

        Route::get('/withdrawals',                       [AdminWithdrawalController::class, 'index'])->name('withdrawals.index');
        Route::get('/withdrawals/{withdrawal}',          [AdminWithdrawalController::class, 'show'])->name('withdrawals.show');
        Route::post('/withdrawals/{withdrawal}/approve', [AdminWithdrawalController::class, 'approve'])->name('withdrawals.approve');
        Route::post('/withdrawals/{withdrawal}/reject',  [AdminWithdrawalController::class, 'reject'])->name('withdrawals.reject');
        Route::post('/withdrawals/{withdrawal}/hold',  [AdminWithdrawalController::class, 'hold'])->name('withdrawals.hold');
        Route::post('/withdrawals/{withdrawal}/notes', [AdminWithdrawalController::class, 'addNote'])->name('withdrawals.notes');


        Route::get('/messages',                  [MessageController::class, 'adminIndex'])->name('messages.index');
        Route::post('/messages/{investor}/send', [MessageController::class, 'adminSend'])->name('messages.send');
        Route::delete('/messages/{message}',     [MessageController::class, 'adminDelete'])->name('messages.destroy');
        Route::get('/messages/{investor}',       [MessageController::class, 'adminShow'])->name('messages.show');

    /*
|--------------------------------------------------------------------------
| EMAIL CENTER
|--------------------------------------------------------------------------
*/

Route::prefix('email-center')->name('email-center.')->group(function () {

    // Dashboard
    Route::get('/dashboard', [AdminEmailController::class, 'dashboard'])
        ->name('dashboard');
    Route::get('/countries', [AdminEmailController::class, 'countries'])->name('countries');
    // Search Investors
    Route::get('/investors/search', [AdminEmailController::class, 'searchInvestors'])
        ->name('investors.search');

    // Send Email
    Route::post('/send', [AdminEmailController::class, 'send'])
        ->name('send');

    Route::post('/send-test', [AdminEmailController::class, 'sendTest'])
        ->name('send-test');

    // Bulk Email
    Route::get('/bulk/count', [AdminEmailController::class, 'bulkCount'])
        ->name('bulk.count');

    Route::post('/bulk/send', [AdminEmailController::class, 'bulkSend'])
        ->name('bulk.send');

    // Templates
    Route::get('/templates', [AdminEmailController::class, 'templatesIndex'])
        ->name('templates.index');

    Route::post('/templates', [AdminEmailController::class, 'templatesStore'])
        ->name('templates.store');

    Route::put('/templates/{template}', [AdminEmailController::class, 'templatesUpdate'])
        ->name('templates.update');

    Route::delete('/templates/{template}', [AdminEmailController::class, 'templatesDestroy'])
        ->name('templates.destroy');

    // Email Logs
    Route::get('/logs', [AdminEmailController::class, 'logs'])
        ->name('logs');

    Route::get('/logs/{sentEmail}', [AdminEmailController::class, 'logsShow'])
        ->name('logs.show');

});
        
        Route::apiResource('announcements', AdminAnnouncementController::class);
        Route::post('/announcements/{announcement}/publish',   [AdminAnnouncementController::class, 'publish'])->name('announcements.publish');
        Route::post('/announcements/{announcement}/unpublish', [AdminAnnouncementController::class, 'unpublish'])->name('announcements.unpublish');

        /*
        |----------------------------------------------------------------------
        | INVESTOR TASK MANAGEMENT (admin side)
        |----------------------------------------------------------------------
        */
        Route::get('/tasks',                          [AdminTaskController::class, 'index'])->name('tasks.index');
        Route::post('/tasks',                          [AdminTaskController::class, 'store'])->name('tasks.store');
        Route::get('/tasks/{taskAssignment}',            [AdminTaskController::class, 'show'])->name('tasks.show');
        Route::put('/tasks/{taskAssignment}',             [AdminTaskController::class, 'update'])->name('tasks.update');
        Route::post('/tasks/{taskAssignment}/amount',     [AdminTaskController::class, 'setAmount'])->name('tasks.amount');
        Route::post('/tasks/{taskAssignment}/activate',   [AdminTaskController::class, 'activate'])->name('tasks.activate');
        Route::post('/tasks/{taskAssignment}/deactivate', [AdminTaskController::class, 'deactivate'])->name('tasks.deactivate');
        Route::post('/tasks/{taskAssignment}/cancel',     [AdminTaskController::class, 'cancel'])->name('tasks.cancel');
        Route::post('/tasks/{taskAssignment}/mark-failed',[AdminTaskController::class, 'markFailed'])->name('tasks.mark-failed');

        Route::post('/tasks/{taskAssignment}/window/extend', [AdminTaskController::class, 'extendWindow'])->name('tasks.window.extend');
        Route::post('/tasks/{taskAssignment}/window/reduce', [AdminTaskController::class, 'reduceWindow'])->name('tasks.window.reduce');
        Route::post('/tasks/{taskAssignment}/window/set',    [AdminTaskController::class, 'setWindow'])->name('tasks.window.set');
        Route::get('/tasks/{taskAssignment}/logs',            [AdminTaskController::class, 'logs'])->name('tasks.logs');

        Route::post('/tasks/{taskAssignment}/review',   [AdminTaskController::class, 'review'])->name('tasks.review');
        Route::post('/tasks/{taskAssignment}/verify',   [AdminTaskController::class, 'verify'])->name('tasks.verify');
        Route::post('/tasks/{taskAssignment}/complete', [AdminTaskController::class, 'complete'])->name('tasks.complete');
        Route::post('/tasks/{taskAssignment}/close',    [AdminTaskController::class, 'close'])->name('tasks.close');
        Route::post('/tasks/{taskAssignment}/close-task', [AdminTaskController::class, 'closeTask'])->name('tasks.close-task');
        Route::post('/tasks/{taskAssignment}/deactivate-task', [AdminTaskController::class, 'deactivateTask'])->name('tasks.deactivate-task');
        Route::post('/tasks/{taskAssignment}/resume-task',     [AdminTaskController::class, 'resumeTask'])->name('tasks.resume-task');

        Route::get('/task-types',                    [AdminTaskTypeController::class, 'index'])->name('task-types.index');
        Route::post('/task-types',                    [AdminTaskTypeController::class, 'store'])->name('task-types.store');
        Route::put('/task-types/{taskType}',            [AdminTaskTypeController::class, 'update'])->name('task-types.update');
        Route::delete('/task-types/{taskType}',         [AdminTaskTypeController::class, 'destroy'])->name('task-types.destroy');

        /*
        |----------------------------------------------------------------------
        | PREDICTION / ACTIVITY MODULE (Phase 4, admin side)
        |----------------------------------------------------------------------
        */
        Route::get('/predictions',                    [\App\Http\Controllers\Admin\AdminPredictionController::class, 'index'])->name('predictions.index');
        Route::post('/predictions',                   [\App\Http\Controllers\Admin\AdminPredictionController::class, 'store'])->name('predictions.store');
        Route::get('/predictions/{round}',             [\App\Http\Controllers\Admin\AdminPredictionController::class, 'show'])->name('predictions.show');
        Route::patch('/predictions/{round}/close',      [\App\Http\Controllers\Admin\AdminPredictionController::class, 'close'])->name('predictions.close');
        Route::patch('/predictions/{round}/cancel',     [\App\Http\Controllers\Admin\AdminPredictionController::class, 'cancel'])->name('predictions.cancel');
        Route::patch('/predictions/{round}/resolve',    [\App\Http\Controllers\Admin\AdminPredictionController::class, 'resolve'])->name('predictions.resolve');

        /*
        |----------------------------------------------------------------------
        | GAMING & PREDICTION — FINAL SPEC (sports fixtures), admin side
        |----------------------------------------------------------------------
        */
        Route::get('/fixtures/overview',                 [\App\Http\Controllers\Admin\AdminFixtureController::class, 'overview'])->name('fixtures.overview');
        Route::get('/fixtures/sync-status',               [\App\Http\Controllers\Admin\AdminFixtureController::class, 'syncStatus'])->name('fixtures.sync-status');
        Route::post('/fixtures/bulk-publish',             [\App\Http\Controllers\Admin\AdminFixtureController::class, 'bulkPublish'])->name('fixtures.bulk-publish');
        Route::get('/fixtures',                          [\App\Http\Controllers\Admin\AdminFixtureController::class, 'index'])->name('fixtures.index');
        Route::post('/fixtures',                          [\App\Http\Controllers\Admin\AdminFixtureController::class, 'store'])->name('fixtures.store');
        Route::post('/fixtures/fetch-api',                [\App\Http\Controllers\Admin\AdminFixtureController::class, 'fetchFromApi'])->name('fixtures.fetch-api');
        Route::patch('/fixtures/{fixture}',               [\App\Http\Controllers\Admin\AdminFixtureController::class, 'update'])->name('fixtures.update');
        Route::get('/fixtures/{fixture}/predictions',     [\App\Http\Controllers\Admin\AdminFixtureController::class, 'predictions'])->name('fixtures.predictions');
        Route::patch('/fixtures/{fixture}/publish',       [\App\Http\Controllers\Admin\AdminFixtureController::class, 'publish'])->name('fixtures.publish');
        Route::patch('/fixtures/{fixture}/unpublish',     [\App\Http\Controllers\Admin\AdminFixtureController::class, 'unpublish'])->name('fixtures.unpublish');
        Route::delete('/fixtures/{fixture}',              [\App\Http\Controllers\Admin\AdminFixtureController::class, 'destroy'])->name('fixtures.destroy');
        Route::post('/fixtures/{fixture}/markets',        [\App\Http\Controllers\Admin\AdminFixtureController::class, 'addMarket'])->name('fixtures.markets.store');
        Route::delete('/fixtures/{fixture}/markets/{market}', [\App\Http\Controllers\Admin\AdminFixtureController::class, 'removeMarket'])->name('fixtures.markets.destroy');
        Route::patch('/fixtures/{fixture}/cancel',        [\App\Http\Controllers\Admin\AdminFixtureController::class, 'cancel'])->name('fixtures.cancel');
        Route::patch('/fixtures/{fixture}/postpone',      [\App\Http\Controllers\Admin\AdminFixtureController::class, 'postpone'])->name('fixtures.postpone');
        Route::patch('/fixtures/{fixture}/reinstate',     [\App\Http\Controllers\Admin\AdminFixtureController::class, 'reinstate'])->name('fixtures.reinstate');
        Route::patch('/fixtures/{fixture}/resolve',       [\App\Http\Controllers\Admin\AdminFixtureController::class, 'resolve'])->name('fixtures.resolve');

        /*
        |----------------------------------------------------------------------
        | GAMING & PREDICTION — admin league selection
        | Which competitions FootballDataService pulls from. Independent
        | of manual fixture entry, which is never restricted by this.
        |----------------------------------------------------------------------
        */
        Route::get('/competitions',                      [\App\Http\Controllers\Admin\AdminCompetitionController::class, 'index'])->name('competitions.index');
        Route::patch('/competitions/{competition}/toggle',[\App\Http\Controllers\Admin\AdminCompetitionController::class, 'toggle'])->name('competitions.toggle');
        Route::post('/competitions/sync-provider',        [\App\Http\Controllers\Admin\AdminCompetitionController::class, 'syncFromProvider'])->name('competitions.sync-provider');
    });

    /*
    |----------------------------------------------------------------------
    | FINANCIAL TEAM ROUTES
    |----------------------------------------------------------------------
    | Deliberately reuses the same controllers as the admin group above
    | (AdminDepositController, AdminWithdrawalController, etc.) rather
    | than duplicating approval/rejection business logic — the financial
    | team performs the exact same deposit/withdrawal actions an admin
    | would, just reached through a narrower, financial-only route group.
    | FinancialMiddleware is what actually keeps this narrow: it accepts
    | role === 'financial' OR 'admin', and nothing in this group touches
    | admin account management, platform settings, or anything outside
    | deposits/withdrawals/investments/dashboard stats.
    */
    Route::middleware('financial')
        ->prefix('financial')
        ->name('financial.')
        ->group(function () {

        Route::get('/dashboard', [AdminDashboardController::class, 'dashboard'])
            ->name('dashboard');

        // MarvFlow Team Dashboard — "Contact Development Team" from the
        // financial side. Same controller/behavior as the admin routes
        // above; own requests only.
        Route::get('/dev-requests',              [DevRequestController::class, 'index'])->name('dev-requests.index');
        Route::post('/dev-requests',              [DevRequestController::class, 'store'])->name('dev-requests.store');
        Route::get('/dev-requests/{id}',          [DevRequestController::class, 'show'])->name('dev-requests.show');
        Route::post('/dev-requests/{id}/reply',   [DevRequestController::class, 'reply'])->name('dev-requests.reply');
        Route::get('/dev-requests/{id}/attachments/{attachment}', [DevRequestController::class, 'downloadAttachment'])->whereNumber(['id', 'attachment'])->middleware('throttle:120,1')->name('dev-requests.attachments.download');

        // Messages FROM the MarvFlow team to the SSI Financial Team inbox.
        Route::get('/marvflow-messages',               [MarvflowInboxController::class, 'index'])->defaults('inbox', 'financial')->middleware(EnsureMessagingAccountActive::class)->name('marvflow-messages.index');
        Route::get('/marvflow-messages/unread-count',  [MarvflowInboxController::class, 'unreadCount'])->defaults('inbox', 'financial')->middleware(EnsureMessagingAccountActive::class)->name('marvflow-messages.unread');
        Route::get('/marvflow-messages/{id}',          [MarvflowInboxController::class, 'show'])->whereNumber('id')->defaults('inbox', 'financial')->middleware(EnsureMessagingAccountActive::class)->name('marvflow-messages.show');
        Route::post('/marvflow-messages/{id}/reply',   [MarvflowInboxController::class, 'reply'])->whereNumber('id')->defaults('inbox', 'financial')->middleware('throttle:30,1')->middleware(EnsureMessagingAccountActive::class)->name('marvflow-messages.reply');

        // Admin <-> Financial shared channel — same table/controller as
        // the admin side; one shared conversation, not per-user threads.
        Route::get('/staff-messages',  [StaffMessageController::class, 'index'])->name('staff-messages.index');
        Route::post('/staff-messages', [StaffMessageController::class, 'store'])->name('staff-messages.store');

        // Deposits — full review/approve/reject/hold workflow, identical
        // to the admin one since it's literally the same controller.
        Route::get('/deposits',                    [AdminDepositController::class, 'index'])->name('deposits.index');
        Route::get('/deposits/{deposit}',          [AdminDepositController::class, 'show'])->name('deposits.show');
        Route::post('/deposits/{deposit}/approve', [AdminDepositController::class, 'approve'])->middleware('can:financial.act-on-transactions')->name('deposits.approve');
        Route::post('/deposits/{deposit}/reject',  [AdminDepositController::class, 'reject'])->middleware('can:financial.act-on-transactions')->name('deposits.reject');
        Route::post('/deposits/{deposit}/hold',    [AdminDepositController::class, 'hold'])->middleware('can:financial.act-on-transactions')->name('deposits.hold');
        Route::post('/deposits/{deposit}/payment-preview', [\App\Http\Controllers\Financial\PolicyPreviewController::class, 'payment'])->whereNumber('deposit')->middleware('throttle:60,1')->name('deposits.payment-preview');   // READ-ONLY FX dry run
        Route::post('/deposits/{deposit}/payment-details', [AdminDepositController::class, 'recordPayment'])->middleware('can:financial.act-on-transactions')->name('deposits.payment');
        Route::post('/deposits/{deposit}/notes',   [AdminDepositController::class, 'addNote'])->name('deposits.notes');

        // Withdrawals — same reasoning as deposits above.
        Route::get('/withdrawals',                       [AdminWithdrawalController::class, 'index'])->name('withdrawals.index');
        Route::get('/withdrawals/{withdrawal}',          [AdminWithdrawalController::class, 'show'])->name('withdrawals.show');
        Route::post('/withdrawals/{withdrawal}/approve', [AdminWithdrawalController::class, 'approve'])->middleware('can:financial.act-on-transactions')->name('withdrawals.approve');
        Route::post('/withdrawals/{withdrawal}/reject',  [AdminWithdrawalController::class, 'reject'])->middleware('can:financial.act-on-transactions')->name('withdrawals.reject');
        Route::post('/withdrawals/{withdrawal}/hold',    [AdminWithdrawalController::class, 'hold'])->middleware('can:financial.act-on-transactions')->name('withdrawals.hold');
        Route::post('/withdrawals/{withdrawal}/notes',   [AdminWithdrawalController::class, 'addNote'])->name('withdrawals.notes');

        // Investment records — read-only. The countdown-manipulation
        // endpoints (extend/reduce/override/complete) stay admin-only;
        // reviewing investment-related financial records doesn't require
        // being able to alter an investor's investment terms.
        Route::get('/investments',              [AdminInvestmentController::class, 'index'])->name('investments.index');
        Route::get('/investments/{investment}', [AdminInvestmentController::class, 'show'])->name('investments.show');

        // Investor rank approvals + reporting for the Financial Team. Same controllers as the Admin screens; the
        // Gate (ranks.review / ranks.export) is re-checked inside each action. Financial staff can NOT configure
        // criteria, assign, suspend or revoke ranks.
        Route::get('/rank-approvals',                    [RankApprovalController::class, 'index'])->name('rank-approvals.index');
        Route::post('/rank-approvals/{review}/approve',  [RankApprovalController::class, 'approve'])->whereNumber('review')->middleware('throttle:60,1')->name('rank-approvals.approve');
        Route::post('/rank-approvals/{review}/reject',   [RankApprovalController::class, 'reject'])->whereNumber('review')->middleware('throttle:60,1')->name('rank-approvals.reject');
        Route::get('/rank-approvals/investors/{user}/eligibility', [RankStandingController::class, 'eligibility'])->whereNumber('user')->name('rank-approvals.eligibility');
        Route::get('/rank-export',                       [RankStandingController::class, 'export'])->middleware('throttle:10,1')->name('rank-export');

        // USD verification of investment / deposit amounts (rank thresholds are in USD; amounts carry no currency).
        // Appends a valuation row + Financial audit entry; never edits the record itself.
        // Currency policy (Financial Team side): read it and record the Financial review. Confirmation is Admin-only.
        Route::get('/currency/policy',                           [CurrencyPolicyController::class, 'show'])->name('currency.policy');
        Route::get('/currency/policy/history',                   [CurrencyPolicyController::class, 'history'])->name('currency.policy.history');
        Route::post('/currency/policy/review',                   [CurrencyPolicyController::class, 'review'])->middleware('throttle:10,1')->name('currency.policy.review');
        Route::get('/currency/summary',                          [CurrencyVerificationController::class, 'summary'])->name('currency.summary');
        Route::get('/currency/records',                          [CurrencyVerificationController::class, 'index'])->name('currency.records');
        Route::post('/currency/records/{type}/{id}/verify',      [CurrencyVerificationController::class, 'verify'])->whereIn('type', ['investment', 'deposit'])->whereNumber('id')->middleware('throttle:120,1')->name('currency.verify');

        // Financial Team controls (27 Oct 2026): position-level principal, withdrawal classification, flags, reconciliation, rate register.
        Route::get('/ranks/investors/{investor}/positions',        [\App\Http\Controllers\Financial\FinancialControlsController::class, 'positions'])->whereNumber('investor')->name('controls.positions');
        Route::post('/positions/{investment}/flag',                [\App\Http\Controllers\Financial\FinancialControlsController::class, 'flag'])->whereNumber('investment')->middleware('throttle:30,1')->name('controls.flag');
        Route::post('/positions/{investment}/unflag',              [\App\Http\Controllers\Financial\FinancialControlsController::class, 'unflag'])->whereNumber('investment')->middleware('throttle:30,1')->name('controls.unflag');
        Route::post('/positions/{investment}/release',             [\App\Http\Controllers\Financial\FinancialControlsController::class, 'release'])->whereNumber('investment')->middleware('throttle:30,1')->name('controls.release');
        Route::post('/positions/{investment}/return-to-wallet',    [\App\Http\Controllers\Financial\FinancialControlsController::class, 'returnToWallet'])->whereNumber('investment')->middleware('throttle:20,1')->name('controls.return');
        Route::post('/positions/{investment}/external-payout',     [\App\Http\Controllers\Financial\FinancialControlsController::class, 'externalPayout'])->whereNumber('investment')->middleware('throttle:20,1')->name('controls.payout');
        Route::post('/positions/{investment}/correction',          [\App\Http\Controllers\Financial\FinancialControlsController::class, 'correct'])->whereNumber('investment')->middleware('throttle:20,1')->name('controls.correction');
        Route::post('/withdrawals/{withdrawal}/classify',          [\App\Http\Controllers\Financial\FinancialControlsController::class, 'classifyWithdrawal'])->whereNumber('withdrawal')->middleware('throttle:30,1')->name('controls.classify');
        Route::get('/reconciliation',                              [\App\Http\Controllers\Financial\FinancialControlsController::class, 'reconciliation'])->name('controls.reconciliation');
        Route::post('/reconciliation/scan',                        [\App\Http\Controllers\Financial\FinancialControlsController::class, 'scan'])->middleware('throttle:5,1')->name('controls.scan');
        Route::post('/reconciliation/{item}/resolve',              [\App\Http\Controllers\Financial\FinancialControlsController::class, 'resolve'])->whereNumber('item')->middleware('throttle:30,1')->name('controls.resolve');
        Route::get('/fx-sources',                                  [\App\Http\Controllers\Financial\FinancialControlsController::class, 'sources'])->name('controls.sources');
        Route::post('/fx-sources',                                 [\App\Http\Controllers\Financial\FinancialControlsController::class, 'storeSource'])->middleware('throttle:10,1')->name('controls.sources.store');
        Route::get('/currency/supported',                        [CurrencyVerificationController::class, 'supported'])->name('currency.supported');
        Route::get('/currency/rates',                            [CurrencyVerificationController::class, 'rates'])->name('currency.rates');
        Route::post('/currency/bulk-verify',                     [CurrencyVerificationController::class, 'bulkVerify'])->middleware('throttle:20,1')->name('currency.bulk-verify');
        Route::post('/currency/bulk-usd',                        [CurrencyVerificationController::class, 'bulkUsd'])->middleware('throttle:20,1')->name('currency.bulk');

        // Investor financial records — NOW served by FinancialInvestorController
        // instead of AdminUserController. The admin controller route-binds any
        // user id (staff accounts included) and accepts freeze/unfreeze/reset;
        // the financial controller only serves role=investor records and only
        // allows wallet add/deduct. Same URLs and response shapes as before, so
        // the existing pages keep working. Admin routes are unchanged.
        Route::get('/investors',                  [FinancialInvestorController::class, 'index'])->name('investors.index');
        Route::get('/investors/{user}',           [FinancialInvestorController::class, 'show'])->name('investors.show');
        Route::post('/investors/{user}/balance',  [FinancialInvestorController::class, 'adjustBalance'])->name('investors.balance');

        // F-03/F-04/F-14: second-approval inbox. Reachable by financial + admin roles; the service enforces approver != requester and per-operation roles.
        Route::get('/approvals',                  [\App\Http\Controllers\Financial\FinancialApprovalController::class, 'index'])->name('approvals.index');
        Route::post('/approvals/{id}/approve',    [\App\Http\Controllers\Financial\FinancialApprovalController::class, 'approve'])->whereNumber('id')->middleware('throttle:30,1')->name('approvals.approve');
        Route::post('/approvals/{id}/reject',     [\App\Http\Controllers\Financial\FinancialApprovalController::class, 'reject'])->whereNumber('id')->middleware('throttle:30,1')->name('approvals.reject');
        Route::get('/approvals/{id}',             [\App\Http\Controllers\Financial\FinancialApprovalController::class, 'show'])->whereNumber('id')->name('approvals.show');
        Route::post('/approvals/{id}/retry',      [\App\Http\Controllers\Financial\FinancialApprovalController::class, 'retry'])->whereNumber('id')->middleware('throttle:30,1')->name('approvals.retry');
        Route::post('/approvals/{id}/cancel',     [\App\Http\Controllers\Financial\FinancialApprovalController::class, 'cancel'])->whereNumber('id')->middleware('throttle:30,1')->name('approvals.cancel');

        // Controlled, audited correction of an investment RECORD (amount /
        // ROI %). Countdown / end-date / completion controls remain admin-only
        // and are deliberately not routed here.
        Route::post('/investments/{investment}/correct', [FinancialInvestorController::class, 'correctInvestment'])->name('investments.correct');

        // Authorized, audited correction of an investor's mailing/postal
        // information (Address Line 1/2, City, State, Postal Code). Reuses
        // the same investor-scoped ownership check, reason requirement,
        // and financial_audit_logs trail as the investment correction above.
        Route::post('/investors/{user}/mailing-address', [FinancialInvestorController::class, 'correctMailingAddress'])->name('investors.mailing-address');

        // Unified transactions (read-only) + audit trail (read-only).
        Route::get('/transactions',                  [FinancialTransactionController::class, 'index'])->name('transactions.index');
        Route::get('/transactions/{type}/{id}',      [FinancialTransactionController::class, 'show'])
            ->whereIn('type', ['deposit', 'withdrawal', 'investment', 'adjustment'])->whereNumber('id')->name('transactions.show');
        Route::get('/audit-logs',                    [FinancialTransactionController::class, 'auditLogs'])->name('audit-logs.index');
        Route::get('/transactions-export',           [\App\Http\Controllers\Financial\FinancialTransactionExportController::class, 'export'])->middleware('throttle:10,1')->name('transactions.export');   // READ-ONLY, audited CSV
        Route::get('/investment-reconciliation',    [\App\Http\Controllers\Financial\InvestmentReconciliationController::class, 'index'])->name('investment-reconciliation');   // READ-ONLY
        Route::get('/balance-integrity',             [\App\Http\Controllers\Financial\BalanceIntegrityController::class, 'index'])->name('balance-integrity');   // READ-ONLY exception monitor

        // Task 5: referral bonus management + withdrawal fee configuration. Each action re-checks its Gate inside the controller (financial.* abilities);
        // approving a policy as Management-approved and reversing a credited reward are Administrator-only inside the service/gate.
        Route::prefix('referrals')->name('referrals.')->group(function () {
            $c = \App\Http\Controllers\Financial\FinancialReferralController::class;
            Route::get('/summary',               [$c, 'summary'])->name('summary');
            Route::get('/',                      [$c, 'index'])->name('index');
            Route::get('/{reward}',              [$c, 'show'])->whereNumber('reward')->name('show');
            Route::post('/{reward}/evaluate',    [$c, 'evaluate'])->whereNumber('reward')->middleware('throttle:60,1')->name('evaluate');
            Route::post('/{reward}/approve',     [$c, 'approve'])->whereNumber('reward')->middleware('throttle:30,1')->name('approve');
            Route::post('/{reward}/reject',      [$c, 'reject'])->whereNumber('reward')->middleware('throttle:30,1')->name('reject');
            Route::post('/{reward}/credit',      [$c, 'credit'])->whereNumber('reward')->middleware('throttle:20,1')->name('credit');
            Route::post('/{reward}/reverse',     [$c, 'reverse'])->whereNumber('reward')->middleware('throttle:10,1')->name('reverse');
            Route::post('/{reward}/flag',        [$c, 'flag'])->whereNumber('reward')->middleware('throttle:30,1')->name('flag');
            Route::post('/{reward}/unflag',      [$c, 'unflag'])->whereNumber('reward')->middleware('throttle:30,1')->name('unflag');
        });
        Route::get('/referrals-export', [\App\Http\Controllers\Financial\FinancialReferralController::class, 'export'])->middleware('throttle:10,1')->name('referrals.export');
        Route::get('/referral-policy',  [\App\Http\Controllers\Financial\FinancialReferralController::class, 'policy'])->name('referral-policy.show');
        Route::post('/referral-policy', [\App\Http\Controllers\Financial\FinancialReferralController::class, 'savePolicy'])->middleware('throttle:10,1')->name('referral-policy.save');
        Route::post('/referral-policy/preview', [\App\Http\Controllers\Financial\PolicyPreviewController::class, 'referral'])->middleware('throttle:30,1')->name('referral-policy.preview');   // READ-ONLY impact preview
        Route::post('/referral-policy/{policy}/approve', [\App\Http\Controllers\Financial\FinancialReferralController::class, 'approvePolicy'])->whereNumber('policy')->middleware('throttle:10,1')->name('referral-policy.approve');
        Route::post('/referral-policy/{policy}/reject',  [\App\Http\Controllers\Financial\FinancialReferralController::class, 'rejectPolicy'])->whereNumber('policy')->middleware('throttle:10,1')->name('referral-policy.reject');

        Route::prefix('withdrawal-fees')->name('withdrawal-fees.')->group(function () {
            $c = \App\Http\Controllers\Financial\FinancialWithdrawalFeeController::class;
            Route::get('/policy',                                   [$c, 'policy'])->name('policy');
            Route::post('/policy',                                  [$c, 'savePolicy'])->middleware('throttle:10,1')->name('policy.save');
            Route::post('/policy/preview',                          [\App\Http\Controllers\Financial\PolicyPreviewController::class, 'withdrawalFee'])->middleware('throttle:30,1')->name('policy.preview');   // READ-ONLY impact preview
            Route::post('/policy/{policy}/approve',                 [$c, 'approvePolicy'])->whereNumber('policy')->middleware('throttle:10,1')->name('policy.approve');
            Route::post('/policy/{policy}/reject',                  [$c, 'rejectPolicy'])->whereNumber('policy')->middleware('throttle:10,1')->name('policy.reject');
            Route::get('/summary',                                  [$c, 'summary'])->name('summary');
            Route::get('/reconciliation',                           [$c, 'reconciliation'])->name('reconciliation');
            Route::get('/withdrawals',                              [$c, 'withdrawals'])->name('withdrawals');
            Route::get('/withdrawals/{withdrawal}/events',          [$c, 'events'])->whereNumber('withdrawal')->name('events');
            Route::post('/withdrawals/{withdrawal}/adjust',         [$c, 'adjust'])->whereNumber('withdrawal')->middleware('throttle:20,1')->name('adjust');
        });

        // Financial Team mailbox — extends the existing messages table.
        // Static paths are declared before the {investor} ones.
        Route::get('/messages',                      [FinancialMessageController::class, 'index'])->name('messages.index');
        Route::get('/messages/unread-count',         [FinancialMessageController::class, 'unreadCount'])->name('messages.unread-count');
        Route::get('/messages/broadcasts',           [FinancialMessageController::class, 'broadcasts'])->name('messages.broadcasts');
        Route::get('/messages/broadcasts/{broadcastId}', [FinancialMessageController::class, 'broadcastShow'])->name('messages.broadcasts.show');
        Route::post('/messages/broadcast',           [FinancialMessageController::class, 'broadcast'])->middleware('throttle:10,1')->name('messages.broadcast');
        Route::get('/messages/{investor}',           [FinancialMessageController::class, 'show'])->whereNumber('investor')->name('messages.show');
        Route::post('/messages/{investor}/send',     [FinancialMessageController::class, 'send'])->whereNumber('investor')->middleware('throttle:60,1')->name('messages.send');

        // Financial Team access to the existing Email Center (Brevo email:
        // compose, bulk, templates, logs). Same code as the admin Email Center
        // via FinancialEmailController (extends AdminEmailController), scoped
        // to department = 'financial', gated by financial.communicate /
        // financial.issue-notices, and written to the financial audit trail.
        Route::prefix('email-center')->name('email-center.')->group(function () {
            Route::get('/dashboard',          [FinancialEmailController::class, 'dashboard'])->name('dashboard');
            Route::get('/countries',          [FinancialEmailController::class, 'countries'])->name('countries');
            Route::get('/plans',              [FinancialEmailController::class, 'plans'])->name('plans');
            Route::get('/investors/search',   [FinancialEmailController::class, 'searchInvestors'])->name('investors.search');

            Route::post('/send',              [FinancialEmailController::class, 'send'])->middleware('throttle:60,1')->name('send');
            Route::post('/send-test',         [FinancialEmailController::class, 'sendTest'])->middleware('throttle:10,1')->name('send-test');

            Route::get('/bulk/count',         [FinancialEmailController::class, 'bulkCount'])->name('bulk.count');
            Route::post('/bulk/send',         [FinancialEmailController::class, 'bulkSend'])->middleware('throttle:10,1')->name('bulk.send');

            Route::get('/templates',              [FinancialEmailController::class, 'templatesIndex'])->name('templates.index');
            Route::post('/templates',             [FinancialEmailController::class, 'templatesStore'])->name('templates.store');
            Route::put('/templates/{template}',   [FinancialEmailController::class, 'templatesUpdate'])->name('templates.update');
            Route::delete('/templates/{template}',[FinancialEmailController::class, 'templatesDestroy'])->name('templates.destroy');

            Route::get('/logs',               [FinancialEmailController::class, 'logs'])->name('logs');
            Route::get('/logs/{sentEmail}',   [FinancialEmailController::class, 'logsShow'])->whereNumber('sentEmail')->name('logs.show');
        });

        // Financial Team Notices in the News & Information Centre
        // (existing announcements table; own-department items only).
        Route::get('/notices',                          [FinancialNoticeController::class, 'index'])->name('notices.index');
        Route::post('/notices',                         [FinancialNoticeController::class, 'store'])->name('notices.store');
        Route::post('/notices/{announcement}/publish',   [FinancialNoticeController::class, 'publish'])->name('notices.publish');
        Route::post('/notices/{announcement}/unpublish', [FinancialNoticeController::class, 'unpublish'])->name('notices.unpublish');

        // Notifications — the exact same controller/table investors use
        // (Auth::user()->notifications()), just reached from here. New
        // deposit/withdrawal notifications are pushed to financial+admin
        // users the same way (see FinancialNotificationService).
        Route::get('/notifications',                      [NotificationController::class, 'index'])->name('notifications.index');
        Route::post('/notifications/{notification}/read', [NotificationController::class, 'markAsRead'])->name('notifications.read');
        Route::delete('/notifications/{notification}',    [NotificationController::class, 'destroy'])->name('notifications.destroy');

        // Profile — own account only, no route parameter, so there's no
        // way to target anyone else's user record through this.
        Route::get('/profile',           [\App\Http\Controllers\Financial\FinancialProfileController::class, 'show'])->name('profile.show');
        Route::post('/profile/password', [\App\Http\Controllers\Financial\FinancialProfileController::class, 'changePassword'])->name('profile.password');
    });

    Route::get('/notifications/mark-all-read', function (Request $request) {
        $user = $request->user();
        $user->unreadNotifications->markAsRead();
        return response()->json(['message' => 'All notifications marked as read.']);
    })->name('notifications.mark-all-read');

    /*
    |--------------------------------------------------------------------
    | MARVFLOW TEAM DASHBOARD
    |--------------------------------------------------------------------
    | Smart System Investment's external development team (MarvFlow
    | Technologies), NOT part of SSI's own admin/financial hierarchy —
    | gated by MarvflowMiddleware, which deliberately does NOT let admin
    | through the way FinancialMiddleware does for financial. See that
    | middleware's docblock and the final report for why.
    */
    Route::middleware('marvflow')
        ->prefix('marvflow')
        ->name('marvflow.')
        ->group(function () {

        Route::get('/dashboard', [MarvflowDashboardController::class, 'index'])->name('dashboard');

        // Requests — view/reply/status open to both marvflow_member and
        // marvflow_lead; reassigning to someone else and changing
        // priority are lead-only (marvflow.lead middleware stacked on
        // just those two routes below).
        Route::get('/requests',                [MarvflowRequestController::class, 'index'])->name('requests.index');
        Route::get('/requests/{id}',           [MarvflowRequestController::class, 'show'])->name('requests.show');
        Route::post('/requests/{id}/reply',    [MarvflowRequestController::class, 'reply'])->name('requests.reply');
        Route::get('/requests/{id}/attachments/{attachment}', [MarvflowRequestController::class, 'downloadAttachment'])->whereNumber(['id', 'attachment'])->middleware('throttle:120,1')->name('requests.attachments.download');
        Route::post('/requests/{id}/status',   [MarvflowRequestController::class, 'updateStatus'])->name('requests.status');

        // Direct messages to SSI Admin / Financial Team (static paths before {id}).
        Route::get('/messages/recipients',     [MarvflowMessageController::class, 'recipients'])->middleware(EnsureMessagingAccountActive::class)->name('messages.recipients');
        Route::get('/messages/unread-count',   [MarvflowMessageController::class, 'unreadCount'])->middleware(EnsureMessagingAccountActive::class)->name('messages.unread-count');
        Route::get('/messages',                [MarvflowMessageController::class, 'index'])->middleware(EnsureMessagingAccountActive::class)->name('messages.index');
        Route::post('/messages',               [MarvflowMessageController::class, 'store'])->middleware('throttle:20,1')->middleware(EnsureMessagingAccountActive::class)->name('messages.store');
        Route::post('/messages/direct',        [MarvflowMessageController::class, 'storeDirect'])->middleware('throttle:30,1')->middleware(EnsureMessagingAccountActive::class)->name('messages.direct');
        Route::get('/messages/{id}',           [MarvflowMessageController::class, 'show'])->whereNumber('id')->middleware(EnsureMessagingAccountActive::class)->name('messages.show');
        Route::post('/messages/{id}/reply',    [MarvflowMessageController::class, 'reply'])->whereNumber('id')->middleware('throttle:30,1')->middleware(EnsureMessagingAccountActive::class)->name('messages.reply');
        Route::post('/requests/{id}/assign',   [MarvflowRequestController::class, 'assign'])->name('requests.assign');

        Route::middleware('marvflow.lead')->group(function () {
            Route::post('/requests/{id}/priority', [MarvflowRequestController::class, 'updatePriority'])->name('requests.priority');
        });

        Route::get('/team', [MarvflowTeamController::class, 'index'])->name('team.index');

        // Notifications — same shared controller/table every other role
        // uses (Auth::user()->notifications()).
        Route::get('/notifications',                      [NotificationController::class, 'index'])->name('notifications.index');
        Route::post('/notifications/{notification}/read', [NotificationController::class, 'markAsRead'])->name('notifications.read');
        Route::delete('/notifications/{notification}',    [NotificationController::class, 'destroy'])->name('notifications.destroy');

        Route::get('/profile',           [MarvflowProfileController::class, 'show'])->name('profile.show');
        Route::post('/profile/password', [MarvflowProfileController::class, 'changePassword'])->name('profile.password');
    });
});

// TASK 3 — Mailing module (General Public / Investor mailing). Self-contained route file.
require __DIR__ . '/mailing.php';

// TASK 4 — News & Media module. Self-contained route file.
require __DIR__ . '/news.php';

require __DIR__ . '/programmes.php';

// CENTRAL FORM MANAGEMENT SYSTEM — public/programme/recruitment forms, applications, Registration Team workspace. Self-contained route file.
require __DIR__ . '/forms.php';

// REGISTRATION TEAM COMMUNICATION (Dec 2026) — Management <-> Registration Team messages, and Registration Team -> MarvFlow requests.
require __DIR__ . '/registration_messages.php';
