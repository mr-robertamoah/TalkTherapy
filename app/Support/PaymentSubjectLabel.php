<?php

namespace App\Support;

use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;

// SCRUM-529: the one set of rules for naming what a money row was for, shared by every payment-history view (client,
// counsellor, organisation, guardian) and the org reconciliation resources it was lifted from (SCRUM-241/385). Built
// from system/professional data only -- the counsellor's name, a group's start date, a session's start date. NEVER a
// therapy's or session's own `name`: that is free text the client typed, and anonymous clients stay anonymous because
// nothing here ever names or describes the client.
class PaymentSubjectLabel
{
    public static function forSubject(Therapy|GroupTherapy|null $subject): ?string
    {
        if ($subject instanceof GroupTherapy) {
            return 'Group therapy (started '.$subject->created_at->format('j M Y').')';
        }

        if ($subject instanceof Therapy) {
            return $subject->counsellor ? "Therapy with {$subject->counsellor->name}" : 'Therapy';
        }

        return null;
    }

    // SCRUM-531 (the user's decision, 2026-12-14): a client's PDF receipt never names the counsellor, for any therapy,
    // anonymous or not -- people send receipts to employers and insurers, and the name says who the holder saw. A
    // therapy (and a session of one) is just "Therapy"; a group is as forSubject() (its start date -- it names no one).
    // The on-screen list keeps "Therapy with {counsellor}" (forSubject()), the holder's own screen.
    public static function forReceipt(Therapy|GroupTherapy|null $subject): ?string
    {
        return $subject instanceof Therapy ? __('payments.receipt.pdf.therapy') : self::forSubject($subject);
    }

    // A retainer invoice line's session (OrganizationInvoiceLineResource): its kind and start date only.
    public static function forSession(?Session $session): string
    {
        return ($session?->for_type === GroupTherapy::class ? 'Group session' : 'Session')
            .($session?->start_time ? ' on '.$session->start_time->format('j M Y') : '');
    }

    // SCRUM-532: an earning's label, seen only by its counsellor -- "Therapy with {their own name}" told them nothing, so
    // an earning names its therapy by number and start date, a session by its date, a group as forSubject() does.
    // System data only (an id, dates), from lang/{locale}/earnings.php: never the client, never a therapy's or
    // session's own name. Needs the transaction's `for` loaded (LoadTransactionSubjectsAction).
    public static function forCounsellorEarning(Transaction $transaction): ?string
    {
        $for = $transaction->for;

        return match (true) {
            $for instanceof Session => self::forCounsellorSession($for),
            $for instanceof Therapy => __('earnings.labels.therapy', ['id' => $for->id, 'date' => $for->created_at?->format('j M Y')]),
            $for instanceof GroupTherapy => self::forSubject($for),
            default => null,
        };
    }

    // SCRUM-532: a session an earning came from (paid for on its own, or a retainer invoice line's) -- its kind and date.
    public static function forCounsellorSession(?Session $session): string
    {
        $group = $session?->for_type === GroupTherapy::class;

        return $session?->start_time
            ? __($group ? 'earnings.labels.group_session' : 'earnings.labels.session', ['date' => $session->start_time->format('j M Y')])
            : __($group ? 'earnings.labels.group_session_undated' : 'earnings.labels.session_undated');
    }
}
