<?php

namespace Database\Factories;

use App\Enums\OrganizationEarningStatusEnum;
use App\Enums\OrganizationEarningStatusSourceEnum;
use App\Models\OrganizationEarning;
use App\Models\OrganizationEarningStatusHistory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrganizationEarningStatusHistory>
 */
class OrganizationEarningStatusHistoryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'organization_earning_id' => OrganizationEarning::factory(),
            'status' => OrganizationEarningStatusEnum::pending->value,
            'source' => OrganizationEarningStatusSourceEnum::generation->value,
        ];
    }
}
