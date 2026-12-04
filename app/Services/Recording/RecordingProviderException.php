<?php

namespace App\Services\Recording;

use RuntimeException;

// SCRUM-490 (TT-3.4c): a recording provider couldn't do what was asked (unsupported provider, nothing to act on yet).
// Server-side only (jobs and the scheduler), never shown to a participant -- so deliberately not an AppException, whose
// messages are written for people.
class RecordingProviderException extends RuntimeException
{
    //
}
