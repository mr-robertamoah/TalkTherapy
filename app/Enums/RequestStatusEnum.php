<?php

namespace App\Enums;

use App\Support\AdminListFilters;
use App\Traits\EnumTrait;

enum RequestStatusEnum: string
{
    use EnumTrait;

    case pending = 'PENDING';
    case rejected = 'REJECTED';
    case accepted = 'ACCEPTED';
    case inconsequencial = 'INCONSEQUENCIAL';
    // TT-4.11c/SCRUM-304: a pending dobChange request auto-closed because an ageVerification
    // request for the same user was approved instead -- deliberately NOT `rejected`, which would
    // misleadingly imply the guardian's submitted dob was judged wrong on its own merits rather
    // than simply superseded by stronger, admin-verified evidence. One-directional: an ordinary
    // dobChange approval never supersedes a pending ageVerification (a self-report is never
    // "verified"). See SupersedePendingDobChangeRequestsAction.
    case superseded = 'SUPERSEDED';

    // SCRUM-555: as the admin lists' status filters show it (useEnums.js RequestStatusLabels' wording).
    public function label(): string
    {
        return match ($this) {
            self::pending => 'Pending',
            self::rejected => 'Rejected',
            self::accepted => 'Accepted',
            self::inconsequencial => 'Closed',
            self::superseded => 'Superseded',
        };
    }

    // Every status => its label, then 'all' => 'All' (an admin queue's own "everything": it opens on the pending ones).
    public static function adminFilterChoices(): array
    {
        return [...AdminListFilters::enumOptions(self::cases()), AdminListFilters::ALL => 'All'];
    }
}
