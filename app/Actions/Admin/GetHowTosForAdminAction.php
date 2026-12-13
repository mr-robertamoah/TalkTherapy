<?php

namespace App\Actions\Admin;

use App\Actions\Action;
use App\Exceptions\HowToException;
use App\Models\HowTo;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

// SCRUM-527: Admin > Content > How-tos -- every guided tour, newest first, 15 a page, searched by its name or the page
// it is shown on (AdminSearch's term). Administrators only (checked here too, not only by the route and controller).
class GetHowTosForAdminAction extends Action
{
    public const PER_PAGE = 15;

    public function execute(?User $viewer, ?string $search): LengthAwarePaginator
    {
        if (is_null($viewer) || $viewer->isNotAdmin()) {
            throw new HowToException('You are not authorized to manage how-tos.', 403);
        }

        return HowTo::query()
            ->with('howToSteps.stepFile')
            ->when($search, fn ($query, string $term) => $query->whereContains(['name', 'page'], $term))
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();
    }
}
