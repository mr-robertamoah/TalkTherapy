<?php

namespace App\Exceptions;

// SCRUM-491 (TT-3.4d, review): the counsellor asked to record a call that already has a recording past the asking
// stage (both agreed and it is starting, or it is running or stopping). 409 with a code, so the call panel can tell it
// from a request it may show again (an open request is simply returned).
class RecordingInProgressException extends VideoException implements HasErrorCode
{
    public const CODE = 'recording_in_progress';

    public const MESSAGE = 'This call already has a recording in progress.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE, 409);
    }

    public function errorCode(): ?string
    {
        return self::CODE;
    }
}
