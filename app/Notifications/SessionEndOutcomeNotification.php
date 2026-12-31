<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Models\Session;
use App\Models\User;
use App\Support\NotificationEntry;
use App\Support\TherapyLink;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

// SCRUM-558: what happened to a session's end that nobody confirmed (AutoConfirmSessionEndsAction), to the people in it.
//  - reminder: it is still waiting for its end to be confirmed, and will be confirmed automatically at the deadline;
//  - auto_confirmed: nobody confirmed it within the window, so TalkTherapy confirmed it;
//  - sent_for_review: an administrator will decide it (it can't be confirmed automatically).
// Never says the session took place -- only that its end was confirmed, or by whom it will be decided. Names no person
// (the session's and therapy's own names only, which aren't anyone's), so no WardRef. Text in lang/en/sessions.php.
class SessionEndOutcomeNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    public const REMINDER = 'reminder';

    public const AUTO_CONFIRMED = 'auto_confirmed';

    public const SENT_FOR_REVIEW = 'sent_for_review';

    public function __construct(public Session $session, public string $kind, public ?CarbonInterface $deadline = null)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return $notifiable->email_verified_at ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $data = $this->toArray($notifiable);
        $entry = self::present($data);

        return (new MailMessage)
            ->subject($entry->title)
            ->greeting(__('sessions.end_outcome.greeting', ['name' => $notifiable->name]))
            ->line($entry->message)
            ->action(__('sessions.end_outcome.action'), $this->session->for ? TherapyLink::to($this->session->for) : route('home'));
    }

    public function toArray(object $notifiable): array
    {
        $for = $this->session->for;

        return [
            'type' => 'session.end_outcome',
            'kind' => $this->kind,
            'sessionId' => $this->session->id,
            'sessionName' => $this->session->name,
            'deadline' => $this->deadline?->toJSON(),
            // The window it was confirmed after, as it was then (the setting may change later).
            'hours' => (int) config('limits.session_end_auto_confirm_hours'),
            // What they can do about an automatic confirmation: a counsellor can report it; a client (or their guardian)
            // can ask for a refund too.
            'role' => $for && $notifiable instanceof User && $notifiable->counsellor && $for->isCounsellor($notifiable->counsellor) ? 'counsellor' : 'client',
            ...($for ? TherapyLink::ids($for) : []),
        ];
    }

    // In the notification center (and the email's words).
    public static function present(array $data): NotificationEntry
    {
        $name = NotificationEntry::text($data, 'sessionName', __('sessions.end_outcome.a_session'));
        // With its time, in UTC, as the status notice gives it.
        $deadline = is_string($data['deadline'] ?? null) ? rescue(fn () => Carbon::parse($data['deadline'])->utc()->toDayDateTimeString().' UTC', null, report: false) : null;
        $hours = (int) ($data['hours'] ?? config('limits.session_end_auto_confirm_hours'));
        $contest = ($data['role'] ?? 'client') === 'counsellor'
            ? __('sessions.end_outcome.auto_confirmed.contest_counsellor')
            : __('sessions.end_outcome.auto_confirmed.contest_client');

        [$title, $message] = match ($data['kind'] ?? null) {
            self::AUTO_CONFIRMED => [__('sessions.end_outcome.auto_confirmed.title'), __('sessions.end_outcome.auto_confirmed.message', ['name' => $name, 'hours' => $hours]).' '.$contest],
            self::SENT_FOR_REVIEW => [__('sessions.end_outcome.sent_for_review.title'), __('sessions.end_outcome.sent_for_review.message', ['name' => $name])],
            default => [__('sessions.end_outcome.reminder.title'), $deadline
                ? __('sessions.end_outcome.reminder.message', ['name' => $name, 'deadline' => $deadline])
                : __('sessions.end_outcome.reminder.message_no_date', ['name' => $name])],
        };

        return new NotificationEntry($title, $message, TherapyLink::fromIds($data));
    }
}
