<?php

namespace App\Exceptions;

// SCRUM-493 (TT-3.4f): a recording can't be played by this person -- one 404 for every reason (not theirs, not
// available yet, deleted, set to be deleted, kept for a review, recording switched off), so the play and stream routes
// can't be used to learn anything about a recording or a complaint.
class SessionRecordingUnavailableException extends AppException
{
    public const MESSAGE = 'This recording is not available.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE, 404);
    }
}
