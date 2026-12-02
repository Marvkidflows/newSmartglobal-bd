<?php
// LOCATION: app/Support/AccountStatusPolicy.php
//
// Reads config/account_status.php. Used by CheckAccountStatus (enforcement), AdminUserController (validation + transitions),
// FinancialInvestorController (read-only visibility) and the /user payload (what the investor is told).

namespace App\Support;

use App\Models\User;

class AccountStatusPolicy
{
    /** Statuses Management may assign to an investor. */
    public static function assignable(): array
    {
        return array_keys(array_filter(config('account_status.investor_statuses', []), fn ($s) => !empty($s['assignable'])));
    }

    /** Every status value that may legitimately exist in the users.status column (includes legacy). */
    public static function known(): array
    {
        return array_keys(config('account_status.investor_statuses', []));
    }

    public static function label(?string $status): string
    {
        $status = self::normalise($status);
        return config("account_status.investor_statuses.{$status}.label") ?? ucfirst($status);
    }

    public static function normalise(?string $status): string
    {
        $s = strtolower(trim((string) $status));
        return $s === '' ? 'active' : $s;
    }

    /** Policy for a status; unknown values fail safe to the suspended policy. */
    public static function policyFor(?string $status): array
    {
        $status = self::normalise($status);
        $policies = config('account_status.policies', []);
        return $policies[$status] ?? $policies['suspended'];
    }

    public static function blockedWriteRoutes(?string $status): array
    {
        return self::policyFor($status)['blocked_write_routes'] ?? [];
    }

    /** Structured description for the investor, the Financial Team and Management (no secrets, no internal data). */
    public static function describe(?User $user): array
    {
        $status = self::normalise($user?->status);
        $policy = self::policyFor($status);
        return [
            'status'       => $status,
            'label'        => self::label($status),
            'is_limited'   => $status !== 'active',
            'restrictions' => $policy['restrictions'] ?? [],
            'message'      => $policy['summary'] ?? null,
            'support_path' => config('account_status.support_path', '/investor/messages'),
        ];
    }
}
