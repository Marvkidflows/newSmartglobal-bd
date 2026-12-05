<?php
// LOCATION: app/Models/RegistrationForm.php   (NEW — Central Form Management System)
// One configurable public / investor-dashboard form (recruitment profile, programme, opportunity ...). Created and managed by the Registration
// Team; nothing about any programme is hardcoded.

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RegistrationForm extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'opens_at' => 'datetime', 'closes_at' => 'datetime', 'archived_at' => 'datetime', 'window_start_date' => 'date:Y-m-d', 'window_end_date' => 'date:Y-m-d',
        'enabled' => 'boolean', 'visibility_public' => 'boolean', 'visibility_investor' => 'boolean',
        'version' => 'integer',
        'submitted_for_approval_at' => 'datetime', 'approved_at' => 'datetime', 'published_at' => 'datetime', 'unpublished_at' => 'datetime',
        'configuration' => 'array', 'suspended_at' => 'datetime',
    ];

    public function fields(): HasMany { return $this->hasMany(RegistrationFormField::class, 'form_id')->orderBy('sort_order')->orderBy('id'); }
    public function events(): HasMany { return $this->hasMany(RegistrationFormEvent::class, 'form_id')->orderBy('id'); }
    public function versions(): HasMany { return $this->hasMany(RegistrationFormVersion::class, 'form_id')->orderBy('version'); }
    public function submissions(): HasMany { return $this->hasMany(RegistrationFormSubmission::class, 'form_id'); }
    public function flyer(): BelongsTo { return $this->belongsTo(RegistrationFormMedia::class, 'flyer_media_id'); }
    public function banner(): BelongsTo { return $this->belongsTo(RegistrationFormMedia::class, 'banner_media_id'); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }

    /**
     * open | opens_soon | closed | unavailable (not published, or switched off).
     * `closes_at` is exclusive: at exactly closes_at the form is closed; at exactly opens_at it is open.
     */
    public function isArchived(): bool { return $this->status === 'archived'; }

    /**
     * Three SEPARATE settings (Management, 3 Dec 2026):
     *   listedPublicly()            the card, flyer, description, benefits and requirements are shown on the public website
     *                               (configuration.public_listing, default true) — independent of who may apply;
     *   acceptsPublicApplications() members of the public apply without an investor login (visibility_public) — ALWAYS false when the form is
     *                               "Ranked SSI investors only", whatever the checkbox says, so a ranked-only form can never take a public application;
     *   visibility_investor         investors apply from the Investor Dashboard (rank rule checked there).
     */
    public function listedPublicly(): bool
    {
        return (bool) ($this->requirementConfig()['public_listing'] ?? true) && ($this->visibility_public || $this->visibility_investor);
    }

    public function acceptsPublicApplications(): bool
    {
        return (bool) $this->visibility_public && ! $this->requirementConfig()['investor_rank_required'];
    }

    /** Suspended by Management: offline, and the Registration Team cannot put it back online until Management lifts the suspension. */
    public function isSuspended(): bool { return $this->suspended_at !== null; }

    /**
     * The form's own requirements configuration (set by the Registration Team) over the defaults in config/forms.php. Nothing programme-specific
     * is hard-coded: a form that never saved "Ranked investors only" falls back to the legacy config list forms.ranked_investor_forms.
     */
    /**
     * Rank rule for Investor Dashboard applications, checked against SSI's real ranking system (Dec 2026 verification):
     *   - the investor must HOLD a rank (users.investor_rank_id), AND
     *   - that rank must be officially ACTIVE (users.rank_status = 'active'): a suspended or revoked rank keeps investor_rank_id in the
     *     database (RankStatusService only changes rank_status), so investor_rank_id alone is NOT enough, AND
     *   - if the form sets a minimum rank (configuration.minimum_rank_level, e.g. 3 = Gold), the rank's level must be at least that.
     * @return array{investor_eligible:bool, requires_rank:bool, ineligible_reason?:?string, minimum_rank?:?string}
     */
    public function rankEligibility(?User $user): array
    {
        $cfg = $this->requirementConfig();
        if (! $cfg['investor_rank_required']) {
            return ['investor_eligible' => true, 'requires_rank' => false];
        }
        $min = isset($cfg['minimum_rank_level']) && $cfg['minimum_rank_level'] !== null ? (int) $cfg['minimum_rank_level'] : null;
        $minName = $min ? (InvestorRank::where('level', $min)->value('name') ?? ('level ' . $min)) : null;
        $rank = $user && $user->investor_rank_id ? InvestorRank::find($user->investor_rank_id) : null;

        $reason = null;
        if (! $rank) {
            $reason = 'This programme is for ranked SSI investors, and your account does not hold a rank yet.';
        } elseif (($user->rank_status ?? 'active') !== 'active') {
            $reason = 'This programme is for ranked SSI investors, and your rank is currently ' . $user->rank_status . '.';
        } elseif ($min !== null && (int) $rank->level < $min) {
            $reason = "This programme is for SSI investors ranked {$minName} or above. Your current rank is {$rank->name}.";
        }

        return ['investor_eligible' => $reason === null, 'requires_rank' => true, 'ineligible_reason' => $reason, 'minimum_rank' => $minName];
    }

    /**
     * Who may APPLY (Management, 4 Dec 2026). One of four audiences, chosen by Registration Officers / Leads; stored as the existing switches so every
     * submission path keeps using the same columns:
     *   ranked_investors      visibility_investor, rank required   (active account + approved KYC + active rank >= minimum)
     *   investors             visibility_investor, no rank         (active account + approved KYC)
     *   public                visibility_public only               (no investor account, no KYC)
     *   investors_and_public  both                                 (investors as above; the public without an account)
     * Showing the flyer/card on the public website is a SEPARATE switch (configuration.public_listing).
     */
    public const AUDIENCES = ['ranked_investors', 'investors', 'public', 'investors_and_public'];

    public function audience(): ?string
    {
        $rank = $this->requirementConfig()['investor_rank_required'];
        if ($this->visibility_investor && $rank) return 'ranked_investors';
        if ($this->visibility_investor && $this->visibility_public) return 'investors_and_public';
        if ($this->visibility_investor) return 'investors';
        if ($this->visibility_public) return 'public';
        return null;
    }

    /** The column values for an audience. */
    public static function audienceSwitches(string $audience): array
    {
        return match ($audience) {
            'ranked_investors'     => ['visibility_public' => false, 'visibility_investor' => true, 'investor_rank_required' => true],
            'investors'            => ['visibility_public' => false, 'visibility_investor' => true, 'investor_rank_required' => false],
            'public'               => ['visibility_public' => true, 'visibility_investor' => false, 'investor_rank_required' => false],
            'investors_and_public' => ['visibility_public' => true, 'visibility_investor' => true, 'investor_rank_required' => false],
        };
    }

    /** The rules in force right now, stored on each submission so later changes never re-judge it. */
    public function eligibilitySnapshot(string $channel): array
    {
        $cfg = $this->requirementConfig();
        return ['audience' => $this->audience(), 'channel' => $channel, 'visibility_public' => (bool) $this->visibility_public,
            'visibility_investor' => (bool) $this->visibility_investor, 'investor_rank_required' => (bool) $cfg['investor_rank_required'],
            'minimum_rank_level' => $cfg['minimum_rank_level'] ?? null, 'kyc_required' => $channel === 'investor', 'form_version' => $this->version,
            'recorded_at' => now()->toIso8601String()];
    }

    /**
     * Every Investor Portal application (both investor audiences): an ACTIVE investor account with COMPLETED AND APPROVED KYC
     * (kyc_status 'approved' AND kyc_verified, the same test the referral rules use). Then, only for "ranked investors only", the rank rule.
     * @return array{investor_eligible:bool, requires_rank:bool, requires_kyc:bool, ineligible_code?:?string, ineligible_reason?:?string, minimum_rank?:?string}
     */
    public function investorEligibility(?User $user): array
    {
        $rank = $this->rankEligibility($user);
        $base = ['requires_kyc' => true, 'requires_rank' => $rank['requires_rank'], 'minimum_rank' => $rank['minimum_rank'] ?? null];
        if (! $user || $user->role !== 'investor' || ($user->status ?? 'active') !== 'active') {
            return $base + ['investor_eligible' => false, 'ineligible_code' => 'account_inactive', 'ineligible_reason' => 'Your SSI investor account must be active to apply.'];
        }
        if (($user->kyc_status ?? null) !== 'approved' || ! (bool) $user->kyc_verified) {
            return $base + ['investor_eligible' => false, 'ineligible_code' => 'kyc_required', 'ineligible_reason' => 'This programme needs completed and approved KYC on your SSI investor account.'];
        }
        if (! $rank['investor_eligible']) {
            return $base + ['investor_eligible' => false, 'ineligible_code' => 'rank_required', 'ineligible_reason' => $rank['ineligible_reason']];
        }
        return $base + ['investor_eligible' => true, 'ineligible_code' => null, 'ineligible_reason' => null];
    }

    public function requirementConfig(): array
    {
        $own = is_array($this->configuration) ? $this->configuration : [];
        $out = array_replace_recursive((array) config('forms.configuration.defaults', []), $own);
        if (! array_key_exists('investor_rank_required', $own)) {
            $out['investor_rank_required'] = in_array($this->slug, (array) config('forms.ranked_investor_forms', []), true);
        }
        $out['investor_rank_required'] = (bool) $out['investor_rank_required'];
        return $out;
    }

    public function availability(?CarbonInterface $now = null): string
    {
        if ($this->status !== 'published' || ! $this->enabled || $this->suspended_at !== null) {
            return 'unavailable';
        }
        $now ??= now();
        if ($this->opens_at && $now->lt($this->opens_at)) {
            return 'opens_soon';
        }
        if ($this->closes_at && $now->gte($this->closes_at)) {
            return 'closed';
        }
        return 'open';
    }

    /** The single rule every submission path uses. $audience: 'public' | 'investor'. */
    public function acceptsApplications(string $audience = 'public', ?CarbonInterface $now = null): bool
    {
        if ($this->availability($now) !== 'open') {
            return false;
        }
        return $audience === 'investor' ? (bool) $this->visibility_investor : $this->acceptsPublicApplications();
    }

    /** Registration records are retained for audit: they are never hard-deleted. Archive the form instead. */
    protected static function booted(): void
    {
        static::deleting(function () {
            throw new \LogicException('Registration records are retained and cannot be deleted.');
        });
    }
}
