<?php

namespace App\Actions\Admin;

use App\Actions\Action;
use App\Enums\RequestTypeEnum;
use App\Models\Counsellor;
use App\Models\License;
use App\Models\Request;
use App\Models\User;
use App\Support\AdminListFilters;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Pagination\LengthAwarePaginator;

// SCRUM-555: Admin > People > Counsellor verification -- counsellors' verification requests, newest first, 20 a page
// (AdminListFilters; was "get more" over the admin.verification.requests JSON). One status at a time, the pending ones
// unless another (or "all") is asked for, the day it was sent, and the page's search: the counsellor asking -- their
// name, or their account's names and username (SCRUM-390).
class GetVerificationRequestsForAdminAction extends Action
{
    public function execute(?User $viewer, AdminListFilters $list, ?string $search): LengthAwarePaginator
    {
        if (is_null($viewer) || $viewer->isNotAdmin()) {
            throw new AuthorizationException('You are not authorized to list verification requests.');
        }

        $query = Request::query()
            ->where('type', RequestTypeEnum::counsellor->value)
            ->when($list->narrows('status'), fn ($query) => $query->where('status', $list->status))
            ->when($search, fn ($query, $term) => $query->whereHasMorph('from', [Counsellor::class], fn ($query) => $query->whereName($term)))
            // What each row shows (AdminCounsellorVerificationRequestResource), loaded with the page, not per row
            // (review): the counsellor -- deleted ones too -- with their account, profession and avatar.
            ->with(['from' => fn (MorphTo $morph) => $morph->withTrashed()->morphWith([Counsellor::class => ['user', 'profession', 'avatarFile']])])
            ->latest('id');

        $page = $list->paginate($list->whereDateBetween($query, 'created_at'));
        $this->loadLicences($page->getCollection());

        return $page;
    }

    // The two licences each request names (data.nationalIdLicense, data.otherLicense), read for the whole page at once
    // with what LicenseResource shows, and set on each request as `nationalIdLicense` / `otherLicense`.
    private function loadLicences(Collection $requests): void
    {
        $keys = ['nationalIdLicense', 'otherLicense'];
        $ids = $requests->flatMap(fn (Request $request) => array_map(fn ($key) => $request->data[$key] ?? null, $keys))
            ->filter(fn ($id) => is_scalar($id) && $id !== '')->unique()->values();
        $licences = $ids->isEmpty() ? collect() : License::query()->with(['licensingAuthority', 'files'])->whereIn('id', $ids)->get()->keyBy('id');

        foreach ($requests as $request) {
            foreach ($keys as $key) {
                $id = $request->data[$key] ?? null;
                $request->setRelation($key, is_scalar($id) ? $licences->get($id) : null);
            }
        }
    }
}
