<?php

namespace App\Exceptions;

// SCRUM-492 (TT-3.4e, security review M2): an agreement names the consent wording version the person was shown, and
// it isn't the current one (config video.recording.consent_wording_version) -- a page loaded before new wording was
// deployed. 409 with a code, so the call panel refreshes its state; nothing is recorded.
class RecordingWordingChangedException extends VideoException implements HasErrorCode
{
    public const CODE = 'wording_changed';

    public const MESSAGE = 'The recording wording has changed. Reload the page to read it.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE, 409);
    }

    public function errorCode(): ?string
    {
        return self::CODE;
    }
}
