<?php
// LOCATION: app/Services/Registration/PortalInvitationService.php
//
// One-time, expiring set-password invitations for the two SEPARATE portal account types:
//   programme  -> programme_participants  (programme dashboards)
//   applicant  -> applicant_accounts      (SSI Applicant Portal)
// Neither is a `users` row: no investor account, wallet, KYC or financial record is ever created here.
// Only the SHA-256 of the token is stored; the plaintext exists only in the e-mail link (URL fragment, so it is not sent to servers or logged).
// Duplicate protection: while a usable invitation exists for the same account, a new one is NOT created (the caller is told it is pending).

namespace App\Services\Registration;

use App\Models\Applicant\ApplicantAccount;
use App\Models\PortalInvitation;
use App\Models\Programme\ProgrammeParticipant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PortalInvitationService
{
    public const PORTALS = ['programme', 'applicant'];

    public function ttlHours(): int
    {
        return max(1, (int) config('registration.portal_invitation_ttl_hours', 168));
    }

    /** @return array{invitation: PortalInvitation, token: ?string, created: bool} token is null when an existing usable invitation was reused */
    public function issue(string $portal, int $accountId, string $email, ?User $actor, ?int $submissionId): array
    {
        $this->assertPortal($portal);

        return DB::transaction(function () use ($portal, $accountId, $email, $actor, $submissionId) {
            $pending = PortalInvitation::where('portal', $portal)->where('account_id', $accountId)
                ->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->lockForUpdate()->first();
            if ($pending) {
                return ['invitation' => $pending, 'token' => null, 'created' => false];
            }

            $token = Str::random(48);
            $inv = PortalInvitation::create([
                'portal' => $portal, 'account_id' => $accountId, 'email' => strtolower(trim($email)), 'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addHours($this->ttlHours()), 'invited_by' => $actor?->id, 'submission_id' => $submissionId,
            ]);

            return ['invitation' => $inv, 'token' => $token, 'created' => true];
        });
    }

    /** True when the account has already accepted an invitation (i.e. it has a password the person chose). */
    public function hasAccepted(string $portal, int $accountId): bool
    {
        return PortalInvitation::where('portal', $portal)->where('account_id', $accountId)->whereNotNull('accepted_at')->exists();
    }

    /** Set the password from a valid invitation. Single use; every other pending invitation for the account is revoked. */
    public function accept(string $portal, string $token, string $password): ApplicantAccount|ProgrammeParticipant
    {
        $this->assertPortal($portal);

        return DB::transaction(function () use ($portal, $token, $password) {
            $inv = PortalInvitation::where('portal', $portal)->where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
            if (!$inv || !$inv->isUsable()) {
                throw ValidationException::withMessages(['token' => 'This invitation link is invalid or has expired. Ask the SSI Registration Team for a new one.']);
            }
            $account = $portal === 'programme' ? ProgrammeParticipant::find($inv->account_id) : ApplicantAccount::find($inv->account_id);
            if (!$account) {
                throw ValidationException::withMessages(['token' => 'This invitation link is invalid or has expired.']);
            }
            $account->forceFill(['password' => $password])->save();   // 'hashed' cast
            $inv->forceFill(['accepted_at' => now()])->save();
            PortalInvitation::where('portal', $portal)->where('account_id', $inv->account_id)->where('id', '!=', $inv->id)
                ->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
            if (method_exists($account, 'tokens')) {
                $account->tokens()->delete();   // any session from before the password was set ends
            }

            return $account;
        });
    }

    private function assertPortal(string $portal): void
    {
        if (!in_array($portal, self::PORTALS, true)) {
            throw new \InvalidArgumentException("Unknown portal [$portal].");
        }
    }
}
