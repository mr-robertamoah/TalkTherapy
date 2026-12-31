<?php

namespace App\Notifications;

use App\Contracts\ShownInNotificationCenter;
use App\Models\Organization;
use App\Models\OrganizationAdminEvent;
use App\Models\User;
use App\Support\NotificationEntry;
use App\Support\SupportEmail;
use App\Support\SupportPage;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// SCRUM-553 (security review M2): when an owner or admin of an organisation is removed, or an owner demoted
// (RecordOrganizationRosterChangeAction) -- to the person affected, every remaining owner and admin, and every contact
// email of the last 30 days. Always sent: it is how people pushed out of an organisation, or still in it, notice a
// takeover. Says payout account changes are frozen until when (UTC) and how to reach support. Snapshotted when sent;
// names the role, never the person (the notification center's rule) -- the person affected is told it was them.
class OrganizationRosterChangedNotification extends Notification implements ShouldQueue, ShownInNotificationCenter
{
    use Queueable;

    private const TITLE = "An organisation's owners or admins changed";

    private int $organizationId;

    private ?string $organizationName;

    private int $subjectId;

    private string $action;

    private ?string $fromRole;

    private ?string $toRole;

    private ?string $frozenUntil;

    public function __construct(Organization $organization, User $subject, OrganizationAdminEvent $event, ?DateTimeInterface $frozenUntil, private bool $payoutAccountSentForReview)
    {
        $this->organizationId = $organization->id;
        $this->organizationName = $organization->name;
        $this->subjectId = $subject->id;
        $this->action = $event->action;
        $this->fromRole = $event->from_role;
        $this->toRole = $event->to_role;
        $this->frozenUntil = $frozenUntil?->format(DateTimeInterface::ATOM);
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        if ($notifiable instanceof AnonymousNotifiable) {
            return ['mail'];
        }

        return $notifiable->email_verified_at ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(self::TITLE)
            ->greeting($notifiable instanceof AnonymousNotifiable ? 'Hello!' : "Hello {$notifiable->name}!");

        foreach (self::lines($this->toArray($notifiable)) as $line) {
            $mail->line($line);
        }

        $mail->line('If you did not expect this, contact TalkTherapy support straight away at '.SupportEmail::address().'.')
            ->line(SupportPage::mailLine());

        // The person removed can no longer open the dashboard.
        return $notifiable instanceof User && $notifiable->id === $this->subjectId && $this->action === OrganizationAdminEvent::REMOVED
            ? $mail
            : $mail->action('Open the organisation dashboard', route('organizations.dashboard', ['organizationId' => $this->organizationId]));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'organizationId' => $this->organizationId,
            'organizationName' => $this->organizationName,
            'action' => $this->action,
            'fromRole' => $this->fromRole,
            'toRole' => $this->toRole,
            'aboutYou' => $notifiable instanceof User && $notifiable->id === $this->subjectId,
            'frozenUntil' => $this->frozenUntil,
            'payoutAccountSentForReview' => $this->payoutAccountSentForReview,
        ];
    }

    public static function present(array $data): NotificationEntry
    {
        $removedYou = ($data['aboutYou'] ?? false) && ($data['action'] ?? null) === OrganizationAdminEvent::REMOVED;

        return new NotificationEntry(
            self::TITLE,
            implode(' ', self::lines($data)),
            $removedYou ? null : NotificationEntry::link('organizations.dashboard', ['organizationId' => $data['organizationId'] ?? null]),
        );
    }

    /**
     * @return array<int, string>
     */
    private static function lines(array $data): array
    {
        $organization = NotificationEntry::text($data, 'organizationName', 'your organisation');
        $from = strtolower(NotificationEntry::text($data, 'fromRole', 'admin'));
        $to = strtolower(NotificationEntry::text($data, 'toRole', 'admin'));
        $aboutYou = (bool) ($data['aboutYou'] ?? false);

        $lines = [($data['action'] ?? null) === OrganizationAdminEvent::REMOVED
            ? ($aboutYou ? "You were removed as an {$from} of {$organization}." : "An {$from} of {$organization} was removed.")
            : ($aboutYou ? "You were changed from {$from} to {$to} at {$organization}." : "An {$from} of {$organization} was changed to {$to}.")];

        if ($until = self::utc($data['frozenUntil'] ?? null)) {
            $lines[] = "The organisation's payout account can't be added or changed until {$until}.";
        }

        if ($data['payoutAccountSentForReview'] ?? false) {
            $lines[] = 'Its payout account has gone back to the TalkTherapy team for review; no payout is sent until it is approved again.';
        }

        return $lines;
    }

    // "21 Dec 2026, 09:04 UTC" -- the same format as the refusal message (EnsureCanSetOrganizationPayoutAccountAction).
    private static function utc(mixed $value): ?string
    {
        return is_string($value) && $value !== ''
            ? rescue(fn () => CarbonImmutable::parse($value)->utc()->format('j M Y, H:i').' UTC', null, report: false)
            : null;
    }
}
