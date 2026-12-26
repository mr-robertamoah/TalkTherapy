<?php

namespace Database\Seeders;

use App\Actions\Request\CreateRequestAction;
use App\DTOs\CreateRequestDTO;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\SessionTypeEnum;
use App\Enums\SuspensionScopeEnum;
use App\Enums\TherapyStatusEnum;
use App\Models\Counsellor;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\Profession;
use App\Models\Report;
use App\Models\Request;
use App\Models\Session;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// SCRUM-556 / SCRUM-551: data for trying the session undo guards and the revenue-share cooldown. All adults; passwords:
// "password". Each 1:1 therapy has one session, because a therapy page shows one active session at a time.
// - guards_demo_client (Gina Guards) with guards_demo_counsellor (Dr. Guards Counsellor):
//   - RUNNING_THERAPY's session: online, IN_SESSION, its end 10 minutes before seeding -- no "Abandon" for either of
//     them, only "End session"; POST .../abandon is refused.
//   - WAITING_THERAPY's session: online, HELD_CONFIRMATION, ended by the counsellor 10 minutes after its end -- the
//     client is offered only "End session for you" (confirm); .../in_session, .../abandon and .../fail are refused.
// - guards_demo_client with guards_demo_suspended_counsellor (Dr. Guards Suspended), whose counsellor role is suspended
//   (30 days): SUSPENDED_THERAPY's session is HELD_CONFIRMATION past its end. Nobody can end it; an administrator closes
//   it from the therapy page's recent sessions (the session's "Actions" -> "Close session").
// - "Guards Demo Provider Organisation" (verified provider; owner guards_demo_org_owner): guards_demo_share_counsellor
//   (Dr. Guards Share) is ACTIVE on free terms and turned down the organisation's 10% share 2 days before seeding -- the
//   organisation can't offer a share again for 12 more days (terms without one are fine).
// - "Guards Demo Second Provider Organisation" (verified provider; owner guards_demo_org2_owner): the same counsellor,
//   ACTIVE on free terms -- it can offer a share now.
// Running it again resets the sessions and the rejected offer (and drops any pending offer on those two affiliations);
// accounts and rows are found first and made only if missing.
class SessionAndRevenueShareGuardsDemoSeeder extends Seeder
{
    use RefusesOutsideLocal;

    public const CLIENT = 'guards_demo_client';

    public const COUNSELLOR = 'guards_demo_counsellor';

    public const SUSPENDED_COUNSELLOR = 'guards_demo_suspended_counsellor';

    public const SHARE_COUNSELLOR = 'guards_demo_share_counsellor';

    public const RUNNING_THERAPY = 'Guards Demo Therapy -- Running Past End';

    public const WAITING_THERAPY = 'Guards Demo Therapy -- Waiting To End';

    public const SUSPENDED_THERAPY = 'Guards Demo Therapy -- Suspended Counsellor';

    public const ORGANISATION = 'Guards Demo Provider Organisation';

    public const SECOND_ORGANISATION = 'Guards Demo Second Provider Organisation';

    public function run(): void
    {
        if ($this->refusedHere()) {
            return;
        }

        DB::transaction(function () {
            $client = $this->person(self::CLIENT, 'Gina', 'Guards');
            $counsellor = $this->counsellor(self::COUNSELLOR, 'Counsellor');
            $suspended = $this->counsellor(self::SUSPENDED_COUNSELLOR, 'Suspended');

            $this->session($counsellor, $this->therapy($client, $counsellor, self::RUNNING_THERAPY), SessionStatusEnum::in_session, null);
            $this->session($counsellor, $this->therapy($client, $counsellor, self::WAITING_THERAPY), SessionStatusEnum::held_confirmation, $counsellor);
            $suspendedTherapy = $this->therapy($client, $suspended, self::SUSPENDED_THERAPY);
            $this->session($suspended, $suspendedTherapy, SessionStatusEnum::held_confirmation, $suspended);
            $this->suspend($suspended, $client, $suspendedTherapy);

            $this->revenueShareCooldown();
        });
    }

    private function revenueShareCooldown(): void
    {
        $owner = $this->person('guards_demo_org_owner', 'Guards', 'OrgOwner');
        $organisation = $this->organisation(self::ORGANISATION, 'REG-GUARDS-001', $owner);
        $secondOwner = $this->person('guards_demo_org2_owner', 'Guards', 'SecondOrgOwner');
        $second = $this->organisation(self::SECOND_ORGANISATION, 'REG-GUARDS-002', $secondOwner);

        $counsellor = $this->counsellor(self::SHARE_COUNSELLOR, 'Share');
        $affiliation = $this->affiliate($organisation, $counsellor, $owner);
        $this->affiliate($second, $counsellor, $secondOwner);

        // The organisation's 10% share, turned down by the counsellor 2 days ago -- made once, its dates reset each run.
        // Straight to the request, not the propose action: no notification for seeded data.
        $rejected = Request::query()
            ->where('type', RequestTypeEnum::organizationCounsellorCompensationChange->value)
            ->whereMorphedTo('for', $affiliation)
            ->where('status', RequestStatusEnum::rejected->value)
            ->whereNotNull('responded_by_id')
            ->latest('id')
            ->first() ?? CreateRequestAction::new()->execute(CreateRequestDTO::new()->fromArray([
                'for' => $affiliation,
                'from' => $organisation,
                'to' => $counsellor,
                'type' => RequestTypeEnum::organizationCounsellorCompensationChange->value,
                'data' => [
                    'type' => OrganizationCounsellorCompensationTypeEnum::free->value,
                    'amount' => null,
                    'currency' => null,
                    'percentage' => null,
                    'basis' => null,
                    'negotiatedRateAmount' => null,
                    'revenueShareBps' => 1000,
                    'proposedById' => $owner->id,
                ],
                'expiresAt' => now()->addDays(5),
                'round' => 1,
            ]));
        $rejected->forceFill([
            'status' => RequestStatusEnum::rejected->value,
            'responded_at' => now()->subDays(2),
            'responded_by_id' => $counsellor->user_id,
            'created_at' => now()->subDays(2)->subHour(),
        ])->saveQuietly();
    }

    private function therapy(User $client, Counsellor $counsellor, string $name): Therapy
    {
        return Therapy::query()->where('counsellor_id', $counsellor->id)->where('name', $name)->first()
            ?? $client->addedTherapies()->create([
                'name' => $name,
                'background_story' => 'Seeded therapy for trying that a session that really happened can\'t be undone (SCRUM-556).',
                'counsellor_id' => $counsellor->id,
                'session_type' => 'ONCE',
                'payment_type' => 'FREE',
                'allow_in_person' => false,
                'anonymous' => false,
                'public' => false,
                'client_was_minor_at_creation' => false,
                'status' => TherapyStatusEnum::in_session->value,
            ]);
    }

    // The therapy's one session, past its end by 10 minutes, in $status -- asked for by $asker (null: nobody).
    private function session(Counsellor $counsellor, Therapy $therapy, SessionStatusEnum $status, ?Counsellor $asker): void
    {
        $session = Session::query()->whereMorphedTo('for', $therapy)->latest('id')->first();

        if (! $session) {
            $session = $counsellor->addedSessions()->make([
                'name' => $therapy->name.' -- Session',
                'about' => 'Seeded online session past its end (SCRUM-556).',
                'type' => SessionTypeEnum::online->value,
                'payment_type' => 'FREE',
            ]);
            $session->for()->associate($therapy);
        }

        $session->forceFill([
            'status' => $status->value,
            'start_time' => now()->subMinutes(70)->utc(),
            'end_time' => now()->subMinutes(10)->utc(),
            'ended_at' => null,
            'updatedby_type' => $asker ? $asker->getMorphClass() : null,
            'updatedby_id' => $asker?->id,
            'updatedby_anonymous' => false,
        ])->save();
    }

    // A counsellor-role suspension for 30 days, from a report by the client (no effects applied: the session above is
    // the state it leaves behind).
    private function suspend(Counsellor $counsellor, User $reporter, Therapy $therapy): void
    {
        if (Suspension::query()->where('user_id', $counsellor->user_id)->active()->exists()) {
            return;
        }

        $report = new Report([
            'description' => '[Guards demo] Seeded report behind a counsellor suspension (SCRUM-556).',
            'data' => ['userId' => $counsellor->user_id],
        ]);
        $report->addedby()->associate($reporter);
        $report->reportable()->associate($therapy);
        $report->save();

        Suspension::create([
            'user_id' => $counsellor->user_id,
            'report_id' => $report->id,
            'scope' => SuspensionScopeEnum::counsellor->value,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addDays(30),
            'public_reason' => 'Seeded suspension (SCRUM-556).',
            'internal_note' => 'Seeded (SCRUM-556).',
        ]);
    }

    private function organisation(string $name, string $registrationNumber, User $owner): Organization
    {
        $organisation = Organization::query()->where('name', $name)->first() ?? Organization::factory()->create([
            'name' => $name,
            'legal_name' => "{$name} Ltd",
            'registration_number' => $registrationNumber,
            'description' => 'Seeded provider organisation for the revenue-share cooldown (SCRUM-551).',
            'email' => str_replace(' ', '.', strtolower($name)).'@example.com',
            'is_provider' => true,
            'is_consumer' => false,
            'self_apply_enabled' => false,
            'verified_at' => now(),
        ]);

        if (! $organisation->admins()->whereKey($owner->id)->exists()) {
            $organisation->admins()->attach($owner->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
        }

        return $organisation;
    }

    // ACTIVE on free terms, no share; any pending negotiation on it dropped, so the organisation can propose.
    private function affiliate(Organization $organisation, Counsellor $counsellor, User $owner): OrganizationCounsellor
    {
        $affiliation = OrganizationCounsellor::query()->firstOrCreate(
            ['organization_id' => $organisation->id, 'counsellor_id' => $counsellor->id],
            ['status' => OrganizationCounsellorStatusEnum::active->value, 'source' => 'INVITED'],
        );

        // Free terms with no share -- again if a share was agreed since (trying the demo), so a re-run resets it.
        $latest = $affiliation->latestCompensation()->first();
        if (! $latest || ! is_null($latest->revenue_share_bps)) {
            $affiliation->compensations()->create([
                'set_by_id' => $owner->id,
                'type' => OrganizationCounsellorCompensationTypeEnum::free->value,
                'effective_from' => $latest ? now() : now()->subMonth(),
            ]);
        }

        Request::query()
            ->where('type', RequestTypeEnum::organizationCounsellorCompensationChange->value)
            ->where('status', RequestStatusEnum::pending->value)
            ->whereMorphedTo('for', $affiliation)
            ->update(['status' => RequestStatusEnum::inconsequencial->value, 'responded_at' => now()]);

        return $affiliation;
    }

    private function person(string $username, string $first, string $last): User
    {
        return User::query()->where('username', $username)->first() ?? User::factory()->create([
            'firstName' => $first, 'lastName' => $last, 'username' => $username,
            'email' => str_replace('_', '.', $username).'@example.com',
            'password' => Hash::make('password'), 'email_verified_at' => now(),
            'dob' => now()->subYears(35)->toDateString(), 'country' => 'Ghana',
        ]);
    }

    private function counsellor(string $username, string $last): Counsellor
    {
        $user = $this->person($username, 'Guards', $last);

        if ($user->counsellor) {
            return $user->counsellor;
        }

        $counsellor = $user->counsellor()->create([
            'name' => "Dr. Guards {$last}",
            'about' => 'Seeded counsellor for the session and revenue-share guards (SCRUM-556, SCRUM-551).',
            'email' => $user->email,
            'phone' => fake()->phoneNumber(),
            'email_verified_at' => now(),
            'profession_id' => Profession::query()->orderBy('id')->value('id'),
            'contact_visible' => true,
        ]);
        // Verified and not ended (SCRUM-31: a verified counsellor needs an end date too).
        $counsellor->forceFill(['verified_at' => now()->subMonths(2), 'verification_expires_at' => now()->addMonths(10)])->save();

        return $counsellor;
    }
}
