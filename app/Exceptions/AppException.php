<?php

namespace App\Exceptions;

use Exception;

// SCRUM-95: the app's own refusals. ResolvesExceptionResponse shows an exception's code and message
// to the user only when it extends this class, because these messages are written for people.
// Anything else (an HTTP client error, a driver error) is shown as a generic 500, whatever its code,
// since its message can carry an upstream response body or internals.
abstract class AppException extends Exception
{
    // SCRUM-583 (SCRUM-560 M5): a refusal whose message asks the person to contact support. FailureResponse::code() gives
    // it the code below (unless the exception has its own -- HasErrorCode), and the frontend shows a "Contact support"
    // link to /support#contact beside the message (useContactSupport). The page adds what it is about, never the error.
    public const CONTACT_SUPPORT_CODE = 'contact_support';

    private bool $contactSupport = false;

    public function withContactSupport(): static
    {
        $this->contactSupport = true;

        return $this;
    }

    public function asksToContactSupport(): bool
    {
        return $this->contactSupport;
    }
}
