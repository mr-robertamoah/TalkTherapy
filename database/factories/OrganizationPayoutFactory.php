<?php

namespace Database\Factories;

use App\Enums\CounsellorPayoutStatusEnum;
use App\Models\Organization;
use App\Models\OrganizationPayout;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrganizationPayout>
 */
class OrganizationPayoutFactory extends Factory
{
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory()->state(['verified_at' => now(), 'is_provider' => true]),
            'initiated_by_id' => User::factory(),
            'reference' => OrganizationPayout::REFERENCE_PREFIX.$this->faker->unique()->uuid(),
            'amount' => $this->faker->numberBetween(1000, 100000),
            'currency' => 'GHS',
            'status' => CounsellorPayoutStatusEnum::pending->value,
            'payout_account_revision' => 1,
            'recipient_code' => 'RCP_'.$this->faker->bothify('????????'),
        ];
    }
}
