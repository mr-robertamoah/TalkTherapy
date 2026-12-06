<?php

namespace App\Support;

use App\Enums\SpeakingPermissionRevocationReasonEnum;
use App\Models\VideoSessionSpeakingGrant;

// SCRUM-497 (review nit 4): what CarryForwardSpeakingGrantAction decided for an automatic rejoin -- the grant it
// carried onto the new join row, or why the person's floor must be closed instead (the join does that after minting,
// still under the person's join lock: CarryForwardSpeakingGrantAction::closeFloor()). Both null: nothing to do.
final class SpeakingGrantCarry
{
    public function __construct(
        public readonly ?VideoSessionSpeakingGrant $carried = null,
        public readonly ?SpeakingPermissionRevocationReasonEnum $closeFloorFor = null,
    ) {}
}
