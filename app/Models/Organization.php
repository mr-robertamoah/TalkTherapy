<?php

namespace App\Models;

use App\Enums\FileTagEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationInvoiceStatusEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Traits\HasTaggedFiles;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class Organization extends Model
{
    use HasFactory, HasTaggedFiles, SoftDeletes;

    protected $fillable = [
        'name',
        'legal_name',
        'registration_number',
        'description',
        'email',
        'phone',
        'logo_id',
        'is_provider',
        'is_consumer',
        'self_apply_enabled',
    ];

    protected $casts = [
        'is_provider' => 'boolean',
        'is_consumer' => 'boolean',
        'self_apply_enabled' => 'boolean',
        'verified_at' => 'datetime',
        'billing_suspended_at' => 'datetime',
        'billing_suspension_lifted_at' => 'datetime',
    ];

    public function admins()
    {
        return $this->belongsToMany(User::class, 'organization_admins')
            ->withPivot(['role'])
            ->withTimestamps();
    }

    public function organizationCounsellors()
    {
        return $this->hasMany(OrganizationCounsellor::class);
    }

    public function members()
    {
        return $this->hasMany(OrganizationMember::class);
    }

    // TT-7.3b-a/SCRUM-231: at most one row (unique FK) -- what a future pay-per-use/retainer
    // charge (TT-7.3b-c/-e) charges against via PaystackClient::chargeAuthorization().
    public function paymentInstrument()
    {
        return $this->hasOne(OrganizationPaymentInstrument::class);
    }

    // SCRUM-566 (SCRUM-561 M4): the card a charge may use -- for a real charge only a real card (one registered while
    // payments were simulated is the same as none), for a simulated charge whichever is on file (nothing is sent).
    public function paymentInstrumentFor(bool $simulatedCharge): ?OrganizationPaymentInstrument
    {
        $instrument = $this->paymentInstrument;

        return $instrument && ($simulatedCharge || ! $instrument->is_simulated) ? $instrument : null;
    }

    // TT-7.3b-e/SCRUM-236: the inverse of OrganizationInvoice::organization() -- not previously
    // needed since GetOrganizationRetainerInvoicesAction queries OrganizationInvoice directly, but
    // SCRUM-245's admin billing-suspension view needs each suspended org's own latest failed
    // invoice, hence latestFailedInvoice() below.
    public function invoices()
    {
        return $this->hasMany(OrganizationInvoice::class);
    }

    // SCRUM-542 (P8-2): the organisation's revenue shares of its counsellors' personal earnings.
    public function organizationEarnings(): HasMany
    {
        return $this->hasMany(OrganizationEarning::class);
    }

    // SCRUM-544 (P8-4): where its revenue share is paid -- at most one (unique organization_id).
    public function payoutAccount(): HasOne
    {
        return $this->hasOne(OrganizationPayoutAccount::class);
    }

    // SCRUM-545 (P8-5): payouts of its revenue share.
    public function organizationPayouts(): HasMany
    {
        return $this->hasMany(OrganizationPayout::class);
    }

    public function payoutAccountEvents(): HasMany
    {
        return $this->hasMany(OrganizationPayoutAccountEvent::class);
    }

    // SCRUM-553: who was added, removed, promoted or demoted as an owner or admin, and by whom.
    public function adminEvents(): HasMany
    {
        return $this->hasMany(OrganizationAdminEvent::class);
    }

    public function contactEmailEvents(): HasMany
    {
        return $this->hasMany(OrganizationContactEmailEvent::class);
    }

    // SCRUM-553 (security review M3): how many days back a former contact email still hears of security events.
    public const CONTACT_EMAIL_MEMORY_DAYS = 30;

    // SCRUM-553: every contact email this organisation has had in the last 30 days -- the current one first, then the
    // ones it was changed from or to -- once each (case-insensitive). Security notices go to all of them, so an admin
    // who changes the address can't also silence the old one.
    /** @return array<int, string> */
    public function recentContactEmails(): array
    {
        $history = $this->contactEmailEvents()
            ->where('created_at', '>=', now()->subDays(self::CONTACT_EMAIL_MEMORY_DAYS))
            ->latest('id')
            ->get(['from_email', 'to_email'])
            ->flatMap(fn (OrganizationContactEmailEvent $event) => [$event->to_email, $event->from_email]);

        return collect([$this->email])->merge($history)
            ->filter(fn ($email) => is_string($email) && trim($email) !== '')
            ->map(fn (string $email) => trim($email))
            ->unique(fn (string $email) => strtolower($email))
            ->values()
            ->all();
    }

    // SCRUM-553: the role $user holds here (OWNER | ADMIN), or null.
    public function adminRoleOf(User $user): ?string
    {
        return $this->admins()->whereKey($user->id)->first()?->pivot?->role;
    }

    // SCRUM-544 (security review): the latest ACCEPTED verification request -- its data.legalName is the legal name the
    // platform verified (CreateOrganizationVerificationRequestAction), which an admin may later edit away from.
    public function acceptedVerificationRequest(): MorphOne
    {
        return $this->morphOne(Request::class, 'from')->ofMany(['id' => 'max'], fn ($query) => $query
            ->where('type', RequestTypeEnum::organization->value)
            ->where('status', RequestStatusEnum::accepted->value));
    }

    // The legal name as verified, or null when there's no accepted verification request with one (e.g. verified by hand).
    public function verifiedLegalName(): ?string
    {
        $legalName = $this->acceptedVerificationRequest?->data['legalName'] ?? null;

        return is_string($legalName) && $legalName !== '' ? $legalName : null;
    }

    // TT-7.3b-followup/SCRUM-245: lets the admin billing-suspension list eager-load "what actually
    // needs retrying" per org in one query rather than an N+1 per-row lookup -- same ofMany()
    // mechanism as OrganizationMember::latestBillingConfig()/OrganizationCounsellor::latestCompensation(),
    // extended with ofMany()'s own documented constraint-closure form (`ofMany($column, $closure)`)
    // since this one also needs a `status` filter, not just "latest" -- those two don't use it
    // because neither needed a filter beyond the aggregate itself.
    public function latestFailedInvoice(): HasOne
    {
        return $this->hasOne(OrganizationInvoice::class)
            ->ofMany(['created_at' => 'max'], function ($query) {
                // SCRUM-569 (SCRUM-561 M7): a real invoice only -- a simulated one never suspends billing (SCRUM-566),
                // and the admin billing page lists simulated invoices in their own section.
                $query->where('status', OrganizationInvoiceStatusEnum::failed->value)->whereReal();
            });
    }

    // SCRUM-387 (review): an organisation an administrator needs to look at for billing --
    // billing-suspended, or with a failed invoice (one that can be retried without being suspended).
    // The organisation billing page lists these, and the admin overview counts them.
    // SCRUM-569 (SCRUM-561 M7): a failed REAL invoice only -- a failed simulated one is shown in the billing page's
    // Simulated section, and isn't counted on the to-do list.
    public function scopeNeedsBillingAttention($query)
    {
        return $query->where(fn ($query) => $query
            ->whereNotNull('billing_suspended_at')
            ->orWhereHas('invoices', fn ($query) => $query->where('status', OrganizationInvoiceStatusEnum::failed->value)->whereReal()));
    }

    // SCRUM-182/TT-10.4: tagged fileables pivot, same pattern as Counsellor::avatarFile()/
    // coverFile() (TT-10.2) -- withPivotValue (not the similarly-named, nonexistent
    // wherePivotValue) is what actually constrains reads AND auto-populates the tag column on
    // attach()/sync(). logo_id/logoFile() coexist for now; dropping the FK column is deferred.
    public function logoFile(): MorphToMany
    {
        return $this->taggedFile(FileTagEnum::logo);
    }

    public function getLogoAttribute(): ?File
    {
        return $this->logoFile->first();
    }

    public function sentRequests()
    {
        return $this->morphMany(Request::class, 'from');
    }

    public function receivedRequests()
    {
        return $this->morphMany(Request::class, 'to');
    }

    public function requests()
    {
        return $this->morphMany(Request::class, 'for');
    }

    public function isAdministeredBy(User $user): bool
    {
        return $this->admins()->whereKey($user->id)->exists();
    }

    // SCRUM-544 (P8-4): an OWNER, not just any admin (EnsureUserIsOrganizationOwnerAction is the gate for actions).
    public function isOwnedBy(User $user): bool
    {
        return $this->admins()->whereKey($user->id)->wherePivot('role', OrganizationAdminRoleEnum::owner->value)->exists();
    }

    public function isVerified(): bool
    {
        return (bool) $this->verified_at;
    }

    public function isNotVerified(): bool
    {
        return ! $this->isVerified();
    }

    // SCRUM-214: whether people can apply to join as members -- THE one rule, shared by applying
    // (EnsureOrganizationCanReceiveMemberApplicationsAction) and by creating a join link for it
    // (EnsureUserCanCreateOrganizationSelfApplyLinkAction), so a link can never outlive what applying accepts.
    public function acceptsMemberApplications(): bool
    {
        return $this->isVerified() && $this->is_consumer && $this->self_apply_enabled;
    }

    // SCRUM-541 (P8-1): THE rule for who may agree a revenue share with a counsellor (propose, counter and accept it) --
    // a verified provider that hasn't been deleted (documentation/provider-organisation-payouts-proposal.md, Q2).
    public function canTakeRevenueShare(): bool
    {
        return $this->isVerified() && $this->is_provider && ! $this->trashed();
    }

    public function verify(): void
    {
        $this->verified_at = now()->utc();
        $this->save();
    }

    public function hasPendingVerificationRequest(): bool
    {
        return $this->sentRequests()
            ->where('type', RequestTypeEnum::organization->value)
            ->where('status', RequestStatusEnum::pending->value)
            ->exists();
    }

    // TT-7.3b-f2/SCRUM-238: mirrors verify()/isVerified()'s own single-current-state-flag
    // precedent -- an org-level billing standing, not a per-session gate. Writers:
    // UpdateOrganizationInvoiceStatusAction (suspends, on a retainer invoice settlement failure)
    // and LiftOrganizationBillingSuspensionAction/SCRUM-245 (resumes, admin-triggered below).
    public function isBillingSuspended(): bool
    {
        return (bool) $this->billing_suspended_at;
    }

    public function isNotBillingSuspended(): bool
    {
        return ! $this->isBillingSuspended();
    }

    // SCRUM-513: each suspension and lift is also recorded (OrganizationBillingSuspensionEvent, append-only).
    public function suspendBilling(?string $reason = null, ?User $by = null): void
    {
        DB::transaction(function () use ($reason, $by) {
            $this->billing_suspended_at = now()->utc();
            $this->billing_suspension_reason = $reason;
            $this->save();
            $this->recordBillingSuspensionEvent(OrganizationBillingSuspensionEvent::SUSPENDED, $reason, $by);
        });
    }

    // TT-7.3b-followup/SCRUM-245: the "undo" half SCRUM-238 deliberately left unbuilt (no
    // dunning/auto-retry existed yet at the time) -- platform-admin-only (mirrors verify()'s own
    // "a trust decision made by staff, not self-service" precedent), invoked once ops has
    // confirmed the org's payment method is fixed and/or its outstanding invoice settled.
    // SCRUM-513: who lifted it and why (required of an administrator) are kept as the last lift.
    public function resumeBilling(?User $liftedBy = null, ?string $reason = null): void
    {
        DB::transaction(function () use ($liftedBy, $reason) {
            $this->billing_suspended_at = null;
            $this->billing_suspension_reason = null;
            if ($liftedBy) {
                $this->billing_suspension_lifted_at = now()->utc();
                $this->billing_suspension_lifted_by_id = $liftedBy->id;
                $this->billing_suspension_lift_reason = $reason;
            }
            $this->save();
            $this->recordBillingSuspensionEvent(OrganizationBillingSuspensionEvent::LIFTED, $reason, $liftedBy);
        });
    }

    // SCRUM-513: the administrator who last lifted its billing suspension (billing_suspension_lifted_by_id has no
    // foreign key -- see its migration).
    public function billingSuspensionLiftedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'billing_suspension_lifted_by_id')->withTrashed();
    }

    public function billingSuspensionEvents(): HasMany
    {
        return $this->hasMany(OrganizationBillingSuspensionEvent::class);
    }

    private function recordBillingSuspensionEvent(string $action, ?string $reason, ?User $actor): void
    {
        OrganizationBillingSuspensionEvent::query()->create([
            'organization_id' => $this->id,
            'action' => $action,
            'reason' => $reason,
            'actor_id' => $actor?->id,
        ]);
    }
}
