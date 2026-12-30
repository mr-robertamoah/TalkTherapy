<?php

namespace App\Notifications;

use App\Contracts\SentOnlyToSuperAdministrators;
use App\Contracts\ShownInNotificationCenter;
use App\Enums\AdminAccountSetupEventActionEnum as Event;
use App\Models\User;
use App\Support\NotificationEntry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-578 (SCRUM-573 M5): to the other super administrators (never the one who did it), when a super administrator
// verifies a counsellor through the account-setup tools ("Add counsellor", "Verify now", a revocation lifted) or links a
// guardian to a child. Who did what to whom in-app, and a link to the account-setup log -- never a date of birth, an
// email address or the reason given (those stay in the log). A guardian link's EMAIL names nobody (safeguarding: a
// child's name doesn't leave the app by email). Holds plain strings, not accounts, so the queued job never reloads (or
// fails on) an account.
class AccountSetupAdminNotification extends Notification implements SentOnlyToSuperAdministrators, ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    public function __construct(
        private string $adminName,
        private Event $action,
        private string $subjectName,
        private ?string $subjectUsername = null,
        private ?string $relatedName = null,
    ) {
        $this->afterCommit();
    }

    // $subject: the counsellor's account, or the child's; $related: the guardian linked (or whoever revoked a lifted
    // revocation -- not named).
    public static function about(User $admin, Event $action, User $subject, ?User $related = null): self
    {
        return new self($admin->name, $action, $subject->name, $subject->username, $action === Event::guardianLinked ? $related?->name : null);
    }

    public function via(object $notifiable): array
    {
        return $notifiable->email_verified_at ? ['database', 'mail'] : ['database'];
    }

    // The log itself, never searched for the person (the URL would carry their username).
    public function toMail(object $notifiable): MailMessage
    {
        $entry = self::present($this->toArray($notifiable));

        return (new MailMessage)
            ->subject($entry->title)
            ->greeting("Hello {$notifiable->name},")
            ->line($this->action === Event::guardianLinked ? 'A super administrator linked a guardian to a child\'s account.' : $entry->message)
            ->line('The account setup log in the admin area shows the details, including the reason they gave.')
            ->action('Open the account setup log', route('administrator.account_setup_log'));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'account_setup.admin',
            'action' => $this->action->value,
            'adminName' => $this->adminName,
            'subjectName' => $this->subjectName,
            'subjectUsername' => $this->subjectUsername,
            'relatedName' => $this->relatedName,
        ];
    }

    // SCRUM-39: in the notification center -- from the saved data only.
    public static function present(array $data): NotificationEntry
    {
        $admin = NotificationEntry::personName($data, 'adminName', 'A super administrator');
        $subject = NotificationEntry::personName($data, 'subjectName', 'someone');
        $guardian = NotificationEntry::personName($data, 'relatedName', 'someone');
        $username = is_string($data['subjectUsername'] ?? null) && $data['subjectUsername'] !== '' ? $data['subjectUsername'] : null;

        [$title, $message] = match (Event::tryFrom((string) ($data['action'] ?? ''))) {
            Event::counsellorCreated => ['A counsellor was added and verified', "{$admin} made {$subject} a counsellor and verified them."],
            Event::counsellorVerified => ['A counsellor was verified', "{$admin} verified {$subject} as a counsellor."],
            Event::revocationLifted => ['A counsellor revocation was lifted', "{$admin} lifted the revocation of {$subject}'s counsellor verification and verified them again."],
            Event::guardianLinked => ['A guardian was linked', "{$admin} linked {$guardian} as a guardian of {$subject}."],
            default => ['An account was set up', "{$admin} used the account setup tools."],
        };

        return new NotificationEntry(
            $title,
            $message,
            NotificationEntry::link('administrator.account_setup_log', $username ? ['search' => $username] : []),
        );
    }
}
