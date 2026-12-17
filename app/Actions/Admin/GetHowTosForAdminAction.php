<?php

namespace App\Actions\Admin;

use App\Actions\Action;
use App\Exceptions\HowToException;
use App\Models\HowTo;
use App\Models\User;
use App\Support\AdminListFilters;
use Illuminate\Pagination\LengthAwarePaginator;

// SCRUM-527: Admin > Content > How-tos -- every guided tour, newest first, 20 a page (SCRUM-555: AdminListFilters), searched by its name or the page
// it is shown on (AdminSearch's term). Administrators only (checked here too, not only by the route and controller).
class GetHowTosForAdminAction extends Action
{
    public function execute(?User $viewer, AdminListFilters $list): LengthAwarePaginator
    {
        if (is_null($viewer) || $viewer->isNotAdmin()) {
            throw new HowToException('You are not authorized to manage how-tos.', 403);
        }

        return $list->paginate(HowTo::query()
            ->with('howToSteps.stepFile')
            ->when($list->search, fn ($query, string $term) => $query->whereContains(['name', 'page'], $term))
            ->latest('id'));
    }
}
