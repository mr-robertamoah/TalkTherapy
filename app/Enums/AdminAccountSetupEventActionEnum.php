<?php

namespace App\Enums;

use App\Traits\EnumTrait;

// SCRUM-574 (SCRUM-573): what a row of the account-setup log (admin_account_setup_events) records -- each thing a super
// administrator did through the account-setup tools. All five are here from the start; the counsellor and guardian ones
// are written from SCRUM-573's later milestones.
enum AdminAccountSetupEventActionEnum: string
{
    use EnumTrait;

    case userCreated = 'user_created';
    case counsellorCreated = 'counsellor_created';
    case counsellorVerified = 'counsellor_verified';
    case guardianLinked = 'guardian_linked';
    case inviteResent = 'invite_resent';

    public function label(): string
    {
        return match ($this) {
            self::userCreated => 'Account created',
            self::counsellorCreated => 'Counsellor profile created',
            self::counsellorVerified => 'Counsellor verified',
            self::guardianLinked => 'Guardian linked',
            self::inviteResent => 'Invite sent again',
        };
    }
}
