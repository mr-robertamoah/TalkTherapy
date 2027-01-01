<?php

namespace App\Actions\GroupTherapy;

use App\Actions\Action;
use App\Actions\Guardianship\EnsureMinorHasActiveGuardianAction;
use App\Enums\TherapyStatusEnum;
use App\Exceptions\TherapyException;
use App\Models\AdminContentAccess;
use App\Models\GroupTherapy;
use App\Models\User;
use App\Support\AdminAuthority;
use Illuminate\Support\Facades\DB;

// SCRUM-595: the one-off choice for a group that doesn't have one yet (made before the choice existed, or while
// organisations were off) -- whether members whose organisation pays for their place are accepted. Once made it never
// changes, so covered members never suddenly have to pay for themselves. The route is behind the organisations switch
// (SCRUM-600).
//  - Who: the group's creator; or, once the creator's account is gone (GroupTherapy::creatorIsGone -- the product
//    owner's decision D, 2027-01-01), a platform administrator overseeing it (AdminAuthority::over: not one who takes
//    part in it), recorded in the admin audit (AdminContentAccess::SPONSORED_MEMBERS_DECIDED).
//  - Where it applies: a paid group that hasn't ended, while the page would show the setting at all
//    (GroupTherapy::sponsoredMembersState() not null) -- never a free or ended group.
class DecideGroupSponsoredMembersAction extends Action
{
    public function execute(?GroupTherapy $group, ?User $user, bool $accepts): GroupTherapy
    {
        if (! $group || ! $user) {
            throw TherapyException::notAllowed();
        }

        $asAdministrator = self::decidesAsAdministrator($group, $user);

        if (! $group->isCreatedBy($user) && ! $asAdministrator) {
            throw TherapyException::notAllowed();
        }

        if ($group->sponsoredMembersState() === null || $group->status === TherapyStatusEnum::ended->value) {
            throw new TherapyException(__('therapy.sponsored_members.not_open'), 422);
        }

        // SCRUM-288: a group's settings don't change while it is paused for a missing guardian (as an edit).
        if (! $asAdministrator) {
            EnsureMinorHasActiveGuardianAction::new()->execute($user, $group);
        }

        return DB::transaction(function () use ($group, $user, $accepts, $asAdministrator) {
            // The row lock makes a second answer (a double click, two tabs, the creator and an administrator) wait and then
            // see the first.
            $locked = GroupTherapy::query()->whereKey($group->id)->lockForUpdate()->firstOrFail();

            if ($locked->hasDecidedSponsoredMembers()) {
                throw new TherapyException(__('therapy.sponsored_members.already_decided'), 409);
            }

            $locked->accepts_sponsored_members = $accepts;
            $locked->sponsored_members_decided_at = now();
            $locked->save();

            if ($asAdministrator) {
                AdminContentAccess::create([
                    'admin_user_id' => $user->id,
                    'resource' => AdminContentAccess::SPONSORED_MEMBERS_DECIDED,
                    'subject_type' => $locked->getMorphClass(),
                    'subject_id' => $locked->getKey(),
                    'ip' => request()?->ip(),
                    'user_agent' => ($agent = request()?->userAgent()) ? mb_substr($agent, 0, 512) : null,
                ]);
            }

            return $locked;
        });
    }

    // Whether $user makes the choice as a platform administrator: the creator's account is gone, and they oversee the group.
    public static function decidesAsAdministrator(GroupTherapy $group, User $user): bool
    {
        return $group->creatorIsGone() && ! $group->isCreatedBy($user) && AdminAuthority::over($user, $group);
    }
}
