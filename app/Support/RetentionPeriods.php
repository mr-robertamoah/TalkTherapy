<?php

namespace App\Support;

use App\Actions\Contact\PruneContactMessagesAction;
use App\Actions\Notification\PruneNotificationsAction;
use App\Actions\Session\ClearOldSessionPinsAction;
use App\Actions\SessionEnd\PruneSessionEndReviewNotesAction;

// SCRUM-368: how long things are kept, in days, read from config on each call -- never copies that could drift from
// what the scheduled jobs actually do. SCRUM-50: shared by the privacy policy and "What we hold about you".
class RetentionPeriods
{
    public static function days(): array
    {
        return [
            'closedAccount' => config('user.closed_account_retention_days'),
            'counsellorProfile' => config('counsellor.deletion_grace_period_days'),
            'identityDocument' => config('identity_verification.document_retention_days'),
            'licenseRejected' => config('counsellor.license_rejected_retention_days'),
            'nationalId' => config('counsellor.national_id_retention_days'),
            'licenseAbandoned' => config('counsellor.license_abandoned_retention_days'),
            // SCRUM-33 (TT-4.4c): urgent help chats.
            'helpChat' => config('help.transcript_retention_days'),
            // SCRUM-39 (TT-5.4d): notifications (each person can change theirs).
            'notifications' => PruneNotificationsAction::defaultDays(),
            // SCRUM-447 (TT-2.9f): an in-person session's exact map pin.
            'sessionPin' => ClearOldSessionPinsAction::days(),
            // SCRUM-489 (TT-3.4b): a session recording, once available.
            'sessionRecording' => config('video.recording.retention_days'),
            // SCRUM-494 (TT-3.4g): the longest a complaint may keep a recording past its due date (the privacy policy).
            'sessionRecordingHoldMax' => config('video.recording.complaint_hold_max_days'),
            // SCRUM-584 (SCRUM-560 M6): a support message, after it was handled (null when the setting isn't usable -- the
            // daily job then deletes nothing).
            'contactMessage' => PruneContactMessagesAction::days(),
            // SCRUM-558 (M5): a concern raised about a session's end -- its words and who raised it, after it was decided.
            'sessionEndConcern' => PruneSessionEndReviewNotesAction::days(),
        ];
    }
}
