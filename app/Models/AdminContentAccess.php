<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Model;

// SCRUM-360: see the admin_content_accesses migration. Written only by RecordAdminContentReadAction.
class AdminContentAccess extends Model
{
    use AppendOnly;

    public const UPDATED_AT = null;

    // A private therapy's or group's page: its background story, members and sessions.
    public const THERAPY = 'therapy';

    // SCRUM-367: a session's details (name, about, topics), fetched after a live update.
    public const SESSION = 'session';

    public const SESSION_MESSAGES = 'session_messages';

    // SCRUM-615: a private therapy's or group's list of sessions (names, about, topics, whether each has messages) --
    // about the therapy or group, one row per page fetched.
    public const SESSION_LIST = 'session_list';

    // SCRUM-445: an in-person session's attendance register.
    public const SESSION_ATTENDANCE = 'session_attendance';

    public const TOPIC_MESSAGES = 'topic_messages';

    // SCRUM-615 (security review): a private therapy's list of topics (their names) -- about the therapy, one row per
    // page fetched.
    public const TOPIC_LIST = 'topic_list';

    public const MESSAGE = 'message';

    public const MESSAGE_REPLIES = 'message_replies';

    public const MESSAGE_ATTACHMENT = 'message_attachment';

    public const DISCUSSION_MESSAGES = 'discussion_messages';

    public const LICENSE_DOCUMENT = 'license_document';

    public const IDENTITY_DOCUMENT = 'identity_document';

    // SCRUM-33 (TT-4.4b): who asked for urgent help, revealed to an administrator handling it.
    public const HELP_REQUEST_IDENTITY = 'help_request_identity';

    // SCRUM-32: who a safety flag is about, and the counsellor's reason -- to the administrator handling it.
    public const SAFETY_FLAG_IDENTITY = 'safety_flag_identity';

    public const SAFETY_FLAG_REASON = 'safety_flag_reason';

    // SCRUM-493 (TT-3.4f): a session recording played through a complaint review -- one row per play link, about the
    // session.
    public const SESSION_RECORDING = 'session_recording';

    // SCRUM-580 (SCRUM-560 M2): a "Contact us" message opened in the support inbox -- about the message, owned by its
    // sender (none for a guest).
    public const CONTACT_MESSAGE = 'contact_message';

    // SCRUM-558 (M5): a session end review opened in the admin queue when it carries a participant's words (a concern they
    // raised) -- about the review, owned by whoever raised it.
    public const SESSION_END_REVIEW = 'session_end_review';

    // SCRUM-559 (L2): not a read -- an administrator closing (abandoning) a session of a therapy or group they oversee
    // (SessionService::abandonSession, AdminAuthority::over): about the session, one row per close. Kept here so the
    // people in it see it among what administrators did with their sessions (YourDataScope), as the reads are.
    public const SESSION_CLOSED = 'session_closed';

    // SCRUM-595 (decision D): not a read -- an administrator making a group's one-off "accepts organisation-sponsored
    // members" choice because its creator's account is gone (DecideGroupSponsoredMembersAction). About the group.
    public const SPONSORED_MEMBERS_DECIDED = 'sponsored_members_decided';

    public const RESOURCES = [
        self::THERAPY,
        self::SESSION,
        self::SESSION_MESSAGES,
        self::SESSION_LIST,
        self::SESSION_ATTENDANCE,
        self::TOPIC_MESSAGES,
        self::TOPIC_LIST,
        self::MESSAGE,
        self::MESSAGE_REPLIES,
        self::MESSAGE_ATTACHMENT,
        self::DISCUSSION_MESSAGES,
        self::LICENSE_DOCUMENT,
        self::IDENTITY_DOCUMENT,
        self::HELP_REQUEST_IDENTITY,
        self::SAFETY_FLAG_IDENTITY,
        self::SAFETY_FLAG_REASON,
        self::SESSION_RECORDING,
        self::CONTACT_MESSAGE,
        self::SESSION_END_REVIEW,
        self::SESSION_CLOSED,
        self::SPONSORED_MEMBERS_DECIDED,
    ];

    protected $guarded = ['id'];

    protected $casts = ['created_at' => 'datetime'];

    public function admin()
    {
        return $this->belongsTo(User::class, 'admin_user_id')->withTrashed();
    }

    public function subject()
    {
        return $this->morphTo();
    }

    public function file()
    {
        return $this->belongsTo(File::class);
    }
}
