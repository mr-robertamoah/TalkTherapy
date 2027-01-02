<?php

use App\Contracts\SentOnlyToAdministrators;
use App\Contracts\SentOnlyToSuperAdministrators;
use App\Contracts\ShownInNotificationCenter;
use App\Enums\AdministratorTypeEnum;
use App\Enums\ReportStatusEnum;
use App\Events\NotificationsChangedEvent;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\Discussion;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationPayout;
use App\Models\OrganizationPayoutAccount;
use App\Models\Refund;
use App\Models\Report;
use App\Models\Request;
use App\Models\SafeguardingException;
use App\Models\Session;
use App\Models\Suspension;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\AgeVerificationRequestApprovedNotification;
use App\Notifications\AgeVerificationRequestRejectedNotification;
use App\Notifications\ClientAccessPausedNotification;
use App\Notifications\ClientAccessResumedNotification;
use App\Notifications\CounsellorUnavailableNotification;
use App\Notifications\CounsellorVerificationEndedNotification;
use App\Notifications\CounsellorVerificationEndingAdminNotification;
use App\Notifications\CounsellorVerificationEndingNotification;
use App\Notifications\CounsellorVerificationRequestRejectedNotification;
use App\Notifications\CounsellorVerificationRevokedNotification;
use App\Notifications\DiscussionDeletedNotification;
use App\Notifications\DiscussionDueNotification;
use App\Notifications\DiscussionInclusionNotification;
use App\Notifications\DiscussionRequestNotification;
use App\Notifications\DiscussionStatusChangedNotification;
use App\Notifications\DiscussionUpdatedNotification;
use App\Notifications\DobChangeRequestApprovedNotification;
use App\Notifications\DobChangeRequestRejectedNotification;
use App\Notifications\DobChangeRequestSupersededNotification;
use App\Notifications\GroupTherapyCounsellorLinkUsedNotification;
use App\Notifications\GroupTherapyMemberJoinedGuardianNotification;
use App\Notifications\GroupTherapyMemberLeftGuardianNotification;
use App\Notifications\GroupTherapyMemberLeftNotification;
use App\Notifications\GroupTherapyMembershipRequestAcceptedNotification;
use App\Notifications\GroupTherapyMembershipRequestRejectedNotification;
use App\Notifications\GuardianAccessPausedNotification;
use App\Notifications\GuardianAccessResumedNotification;
use App\Notifications\GuardianLinkedByAdminNotification;
use App\Notifications\GuardianSafetyNoticeNotification;
use App\Notifications\GuardianshipEstablishedNotification;
use App\Notifications\GuardianshipRemovedNotification;
use App\Notifications\GuardianshipRequestNotification;
use App\Notifications\GuardianVideoConsentReminderNotification;
use App\Notifications\HelpRequestWaitingNotification;
use App\Notifications\HelpTherapyInviteNotification;
use App\Notifications\OrganizationCounsellorAffiliationEndedNotification;
use App\Notifications\OrganizationCounsellorCompensationChangeAcceptedNotification;
use App\Notifications\OrganizationCounsellorCompensationChangeExpiredNotification;
use App\Notifications\OrganizationCounsellorCompensationChangeExpiryReminderNotification;
use App\Notifications\OrganizationCounsellorCompensationChangeProposedNotification;
use App\Notifications\OrganizationCounsellorCompensationChangeRejectedNotification;
use App\Notifications\OrganizationFinancedRefundFailedNotification;
use App\Notifications\OrganizationFinancedTransactionRefundedNotification;
use App\Notifications\OrganizationMemberJoinedGuardianNotification;
use App\Notifications\OrganizationMembershipEndedNotification;
use App\Notifications\OrganizationPayoutAccountAwaitingReviewNotification;
use App\Notifications\OrganizationPayoutAccountChangedNotification;
use App\Notifications\OrganizationPayoutStatusNotification;
use App\Notifications\OrganizationShareRefundedAfterPayoutNotification;
use App\Notifications\OrganizationVerificationRequestRejectedNotification;
use App\Notifications\PaymentForWardConfirmedNotification;
use App\Notifications\PaymentForYouRefundedNotification;
use App\Notifications\PaymentMadeForYouNotification;
use App\Notifications\PaymentRefundedAfterPriceChangeNotification;
use App\Notifications\RefundFailedNotification;
use App\Notifications\RefundRequestRejectedNotification;
use App\Notifications\RefundStuckAdminNotification;
use App\Notifications\RefundSucceededNotification;
use App\Notifications\ReportClosedNotification;
use App\Notifications\SafeguardingExceptionEndingSoonNotification;
use App\Notifications\SafeguardingExceptionRequestDecidedNotification;
use App\Notifications\SafeguardingExceptionRequestedNotification;
use App\Notifications\SafetyFlagRaisedNotification;
use App\Notifications\SafetyFlagReAlertNotification;
use App\Notifications\SafetyFlagWithdrawnNotification;
use App\Notifications\SafetyNoticeNotification;
use App\Notifications\SessionCreatedNotification;
use App\Notifications\SessionDeletedNotification;
use App\Notifications\SessionDueNotification;
use App\Notifications\SessionScheduleProposalAcceptedNotification;
use App\Notifications\SessionScheduleProposalRejectedNotification;
use App\Notifications\SessionScheduleProposedNotification;
use App\Notifications\SessionUpdatedNotification;
use App\Notifications\SuspensionAppealDecidedNotification;
use App\Notifications\SuspensionAppealSubmittedNotification;
use App\Notifications\SuspensionAppliedNotification;
use App\Notifications\SuspensionEndedNotification;
use App\Notifications\TherapyAssistanceLinkNotification;
use App\Notifications\TherapyAssistanceRequestAcceptedGuardianNotification;
use App\Notifications\TherapyAssistanceRequestAcceptedNotification;
use App\Notifications\TherapyContinuationNotification;
use App\Notifications\TherapyCreatedNotification;
use App\Notifications\WardAskedGuardianToPayNotification;
use App\Notifications\WardSuspendedNotification;
use App\Support\NotificationCenter;
use App\Support\WardRef;
use Database\Seeders\NotificationCenterSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

// SCRUM-39 (TT-5.4a): the notification center's JSON. Helpers are file-local and ncent-prefixed (--parallel).

function ncentInsert(User|Counsellor $notifiable, string $type, array $data = [], array $extra = []): string
{
    $id = (string) Str::uuid();
    DB::table('notifications')->insert([
        'id' => $id, 'type' => $type, 'notifiable_type' => $notifiable::class, 'notifiable_id' => $notifiable->id,
        'data' => json_encode($data), 'created_at' => now(), 'updated_at' => now(), ...$extra,
    ]);

    return $id;
}

function ncentAdmin(AdministratorTypeEnum $type = AdministratorTypeEnum::super): User
{
    return User::factory()->adult()->has(Administrator::factory()->state(['type' => $type->value]))->create();
}

test('every class stored in the database is worded for the center', function () {
    $missing = collect(glob(app_path('Notifications/*.php')))
        ->filter(fn (string $file) => str_contains(file_get_contents($file), "'database'"))
        ->map(fn (string $file) => 'App\\Notifications\\'.basename($file, '.php'))
        ->reject(fn (string $class) => is_subclass_of($class, ShownInNotificationCenter::class))
        ->values()->all();

    expect($missing)->toBe([]);
});

test('the admin-only lists are exactly the classes marked as sent only to administrators', function () {
    $marked = fn (string $interface) => collect(glob(app_path('Notifications/*.php')))
        ->map(fn (string $file) => 'App\\Notifications\\'.basename($file, '.php'))
        ->filter(fn (string $class) => is_subclass_of($class, $interface))
        ->sort()->values()->all();

    expect(collect(NotificationCenter::ADMIN_ONLY)->sort()->values()->all())->toBe($marked(SentOnlyToAdministrators::class))
        ->and(collect(NotificationCenter::SUPER_ADMIN_ONLY)->sort()->values()->all())->toBe($marked(SentOnlyToSuperAdministrators::class));
});

// Each worded class, fed its own toArray() (so a renamed key can't silently lose a name, date or link),
// with ids that would show if any leaked into the text.
dataset('ncent worded notifications', function () {
    $ward = fn () => tap(new User, fn (User $user) => $user->forceFill(['id' => 4242, 'name' => 'Kofi Mensah']));
    // SCRUM-577: a person whose name the notification reads (User::name is built from the names).
    $named = fn (int $id, string $first, string $last) => tap(new User, fn (User $user) => $user->forceFill(['id' => $id, 'firstName' => $first, 'lastName' => $last]));
    $therapy = fn () => tap(new Therapy, fn (Therapy $therapy) => $therapy->forceFill(['id' => 4243, 'name' => 'Talks']));
    $group = fn () => tap(new GroupTherapy, fn (GroupTherapy $group) => $group->forceFill(['id' => 4244, 'name' => 'Circle']));
    $suspension = fn (array $extra = []) => tap(new Suspension, fn (Suspension $suspension) => $suspension->forceFill(['id' => 4245, 'user_id' => 4242, 'scope' => 'account', 'ends_at' => now()->addDays(3), ...$extra]));
    $request = fn () => tap(new Request, fn (Request $request) => $request->forceFill(['id' => 4246]));
    $exception = fn () => tap(new SafeguardingException, fn (SafeguardingException $exception) => $exception->forceFill(['id' => 4247, 'ends_at' => now()->addDays(3)]));
    $counsellor = fn () => tap(new Counsellor, fn (Counsellor $counsellor) => $counsellor->forceFill(['id' => 4248]));
    $discussion = fn () => tap(new Discussion, fn (Discussion $discussion) => $discussion->forceFill(['id' => 4251, 'name' => 'Plan', 'for_type' => Therapy::class, 'for_id' => 4243])->setRelation('for', $therapy()));
    $session = fn () => tap(new Session, fn (Session $session) => $session->forceFill(['id' => 4252, 'name' => 'Week 1', 'for_type' => Therapy::class, 'for_id' => 4243])->setRelation('for', $therapy()));
    $forRequest = fn ($for, array $data = []) => tap(new Request, fn (Request $request) => $request->forceFill(['id' => 4246, 'for_type' => $for::class, 'for_id' => $for->id, 'data' => $data])->setRelation('for', $for));
    $refund = fn () => tap(new Refund, fn (Refund $refund) => $refund->forceFill(['id' => 4253, 'transaction_id' => 4254]));
    $transaction = fn () => tap(new Transaction, fn (Transaction $transaction) => $transaction->forceFill(['id' => 4254]));
    $organization = fn () => tap(new Organization, fn (Organization $organization) => $organization->forceFill(['id' => 4255, 'name' => 'Org']));
    $report = fn () => tap(new Report, fn (Report $report) => $report->forceFill(['id' => 4256]));
    $profile = fn () => route('profile.show');
    $orgs = fn () => route('organizations.mine.dashboard');
    $organizationPayout = fn (array $extra = []) => tap(new OrganizationPayout, fn (OrganizationPayout $payout) => $payout->forceFill(['id' => 4259, 'organization_id' => 4255, 'reference' => 'org_payout_x', 'amount' => 6300, 'currency' => 'GHS', 'created_at' => now()->subDay(), ...$extra])->setRelation('organization', $organization()));
    $payoutAccount = fn (array $extra = []) => tap(new OrganizationPayoutAccount, fn (OrganizationPayoutAccount $account) => $account->forceFill(['id' => 4258, 'organization_id' => 4255, 'masked_account_number' => '**** 6789', 'bank_name' => 'Opa Bank', 'status' => 'PENDING_REVIEW', ...$extra]));

    return [
        'client paused' => [fn () => new ClientAccessPausedNotification($therapy(), 'Ama', $ward()), fn () => route('therapies.get', ['therapyId' => 4243]), 'Ama'],
        'member paused' => [fn () => new ClientAccessPausedNotification($group(), 'Ama', $ward()), fn () => route('group.therapies.get', ['groupTherapyId' => 4244]), 'participation'],
        'client resumed' => [fn () => new ClientAccessResumedNotification($therapy(), 'Ama', $ward(), now()->addDays(3)), fn () => route('therapies.get', ['therapyId' => 4243]), 'Ama'],
        'counsellor unavailable' => [fn () => new CounsellorUnavailableNotification('Dr Osei', now()->addDays(3), 2, true), null, 'Dr Osei'],
        'verification ending' => [fn () => new CounsellorVerificationEndingNotification(now()->addDays(3), 3), fn () => route('counsellor.dashboard'), 'ends soon'],
        'verification ending (admin)' => [fn () => new CounsellorVerificationEndingAdminNotification($counsellor(), now()->addDays(3), 3), fn () => route('administrator.counsellor_verification', ['view' => 'renewals']), 'ends soon'],
        'verification ended' => [fn () => new CounsellorVerificationEndedNotification(now()->subDay()), fn () => route('counsellor.dashboard'), 'ended'],
        'verification revoked' => [fn () => new CounsellorVerificationRevokedNotification('Licence lapsed'), fn () => route('counsellor.dashboard'), 'Licence lapsed'],
        // SCRUM-526: a rejected verification request, with the administrator's reason.
        'verification request rejected' => [fn () => new CounsellorVerificationRequestRejectedNotification('Licence unreadable'), fn () => route('counsellor.dashboard'), 'Licence unreadable'],
        'organisation verification rejected' => [fn () => new OrganizationVerificationRequestRejectedNotification($organization(), 'Registration number not found'), $orgs, 'Registration number not found'],
        'ward left group' => [fn () => new GroupTherapyMemberLeftGuardianNotification($group()), null, 'left'],
        'member left' => [fn () => new GroupTherapyMemberLeftNotification($group(), 'Ama', $ward()), fn () => route('group.therapies.get', ['groupTherapyId' => 4244]), 'Ama'],
        'access paused' => [fn () => new GuardianAccessPausedNotification, null, 'paused'],
        'access resumed' => [fn () => new GuardianAccessResumedNotification(now()->addDays(3)), null, 'continue'],
        'guardian safety notice' => [fn () => new GuardianSafetyNoticeNotification($ward()), null, 'check in'],
        'safety notice' => [fn () => new SafetyNoticeNotification, null, 'TalkTherapy'],
        'help waiting' => [fn () => new HelpRequestWaitingNotification(4249, 5, true), fn () => route('administrator.help_requests'), 'Still waiting'],
        'help invite' => [fn () => new HelpTherapyInviteNotification(4249, 'Dr Osei', true), fn () => route('help.chat', ['helpRequest' => 4249]), 'Dr Osei'],
        'flag raised' => [fn () => new SafetyFlagRaisedNotification(4250, 'pub-id', 'urgent'), fn () => route('administrator.safety_flags'), 'urgent'],
        'flag re-alert' => [fn () => new SafetyFlagReAlertNotification(4250, 'pub-id', 'urgent', 2), fn () => route('administrator.safety_flags'), 'Still waiting'],
        'flag withdrawn' => [fn () => new SafetyFlagWithdrawnNotification('pub-id', 'urgent', SafetyFlagWithdrawnNotification::ALERTED), fn () => route('administrator.safety_flags'), 'withdrawn'],
        'exception requested' => [fn () => new SafeguardingExceptionRequestedNotification($request()), fn () => route('administrator.safeguarding_exceptions'), 'requested'],
        'exception ending' => [fn () => new SafeguardingExceptionEndingSoonNotification($exception()), fn () => route('administrator.safeguarding_exceptions'), 'ends soon'],
        'exception approved' => [fn () => new SafeguardingExceptionRequestDecidedNotification($request(), now()->addDays(30)), null, 'approved'],
        'exception closed' => [fn () => new SafeguardingExceptionRequestDecidedNotification($request(), null, true), null, 'closed'],
        'exception not approved' => [fn () => new SafeguardingExceptionRequestDecidedNotification($request(), null), null, 'not approved'],
        'appeal submitted' => [fn () => new SuspensionAppealSubmittedNotification($suspension()), fn () => route('administrator.suspensions'), 'appealed'],
        'appeal lifted' => [fn () => new SuspensionAppealDecidedNotification($suspension(['appeal_decision' => 'lifted'])), null, 'accepted'],
        'appeal upheld' => [fn () => new SuspensionAppealDecidedNotification($suspension(['appeal_decision' => 'upheld'])), fn () => route('suspended.show'), 'not accepted'],
        'suspended' => [fn () => new SuspensionAppliedNotification($suspension()), fn () => route('suspended.show'), 'suspended'],
        'suspension ended' => [fn () => new SuspensionEndedNotification($suspension(), SuspensionEndedNotification::LIFTED), null, 'ended'],
        'ward suspended' => [fn () => new WardSuspendedNotification($suspension()), null, 'suspended'],
        // TT-5.4b: the classes that store only ids.
        'age verified' => [fn () => new AgeVerificationRequestApprovedNotification($request()), $profile, 'approved'],
        'age not verified' => [fn () => new AgeVerificationRequestRejectedNotification($request()), $profile, 'not approved'],
        'discussion deleted' => [fn () => new DiscussionDeletedNotification($discussion()), null, 'deleted'],
        'discussion due' => [fn () => new DiscussionDueNotification($discussion()), fn () => route('discussions.chat', ['discussionId' => 4251]), 'starts soon'],
        'discussion inclusion' => [fn () => new DiscussionInclusionNotification($counsellor(), $discussion()), fn () => route('discussions.chat', ['discussionId' => 4251]), 'accepted'],
        'discussion request' => [fn () => new DiscussionRequestNotification($discussion()), fn () => route('home'), 'invited'],
        'discussion status' => [fn () => new DiscussionStatusChangedNotification($discussion()), fn () => route('discussions.chat', ['discussionId' => 4251]), 'status'],
        'discussion updated' => [fn () => new DiscussionUpdatedNotification($discussion()), fn () => route('discussions.chat', ['discussionId' => 4251]), 'updated'],
        'dob approved' => [fn () => new DobChangeRequestApprovedNotification($request()), $profile, 'approved'],
        'dob declined' => [fn () => new DobChangeRequestRejectedNotification($request()), $profile, 'declined'],
        'dob superseded' => [fn () => new DobChangeRequestSupersededNotification($request()), $profile, 'closed'],
        // SCRUM-577: closed because the administration set the date directly.
        'dob request superseded by administration' => [fn () => new DobChangeRequestSupersededNotification($request(), true), $profile, 'administration has confirmed'],
        'counsellor link used' => [fn () => new GroupTherapyCounsellorLinkUsedNotification($group(), $counsellor()), fn () => route('group.therapies.get', ['groupTherapyId' => 4244]), 'invitation link'],
        'counsellor joined ward group' => [fn () => new GroupTherapyCounsellorLinkUsedNotification($group(), $counsellor(), true), fn () => route('group.therapies.get', ['groupTherapyId' => 4244]), "ward's group"],
        'ward joined group' => [fn () => new GroupTherapyMemberJoinedGuardianNotification($group()), fn () => route('group.therapies.get', ['groupTherapyId' => 4244]), 'joined'],
        'ward joined group (link)' => [fn () => new GroupTherapyMemberJoinedGuardianNotification($group(), GroupTherapyMemberJoinedGuardianNotification::VIA_LINK), fn () => route('group.therapies.get', ['groupTherapyId' => 4244]), 'joined'],
        'ward joined organization' => [fn () => new OrganizationMemberJoinedGuardianNotification(tap(new Organization, fn (Organization $organization) => $organization->forceFill(['id' => 4245, 'name' => 'Harbour Wellbeing'])), 'APPLIED'), null, 'Harbour Wellbeing'],
        'membership accepted' => [fn () => new GroupTherapyMembershipRequestAcceptedNotification($forRequest($group())), fn () => route('group.therapies.get', ['groupTherapyId' => 4244]), 'accepted'],
        'membership declined' => [fn () => new GroupTherapyMembershipRequestRejectedNotification($forRequest($group())), null, 'declined'],
        'guardianship established' => [fn () => new GuardianshipEstablishedNotification($ward()), $profile, 'guardian'],
        // SCRUM-577: made by the administration.
        'guardianship established by administration' => [fn () => new GuardianshipEstablishedNotification($ward(), byAdministration: true), $profile, 'administration linked a guardian'],
        'guardian linked by administration' => [fn () => new GuardianLinkedByAdminNotification($named(4242, 'Kofi', 'Mensah'), $named(4260, 'Ama', 'Owusu'), GuardianLinkedByAdminNotification::YOU), $profile, 'made you a guardian of Kofi Mensah'],
        'another guardian linked by administration' => [fn () => new GuardianLinkedByAdminNotification($named(4242, 'Kofi', 'Mensah'), $named(4260, 'Ama', 'Owusu'), GuardianLinkedByAdminNotification::ANOTHER), $profile, 'added Ama Owusu as a guardian of Kofi Mensah'],
        'guardianship removed' => [fn () => new GuardianshipRemovedNotification($ward()), $profile, 'removed'],
        'guardianship request' => [fn () => new GuardianshipRequestNotification($ward()), fn () => route('home'), 'guardian'],
        'video consent' => [fn () => new GuardianVideoConsentReminderNotification($session(), 'hour_before'), fn () => route('therapies.get', ['therapyId' => 4243]), 'within the hour'],
        'video consent (day before)' => [fn () => new GuardianVideoConsentReminderNotification($session(), 'day_before'), fn () => route('therapies.get', ['therapyId' => 4243]), 'An upcoming session'],
        'terms accepted' => [fn () => new OrganizationCounsellorCompensationChangeAcceptedNotification($request()), $orgs, 'accepted'],
        'terms expired' => [fn () => new OrganizationCounsellorCompensationChangeExpiredNotification($request()), $orgs, 'expired'],
        'terms expiring' => [fn () => new OrganizationCounsellorCompensationChangeExpiryReminderNotification($request()), $orgs, 'expires soon'],
        'terms proposed' => [fn () => new OrganizationCounsellorCompensationChangeProposedNotification($organization(), []), $orgs, 'proposed'],
        'terms declined' => [fn () => new OrganizationCounsellorCompensationChangeRejectedNotification($request()), $orgs, 'declined'],
        'membership ended' => [fn () => new OrganizationMembershipEndedNotification($organization(), 'Contract over'), $orgs, 'Contract over'],
        'membership ended (no reason)' => [fn () => new OrganizationMembershipEndedNotification($organization()), $orgs, 'Org no longer pays'],
        'affiliation ended' => [fn () => new OrganizationCounsellorAffiliationEndedNotification($organization(), 'Programme closed'), $orgs, 'Programme closed'],
        'financed refund' => [fn () => new OrganizationFinancedTransactionRefundedNotification($transaction(), true), $orgs, 'manual follow-up'],
        // SCRUM-544: an organisation payout account's events, and one waiting for an administrator's review.
        'payout account added' => [fn () => new OrganizationPayoutAccountChangedNotification($organization(), $payoutAccount(), 'created'), fn () => route('organizations.dashboard', ['organizationId' => 4255]), 'A payout account (**** 6789, Opa Bank) was added for Org'],
        'payout account approved' => [fn () => new OrganizationPayoutAccountChangedNotification($organization(), $payoutAccount(['status' => 'APPROVED', 'usable_from' => now()->addDays(3)]), 'approved'), fn () => route('organizations.dashboard', ['organizationId' => 4255]), 'Payouts can be sent to it from'],
        'payout account rejected' => [fn () => new OrganizationPayoutAccountChangedNotification($organization(), $payoutAccount(['status' => 'REJECTED', 'rejection_reason' => 'Name mismatch']), 'rejected'), fn () => route('organizations.dashboard', ['organizationId' => 4255]), 'not approved: Name mismatch'],
        'payout account awaiting review' => [fn () => new OrganizationPayoutAccountAwaitingReviewNotification($organization(), $payoutAccount(), true), fn () => route('administrator.payouts'), 'Org changed its payout account (**** 6789, Opa Bank)'],
        // SCRUM-545: an organisation payout sent, or failed.
        'organisation payout sent' => [fn () => new OrganizationPayoutStatusNotification($organizationPayout(['status' => 'SUCCEEDED'])), fn () => route('organizations.dashboard', ['organizationId' => 4255]), 'The payout of GHS 63.00 for Org started on'],
        'organisation payout failed' => [fn () => new OrganizationPayoutStatusNotification($organizationPayout(['status' => 'FAILED'])), fn () => route('organizations.dashboard', ['organizationId' => 4255]), 'could not be sent'],
        // SCRUM-543: a refunded payment's organisation share already paid out.
        'organisation share refunded' => [fn () => new OrganizationShareRefundedAfterPayoutNotification(4255, [['id' => 4257, 'organizationId' => 4255, 'status' => 'PAID_OUT', 'amount' => 1800, 'currency' => 'GHS', 'organizationName' => 'Org', 'counsellorName' => 'Dr Osei']]), $orgs, 'client of Dr Osei was refunded after your organisation\'s share (GHS 18.00)'],
        'refund failed' => [fn () => new RefundFailedNotification($refund()), null, 'could not'],
        // SCRUM-549: a refund stuck in progress, to the platform administrators (no id in the text, only the link).
        'refund stuck' => [fn () => new RefundStuckAdminNotification(tap($refund(), fn (Refund $refund) => $refund->forceFill(['amount' => 5000, 'currency' => 'GHS', 'status' => 'PROCESSING', 'created_at' => now()->subDays(4)]))), fn () => route('administrator.refund_requests'), 'A refund of GHS 50.00 has been processing for 4 days'],
        'refund declined' => [fn () => new RefundRequestRejectedNotification($forRequest($transaction(), ['rejectionReason' => 'x'])), null, 'declined'],
        'refund done' => [fn () => new RefundSucceededNotification($refund()), null, 'processed'],
        // SCRUM-612: a payment refused because the price changed, refunded automatically.
        'price changed refund' => [fn () => new PaymentRefundedAfterPriceChangeNotification($transaction()), fn () => route('payments'), 'Pay the new price'],
        // SCRUM-621 (SCRUM-593): a guardian paid for the ward's place (to the ward; the guardian's confirmation), and its refund.
        'paid for by a guardian' => [fn () => new PaymentMadeForYouNotification($transaction()), fn () => route('payments'), 'Your guardian paid for a place on TalkTherapy'],
        'payment for a ward confirmed' => [fn () => new PaymentForWardConfirmedNotification($transaction()), fn () => route('payments'), 'You paid for a former ward\'s place'],
        // SCRUM-624: a ward asked their guardian to pay -- nobody resolvable here, so the nameless wording and no link.
        'ward asked guardian to pay' => [fn () => new WardAskedGuardianToPayNotification(4242, 'therapy', 4243), null, 'no longer this person\'s guardian'],
        'payment for you refunded' => [fn () => new PaymentForYouRefundedNotification($refund()), fn () => route('payments'), 'was refunded to them'],
        'organisation refund failed' => [fn () => new OrganizationFinancedRefundFailedNotification($transaction()), $orgs, 'could not be refunded'],
        'price changed refund (organisation)' => [fn () => new PaymentRefundedAfterPriceChangeNotification(tap($transaction(), fn (Transaction $transaction) => $transaction->forceFill(['organization_id' => 4255]))), fn () => route('payments'), 'organisation\'s payment is being returned'],
        'report closed (reporter)' => [fn () => new ReportClosedNotification($report(), ReportStatusEnum::dismissed, ReportClosedNotification::REPORTER, false), null, 'without further action'],
        'report resolved (reporter)' => [fn () => new ReportClosedNotification($report(), ReportStatusEnum::resolved, ReportClosedNotification::REPORTER, false), null, 'taken it forward'],
        'report dismissed (reported)' => [fn () => new ReportClosedNotification($report(), ReportStatusEnum::dismissed, ReportClosedNotification::REPORTED, false), null, 'involving you was reviewed by an administrator and closed'],
        'report closed (reported)' => [fn () => new ReportClosedNotification($report(), ReportStatusEnum::resolved, ReportClosedNotification::REPORTED, true), null, 'confidential'],
        'session created' => [fn () => new SessionCreatedNotification($session()), fn () => route('therapies.get', ['therapyId' => 4243]), 'scheduled'],
        'session deleted' => [fn () => new SessionDeletedNotification($session()), fn () => route('therapies.get', ['therapyId' => 4243]), 'deleted'],
        'session due' => [fn () => new SessionDueNotification($session()), fn () => route('therapies.get', ['therapyId' => 4243]), 'starts soon'],
        'session updated' => [fn () => new SessionUpdatedNotification($session()), fn () => route('therapies.get', ['therapyId' => 4243]), 'updated'],
        'time accepted' => [fn () => new SessionScheduleProposalAcceptedNotification($forRequest($therapy())), fn () => route('therapies.get', ['therapyId' => 4243]), 'accepted'],
        'time declined (no reason)' => [fn () => new SessionScheduleProposalRejectedNotification($forRequest($therapy())), fn () => route('therapies.get', ['therapyId' => 4243]), 'declined'],
        'time declined' => [fn () => new SessionScheduleProposalRejectedNotification($forRequest($therapy(), ['reason' => 'Busy that day'])), fn () => route('therapies.get', ['therapyId' => 4243]), 'Busy that day'],
        'time proposed' => [fn () => new SessionScheduleProposedNotification($forRequest($therapy())), fn () => route('therapies.get', ['therapyId' => 4243]), 'proposed'],
        'assistance link' => [fn () => new TherapyAssistanceLinkNotification($therapy()), fn () => route('therapies.get', ['therapyId' => 4243]), 'link was used'],
        'ward assistance accepted' => [fn () => new TherapyAssistanceRequestAcceptedGuardianNotification($therapy()), fn () => route('therapies.get', ['therapyId' => 4243]), "ward's"],
        'group invitation accepted' => [fn () => new TherapyAssistanceRequestAcceptedNotification($forRequest($group())), fn () => route('group.therapies.get', ['groupTherapyId' => 4244]), 'invitation'],
        'offer to help accepted' => [fn () => new TherapyAssistanceRequestAcceptedNotification(tap($forRequest($group()), fn (Request $request) => $request->forceFill(['type' => Request::ASSISTANCE_TYPES[0], 'from_type' => Counsellor::class, 'to_type' => User::class]))), fn () => route('group.therapies.get', ['groupTherapyId' => 4244]), 'offer'],
        'request for help accepted' => [fn () => new TherapyAssistanceRequestAcceptedNotification($forRequest($therapy())), fn () => route('therapies.get', ['therapyId' => 4243]), 'request for help'],
        'continuation (client)' => [fn () => new TherapyContinuationNotification(TherapyContinuationNotification::ENDING_SOON, now()->addDays(3)), $profile, 'crisis line'],
        'continuation renewed (client)' => [fn () => new TherapyContinuationNotification(TherapyContinuationNotification::RENEWED, now()->addDays(3)), null, 'For now, until'],
        'continuation ending (counsellor, therapy)' => [fn () => new TherapyContinuationNotification(TherapyContinuationNotification::ENDING_SOON, now()->addDays(3), $therapy(), 'Ama', $ward()), fn () => route('therapies.get', ['therapyId' => 4243]), 'Your therapy with Ama'],
        'continuation (counsellor)' => [fn () => new TherapyContinuationNotification(TherapyContinuationNotification::RENEWED, now()->addDays(3), $group(), 'Ama', $ward()), fn () => route('group.therapies.get', ['groupTherapyId' => 4244]), "Ama's participation in your group"],
        'therapy created' => [fn () => new TherapyCreatedNotification($therapy()), fn () => route('therapies.get', ['therapyId' => 4243]), 'started'],
        'group created' => [fn () => new TherapyCreatedNotification($group()), fn () => route('group.therapies.get', ['groupTherapyId' => 4244]), 'group therapy'],
    ];
});

test('each worded notification reads its own saved data', function (Closure $make, ?Closure $url, string $mentions) {
    $notification = $make();
    $entry = $notification::present($notification->toArray(new User));
    $text = $entry->title.' '.$entry->message;

    expect($entry->title)->not->toBe('')->not->toBe('You have an update')
        ->and($text)->toContain($mentions)->not->toMatch('/42\d\d/')->not->toContain('pub-id')
        ->and($entry->url)->toBe($url ? $url() : null);
})->with('ncent worded notifications');

test('rows saved before the center knew more get neutral wording and no wrong link', function () {
    // TherapyCreated once saved a group's id as therapy_id: no link rather than a wrong one.
    expect(TherapyCreatedNotification::present(['therapy_id' => 4243])->url)->toBeNull();
    // An assistance acceptance saved no kind: wording true for an offer, an invitation and a request.
    expect(TherapyAssistanceRequestAcceptedNotification::present(['group_therapy_id' => 4244])->title)->toBe('Your request or invitation was accepted');
    // A session saved only its own id: no link, and still worded.
    expect(SessionDueNotification::present(['session_id' => 4252]))->title->toBe('A session starts soon')->url->toBeNull();
    // An endsAt that's missing doesn't break the wording.
    expect(TherapyContinuationNotification::present(['type' => 'guardian_access.continuation_ending_soon', 'therapyId' => 4243, 'clientName' => 'Ama'])->message)->toContain('will be paused');
});

test('an assistance acceptance sent to a counsellor for a therapy says their request to help was accepted', function () {
    $therapy = tap(new Therapy, fn (Therapy $therapy) => $therapy->forceFill(['id' => 4243]));
    $request = tap(new Request, fn (Request $request) => $request->forceFill(['id' => 4246, 'for_type' => Therapy::class, 'for_id' => 4243])->setRelation('for', $therapy));
    $data = (new TherapyAssistanceRequestAcceptedNotification($request))->toArray(new Counsellor);

    expect(TherapyAssistanceRequestAcceptedNotification::present($data)->title)->toBe('Your request to help with a therapy was accepted');
});

test('the list shows one fixed shape -- never the saved data, ids, a ward reference or the class name', function () {
    $viewer = User::factory()->adult()->create();
    $ward = User::factory()->adult()->create();
    ncentInsert($viewer, ClientAccessPausedNotification::class, ['type' => 'guardian_access.client_paused', 'therapyId' => 987654, 'clientName' => 'Ama', WardRef::KEY => WardRef::of($ward)]);

    $response = $this->actingAs($viewer)->getJson(route('notifications.index'))->assertOk();
    $item = $response->json('notifications.0');

    expect(array_keys($item))->toBe(['id', 'title', 'message', 'url', 'createdAt', 'read', 'audience', 'safetyNotice'])
        ->and($item['title'])->toBe("Ama's therapy is paused")
        ->and($item['url'])->toBe(route('therapies.get', ['therapyId' => 987654]))
        ->and($item['audience'])->toBe('user')
        ->and($item['read'])->toBeFalse();
    $body = $response->getContent();
    expect($body)->not->toContain(WardRef::of($ward))->not->toContain('wardRef')->not->toContain('Notification')->not->toContain('"data"');
});

test('an unknown class shows generically, and broken saved data never breaks the list', function () {
    $viewer = User::factory()->adult()->create();
    ncentInsert($viewer, 'App\\Notifications\\NoLongerExistsNotification', ['therapy_id' => 1]);
    ncentInsert($viewer, ClientAccessPausedNotification::class, ['clientName' => ['not' => 'a string']]);

    $items = $this->actingAs($viewer)->getJson(route('notifications.index'))->assertOk()->json('notifications');

    expect(collect($items)->pluck('title')->sort()->values()->all())->toBe(["A client's therapy is paused", 'You have an update']);
});

test('one list holds the person\'s own and their counsellor profile\'s notifications, labelled, and nobody else\'s', function () {
    $counsellor = Counsellor::factory()->for(User::factory()->adult())->create();
    $viewer = $counsellor->user;
    ncentInsert($viewer, GuardianAccessPausedNotification::class, ['type' => 'guardian_access.paused']);
    ncentInsert($counsellor, CounsellorVerificationEndingNotification::class, ['type' => 'counsellor_verification.ending', 'expiresAt' => now()->addDays(5)->toJSON(), 'daysLeft' => 5]);
    $someoneElse = User::factory()->adult()->create();
    $theirs = ncentInsert($someoneElse, GuardianAccessPausedNotification::class);

    $items = collect($this->actingAs($viewer)->getJson(route('notifications.index'))->assertOk()->json('notifications'));

    expect($items->pluck('audience')->sort()->values()->all())->toBe(['counsellor', 'user'])
        ->and($items->pluck('id'))->not->toContain($theirs);
    $this->actingAs($viewer)->getJson(route('notifications.count'))->assertOk()->assertJson(['unread' => 2]);

    // Their counsellor profile's can be.
    $profiles = DB::table('notifications')->where('notifiable_type', Counsellor::class)->value('id');
    $this->actingAs($viewer)->postJson(route('notifications.read', $profiles))->assertOk();
    expect(DB::table('notifications')->where('id', $profiles)->value('read_at'))->not->toBeNull();

    // Someone else's notification can't be marked: the same 404 as one that doesn't exist.
    $this->actingAs($viewer)->postJson(route('notifications.read', $theirs))->assertNotFound();
    expect(DB::table('notifications')->where('id', $theirs)->value('read_at'))->toBeNull();
    $this->actingAs($viewer)->postJson(route('notifications.read', (string) Str::uuid()))->assertNotFound();
    $this->actingAs($viewer)->postJson('/notifications/not-a-uuid/read')->assertNotFound();
});

test('marking one or all read never marks a safety notice, which only its own dialog dismisses', function () {
    config(['safety.enabled' => true]);
    $viewer = User::factory()->adult()->create();
    $one = ncentInsert($viewer, GuardianAccessPausedNotification::class);
    $two = ncentInsert($viewer, GuardianAccessPausedNotification::class);
    $notice = ncentInsert($viewer, SafetyNoticeNotification::class, ['type' => 'safety.notice']);
    $guardianNotice = ncentInsert($viewer, GuardianSafetyNoticeNotification::class, ['type' => 'safety.guardian_notice', 'wardName' => 'Kofi']);

    $this->actingAs($viewer)->postJson(route('notifications.read', $one))->assertOk();
    expect(DB::table('notifications')->where('id', $one)->value('read_at'))->not->toBeNull();
    // Marking an already-read one is fine (opening it twice).
    $this->actingAs($viewer)->postJson(route('notifications.read', $one))->assertOk();
    $this->actingAs($viewer)->postJson(route('notifications.read', $notice))->assertNotFound();

    $this->actingAs($viewer)->postJson(route('notifications.read_all'))->assertOk()->assertJson(['marked' => 1]);

    expect(DB::table('notifications')->where('id', $two)->value('read_at'))->not->toBeNull()
        ->and(DB::table('notifications')->whereIn('id', [$notice, $guardianNotice])->whereNull('read_at')->count())->toBe(2);
    $this->actingAs($viewer)->getJson(route('notifications.count'))->assertJson(['unread' => 2]);

    $items = collect($this->actingAs($viewer)->getJson(route('notifications.index'))->json('notifications'))->keyBy('id');
    expect($items[$notice]['safetyNotice'])->toBeTrue()->and($items[$notice]['url'])->toBeNull()
        ->and($items[$notice]['message'])->toBe(SafetyNoticeNotification::message())
        ->and($items[$one]['safetyNotice'])->toBeFalse();
});

test('what only administrators are sent is hidden from anyone who isn\'t one now, and safety flags while off', function () {
    $wasAdmin = User::factory()->adult()->create();
    ncentInsert($wasAdmin, HelpRequestWaitingNotification::class, ['type' => 'help_request.waiting', 'helpRequestId' => 1, 'again' => false]);
    ncentInsert($wasAdmin, GuardianAccessPausedNotification::class);

    $hidden = ncentInsert($wasAdmin, SafetyFlagRaisedNotification::class, ['type' => 'safety_flag.raised']);
    config(['safety.enabled' => true]);

    $this->actingAs($wasAdmin)->getJson(route('notifications.count'))->assertJson(['unread' => 1]);
    expect($this->actingAs($wasAdmin)->getJson(route('notifications.index'))->json('notifications'))->toHaveCount(1);
    // Nor can they mark it.
    $this->actingAs($wasAdmin)->postJson(route('notifications.read', $hidden))->assertNotFound();
    expect(DB::table('notifications')->where('id', $hidden)->value('read_at'))->toBeNull();

    // What only super administrators are sent is hidden from an administrator who isn't one.
    $plainAdmin = ncentAdmin(AdministratorTypeEnum::normal);
    ncentInsert($plainAdmin, SafetyFlagReAlertNotification::class, ['type' => 'safety_flag.realert']);
    ncentInsert($plainAdmin, SafetyFlagRaisedNotification::class, ['type' => 'safety_flag.raised']);
    expect(collect($this->actingAs($plainAdmin)->getJson(route('notifications.index'))->json('notifications'))->pluck('title')->all())->toBe(['Safety alert']);

    $admin = ncentAdmin();
    ncentInsert($admin, HelpRequestWaitingNotification::class, ['type' => 'help_request.waiting', 'helpRequestId' => 1, 'again' => true]);
    ncentInsert($admin, SafetyFlagRaisedNotification::class, ['type' => 'safety_flag.raised', 'safetyFlag' => 'abc', 'urgency' => 'urgent']);
    ncentInsert($admin, SafetyNoticeNotification::class, ['type' => 'safety.notice']);

    config(['safety.enabled' => false]);
    expect(collect($this->actingAs($admin)->getJson(route('notifications.index'))->json('notifications'))->pluck('title')->all())
        ->toBe(['Still waiting: someone needs urgent help']);
    $this->actingAs($admin)->getJson(route('notifications.count'))->assertJson(['unread' => 1]);

    config(['safety.enabled' => true]);
    $titles = collect($this->actingAs($admin)->getJson(route('notifications.index'))->json('notifications'))->pluck('title');
    expect($titles)->toContain('Safety alert (urgent)')->toContain('A message from TalkTherapy')->toHaveCount(3);
});

test('pages come newest first by cursor, with no repeats or gaps, in a fixed number of queries', function () {
    $viewer = User::factory()->adult()->create();
    foreach (range(1, 20) as $i) {
        ncentInsert($viewer, GuardianAccessPausedNotification::class, [], ['created_at' => now()->subMinutes($i)]);
    }

    DB::enableQueryLog();
    $first = $this->actingAs($viewer)->getJson(route('notifications.index'))->assertOk();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($first->json('notifications'))->toHaveCount(15)->and($first->json('nextCursor'))->toBeString();
    $second = $this->actingAs($viewer)->getJson(route('notifications.index', ['cursor' => $first->json('nextCursor')]))->assertOk();
    expect($second->json('notifications'))->toHaveCount(5)->and($second->json('nextCursor'))->toBeNull();

    $all = collect([...$first->json('notifications'), ...$second->json('notifications')]);
    expect($all->pluck('id')->unique())->toHaveCount(20)
        ->and($all->pluck('createdAt')->all())->toBe($all->pluck('createdAt')->sortDesc()->values()->all());
    // The session/user lookups plus one page query, however many rows: never one per notification.
    expect($queries)->toBeLessThan(10);

    // A cursor that isn't one of ours -- garbage, or tampered with -- is just the first page, never an error.
    foreach (['garbage', 'MQ', 'eyJ9', base64_encode('{"_pointsToNextItems":true}'), base64_encode('{"created_at":["x"],"id":"1","_pointsToNextItems":true}')] as $cursor) {
        expect($this->actingAs($viewer)->getJson(route('notifications.index', ['cursor' => $cursor]))->assertOk()->json('notifications.0.id'))
            ->toBe($first->json('notifications.0.id'));
    }
});

test('a stored notification and marking read tell the person\'s own channel, with nothing in it', function () {
    Event::fake([NotificationsChangedEvent::class]);
    $counsellor = Counsellor::factory()->for(User::factory()->adult())->create();

    $counsellor->notify(new CounsellorVerificationEndingNotification(now()->addDays(3), 3));
    // Once (registered once; the mail channel doesn't ping), on the owner's own channel, empty.
    Event::assertDispatchedTimes(NotificationsChangedEvent::class, 1);
    Event::assertDispatched(NotificationsChangedEvent::class, fn (NotificationsChangedEvent $event) => $event->broadcastOn()[0]->name === "private-users.{$counsellor->user_id}"
        && $event->broadcastWith() === [] && $event->broadcastAs() === 'notifications.changed');

    // Marking one read tells them; marking an already-read one doesn't.
    $id = $counsellor->notifications()->value('id');
    Event::fake([NotificationsChangedEvent::class]);
    $this->actingAs($counsellor->user)->postJson(route('notifications.read', $id))->assertOk();
    $this->actingAs($counsellor->user)->postJson(route('notifications.read', $id))->assertOk();
    Event::assertDispatchedTimes(NotificationsChangedEvent::class, 1);
    $counsellor->notifications()->update(['read_at' => null]);

    Event::fake([NotificationsChangedEvent::class]);
    $this->actingAs($counsellor->user)->postJson(route('notifications.read_all'))->assertOk();
    Event::assertDispatchedTimes(NotificationsChangedEvent::class, 1);

    // Nothing to mark: nothing to tell.
    Event::fake([NotificationsChangedEvent::class]);
    $this->actingAs($counsellor->user)->postJson(route('notifications.read_all'))->assertOk()->assertJson(['marked' => 0]);
    Event::assertNotDispatched(NotificationsChangedEvent::class);
});

test('a guest and a suspended account can\'t use the center', function () {
    $this->getJson(route('notifications.index'))->assertUnauthorized();

    $suspended = User::factory()->adult()->create();
    $report = new Report(['description' => 'Something happened']);
    $report->addedby()->associate(User::factory()->adult()->create());
    $report->reportable()->associate(GroupTherapy::factory()->create());
    $report->save();
    Suspension::query()->forceCreate(['user_id' => $suspended->id, 'report_id' => $report->id, 'scope' => 'account', 'public_reason' => 'Conduct', 'starts_at' => now()->subMinute()]);

    $this->actingAs($suspended)->getJson(route('notifications.index'))->assertForbidden();
    $this->actingAs($suspended)->getJson(route('notifications.count'))->assertForbidden();
});

test('the demo notifications seed once, for the client and the counsellor as both', function () {
    $client = User::factory()->adult()->create(['username' => 'maria_garcia']);
    $counsellor = Counsellor::factory()->for(User::factory()->adult()->state(['username' => 'sarah_johnson']))->create();
    Therapy::factory()->create(['name' => 'Chat Demo Individual Therapy']);
    GroupTherapy::factory()->create(['name' => 'Chat Demo Group Therapy']);
    Discussion::factory()->create(['name' => 'Chat Demo Discussion']);

    $this->seed(NotificationCenterSeeder::class);
    $this->seed(NotificationCenterSeeder::class);

    expect($client->notifications()->count())->toBe(19)
        ->and($counsellor->user->notifications()->count())->toBe(1)
        ->and($counsellor->notifications()->count())->toBe(3);
    // More than a page, so "Show more" shows.
    $this->actingAs($client)->getJson(route('notifications.index'))->assertJsonPath('nextCursor', fn ($cursor) => is_string($cursor));
    $audiences = collect($this->actingAs($counsellor->user)->getJson(route('notifications.index'))->json('notifications'))->pluck('audience')->unique()->sort()->values()->all();
    expect($audiences)->toBe(['counsellor', 'user']);
});

test('a dismissed safety notice stays in the list by its title only, and dismissing tells the person\'s pages', function () {
    config(['safety.enabled' => true]);
    Event::fake([NotificationsChangedEvent::class]);
    $guardian = User::factory()->adult()->create();
    $id = ncentInsert($guardian, GuardianSafetyNoticeNotification::class, ['type' => 'safety.guardian_notice', 'wardName' => 'Kofi']);

    $item = fn () => collect($this->actingAs($guardian)->getJson(route('notifications.index'))->json('notifications'))->firstWhere('id', $id);
    expect($item()['message'])->toContain('Kofi');

    $this->actingAs($guardian)->postJson(route('safety_notice.dismiss', ['notice' => $id]))->assertOk();
    Event::assertDispatchedTimes(NotificationsChangedEvent::class, 1);

    expect($item())->toMatchArray(['read' => true, 'safetyNotice' => true, 'message' => '', 'title' => 'A message from TalkTherapy']);
});
