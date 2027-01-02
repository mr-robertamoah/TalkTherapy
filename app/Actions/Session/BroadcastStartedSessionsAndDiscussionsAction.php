<?php

namespace App\Actions\Session;

use App\Actions\Action;
use App\Events\DiscussionStartedEvent;
use App\Events\SessionStartedEvent;
use App\Models\Discussion;
use App\Models\Session;
use App\Support\SchedulerOnce;

// Scheduled every minute: tell the open pages of every session and discussion that has become active that it has
// started (SCRUM-369):
//  - each session and discussion is announced once -- a page loaded after that already has it
//    (TherapyTrait's activeSession and getActiveSession share Session::whereActive);
//  - a finished session (abandoned, held) is not active any more.
// SCRUM-374: moved out of AppService.
//
// Session-join fixes: every active session and discussion is announced, read straight from their own tables. It used to
// go only to therapies a page had registered an Alert for -- which only the therapy page did, on load, and which this
// sweep deleted every minute whether or not anything had started -- so a page opened early (or the chat page) rarely
// heard. Only rows not yet past their end (end_time is indexed) and starting within 5 minutes are read, so the sweep stays
// small however long the tables grow; one stuck IN_SESSION after its end is not "just started". A session or discussion
// already started is read whatever its start time: the server doesn't refuse starting one early (only the pages do).
class BroadcastStartedSessionsAndDiscussionsAction extends Action
{
    public function execute(): void
    {
        Session::query()
            ->whereActive()
            ->where('end_time', '>', now())
            ->where(fn ($query) => $query->whereInSession()->orWhere('start_time', '<=', now()->addMinutes(5)))
            ->lazyById()
            ->each(function (Session $session) {
                // A deleted therapy's session has nobody to tell (its channel refuses everyone).
                if (SchedulerOnce::first('session-started', $session) && $session->for) {
                    SessionStartedEvent::broadcast($session);
                }
            });

        Discussion::query()
            ->whereActive()
            ->where('end_time', '>', now())
            ->where(fn ($query) => $query->whereInSession()->orWhere('start_time', '<=', now()->addMinutes(5)))
            ->lazyById()
            ->each(function (Discussion $discussion) {
                if (SchedulerOnce::first('discussion-started', $discussion) && $discussion->for) {
                    DiscussionStartedEvent::broadcast($discussion);
                }
            });
    }
}
