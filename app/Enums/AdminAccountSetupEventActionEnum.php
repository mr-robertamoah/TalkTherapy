<?php

namespace App\Enums;

use App\Traits\EnumTrait;

// SCRUM-574 (SCRUM-573): what a row of the account-setup log (admin_account_setup_events) records -- each thing a super
// administrator did through the account-setup tools. The first five were here from the start (SCRUM-576 added
// revocation_lifted); the counsellor and guardian ones are written from SCRUM-573's later milestones.
enum AdminAccountSetupEventActionEnum: string
{
    use EnumTrait;

    case userCreated = 'user_created';
    case counsellorCreated = 'counsellor_created';
    case counsellorVerified = 'counsellor_verified';
    case guardianLinked = 'guardian_linked';
    case inviteResent = 'invite_resent';
    // SCRUM-576 (user decision A, 2026-12-30): "Verify now" on a revoked counsellor -- the verification, marked as
    // lifting a revocation (related_user_id: the administrator who revoked it).
    case revocationLifted = 'revocation_lifted';

    public function label(): string
    {
        return match ($this) {
            self::userCreated => 'Account created',
            self::counsellorCreated => 'Counsellor profile created',
            self::counsellorVerified => 'Counsellor verified',
            self::guardianLinked => 'Guardian linked',
            self::inviteResent => 'Invite sent again',
            self::revocationLifted => 'Revocation lifted, counsellor verified',
        };
    }

    // SCRUM-578: its pill's colour on the account setup log (AdminStatusPill's tones).
    public function tone(): string
    {
        return match ($this) {
            self::userCreated => 'blue',
            self::inviteResent => 'gray',
            self::counsellorCreated, self::guardianLinked => 'indigo',
            self::counsellorVerified => 'green',
            self::revocationLifted => 'amber',
        };
    }
}
