<?php

namespace App\Http\Requests\Concerns;

// SCRUM-577, moved out of AdminCreateUserRequest in SCRUM-578: a new person's validated values (the fields of
// App\Support\NewPersonRules), under $prefix; without $adult, no dob or country. For a FormRequest.
trait TakesNewPerson
{
    /** @return array{firstName: string, lastName: string, email: string, username: ?string, dob?: string, country?: ?string} */
    protected function personValues(string $prefix = '', bool $adult = true): array
    {
        return [
            'firstName' => trim((string) $this->validated("{$prefix}firstName")),
            'lastName' => trim((string) $this->validated("{$prefix}lastName")),
            'email' => (string) $this->validated("{$prefix}email"),
            'username' => $this->validated("{$prefix}username") ?: null,
            ...($adult ? [
                'dob' => (string) $this->date("{$prefix}dob")?->toDateString(),
                'country' => $this->validated("{$prefix}country") ?: null,
            ] : []),
        ];
    }
}
