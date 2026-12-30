<?php

namespace App\Actions\Admin;

use App\Actions\Action;
use App\Http\Resources\AdminGuardianshipResource;
use App\Models\Guardianship;
use App\Models\User;
use App\Support\AdminListFilters;
use App\Support\AdminSearch;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Pagination\LengthAwarePaginator;

// SCRUM-577 (SCRUM-573 M4): Admin > People > Guardianships -- every guardianship whose guardian and child both still
// have an account (closed accounts are soft-deleted), newest first, 20 a page (AdminListFilters). Searched by the
// guardian's or the child's names and username, as the other People lists search people; filtered by the day it was
// made.
class GetGuardianshipsForAdminAction extends Action
{
    public function execute(?User $viewer, AdminListFilters $list): LengthAwarePaginator
    {
        if (is_null($viewer) || $viewer->isNotAdmin()) {
            throw new AuthorizationException('You are not authorized to list guardianships.');
        }

        $query = Guardianship::query()
            ->whereHas('guardian')
            ->whereHas('ward')
            ->when($list->search, fn ($query, $term) => $query->where(fn ($query) => $query
                ->whereHas('guardian', fn ($q) => AdminSearch::person($q, $term))
                ->orWhereHas('ward', fn ($q) => AdminSearch::person($q, $term))))
            ->with(['guardian:'.AdminGuardianshipResource::PERSON_COLUMNS, 'ward:'.AdminGuardianshipResource::PERSON_COLUMNS])
            ->withExists('accountSetupEvents as linked_by_admin')
            ->orderByDesc('guardianship.created_at')
            ->orderByDesc('guardianship.id');

        $list->whereDateBetween($query, 'guardianship.created_at');

        return $list->paginate($query);
    }
}
