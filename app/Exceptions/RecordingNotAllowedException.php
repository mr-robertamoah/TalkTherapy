<?php

namespace App\Exceptions;

// SCRUM-489 (TT-3.4b): a session can't be recorded (EnsureRecordingIsAllowedForSessionAction). Only ever thrown to a
// participant of the session -- anyone else gets the video gate's generic denial first -- so the reasons may differ.
class RecordingNotAllowedException extends VideoException
{
    public const UNAVAILABLE = 'Recording is not available.';

    public const NOT_FOR_THIS_SESSION = 'This session can\'t be recorded.';

    // SCRUM-491 (TT-3.4d): someone withdrew -- recording is over for the rest of the session (the SCRUM-489 rule).
    public const WITHDRAWN = 'Recording has been turned off for the rest of this session.';

    // SCRUM-491: a request to record needs the video call to be on.
    public const NO_CALL = 'Recording can only be asked for during the video call.';

    public function __construct(string $message = self::NOT_FOR_THIS_SESSION)
    {
        parent::__construct($message, 422);
    }
}
