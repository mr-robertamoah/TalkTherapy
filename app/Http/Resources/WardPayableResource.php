<?php

namespace App\Http\Resources;

use App\Actions\Transaction\GetPayableAmountAction;
use App\Enums\SessionTypeEnum;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Support\Money;
use App\Support\PayableSubject;
use App\Support\PaymentSubjectLabel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// SCRUM-622 (SCRUM-593 M4): one thing a guardian can pay for on their minor ward's behalf (GetWardPayablesAction), as the
// Guardian Hub's minimal pay card shows it -- the product owner's decision: what it is, its price, how it is paid, and for a
// session only its date and whether it is online or in person. Deliberately NOT TherapyResource/GroupTherapyResource:
// those carry the story, the members, the counsellors and the roster, and a guardian may be paying for a members-only
// group they can't open. Never a therapy's or session's own name, nor any about (free text) -- the label comes from
// PaymentSubjectLabel, with the receipt's rule (no counsellor) for an anonymous therapy.
//
// SCRUM-623 (corrects M4 to the user's SCRUM-593 decision: the minimal card "shows only the group name, the price and
// whether it is paid per therapy or per session, plus the session date and online/in-person"): a group's card, and a
// per-session group's session card, also carry the group's `name` -- the card's title, so two group cards can be told
// apart. Null for a 1:1, which keeps its label ("Therapy with <counsellor>"). Only here: payment history, receipts and
// emails keep PaymentSubjectLabel's rule (no free text -- SCRUM-529/531).
//
// `subject` and `id` are what the payment is started with (transactions.initiate.{subject}), nothing more.
class WardPayableResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var Therapy|GroupTherapy|Session $payable */
        $payable = $this->resource;
        $session = $payable instanceof Session ? $payable : null;
        $owner = $session ? $session->for : $payable;
        $price = GetPayableAmountAction::new()->execute($payable);
        $subject = PayableSubject::of($payable);

        return [
            'key' => $subject.'-'.$payable->getKey(),
            'subject' => $subject,
            'id' => $payable->getKey(),
            'kind' => $owner instanceof GroupTherapy ? 'group' : 'individual',
            'per' => $session ? 'session' : 'therapy',
            'label' => self::label($owner),
            'name' => $owner instanceof GroupTherapy ? $owner->name : null,
            'amount' => Money::toMinor($price['amount']),
            'currency' => strtoupper((string) $price['currency']),
            'startsAt' => $session?->start_time?->toIso8601String(),
            'inPerson' => $session ? $session->type === SessionTypeEnum::in_person->value : null,
        ];
    }

    // A therapy names its counsellor ("Therapy with …") unless it is anonymous, then "Therapy", as on a receipt; a group is
    // its start date either way -- it never names anyone.
    // SCRUM-623: what the card is titled -- a group's own name (the user's decision for the minimal card), else label().
    // In-app only (the card and the ward's ask notice); emails, receipts and payment history keep the nameless labels.
    public static function title(Therapy|GroupTherapy $owner): ?string
    {
        return $owner instanceof GroupTherapy && filled($owner->name) ? $owner->name : self::label($owner);
    }

    public static function label(Therapy|GroupTherapy $owner): ?string
    {
        return $owner instanceof Therapy && $owner->anonymous
            ? PaymentSubjectLabel::forReceipt($owner)
            : PaymentSubjectLabel::forSubject($owner);
    }
}
