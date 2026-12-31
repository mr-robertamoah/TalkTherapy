<?php

namespace App\Notifications;

use App\Contracts\SentOnlyToAdministrators;
use App\Contracts\ShownInNotificationCenter;
use App\Enums\SessionEndReviewReasonEnum;
use App\Models\SessionEndReview;
use App\Support\NotificationEntry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-558: to every administrator the session doesn't involve (SendSessionEndToReviewAction) -- a session's end waits for
// an administrator to decide. Why only (the reason's label), never who is in it, the session's or therapy's name, or a
// participant's words; the administrators' review page shows those (AdminSessionEndReviewController). By email too, and to the support
// address when no administrator can be told (NotifyUninvolvedAdminsAction's fallback).
class SessionEndReviewAdminNotification extends Notification implements SentOnlyToAdministrators, ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    public function __construct(private string $reviewPublicId, private string $reason)
    {
        $this->afterCommit();
    }

    // Queued: nothing about a review already decided or gone.
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return SessionEndReview::query()->open()->where('public_id', $this->reviewPublicId)->exists();
    }

    public function via(object $notifiable): array
    {
        if ($notifiable instanceof AnonymousNotifiable) {
            return ['mail'];
        }

        return $notifiable->email_verified_at ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $entry = self::present($this->toArray($notifiable));

        return (new MailMessage)
            ->subject($entry->title)
            ->greeting($notifiable instanceof AnonymousNotifiable ? 'Hello,' : "Hello {$notifiable->name},")
            ->line($entry->message)
            ->action('Open the review', route('administrator.session_end_reviews.show', ['review' => $this->reviewPublicId]));
    }

    public function toArray(object $notifiable): array
    {
        return ['reviewId' => $this->reviewPublicId, 'reason' => $this->reason];
    }

    public static function present(array $data): NotificationEntry
    {
        $why = match (SessionEndReviewReasonEnum::tryFrom((string) ($data['reason'] ?? ''))) {
            SessionEndReviewReasonEnum::disputed => 'someone in it said something is wrong with it',
            SessionEndReviewReasonEnum::cannotProceed => 'its therapy can\'t go on right now, so it can\'t be confirmed automatically',
            SessionEndReviewReasonEnum::partyGone => 'whoever asked to end it, or everyone who could confirm it, no longer has an account',
            SessionEndReviewReasonEnum::backlog => 'it has waited since before end confirmation by time began',
            default => 'it can\'t be confirmed automatically',
        };

        return new NotificationEntry('A session\'s end needs a decision', "A session's end is waiting for an administrator: {$why}. Decide whether it was held or closes as abandoned.", NotificationEntry::link('administrator.session_end_reviews.show', ['review' => $data['reviewId'] ?? null]));
    }
}
