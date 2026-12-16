<?php

namespace Database\Factories;

use App\Enums\OrganizationPayoutAccountStatusEnum;
use App\Enums\PayoutDestinationTypeEnum;
use App\Models\Organization;
use App\Models\OrganizationPayoutAccount;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<OrganizationPayoutAccount>
 */
class OrganizationPayoutAccountFactory extends Factory
{
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'type' => PayoutDestinationTypeEnum::nuban->value,
            'bank_code' => '057',
            'bank_name' => 'Test Bank',
            'account_name' => $this->faker->company.' Ltd',
            'masked_account_number' => '**** '.$this->faker->numerify('####'),
            'recipient_code' => 'RCP_'.Str::lower(Str::random(12)),
            'currency' => 'GHS',
            'status' => OrganizationPayoutAccountStatusEnum::pendingReview->value,
            'revision' => 1,
        ];
    }

    public function approved(?DateTimeInterface $at = null): static
    {
        return $this->state(fn () => [
            'status' => OrganizationPayoutAccountStatusEnum::approved->value,
            'reviewed_at' => $at ?? now(),
            'usable_from' => OrganizationPayoutAccount::usableFromIfApprovedAt($at ?? now()),
        ]);
    }
}
