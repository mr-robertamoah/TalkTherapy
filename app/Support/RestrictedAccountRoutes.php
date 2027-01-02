<?php

namespace App\Support;

use Illuminate\Http\Request;

// SCRUM-586: the routes a signed-in account may still use while it is held back -- the one list behind two middlewares:
// - EnsureAccountIsNotSuspended: a whole account suspended (SUSPENDED);
// - RequireTermsAcceptance: not yet agreed to the current Terms of service (SUSPENDED plus TERMS_PENDING).
// RequireTwoFactorForAdmins also lets URGENT_HELP (and the help chat's channel) through (SCRUM-618).
// Each route still checks who may use it. Named one by one (security review), so a new route -- a new help.* one
// included -- is never let through unasked.
final class RestrictedAccountRoutes
{
    // SCRUM-33: asking for urgent help as the person who needs it -- the numbers to call, asking, waiting, the chat
    // and ending it. Never held back by a form: open to a suspended account, one that hasn't agreed to the terms
    // (through SUSPENDED), and an administrator who still has to set up two-factor sign-in (SCRUM-618,
    // RequireTwoFactorForAdmins). Not the counsellor's side (ringing, accepting, inviting, reporting, flagging).
    public const URGENT_HELP = [
        'help.emergency_numbers', 'help.requests.current', 'help.requests.store', 'help.requests.show', 'help.requests.cancel',
        'help.requests.end', 'help.requests.messages', 'help.requests.messages.store', 'help.chat',
    ];

    // Open to a suspended account (and so to one that hasn't agreed to the terms).
    public const SUSPENDED = [
        // SCRUM-73: leaving a group is a withdrawal, so a suspended member can still leave. SCRUM-586: the Terms of
        // service, readable by anyone, as the privacy policy.
        'suspended.show', 'suspended.appeal', 'logout', 'privacy', 'terms', 'api.group.therapies.leave',
        // SCRUM-33 (the user's decision): getting help in a crisis outranks a suspension.
        ...self::URGENT_HELP,
        // SCRUM-32 (TT-4.3c): the persistent safety notice -- for a suspended account too.
        'safety_notice.current', 'safety_notice.dismiss',
        // SCRUM-399: removing this device from web push.
        'push.subscriptions.destroy_current',
        // SCRUM-493 (the user's decision D2): withdrawing from and deleting session recordings are withdrawals too, as
        // leaving a group is -- the suspended page lists the person's recordings with Delete. Playing stays blocked.
        'sessions.video.recording.withdraw', 'sessions.recordings.destroy',
        // SCRUM-590 (the user's decision): the help and support page and its "Contact us" form -- a suspended person can
        // ask about their suspension. The form attaches a therapy, group or session only when ResolveContactAboutAction
        // allows it, as for anyone.
        'support', 'support.messages.store',
    ];

    // Open, besides SUSPENDED, to an account that hasn't agreed to the current Terms of service (never to a suspended one).
    public const TERMS_PENDING = [
        // Agreeing, whether the page is still signed in, and the agreement page's language.
        'terms.accept.show', 'terms.accept.store', 'session.check', 'locale.update',
        // The product rule (review): someone who doesn't want to agree can take a copy of their data and close their
        // account -- each still asks for the password, with its own limit. Not the rest of the profile.
        'profile.your-data', 'profile.your-data.download', 'profile.destroy',
        // Security review M1: a counsellor on call for urgent help keeps answering after a new version -- being rung,
        // catching up, switching off, accepting, and (in the chat) reporting a prank or raising a safety concern. Not for
        // a suspended counsellor, whose account can't answer anyway (EnsureCounsellorMayTakeOnClientsAction).
        'help.requests.ringing', 'help.availability', 'help.requests.accept', 'help.requests.report',
        'help.requests.safety_flag', 'help.requests.safety_flags',
    ];

    // SCRUM-33: joining a help chat's own channel (the channel's rule still checks they're in it).
    public static function isHelpChannelAuth(Request $request): bool
    {
        return self::helpChannelRequestId($request) !== null;
    }

    // SCRUM-618: which help request's channel is being joined, or null when it isn't a help chat's channel.
    public static function helpChannelRequestId(Request $request): ?int
    {
        return self::isChannelAuth($request, '/^private-help-requests\.(\d+)\z/', $matches) ? (int) $matches[1] : null;
    }

    // Security review M1 (SCRUM-586): a counsellor's own channel, where urgent help rings them (HelpRingModal). The
    // channel's rule still checks it is theirs.
    public static function isCounsellorChannelAuth(Request $request): bool
    {
        return self::isChannelAuth($request, '/^private-counsellors\.\d+\z/');
    }

    // Security review I2 (SCRUM-618): a channel name that isn't a string (an array) is refused, never a 500.
    private static function isChannelAuth(Request $request, string $pattern, ?array &$matches = null): bool
    {
        $channel = $request->input('channel_name');

        return $request->is('broadcasting/auth') && is_string($channel) && preg_match($pattern, $channel, $matches) === 1;
    }
}
