<?php

namespace App\DTOs;

use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use MrRobertAmoah\DTO\BaseDTO;

class TransactionDTO extends BaseDTO
{
    public ?User $user = null;

    public Therapy|GroupTherapy|Session|null $for = null;

    public ?Transaction $transaction = null;

    // SCRUM-48 (TT-7.3a): organizationId is the raw, unresolved input -- null means the existing
    // personal-pay flow was requested (the mode switch EnsureOrganizationCanPayForModelAction
    // guards on). organization is the resolved model, separately nullable so that "an
    // organizationId was supplied but doesn't resolve to a real org" is distinguishable, inside
    // that action, from "no organizationId was supplied at all" -- collapsing the two would let an
    // invalid/foreign organizationId silently fall back to being charged personally instead of
    // being rejected.
    public ?int $organizationId = null;

    public ?Organization $organization = null;

    public ?string $reference = null;

    public ?string $signature = null;

    public ?array $payload = null;

    public ?string $rawBody = null;

    public ?string $callbackUrl = null;

    // SCRUM-619 (SCRUM-593 M1): whose place a payment is for, when that isn't the acting user ($user, who pays) -- a
    // guardian's ward (SCRUM-593 M2). Null: the payer is paying for their own place.
    public ?User $beneficiary = null;

    // SCRUM-595/619: whose place a payment is for -- the transaction's user_id. Every check about the place (already
    // paid, the organisation's charge or retainer, the open checkout, the price hold) reads it through here; checks about
    // the payer's own card (refund caps, the Paystack email) read $user.
    public function beneficiary(): ?User
    {
        return $this->beneficiary ?? $this->user;
    }
}
