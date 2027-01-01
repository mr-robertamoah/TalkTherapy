<?php

namespace App\Support;

use App\Models\GroupTherapy;
use App\Models\OrganizationMemberBillingConfig;
use App\Models\Session;
use App\Models\User;

// SCRUM-595: whether an organisation may pay for one member's place in a group -- the one rule the retainer
// (GetRetainerCoveringOrganizationAction, so the payment gate, the invoice lines and the badges), pay-per-use
// (EnsureOrganizationCanPayForModelAction, so the card charge and the "Paid by" offer) all ask. Null when it may; else
// why not:
//  - not_accepted: the group's creator hasn't accepted organisation-sponsored members (or hasn't chosen);
//  - groups_excluded: the member's billing leaves group therapy out;
//  - own_group: the member created the group -- an organisation never pays for a group its own member made (the
//    product owner's decision, 2027-01-01: the creator sets the price);
//  - no_cap: the organisation hasn't set the most it pays for a group place (required to cover any group);
//  - over_cap: the place's price (GroupPlacePrice, at $session when given) is above that cap, or in another currency.
// A later price rise above the cap stops cover from the next charge or invoice line: each asks again.
final class GroupPlaceCover
{
    // The reasons worth telling a member, who would otherwise see "Paid by <organisation>" or retainer cover.
    public const TOLD = ['own_group', 'no_cap', 'over_cap'];

    public static function refusal(GroupTherapy $group, User $member, ?OrganizationMemberBillingConfig $config, ?Session $session = null): ?string
    {
        return match (true) {
            ! $group->acceptsSponsoredMembers() => 'not_accepted',
            ! $config?->include_group_therapies => 'groups_excluded',
            $group->isCreatedBy($member) => 'own_group',
            $config->group_place_cap_amount === null || ! $config->group_place_cap_currency => 'no_cap',
            ! self::withinCap($group, $session, $config) => 'over_cap',
            default => null,
        };
    }

    private static function withinCap(GroupTherapy $group, ?Session $session, OrganizationMemberBillingConfig $config): bool
    {
        $price = GroupPlacePrice::minorFor($session ?? $group);

        // No price: nothing for the cap to judge -- the charge and the invoice line refuse an unpriced place themselves
        // (ComputeOrganizationPlaceLinesAction's `unpriced`), with their own words.
        if ($price === null) {
            return true;
        }

        return GroupPlacePrice::currencyFor($session ?? $group) === strtoupper($config->group_place_cap_currency)
            && $price <= $config->group_place_cap_amount;
    }
}
