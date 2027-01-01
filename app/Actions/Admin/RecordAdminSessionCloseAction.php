<?php

namespace App\Actions\Admin;

use App\Actions\Action;
use App\Models\AdminContentAccess;
use App\Models\Session;
use App\Models\User;
use App\Support\AdminAuthority;

// SCRUM-559 (L2): an administrator closing someone else's session -- abandoning a session of a therapy or group they
// oversee (AdminAuthority::over: not one they take part in, nor their ward's) -- is recorded in the admin audit
// (admin_content_accesses, as RecordAdminContentReadAction records reads), one row per close. Before, only the session's
// updatedby said who closed it. A public therapy's session too: closing it is an action, not a read anyone may make.
// Called under the session's lock, in the same transaction as the close, so a close is never without its row.
class RecordAdminSessionCloseAction extends Action
{
    public function execute(User $admin, Session $session): void
    {
        if (! AdminAuthority::over($admin, $session)) {
            return;
        }

        AdminContentAccess::create([
            'admin_user_id' => $admin->id,
            'resource' => AdminContentAccess::SESSION_CLOSED,
            'subject_type' => $session->getMorphClass(),
            'subject_id' => $session->getKey(),
            'ip' => request()?->ip(),
            'user_agent' => ($agent = request()?->userAgent()) ? mb_substr($agent, 0, 512) : null,
        ]);
    }
}
