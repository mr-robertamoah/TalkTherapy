<?php

namespace App\Http\Resources;

use App\Support\PreferenceRanking;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// SCRUM-501 (TT-4.43c): what a counsellor sees of a private therapy open to offers -- on their list
// (GetTherapiesOpenToOffersAction) and on its page (EnsureUserHasAccessToTherapyAction::PREVIEW_OFFER). An explicit
// allow-list: what the therapy asks for, never who asks. The background story only when the client chose to show it
// (offers_show_story). Never the client (name, id, age, minor status), an organisation, sessions, topics, recordings,
// the counsellor field, or the client's own payment settings (the strict payment gate). Rows need their cases loaded
// and viewerCard set (ResolveTherapyCardStateAction).
class TherapyOfferPreviewResource extends JsonResource
{
    // The payment terms a counsellor would be agreeing to -- not the client's own settings.
    private const PAYMENT_TERMS = ['per', 'amount', 'currency', 'inPersonAmount'];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $paymentData = is_array($this->payment_data) ? $this->payment_data : [];

        return [
            'id' => $this->id,
            'name' => $this->name,
            'cases' => TherapyCaseResource::collection($this->cases),
            'paymentType' => $this->payment_type,
            'paymentTerms' => array_intersect_key($paymentData, array_flip(
                $this->allow_in_person ? self::PAYMENT_TERMS : array_diff(self::PAYMENT_TERMS, ['inPersonAmount'])
            )),
            'sessionType' => $this->session_type,
            'allowInPerson' => (bool) $this->allow_in_person,
            'createdAt' => $this->created_at,
            'backgroundStory' => $this->when((bool) $this->offers_show_story, fn () => $this->background_story),
            'storyShown' => (bool) $this->offers_show_story,
            'viewer' => [
                ...($this->resource->viewerCard ?? ['action' => 'view', 'reason' => null]),
                'matchesPreferences' => (int) $this->resource->getAttribute(PreferenceRanking::COLUMN) > 0,
            ],
            'isPreview' => true,
        ];
    }
}
