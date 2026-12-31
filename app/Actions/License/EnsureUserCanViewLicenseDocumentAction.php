<?php

namespace App\Actions\License;

use App\Actions\Action;
use App\Exceptions\LicenseDocumentAccessDeniedException;
use App\Models\Counsellor;
use App\Models\File;
use App\Models\License;
use App\Models\User;
use App\Support\AdminAuthority;

// SCRUM-300: gates the only retrieval path for a counsellor-verification document (national ID
// scan, professional license) -- an admin (any reviewer), or the counsellor the license belongs
// to, viewing their own upload. Mirrors EnsureUserCanViewIdentityDocumentAction, including its
// security-review rule: every refusal is the SAME 404, so a caller can't tell "this license/file
// pair doesn't exist" from "it does, but you can't see it" -- which would itself confirm that a
// given counsellor submitted identity documents.
class EnsureUserCanViewLicenseDocumentAction extends Action
{
    // SCRUM-341: only the private disk -- see EnsureUserCanViewMessageAttachmentAction for why the
    // transitional 'public' allowance could go. A file on any other disk is never streamed here.
    private const LICENSE_DISKS = ['license_documents'];

    public function execute(User $user, License $license, File $file): void
    {
        $isOwner = $user->counsellor && $license->for()->is($user->counsellor);
        // SCRUM-587 (M3 review): an administrator only for a counsellor not caring for them or a ward (the same 404).
        $licensee = $license->for_type === Counsellor::class ? Counsellor::withTrashed()->find($license->for_id) : null;
        $isAuthorized = $isOwner || ($user->isAdmin() && ! ($licensee && AdminAuthority::involvedWithCounsellor($user, $licensee)));
        $isAttachedToLicense = $license->files()->where('files.id', $file->id)->exists();

        if ($isAuthorized && $isAttachedToLicense && in_array($file->storage, self::LICENSE_DISKS, true)) {
            return;
        }

        throw new LicenseDocumentAccessDeniedException('Document not found.', 404);
    }
}
