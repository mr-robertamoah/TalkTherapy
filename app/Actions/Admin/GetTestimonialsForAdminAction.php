<?php

namespace App\Actions\Admin;

use App\Actions\Action;
use App\Models\Counsellor;
use App\Models\Testimonial;
use App\Models\User;
use App\Support\AdminListFilters;
use App\Support\AdminSearch;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Pagination\LengthAwarePaginator;

// SCRUM-555: Admin > Content > Testimonials -- every testimonial, newest first, 20 a page (AdminListFilters; was "get
// more" over the public api.testimonials list, which is unchanged). Searched by what it says or who wrote it (a
// person's names and username, a counsellor's name -- what the row shows), filtered by whether it is shown on the site
// and the day it was written.
class GetTestimonialsForAdminAction extends Action
{
    public const STATUSES = ['shown' => 'shown on the site', 'hidden' => 'not shown'];

    public function execute(?User $viewer, AdminListFilters $list): LengthAwarePaginator
    {
        if (is_null($viewer) || $viewer->isNotAdmin()) {
            throw new AuthorizationException('You are not authorized to list testimonials.');
        }

        $query = Testimonial::query()
            ->when($list->status, fn ($query, $status) => $query->where('use', $status === 'shown'))
            ->when($list->search, fn ($query, $term) => $query->where(fn ($query) => $query
                ->whereContains('content', $term)
                ->orWhereHasMorph('addedby', [User::class], fn ($query) => AdminSearch::person($query, $term))
                ->orWhereHasMorph('addedby', [Counsellor::class], fn ($query) => $query->whereName($term))))
            // What the row shows of who wrote it (TestimonialResource), loaded with the page.
            ->with(['addedby' => fn (MorphTo $morph) => $morph->morphWith([Counsellor::class => ['user', 'avatarFile']])])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        return $list->paginate($list->whereDateBetween($query, 'created_at'));
    }
}
