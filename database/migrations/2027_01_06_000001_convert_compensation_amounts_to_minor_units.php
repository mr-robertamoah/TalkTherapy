<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// SCRUM-607: an organisation's fixed compensation amount and a negotiated rate were saved as typed, in major units
// (500 = GHS 500), while every sum that uses them (ComputeCounsellorCompensationShareAction, the charge breakdown,
// counsellor earnings) reads minor units -- so a counsellor was paid a hundredth of the agreed amount. From now on they
// are saved in minor units like every other money column; this converts what is already saved:
// - organization_counsellor_compensations.amount on FIXED terms, and .negotiated_rate_amount on PERCENTAGE terms of a
//   NEGOTIATED_RATE basis (the only rows either is ever set on -- EnsureOrganizationCounsellorCompensationDataIsValidAction);
// - the same two values in the terms of every compensation negotiation request (requests.data `amount` on FIXED terms,
//   `negotiatedRateAmount` on PERCENTAGE terms of a NEGOTIATED_RATE basis), whatever its status -- a pending one becomes the agreed terms
//   when accepted, and past ones are shown in its history.
// down() divides by 100 again (rounded: an amount typed with pesewas after this ran has no whole-cedi equivalent).
// up() refuses, naming the rows, before changing anything if a value is too large to multiply by 100 as an integer (a
// column would overflow and a JSON value would silently turn into a float).
return new class extends Migration
{
    private const REQUEST_TYPE = 'ORGANIZATION_COUNSELLOR_COMPENSATION_CHANGE_REQUEST';

    // The largest value that can still be multiplied by 100 as a PHP integer (well inside an unsigned bigint).
    private const LARGEST_CONVERTIBLE = 92233720368547758; // intdiv(PHP_INT_MAX, 100)

    public function up(): void
    {
        $this->ensureNothingOverflows();

        $this->convert(fn (int|float $value) => (int) round($value * 100), '* 100');
    }

    public function down(): void
    {
        $this->convert(fn (int|float $value) => (int) round($value / 100), '/ 100');
    }

    private function ensureNothingOverflows(): void
    {
        $limit = self::LARGEST_CONVERTIBLE;

        $rows = DB::table('organization_counsellor_compensations')
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('type', 'FIXED')->where('amount', '>', $limit))
                ->orWhere(fn ($query) => $query->where('type', 'PERCENTAGE')->where('basis', 'NEGOTIATED_RATE')->where('negotiated_rate_amount', '>', $limit)))
            ->pluck('id')
            ->all();

        $requests = [];
        DB::table('requests')
            ->where('type', self::REQUEST_TYPE)
            ->whereNotNull('data')
            ->orderBy('id')
            ->chunkById(500, function ($chunk) use (&$requests) {
                foreach ($chunk as $row) {
                    $data = json_decode($row->data, true);

                    if (is_array($data) && ($this->fixedAmountIn($data) > self::LARGEST_CONVERTIBLE || $this->negotiatedRateIn($data) > self::LARGEST_CONVERTIBLE)) {
                        $requests[] = $row->id;
                    }
                }
            });

        if ($rows || $requests) {
            throw new RuntimeException(sprintf(
                'SCRUM-607: these compensation amounts are too large to convert to minor units -- organization_counsellor_compensations ids [%s], requests ids [%s]. Correct them, then run the migration again.',
                implode(', ', $rows),
                implode(', ', $requests),
            ));
        }
    }

    // The value converted in a negotiation's terms, or null: `amount` on FIXED terms, `negotiatedRateAmount` on
    // PERCENTAGE terms of a NEGOTIATED_RATE basis (the same rows as the table's).
    private function fixedAmountIn(array $data): int|float|null
    {
        return ($data['type'] ?? null) === 'FIXED' && is_numeric($data['amount'] ?? null) ? $data['amount'] + 0 : null;
    }

    private function negotiatedRateIn(array $data): int|float|null
    {
        return ($data['type'] ?? null) === 'PERCENTAGE' && ($data['basis'] ?? null) === 'NEGOTIATED_RATE' && is_numeric($data['negotiatedRateAmount'] ?? null)
            ? $data['negotiatedRateAmount'] + 0
            : null;
    }

    private function convert(Closure $scale, string $sql): void
    {
        DB::transaction(function () use ($scale, $sql) {
            DB::table('organization_counsellor_compensations')
                ->where('type', 'FIXED')
                ->whereNotNull('amount')
                ->update(['amount' => DB::raw("ROUND(amount {$sql})")]);

            DB::table('organization_counsellor_compensations')
                ->where('type', 'PERCENTAGE')
                ->where('basis', 'NEGOTIATED_RATE')
                ->whereNotNull('negotiated_rate_amount')
                ->update(['negotiated_rate_amount' => DB::raw("ROUND(negotiated_rate_amount {$sql})")]);

            DB::table('requests')
                ->where('type', self::REQUEST_TYPE)
                ->whereNotNull('data')
                ->orderBy('id')
                ->chunkById(500, function ($rows) use ($scale) {
                    foreach ($rows as $row) {
                        $data = json_decode($row->data, true);

                        if (! is_array($data)) {
                            continue;
                        }

                        $changed = false;

                        if (! is_null($amount = $this->fixedAmountIn($data))) {
                            $data['amount'] = $scale($amount);
                            $changed = true;
                        }

                        if (! is_null($rate = $this->negotiatedRateIn($data))) {
                            $data['negotiatedRateAmount'] = $scale($rate);
                            $changed = true;
                        }

                        if ($changed) {
                            DB::table('requests')->where('id', $row->id)->update(['data' => json_encode($data)]);
                        }
                    }
                });
        });
    }
};
