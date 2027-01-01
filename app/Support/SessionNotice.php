<?php

namespace App\Support;

use App\Actions\Session\GetGatedSessionIdsForViewerAction;
use App\Models\Session;
use App\Models\User;
use Carbon\Carbon;

// SCRUM-604: what a session notification may say about the session to one recipient. A member who may not read a
// gated paid session (the session lists' rule, GetGatedSessionIdsForViewerAction -- SCRUM-601) gets neutral wording:
// "a paid session" and its time, never its name or a topic's ("a name can say what is talked about"). Members who may
// read it, its counsellors and administrators overseeing it keep the name. Asked per recipient when the notification
// is sent (a queued one in the worker), since one notification goes to many members.
final class SessionNotice
{
    public static function hidesNameFrom(Session $session, object $notifiable): bool
    {
        // A counsellor profile is never gated (it runs the therapy, it doesn't pay into it).
        if (! $notifiable instanceof User || ! $session->for) {
            return false;
        }

        return in_array((int) $session->id, GetGatedSessionIdsForViewerAction::new()->execute($session->for, $notifiable, [$session]), true);
    }

    // The session's name for this recipient, or "the paid session scheduled for <time>". $hidden: hidesNameFrom()'s answer
    // when the caller already has it (SCRUM-605, RemembersSessionNotice).
    public static function nameFor(Session $session, object $notifiable, ?bool $hidden = null): string
    {
        return ($hidden ?? self::hidesNameFrom($session, $notifiable))
            ? __('sessions.notice.name', ['time' => self::time($session)])
            : (string) $session->name;
    }

    public static function time(Session $session): string
    {
        return $session->start_time ? (new Carbon($session->start_time))->toDayDateTimeString().' UTC' : __('sessions.notice.no_time');
    }
}
