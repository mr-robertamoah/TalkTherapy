<?php

namespace App\Notifications\Concerns;

use App\Support\SessionNotice;
use Illuminate\Support\Facades\Cache;

// SCRUM-605: SessionNotice's answer for a recipient, asked once per notification rather than once per channel. Laravel
// sends each channel from its own copy of the notification (and, queued, from its own job), so nothing kept on the
// instance survives; the answer is kept in the cache instead, under the notification's id -- which every channel's copy
// for one recipient shares -- and the recipient, for a minute (the channels' jobs for one notification normally run
// together; a later one simply asks again, and a shorter life keeps a stale answer from lingering). Without an id (a notification built by hand, not sent), it is
// asked each time. For a notification with a $session.
trait RemembersSessionNotice
{
    private const SESSION_NOTICE_CACHE_SECONDS = 60;

    protected function hidesSessionNameFrom(object $notifiable): bool
    {
        if (! $this->id) {
            return SessionNotice::hidesNameFrom($this->session, $notifiable);
        }

        $recipient = $notifiable::class.':'.(method_exists($notifiable, 'getKey') ? $notifiable->getKey() : spl_object_id($notifiable));

        return (bool) Cache::remember(
            "session-notice:{$this->id}:{$recipient}",
            self::SESSION_NOTICE_CACHE_SECONDS,
            fn () => SessionNotice::hidesNameFrom($this->session, $notifiable),
        );
    }

    // The session's name for this recipient (SessionNotice::nameFor).
    protected function sessionNameFor(object $notifiable): string
    {
        return SessionNotice::nameFor($this->session, $notifiable, $this->hidesSessionNameFrom($notifiable));
    }
}
