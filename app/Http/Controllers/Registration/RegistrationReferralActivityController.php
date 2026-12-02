<?php
// LOCATION: app/Http/Controllers/Registration/RegistrationReferralActivityController.php
//
// READ-ONLY referral activity for the Registration Team (and Management): who referred whom, and how far the referred person has got with
// registration / KYC. It deliberately shows NO amounts, rewards, balances or ledger data and offers NO actions — reward review, crediting and
// policy remain with the Financial Team (financial.* gates) and Management. Nothing here changes referral calculations or balances.
//   GET /api/registration/referral-activity?q=&page=

namespace App\Http\Controllers\Registration;

use App\Http\Controllers\Controller;
use App\Models\Referral;
use App\Models\ReferralEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RegistrationReferralActivityController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless(in_array($request->user()?->role, ['registration_member', 'registration_lead', 'admin'], true), 403);

        $q = Referral::query()->with(['referrer:id,name,email', 'referred:id,name,email,registration_stage,registration_completed,kyc_status,created_at'])
            ->orderByDesc('id');
        $term = trim((string) $request->query('q', ''));
        if ($term !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $term) . '%';
            $q->where(fn ($w) => $w->whereHas('referrer', fn ($u) => $u->where('name', 'like', $like)->orWhere('email', 'like', $like))
                ->orWhereHas('referred', fn ($u) => $u->where('name', 'like', $like)->orWhere('email', 'like', $like)));
        }
        $page = $q->paginate(25)->withQueryString();
        $ids = collect($page->items())->pluck('referred_id')->filter()->all();
        $funnel = ReferralEvent::whereIn('referred_id', $ids)->orderBy('id')->get(['referred_id', 'event', 'created_at'])->groupBy('referred_id');

        return response()->json([
            'data' => collect($page->items())->map(fn (Referral $r) => [
                'id' => $r->id, 'referred_at' => optional($r->created_at)->toIso8601String(),
                'referrer' => $r->referrer ? ['id' => $r->referrer->id, 'name' => $r->referrer->name, 'account_id' => $r->referrer->account_id] : null,
                'referred' => $r->referred ? ['id' => $r->referred->id, 'name' => $r->referred->name, 'registration_stage' => $r->referred->registration_stage,
                    'registration_completed' => (bool) $r->referred->registration_completed, 'kyc_status' => $r->referred->kyc_status] : null,
                'events' => ($funnel[$r->referred_id] ?? collect())->map(fn ($e) => ['event' => $e->event, 'at' => optional($e->created_at)->toIso8601String()])->values(),
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'note' => 'Read-only. Reward amounts and payouts are handled by the Financial Team.',
        ]);
    }
}
