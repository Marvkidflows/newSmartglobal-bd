<?php
// LOCATION: config/account_status.php
//
// SSI investor account-status policy (single source of truth, read by App\Support\AccountStatusPolicy).
//
// Required SSI investor statuses: active, suspended, frozen, restricted.
// 'deactivated' is kept as the existing account-closure state (login blocked, tokens revoked) — it is NOT one of the four day-to-day statuses.
// 'inactive' is a LEGACY value: it remains valid in the database so existing rows are not broken, but it can no longer be assigned to an
// investor and is enforced exactly like 'suspended' (fail-safe). Any unknown status is also enforced like 'suspended'.
//
// Route fragments are matched against "api/investor-investment/{fragment}*" (e.g. investor/withdrawals -> /api/investor-investment/investor/withdrawals) (the existing investor API prefix) for NON-GET requests only.
// Reading (GET) is always allowed so the investor can see their dashboard, balances and history.

return [

    'investor_statuses' => [
        'active'      => ['label' => 'Active',      'assignable' => true],
        'suspended'   => ['label' => 'Suspended',   'assignable' => true],
        'frozen'      => ['label' => 'Frozen',      'assignable' => true],
        'restricted'  => ['label' => 'Restricted',  'assignable' => true],
        'deactivated' => ['label' => 'Deactivated', 'assignable' => true],    // account closure (existing behaviour)
        'inactive'    => ['label' => 'Inactive (legacy)', 'assignable' => false],
    ],

    'policies' => [

        'active' => [
            'blocked_write_routes' => [],
            'summary' => null,
            'restrictions' => [],
        ],

        // Existing suspension behaviour (unchanged): all money movement, investing, profile/KYC and PIN writes are disabled.
        'suspended' => [
            'blocked_write_routes' => ['investor/deposits', 'investor/withdrawals', 'investor/investments', 'investor/profile', 'investor/withdrawal-pin'],
            'summary' => 'Your account is suspended. You can still sign in, view your dashboard and message support, but deposits, withdrawals, new investments and profile changes are disabled.',
            'restrictions' => ['deposits', 'withdrawals', 'investments', 'profile_updates', 'withdrawal_pin_changes'],
        ],

        // Existing freeze behaviour (unchanged): financial operations only.
        'frozen' => [
            'blocked_write_routes' => ['investor/deposits', 'investor/withdrawals', 'investor/investments', 'investor/withdrawal-pin'],
            'summary' => 'Your account is frozen. Deposits, withdrawals, new investments and withdrawal-PIN changes are disabled until the freeze is lifted. You can still view your account and message support.',
            'restrictions' => ['deposits', 'withdrawals', 'investments', 'withdrawal_pin_changes'],
        ],

        // NEW explicit policy. Restricted is narrower than frozen: money cannot LEAVE the account and no new investment can be placed,
        // but the investor can still make/confirm deposits (and ask the Financial Team about them), update their profile and KYC so the
        // issue can be resolved, and message support. Adjust here if Management decides on a different scope.
        'restricted' => [
            'blocked_write_routes' => ['investor/withdrawals', 'investor/investments', 'investor/withdrawal-pin'],
            'summary' => 'Your account is restricted. Withdrawals, new investments and withdrawal-PIN changes are disabled. Deposits, profile/KYC updates and messages to support remain available so the restriction can be resolved.',
            'restrictions' => ['withdrawals', 'investments', 'withdrawal_pin_changes'],
        ],

        // Legacy / fail-safe: enforced like suspended.
        'inactive' => [
            'blocked_write_routes' => ['investor/deposits', 'investor/withdrawals', 'investor/investments', 'investor/profile', 'investor/withdrawal-pin'],
            'summary' => 'Your account is inactive. Please contact support to have it reviewed.',
            'restrictions' => ['deposits', 'withdrawals', 'investments', 'profile_updates', 'withdrawal_pin_changes'],
        ],
    ],

    // Where a restricted / suspended / frozen investor is told to go. Uses the existing in-dashboard messaging (not Telegram).
    'support_path' => '/investor/messages',
];
