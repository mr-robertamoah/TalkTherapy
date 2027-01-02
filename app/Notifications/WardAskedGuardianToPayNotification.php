<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Enums\SessionTypeEnum;
use App\Http\Resources\WardPayableResource;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Support\GuardianPayment;
use App\Support\MailText;
use App\Support\NotificationEntry;
use App\Support\PayableSubject;
use App\Support\PaymentSubjectLabel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-624 (SCRUM-593 M6): to each of a minor's guardians who could pay for one of the ward's places right now, when
// the ward asks (AskGuardiansToPayAction). Links to the ward's "Pay for <ward>" section of the Guardian Hub.
//
// Says no more than the hub's pay card (WardPayableResource): what the place is and, for a session, its date and whether
// it is online or in person -- never a therapy's or session's own name, its members or what is said. Only ids are saved
// and the words are built from the live records each time (as the SCRUM-621 notices, GuardianPayment): the centre's
// entry names the ward (and, in-app, a 1:1's counsellor) only while the recipient is still the ward's guardian that
// counts and the ward a minor, and nothing is sent at all if that has stopped by the time it goes out. The email uses
// the receipt's nameless label (no counsellor -- SCRUM-621's L2).
//
// Always sent (not in NotificationCategories): a notice to a guardian about their ward, asked for by the ward.
class WardAskedGuardianToPayNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    public function __construct(private int $wardId, private string $subject, private int $payableId)
    {
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $via = ['database'];

        if ($notifiable->email_verified_at) {
            $via[] = 'mail';
        }

        return $via;
    }

    // Only while the recipient is still the ward's guardian that counts, the ward a minor and the place there.
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $notifiable instanceof User && self::live($notifiable->id, $this->wardId, $this->subject, $this->payableId) !== null;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->greeting('Hello '.MailText::inline($notifiable->name).'!');
        $live = self::live($notifiable->id ?? null, $this->wardId, $this->subject, $this->payableId);

        // shouldSend() has already dropped it in that case; if it is ever rendered anyway, it names nobody.
        if (! $live) {
            return $mail->subject(__('guardian.pay.ask.center_title_former'))->line(__('guardian.pay.ask.center_body_former'));
        }

        [$ward, $payable] = $live;
        $name = GuardianPayment::nameOf($ward) ?? __('guardian.pay.ask.a_ward');
        $mail->subject(__('guardian.pay.ask.mail_subject', ['name' => $name]))
            ->line(MailText::inline(__('guardian.pay.ask.mail_intro', ['name' => $name, 'label' => self::label($payable, email: true)])))
            ->line(__('guardian.pay.ask.mail_where'));

        if ($url = self::hubUrl($ward)) {
            $mail->action(__('guardian.pay.ask.mail_action'), $url);
        }

        return $mail->line('Thank you for choosing to "TalkTherapy".');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'guardianId' => $notifiable->id ?? null,
            'wardId' => $this->wardId,
            'subject' => $this->subject,
            'payableId' => $this->payableId,
        ];
    }

    // In the notification center -- built now from the saved ids, never a saved name.
    public static function present(array $data): NotificationEntry
    {
        $live = self::live($data['guardianId'] ?? null, $data['wardId'] ?? null, $data['subject'] ?? null, $data['payableId'] ?? null);

        if (! $live) {
            return new NotificationEntry(__('guardian.pay.ask.center_title_former'), __('guardian.pay.ask.center_body_former'));
        }

        [$ward, $payable] = $live;

        return new NotificationEntry(
            __('guardian.pay.ask.center_title', ['name' => GuardianPayment::nameOf($ward) ?? __('guardian.pay.ask.a_ward')]),
            __('guardian.pay.ask.center_body', ['label' => self::label($payable, email: false)]),
            self::hubUrl($ward),
        );
    }

    // [ward, payable] while the guardian is still the ward's guardian that counts, the ward a minor and the place still
    // there; otherwise null.
    private static function live(mixed $guardianId, mixed $wardId, mixed $subject, mixed $payableId): ?array
    {
        $guardian = self::user($guardianId);
        $ward = self::user($wardId);

        if (! $guardian || ! $ward || ! $guardian->isActiveGuardianOfMinor($ward)) {
            return null;
        }

        $payable = PayableSubject::find($subject, $payableId);
        $owner = $payable instanceof Session ? $payable->for : $payable;

        return $owner instanceof Therapy || $owner instanceof GroupTherapy ? [$ward, $payable] : null;
    }

    private static function user(mixed $id): ?User
    {
        return is_int($id) || (is_string($id) && ctype_digit($id)) ? User::query()->find((int) $id) : null;
    }

    // What the pay card says the place is: the card's title (a group's name -- SCRUM-623; in an email, the receipt's
    // nameless label, with no counsellor), and for a
    // session its kind and date and whether it is online or in person.
    private static function label(Therapy|GroupTherapy|Session $payable, bool $email): string
    {
        $owner = $payable instanceof Session ? $payable->for : $payable;
        $label = ($email ? PaymentSubjectLabel::forReceipt($owner) : WardPayableResource::title($owner)) ?? __('payments.guardian_paid.a_place');

        if (! $payable instanceof Session) {
            return $label;
        }

        return __('guardian.pay.ask.session', [
            'label' => $label,
            'session' => PaymentSubjectLabel::forSession($payable),
            'mode' => $payable->type === SessionTypeEnum::in_person->value ? __('guardian.pay.ask.in_person') : __('guardian.pay.ask.online'),
        ]);
    }

    // The ward's "Pay for <ward>" section of the Guardian Hub (Guardian/Wards.vue gives it this id).
    private static function hubUrl(User $ward): ?string
    {
        $hub = NotificationEntry::link('guardian.wards', []);

        return $hub === null ? null : $hub.'#pay-for-'.$ward->id;
    }
}
