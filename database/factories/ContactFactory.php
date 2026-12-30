<?php

namespace Database\Factories;

use App\Enums\ContactTypeEnum;
use App\Models\Contact;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Contact>
 */
class ContactFactory extends Factory
{
    // A guest's message; ->for($user, 'addedby') (with name/email null) for a signed-in sender's.
    public function definition(): array
    {
        return [
            'type' => ContactTypeEnum::general->value,
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'organisation' => null,
            'content' => 'A question about how sessions work, please.',
        ];
    }
}
