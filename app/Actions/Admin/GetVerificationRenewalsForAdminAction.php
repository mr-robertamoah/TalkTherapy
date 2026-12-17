<?php

namespace App\Actions\Admin;

use App\Actions\Action;
use App\Enums\RequestTypeEnum;
use App\Models\Counsellor;
use App\Models\User;
use App\Support\AdminListFilters;
use App\Support\AdminSearch;
use App\Support\CounsellorVerification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Pagination\LengthAwarePaginator;

// SCRUM-31: who is due, ended or revoked. SCRUM-555: paged on the page itself (renewals_page, 20 a page; was "get more"
// over the admin.counsellors.verification.renewals JSON). `state` due (the default): ending within the renewal window,
// soonest first -- asked to re-verify or not (the overview's count is the ones not asked yet). `state` ended: ended or
// revoked, most recent first. Searched by the counsellor's name or their account's names and username (SCRUM-390).
class GetVerificationRenewalsForAdminAction extends Action
{
    public const DUE = 'due';

    public const ENDED = 'ended';

    public const STATES = [self::DUE => 'ending soon', self::ENDED => 'ended or revoked'];

    public function execute(?User $viewer, AdminListFilters $list, ?string $search): LengthAwarePaginator
    {
        if (is_null($viewer) || $viewer->isNotAdmin()) {
            throw new AuthorizationException('You are not authorized to list verification renewals.');
        }

        $query = Counsellor::query()
            ->when(
                $list->option('state') === self::ENDED,
                fn ($query) => $query->whereVerificationNotCurrent()->orderByDesc('verification_revoked_at')->orderByDesc('verification_expires_at'),
                fn ($query) => $query->whereVerificationEndingWithin(CounsellorVerification::renewalWindowDays())->orderBy('verification_expires_at'),
            )
            ->when($search, fn ($query, $term) => $query->where(fn ($query) => $query
                ->whereContains('counsellors.name', $term)
                ->orWhereHas('user', fn ($query) => AdminSearch::person($query, $term))))
            ->withExists(['sentRequests as pending_verification_request_exists' => fn ($query) => $query
                ->where('type', RequestTypeEnum::counsellor->value)->wherePending()])
            ->with(['user', 'avatarFile'])
            ->orderBy('id');

        return $list->paginate($query);
    }
}
