<?php

namespace App\Actions\Therapy;

use App\Actions\Action;
use App\Models\Counsellor;
use App\Models\Therapy;
use App\Models\User;
use App\Support\PreferenceMatch;
use App\Support\PreferenceRanking;
use Illuminate\Pagination\LengthAwarePaginator;

// SCRUM-501 (TT-4.43c): the private therapies a counsellor may offer to help (Therapy::scopeOpenToOffersFor(), never
// publicForOutsider -- these never appear on Home, /public-therapies or the guest feed). Ranked in SQL by the counsellor's
// own profile (PreferenceMatch::forCounsellorProfile(): cases, and languages against the client's saved ones -- never
// religions), then the visit's seeded order (?seed=), and paged. Each row is preloaded with its cases and the viewer's
// card state (ResolveTherapyCardStateAction, which primes minor clients' guardian cover), so a page costs a fixed number
// of queries. Shown through TherapyOfferPreviewResource only.
class GetTherapiesOpenToOffersAction extends Action
{
    public const PER_PAGE = 6;

    // The one refusal for anyone who may not see the list: no counsellor profile, not verified, or suspended.
    public const NOT_AVAILABLE = 'You can see therapies open to offers while you can take on new clients.';

    public function execute(Counsellor $counsellor, User $viewer, int $seed, ?int $perPage = null): LengthAwarePaginator
    {
        $query = Therapy::query()->openToOffersFor($counsellor);
        PreferenceRanking::apply($query, PreferenceMatch::forCounsellorProfile($counsellor), $seed);

        $page = $query->paginate($perPage ?? self::PER_PAGE)->appends(['seed' => $seed]);

        PreloadTherapyListAction::new()->execute($page);
        $page->getCollection()->loadMissing('cases');
        ResolveTherapyCardStateAction::new()->execute($page, $viewer);

        return $page;
    }

    // The therapy page's preview (one therapy): whether it matches the counsellor's profile, by the same SQL rule as
    // the list -- set on the model for TherapyOfferPreviewResource.
    public function rankOne(Therapy $therapy, Counsellor $counsellor): Therapy
    {
        $match = PreferenceMatch::forCounsellorProfile($counsellor);

        if ($match->isEmpty()) {
            return $therapy;
        }

        [$score, $bindings] = PreferenceRanking::score($therapy, $therapy->getTable(), $match);
        $value = Therapy::query()->whereKey($therapy->id)->selectRaw("({$score}) as ".PreferenceRanking::COLUMN, $bindings)->value(PreferenceRanking::COLUMN);

        return $therapy->setAttribute(PreferenceRanking::COLUMN, (int) $value);
    }
}
