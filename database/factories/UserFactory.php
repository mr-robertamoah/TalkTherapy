<?php

namespace Database\Factories;

use App\Models\User;
use App\Support\TermsOfService;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'username' => fake()->unique()->userName(),
            'firstName' => fake()->name(),
            'lastName' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    // SCRUM-586: a made account has agreed to the current Terms of service, as anyone who signs up has -- otherwise every
    // request it makes would be sent to agree first (RequireTermsAcceptance). withoutAcceptedTerms() skips it (the table is
    // append-only, in the model and the database, so it is never recorded and then removed).
    private bool $acceptsTerms = true;

    public function withoutAcceptedTerms(): static
    {
        $factory = $this->newInstance();
        $factory->acceptsTerms = false;

        return $factory;
    }

    // Carries the choice into every copy a state or count makes.
    protected function newInstance(array $arguments = [])
    {
        $factory = parent::newInstance($arguments);
        $factory->acceptsTerms = $this->acceptsTerms;

        return $factory;
    }

    // Recorded before the factory's own after-creating callbacks, so they see an account that has agreed.
    protected function callAfterCreating(Collection $instances, ?Model $parent = null)
    {
        if ($this->acceptsTerms) {
            $instances->each(fn (User $user) => TermsOfService::record($user));
        }

        parent::callAfterCreating($instances, $parent);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    // TT-3.1e/SCRUM-278: dob defaults to null here, and User::isAdult() -- `$this->age &&
    // $this->age >= 18` -- returns false for a null dob (age defaults to 0), so a bare
    // User::factory()->create() is, perhaps surprisingly, a MINOR by this platform's own
    // definition. Any test creating a user who must legitimately pass an isAdult()-gated check
    // (e.g. EnsureVideoIsAvailableForSessionAction's interim minor-block) needs this explicit
    // state rather than relying on the implicit default.
    public function adult(): static
    {
        return $this->state(fn (array $attributes) => [
            'dob' => now()->subYears(30)->toDateString(),
        ]);
    }
}
