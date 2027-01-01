<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Therapy;
use App\Support\OrganizationsFeature;

// SCRUM-547 (P8-7): what a client is told about a counsellor's revenue-share agreement -- "Practises with
// {organisation}", the organisation's public display name and nothing else (never its legal name, registration
// number, the share, an amount or the compensation type).
//
// "Active" means exactly what the split would use if checkout started now: the feature flag
// (OrganizationsFeature::revenueShareEnabled(), SCRUM-600: organisations on too) is on, and ResolveCounsellorRevenueShareTermsAction finds terms at
// now() -- an ACTIVE affiliation with a verified, non-deleted provider organisation and a share above zero. With the
// flag off no share is taken, so nothing is said. If more than one organisation ever qualifies, the one the resolver
// picks is the one named.
class GetCounsellorPractisesWithAction extends Action
{
    // The organisation's display name, or null when no revenue-share agreement is active.
    public function execute(?Counsellor $counsellor): ?string
    {
        if (! $counsellor || $counsellor->trashed() || ! OrganizationsFeature::revenueShareEnabled()) {
            return null;
        }

        return ResolveCounsellorRevenueShareTermsAction::new()
            ->execute($counsellor, now())
            ?->organizationCounsellor
            ->organization
            ->name;
    }

    // For a paid therapy's payment section (its "checkout"): one row per counsellor whose earning from a personal
    // payment would be shared -- the therapy's counsellor, or each active counsellor of a group (P8-2 splits each
    // group counsellor's earning by their own terms). Only names: [{counsellorName, organizationName}].
    public function forPayable(Therapy|GroupTherapy $payable): array
    {
        if (! OrganizationsFeature::revenueShareEnabled()) {
            return [];
        }

        $counsellors = $payable instanceof GroupTherapy
            ? $payable->activeCounsellors()->values()
            : collect([$payable->counsellor])->filter();

        return $counsellors
            ->map(fn (Counsellor $counsellor) => [
                'counsellorName' => $counsellor->getName(),
                'organizationName' => $this->execute($counsellor),
            ])
            ->filter(fn (array $row) => $row['organizationName'] !== null)
            ->values()
            ->all();
    }
}
