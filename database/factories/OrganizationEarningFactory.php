<?php

namespace Database\Factories;

use App\Enums\OrganizationCounsellorCompensationTypeEnum;
use App\Enums\OrganizationCounsellorStatusEnum;
use App\Enums\OrganizationEarningStatusEnum;
use App\Models\CounsellorEarning;
use App\Models\Organization;
use App\Models\OrganizationCounsellor;
use App\Models\OrganizationEarning;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * SCRUM-542 (P8-2): a 20% share of a counsellor earning. The transaction and counsellor follow the earning; by default
 * a verified provider organisation and an ACTIVE affiliation with 20% terms are made for it.
 *
 * @extends Factory<OrganizationEarning>
 */
class OrganizationEarningFactory extends Factory
{
    public function definition(): array
    {
        $earning = fn (array $attributes) => CounsellorEarning::query()->findOrFail($attributes['counsellor_earning_id']);

        return [
            'organization_id' => Organization::factory()->state(['verified_at' => now(), 'is_provider' => true]),
            'counsellor_earning_id' => CounsellorEarning::factory(),
            'transaction_id' => fn (array $attributes) => $earning($attributes)->transaction_id,
            'counsellor_id' => fn (array $attributes) => $earning($attributes)->counsellor_id,
            'organization_counsellor_compensation_id' => fn (array $attributes) => OrganizationCounsellor::query()->firstOrCreate(
                ['organization_id' => $attributes['organization_id'], 'counsellor_id' => $attributes['counsellor_id']],
                ['status' => OrganizationCounsellorStatusEnum::active->value, 'source' => 'INVITED'],
            )->compensations()->create([
                'type' => OrganizationCounsellorCompensationTypeEnum::free->value,
                'revenue_share_bps' => 2000,
                'effective_from' => now()->subMonth(),
            ])->id,
            'base_amount' => 9000,
            'share_bps' => 2000,
            'amount' => 1800,
            'currency' => 'GHS',
            'status' => OrganizationEarningStatusEnum::pending->value,
        ];
    }
}
