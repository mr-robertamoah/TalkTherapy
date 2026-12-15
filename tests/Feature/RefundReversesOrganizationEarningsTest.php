<?php

use App\Actions\Transaction\ReconcileRefundedTransactionEarningsAction;
use App\Actions\Transaction\RecordRefundStatusAction;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationEarningStatusEnum;
use App\Enums\OrganizationEarningStatusSourceEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\RefundStatusSourceEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Administrator;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationEarning;
use App\Models\Refund;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\OrganizationFinancedTransactionRefundedNotification;
use App\Notifications\OrganizationShareRefundedAfterPayoutNotification;
use App\Notifications\RefundedEarningNeedsManualReviewNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

// SCRUM-543 (P8-3): a successful refund reverses the provider organisations' revenue shares of the payment (SCRUM-542)
// in the same lock as its counsellor earnings -- PENDING -> REVERSED; PROCESSING/PAID_OUT flagged once, with the
// organisation's owners and admins and the platform admins told once. Helpers are file-local and rroe_-prefixed (the
// suite runs --parallel).

beforeEach(function () {
    Notification::fake();
});

// A provider clinic with an owner and an admin.
function rroe_clinic(string $name = 'Rroe Care Clinic'): Organization
{
    $organization = Organization::factory()->create(['name' => $name, 'is_provider' => true, 'verified_at' => now()->subMonth()]);
    $organization->admins()->attach(User::factory()->adult()->create()->id, ['role' => OrganizationAdminRoleEnum::owner->value]);
    $organization->admins()->attach(User::factory()->adult()->create()->id, ['role' => OrganizationAdminRoleEnum::admin->value]);

    return $organization;
}

function rroe_counsellor(string $name = 'Dr. Rroe Counsellor'): Counsellor
{
    return Counsellor::factory()->create(['user_id' => User::factory()->adult(), 'name' => $name]);
}

// A successful payment by a client's own card, for a named therapy -- names that must never reach an organisation.
function rroe_payment(?Counsellor $counsellor = null, array $attributes = []): Transaction
{
    $client = User::factory()->adult()->create(['firstName' => 'Kwabena', 'lastName' => 'Rroeclient']);
    $therapy = Therapy::factory()->create([
        'name' => 'Rroe Private Therapy', 'addedby_type' => User::class, 'addedby_id' => $client->id,
        'counsellor_id' => ($counsellor ?? rroe_counsellor())->id,
    ]);

    return Transaction::factory()->create([
        'for_type' => Therapy::class, 'for_id' => $therapy->id, 'user_id' => $client->id,
        'reference' => 'rroe_ref_'.fake()->unique()->numerify('######'), 'amount' => 10000, 'currency' => 'GHS',
        'status' => TransactionStatusEnum::success->value,
        ...$attributes,
    ]);
}

// $counsellor's earning of $transaction (GHS 100.00: fee 10.00, $organization's share 18.00, net 72.00) and the share.
function rroe_share(
    Transaction $transaction,
    Organization $organization,
    ?Counsellor $counsellor = null,
    string $earningStatus = 'PENDING',
    string $shareStatus = 'PENDING',
): OrganizationEarning {
    $earning = CounsellorEarning::factory()->create([
        'transaction_id' => $transaction->id, 'counsellor_id' => ($counsellor ?? rroe_counsellor())->id,
        'gross_amount' => 10000, 'fee_amount' => 1000, 'organization_share_amount' => 1800, 'net_amount' => 7200,
        'currency' => 'GHS', 'revenue_share_organization_id' => $organization->id, 'status' => $earningStatus,
    ]);

    return OrganizationEarning::factory()->create([
        'organization_id' => $organization->id, 'counsellor_earning_id' => $earning->id, 'status' => $shareStatus,
    ]);
}

function rroe_refund(Transaction $transaction, string $status = 'SUCCESS'): Refund
{
    $refund = Refund::factory()->create([
        'transaction_id' => $transaction->id, 'requested_by_id' => $transaction->user_id, 'amount' => $transaction->amount,
        'reason' => 'Rroe private refund reason', 'status' => RefundStatusEnum::pending->value,
    ]);

    return RecordRefundStatusAction::new()->execute($refund, $status, RefundStatusSourceEnum::webhook->value);
}

function rroe_platform_admin(): User
{
    return User::factory()->adult()->has(Administrator::factory())->create();
}

// Everything an organisation's admin can read in the notification: mail, saved data and the notification center.
function rroe_org_text(OrganizationShareRefundedAfterPayoutNotification $notification, User $admin): string
{
    $mail = $notification->toMail($admin);
    $data = $notification->toArray($admin);
    $entry = OrganizationShareRefundedAfterPayoutNotification::present($data);

    return implode(' ', [$mail->subject, ...$mail->introLines, ...$mail->outroLines, $mail->actionUrl, json_encode($data), $entry->title, $entry->message]);
}

test('a successful refund reverses a pending organisation earning, with history, and tells no one', function () {
    $platformAdmin = rroe_platform_admin();
    $clinic = rroe_clinic();
    $transaction = rroe_payment();
    $share = rroe_share($transaction, $clinic);

    rroe_refund($transaction);

    expect($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::reversed->value)
        ->and($share->counsellorEarning->fresh()->status)->toBe(CounsellorEarningStatusEnum::reversed->value)
        ->and($share->statusHistories()->sole()->only('status', 'source', 'message', 'actor_id'))->toBe([
            'status' => OrganizationEarningStatusEnum::reversed->value,
            'source' => OrganizationEarningStatusSourceEnum::refundReconciliation->value,
            'message' => 'Reversed -- the payment was refunded.',
            'actor_id' => null,
        ]);
    Notification::assertNotSentTo($clinic->admins, OrganizationShareRefundedAfterPayoutNotification::class);
    Notification::assertNotSentTo($platformAdmin, RefundedEarningNeedsManualReviewNotification::class);
});

test('a processing or paid-out organisation earning is flagged once, never changed, and both sides told once', function (string $shareStatus) {
    $platformAdmin = rroe_platform_admin();
    $clinic = rroe_clinic();
    $transaction = rroe_payment();
    $share = rroe_share($transaction, $clinic, rroe_counsellor('Dr. Abena Osei'), shareStatus: $shareStatus);

    rroe_refund($transaction);
    // A replay (another webhook, a retried job) changes nothing and tells no one again.
    $needsReview = ReconcileRefundedTransactionEarningsAction::new()->execute($transaction);

    expect($needsReview)->toBeFalse() // the counsellor's own earning was PENDING, so it was simply reversed
        ->and($share->fresh()->status)->toBe($shareStatus)
        ->and($share->counsellorEarning->fresh()->status)->toBe(CounsellorEarningStatusEnum::reversed->value)
        ->and($share->statusHistories()->sole()->only('status', 'source', 'message'))->toBe([
            'status' => $shareStatus,
            'source' => OrganizationEarningStatusSourceEnum::refundReconciliation->value,
            'message' => 'Flagged for manual review -- the payment was refunded after a payout claim.',
        ]);

    expect($clinic->admins)->toHaveCount(2);
    foreach ($clinic->admins as $admin) {
        Notification::assertSentToTimes($admin, OrganizationShareRefundedAfterPayoutNotification::class, 1);
        Notification::assertNotSentTo($admin, RefundedEarningNeedsManualReviewNotification::class);
    }
    Notification::assertSentTo($clinic->admins->first(), OrganizationShareRefundedAfterPayoutNotification::class, function ($notification, $channels, $admin) use ($share, $shareStatus) {
        $text = rroe_org_text($notification, $admin);

        return $notification->toArray($admin) === ['organizationId' => $share->organization_id, 'counsellorName' => 'Dr. Abena Osei', 'amount' => 1800, 'currency' => 'GHS']
            && str_contains($text, 'Dr. Abena Osei')
            && str_contains($text, 'GHS 18.00')
            && str_contains($text, $shareStatus === 'PAID_OUT' ? 'paid out' : 'payout in progress');
    });

    Notification::assertSentToTimes($platformAdmin, RefundedEarningNeedsManualReviewNotification::class, 1);
    Notification::assertSentTo($platformAdmin, RefundedEarningNeedsManualReviewNotification::class, function ($notification) use ($platformAdmin, $share, $transaction) {
        $mail = implode(' ', $notification->toMail($platformAdmin)->introLines);

        return $notification->toArray($platformAdmin) === ['transactionId' => $transaction->id, 'counsellorEarningIds' => [], 'organizationEarningIds' => [$share->id]]
            && str_contains($mail, "Organisation earning #{$share->id}")
            && str_contains($mail, 'Rroe Care Clinic')
            && str_contains($mail, 'GHS 18.00')
            && str_contains($mail, "the organisation's admins have been told")
            && ! str_contains($mail, "a counsellor's earning for it");
    });
})->with([
    'processing' => OrganizationEarningStatusEnum::processing->value,
    'paid out' => OrganizationEarningStatusEnum::paidOut->value,
]);

test('reconciling a reversed share again changes nothing', function () {
    $transaction = rroe_payment();
    $share = rroe_share($transaction, rroe_clinic());

    ReconcileRefundedTransactionEarningsAction::new()->execute($transaction);
    $updatedAt = $share->fresh()->updated_at;
    ReconcileRefundedTransactionEarningsAction::new()->execute($transaction);

    expect($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::reversed->value)
        ->and($share->fresh()->updated_at->equalTo($updatedAt))->toBeTrue()
        ->and($share->statusHistories()->count())->toBe(1);
    Notification::assertNothingSentTo(User::query()->get());
});

test('a refunded payment with no organisation share leaves every organisation earning alone', function () {
    $clinic = rroe_clinic();
    $other = rroe_share(rroe_payment(), $clinic);
    $transaction = rroe_payment();
    $earning = CounsellorEarning::factory()->create(['transaction_id' => $transaction->id, 'counsellor_id' => rroe_counsellor()->id]);

    rroe_refund($transaction);

    expect($earning->fresh()->status)->toBe(CounsellorEarningStatusEnum::reversed->value)
        ->and($other->fresh()->status)->toBe(OrganizationEarningStatusEnum::pending->value)
        ->and($other->statusHistories()->count())->toBe(0);
    Notification::assertNotSentTo($clinic->admins, OrganizationShareRefundedAfterPayoutNotification::class);
});

test('an organisation-financed refund is reconciled and notified as before', function () {
    $financer = rroe_clinic('Rroe Financing Org');
    $clinic = rroe_clinic();
    $other = rroe_share(rroe_payment(), $clinic, shareStatus: OrganizationEarningStatusEnum::paidOut->value);
    $transaction = rroe_payment(attributes: ['organization_id' => $financer->id]);
    $earning = CounsellorEarning::factory()->create(['transaction_id' => $transaction->id, 'counsellor_id' => rroe_counsellor()->id]);

    rroe_refund($transaction);

    expect($earning->fresh()->status)->toBe(CounsellorEarningStatusEnum::reversed->value)
        ->and($other->fresh()->status)->toBe(OrganizationEarningStatusEnum::paidOut->value)
        ->and($other->statusHistories()->count())->toBe(0);
    foreach ($financer->admins as $admin) {
        Notification::assertSentTo($admin, OrganizationFinancedTransactionRefundedNotification::class, fn ($notification) => $notification->toArray($admin)['needsManualReview'] === false);
    }
    Notification::assertNothingSentTo($clinic->admins);
    Notification::assertNotSentTo($financer->admins, OrganizationShareRefundedAfterPayoutNotification::class);
});

test('a refunded group place reverses each counsellor\'s earning and the one share taken', function () {
    $clinic = rroe_clinic();
    $group = GroupTherapy::factory()->create();
    $transaction = rroe_payment(attributes: ['for_type' => GroupTherapy::class, 'for_id' => $group->id]);
    $unshared = CounsellorEarning::factory()->create(['transaction_id' => $transaction->id, 'counsellor_id' => rroe_counsellor('Dr. No Share')->id]);
    $share = rroe_share($transaction, $clinic);

    rroe_refund($transaction);

    expect($unshared->fresh()->status)->toBe(CounsellorEarningStatusEnum::reversed->value)
        ->and($share->counsellorEarning->fresh()->status)->toBe(CounsellorEarningStatusEnum::reversed->value)
        ->and($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::reversed->value);
});

test('only the organisation whose share was already paid out is told -- not another organisation sharing the same payment', function () {
    $paidClinic = rroe_clinic('Rroe Paid Clinic');
    $pendingClinic = rroe_clinic('Rroe Pending Clinic');
    $bystander = rroe_clinic('Rroe Bystander Clinic');
    $group = GroupTherapy::factory()->create();
    $transaction = rroe_payment(attributes: ['for_type' => GroupTherapy::class, 'for_id' => $group->id]);
    $paid = rroe_share($transaction, $paidClinic, rroe_counsellor('Dr. Paid'), shareStatus: OrganizationEarningStatusEnum::paidOut->value);
    $pending = rroe_share($transaction, $pendingClinic, rroe_counsellor('Dr. Pending'));

    rroe_refund($transaction);

    expect($paid->fresh()->status)->toBe(OrganizationEarningStatusEnum::paidOut->value)
        ->and($pending->fresh()->status)->toBe(OrganizationEarningStatusEnum::reversed->value);
    foreach ($paidClinic->admins as $admin) {
        Notification::assertSentTo($admin, OrganizationShareRefundedAfterPayoutNotification::class, function ($notification) use ($admin) {
            $text = rroe_org_text($notification, $admin);

            return $notification->toArray($admin)['counsellorName'] === 'Dr. Paid'
                && str_contains($text, 'Dr. Paid') && ! str_contains($text, 'Dr. Pending') && ! str_contains($text, 'Rroe Pending Clinic');
        });
    }
    Notification::assertNothingSentTo($pendingClinic->admins);
    Notification::assertNothingSentTo($bystander->admins);
});

test('a soft-deleted organisation\'s admins are still told about a share already paid to it', function () {
    $clinic = rroe_clinic();
    $transaction = rroe_payment();
    rroe_share($transaction, $clinic, shareStatus: OrganizationEarningStatusEnum::paidOut->value);
    $clinic->delete();

    rroe_refund($transaction);

    Notification::assertSentTo($clinic->admins, OrganizationShareRefundedAfterPayoutNotification::class);
});

test('a failed or still-processing refund leaves the organisation earning pending', function (string $refundStatus) {
    $transaction = rroe_payment();
    $share = rroe_share($transaction, rroe_clinic());

    rroe_refund($transaction, $refundStatus);

    expect($share->fresh()->status)->toBe(OrganizationEarningStatusEnum::pending->value)
        ->and($share->statusHistories()->count())->toBe(0);
})->with([
    'failed' => RefundStatusEnum::failed->value,
    'processing' => RefundStatusEnum::processing->value,
]);

test('a share is held while its payment is being refunded, and released when the refund fails', function (?string $refundStatus, bool $held) {
    $transaction = rroe_payment();
    $share = rroe_share($transaction, rroe_clinic());
    $untouched = rroe_share(rroe_payment(), rroe_clinic('Rroe Other Clinic'));

    if ($refundStatus) {
        Refund::factory()->create(['transaction_id' => $transaction->id, 'status' => $refundStatus]);
    }

    expect(OrganizationEarning::query()->whereBeingRefunded()->pluck('id')->all())->toBe($held ? [$share->id] : [])
        ->and(OrganizationEarning::query()->whereNotBeingRefunded()->orderBy('id')->pluck('id')->all())->toBe($held ? [$untouched->id] : [$share->id, $untouched->id]);
})->with([
    'no refund' => [null, false],
    'refund pending' => [RefundStatusEnum::pending->value, true],
    'refund processing' => [RefundStatusEnum::processing->value, true],
    'refund succeeded' => [RefundStatusEnum::success->value, true],
    'refund failed' => [RefundStatusEnum::failed->value, false],
]);

test('the platform admins\' manual-review email states the organisation\'s share of a flagged counsellor earning', function (string $earningStatus, string $shareStatus, string $says) {
    $platformAdmin = rroe_platform_admin();
    $clinic = rroe_clinic();
    $transaction = rroe_payment();
    $share = rroe_share($transaction, $clinic, rroe_counsellor('Dr. Kofi Boateng'), $earningStatus, $shareStatus);

    $needsReview = ReconcileRefundedTransactionEarningsAction::new()->execute($transaction);

    expect($needsReview)->toBeTrue()
        ->and($share->counsellorEarning->fresh()->status)->toBe($earningStatus);
    Notification::assertSentTo($platformAdmin, RefundedEarningNeedsManualReviewNotification::class, function ($notification) use ($platformAdmin, $says) {
        $mail = implode(' ', $notification->toMail($platformAdmin)->introLines);

        return str_contains($mail, 'Dr. Kofi Boateng')
            && str_contains($mail, 'GHS 18.00 of this payment was the revenue share of the organisation Rroe Care Clinic')
            && str_contains($mail, "that share is {$says}");
    });
})->with([
    // The counsellor's earning is in a payout, the clinic's share is not: the share is reversed on its own (organisation
    // payouts are separate).
    'earning processing, share pending' => [CounsellorEarningStatusEnum::processing->value, OrganizationEarningStatusEnum::pending->value, 'reversed'],
    'earning paid out, share paid out' => [CounsellorEarningStatusEnum::paidOut->value, OrganizationEarningStatusEnum::paidOut->value, 'paid out to the organisation'],
]);

// Review finding: the platform admins must not be told the organisation was told when nobody could be.
test('an organisation with no admins is not told; the platform admins are, and are asked to recover it directly', function () {
    $platformAdmin = rroe_platform_admin();
    $clinic = Organization::factory()->create(['name' => 'Rroe Unstaffed Clinic', 'is_provider' => true, 'verified_at' => now()->subMonth()]);
    $transaction = rroe_payment();
    $share = rroe_share($transaction, $clinic, shareStatus: OrganizationEarningStatusEnum::paidOut->value);
    Log::spy();

    rroe_refund($transaction);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => str_contains($message, 'it has no admins')
        && $context['organization_id'] === $clinic->id && $context['organization_earning_ids'] === [$share->id])->once();
    Notification::assertSentTimes(OrganizationShareRefundedAfterPayoutNotification::class, 0);
    Notification::assertSentToTimes($platformAdmin, RefundedEarningNeedsManualReviewNotification::class, 1);
    Notification::assertSentTo($platformAdmin, RefundedEarningNeedsManualReviewNotification::class, function ($notification) use ($platformAdmin) {
        $mail = implode(' ', $notification->toMail($platformAdmin)->introLines);

        return str_contains($mail, 'the organisation has no admins to tell -- recover it directly')
            && ! str_contains($mail, "the organisation's admins have been told");
    });
});

// Both the counsellor's earning and the clinic's share already paid out: one platform email covering both, matched by id.
test('a refund after both the earning and the share were paid out sends each notification once', function () {
    $platformAdmin = rroe_platform_admin();
    $clinic = rroe_clinic();
    $transaction = rroe_payment();
    $share = rroe_share($transaction, $clinic, earningStatus: CounsellorEarningStatusEnum::paidOut->value, shareStatus: OrganizationEarningStatusEnum::paidOut->value);

    rroe_refund($transaction);
    ReconcileRefundedTransactionEarningsAction::new()->execute($transaction);

    Notification::assertSentToTimes($platformAdmin, RefundedEarningNeedsManualReviewNotification::class, 1);
    Notification::assertSentTo($platformAdmin, RefundedEarningNeedsManualReviewNotification::class, function ($notification) use ($platformAdmin, $share, $transaction) {
        $mail = implode(' ', $notification->toMail($platformAdmin)->introLines);

        return $notification->toArray($platformAdmin) === ['transactionId' => $transaction->id, 'counsellorEarningIds' => [$share->counsellor_earning_id], 'organizationEarningIds' => [$share->id]]
            && str_contains($mail, "that share is paid out to the organisation (organisation earning #{$share->id})")
            && str_contains($mail, "Organisation earning #{$share->id}");
    });
    foreach ($clinic->admins as $admin) {
        Notification::assertSentToTimes($admin, OrganizationShareRefundedAfterPayoutNotification::class, 1);
    }
});

test('the organisation\'s notification never names the client, the therapy, the refund reason or the payment reference', function () {
    $clinic = rroe_clinic();
    $transaction = rroe_payment(attributes: ['reference' => 'rroe_secret_reference']);
    rroe_share($transaction, $clinic, shareStatus: OrganizationEarningStatusEnum::paidOut->value);

    rroe_refund($transaction);

    $admin = $clinic->admins->first();
    Notification::assertSentTo($admin, OrganizationShareRefundedAfterPayoutNotification::class, function ($notification, $channels) use ($admin) {
        $text = rroe_org_text($notification, $admin);

        return $channels === ['database', 'mail']
            && ! str_contains($text, 'Kwabena')
            && ! str_contains($text, 'Rroeclient')
            && ! str_contains($text, 'Rroe Private Therapy')
            && ! str_contains($text, 'Rroe private refund reason')
            && ! str_contains($text, 'rroe_secret_reference');
    });
});
