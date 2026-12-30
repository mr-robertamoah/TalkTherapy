<?php

namespace App\Http\Resources;

use App\Models\Guardianship;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// SCRUM-577 (SCRUM-573 M4): one row of Admin > People > Guardianships -- who, for whom, since when and how it was made.
// The child shows an age band (under 18, adult, no date of birth), never their date of birth.
class AdminGuardianshipResource extends JsonResource
{
    public const ADMINISTRATION = 'administration';

    public const REQUEST_OR_LINK = 'request_or_link';

    // The columns the row reads of each person (dob only for the age band; anonymised_at because the name reads it).
    public const PERSON_COLUMNS = 'id,firstName,lastName,otherNames,username,dob,anonymised_at';

    // A guardianship as the list loads it (one just made, for the link's answer).
    public static function load(Guardianship $guardianship): Guardianship
    {
        return $guardianship->load(['guardian:'.self::PERSON_COLUMNS, 'ward:'.self::PERSON_COLUMNS])
            ->loadExists('accountSetupEvents as linked_by_admin');
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'guardian' => $this->person($this->guardian),
            'ward' => [...$this->person($this->ward), 'age_band' => $this->ward?->ageBand() ?? 'no_dob'],
            'created_at' => $this->created_at?->toIso8601String(),
            'source' => $this->linked_by_admin ? self::ADMINISTRATION : self::REQUEST_OR_LINK,
        ];
    }

    private function person(?User $user): array
    {
        return ['id' => $user?->id, 'name' => $user?->name, 'username' => $user?->username];
    }
}
