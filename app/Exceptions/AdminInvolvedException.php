<?php

namespace App\Exceptions;

// SCRUM-587: an administrator asked to use an admin power over their own care -- a counsellor caring for them or a ward,
// someone in their care, a request or support message about them. Another administrator has to handle it; the message
// says so (lang/en/admin.php), and never more than that.
class AdminInvolvedException extends AppException
{
    public static function counsellor(): self
    {
        return new self(__('admin.involvement.counsellor'), 403);
    }

    public static function person(): self
    {
        return new self(__('admin.involvement.person'), 403);
    }

    public static function request(): self
    {
        return new self(__('admin.involvement.request'), 403);
    }

    public static function organisation(): self
    {
        return new self(__('admin.involvement.organisation'), 403);
    }

    public static function supportMessage(): self
    {
        return new self(__('admin.involvement.support_message'), 403);
    }
}
