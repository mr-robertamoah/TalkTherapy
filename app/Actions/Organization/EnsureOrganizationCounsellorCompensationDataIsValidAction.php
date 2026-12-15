<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\DTOs\OrganizationCounsellorCompensationDTO;
use App\Enums\OrganizationCounsellorCompensationBasisEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Exceptions\OrganizationException;

class EnsureOrganizationCounsellorCompensationDataIsValidAction extends Action
{
    // Defense-in-depth on top of the FormRequest's conditional validation -- cross-field
    // consistency the request rules alone don't fully capture. Symmetric across all 3 types:
    // each one requires exactly its own fields AND rejects every other type's fields, so e.g. a
    // `fixed` payload can't also carry a leftover `percentage`/`basis` (reviewer-found gap).
    public function execute(OrganizationCounsellorCompensationDTO $dto): void
    {
        // SCRUM-146 (TT-6.4c): orthogonal to compensation-type validation below -- an offerer may
        // override config('organization.compensation_negotiation_default_expiry_days') per-offer,
        // bounded so a negotiation window can't be set to something silly short or indefinitely long.
        if (! is_null($dto->expiryDays) && ($dto->expiryDays < 1 || $dto->expiryDays > 30)) {
            throw new OrganizationException('The expiry period must be between 1 and 30 days.', 422);
        }

        // SCRUM-541 (P8-1): orthogonal to the compensation type too -- a share of the counsellor's personal earnings,
        // in basis points (0..10000 = 0%..100%), allowed alongside any type.
        if (! is_null($dto->revenueShareBps) && ($dto->revenueShareBps < 0 || $dto->revenueShareBps > 10000)) {
            throw new OrganizationException(__('organizations.revenue_share.errors.out_of_range'), 422);
        }

        if ($dto->type === OrganizationCounsellorCompensationTypeEnum::fixed->value) {
            if (is_null($dto->amount) || is_null($dto->currency)) {
                throw new OrganizationException('A fixed compensation amount requires both an amount and a currency.', 422);
            }

            if (! is_null($dto->percentage) || ! is_null($dto->basis) || ! is_null($dto->negotiatedRateAmount)) {
                throw new OrganizationException('A fixed compensation cannot carry a percentage, basis, or negotiated rate amount.', 422);
            }

            return;
        }

        if ($dto->type === OrganizationCounsellorCompensationTypeEnum::percentage->value) {
            if (is_null($dto->percentage) || is_null($dto->basis)) {
                throw new OrganizationException('A percentage compensation requires both a percentage and a basis.', 422);
            }

            if (! is_null($dto->amount) || ! is_null($dto->currency)) {
                throw new OrganizationException('A percentage compensation cannot carry an amount or currency.', 422);
            }

            // TT-7.3b-b0/SCRUM-232: negotiatedRateAmount is required for exactly one basis
            // (NEGOTIATED_RATE) and forbidden for every other basis/type -- symmetric with every
            // other field's requires-exactly-its-own-shape rule above.
            if ($dto->basis === OrganizationCounsellorCompensationBasisEnum::negotiatedRate->value) {
                if (is_null($dto->negotiatedRateAmount)) {
                    throw new OrganizationException('A percentage compensation based on a negotiated rate requires that rate amount.', 422);
                }
            } elseif (! is_null($dto->negotiatedRateAmount)) {
                throw new OrganizationException('negotiatedRateAmount is only valid when basis is a negotiated rate.', 422);
            }

            return;
        }

        if ($dto->type === OrganizationCounsellorCompensationTypeEnum::free->value) {
            if (! is_null($dto->amount) || ! is_null($dto->currency) || ! is_null($dto->percentage) || ! is_null($dto->basis) || ! is_null($dto->negotiatedRateAmount)) {
                throw new OrganizationException('Free compensation cannot carry an amount, currency, percentage, basis, or negotiated rate amount.', 422);
            }

            return;
        }

        throw new OrganizationException('Compensation type must be fixed, percentage, or free.', 422);
    }
}
