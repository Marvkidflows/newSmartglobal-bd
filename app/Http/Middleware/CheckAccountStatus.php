<?php
// LOCATION: app/Http/Middleware/CheckAccountStatus.php
//
// Investor account-status enforcement. The per-status route lists live in config/account_status.php (read through
// App\Support\AccountStatusPolicy) so Management, the Financial Team and the investor all see the same rules that are enforced here.
//   deactivated -> token revoked, every request refused (unchanged)
//   suspended   -> unchanged list: deposits, withdrawals, investments, profile, withdrawal-pin writes refused
//   frozen      -> unchanged list: deposits, withdrawals, investments, withdrawal-pin writes refused
//   restricted  -> NEW: withdrawals, investments, withdrawal-pin writes refused (deposits/profile/KYC/messaging stay available)
//   inactive / unknown -> fail-safe: enforced like suspended
// Reads (GET) are always allowed.

namespace App\Http\Middleware;

use App\Support\AccountStatusPolicy;
use Closure;
use Illuminate\Http\Request;

class CheckAccountStatus
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if (!$user) return $next($request);

        $status = AccountStatusPolicy::normalise($user->status);

        // ── DEACTIVATED — kill the token and block immediately, any method ────
        if ($status === 'deactivated') {
            $user->currentAccessToken()?->delete();
            return response()->json([
                'success' => false,
                'status'  => 'deactivated',
                'message' => 'Your account has been deactivated. Please contact support.',
            ], 401);
        }

        if ($status === 'active' || $user->role === 'admin' || $request->isMethod('GET')) {
            return $next($request);
        }

        $blocked = collect(AccountStatusPolicy::blockedWriteRoutes($status))
            ->some(fn ($route) => $request->is("api/investor-investment/{$route}*"));

        if ($blocked) {
            $info = AccountStatusPolicy::describe($user);
            return response()->json([
                'success'      => false,
                'status'       => $status,
                'code'         => 'account_' . $status,
                'message'      => $info['message'] ?? 'This action is not available for your account. Please contact support.',
                'restrictions' => $info['restrictions'],
                'support_path' => $info['support_path'],
            ], 403);
        }

        return $next($request);
    }
}
