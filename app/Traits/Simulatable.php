<?php

namespace App\Traits;

use Illuminate\Database\Eloquent\Builder;

// SCRUM-561 (TT-7.12): a money record made while payments were simulated (is_simulated, set once when it is made --
// copied from its parent where it has one -- and never changed). Local scopes only, never a global scope: access checks
// (a simulated payment still unlocks a therapy) and state machines (a job finding its own simulated payout) must keep
// seeing these rows. Real totals, payouts, settlements and sweeps ask for whereReal() explicitly; a poison-row test
// (tests/Feature/SimulatedPayments/RealAggregatesIgnoreSimulatedRowsTest.php) catches one that forgets.
trait Simulatable
{
    public function initializeSimulatable(): void
    {
        $this->mergeCasts(['is_simulated' => 'boolean']);

        // The column's own default, so a record just made reads false rather than null before it is refreshed. A row
        // read from the database replaces it with its own value.
        if (! array_key_exists('is_simulated', $this->attributes)) {
            $this->attributes['is_simulated'] = false;
        }

        // Set by the code that makes the record, from the switch or its parent -- NEVER from request data: no validated
        // input, DTO built from a request, or $request->all() may carry is_simulated into create()/fill()/update(). A
        // client able to set it could mark a real payment simulated (kept out of payouts) or the reverse. It is fillable
        // only so the creation sites can pass it explicitly. Only models with a fillable list get it added: on a guarded-only model (OrganizationPayoutAccount) a non-empty fillable list would lock everything else.
        if ($this->getFillable() !== []) {
            $this->mergeFillable(['is_simulated']);
        }
    }

    public function scopeWhereReal(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('is_simulated'), false);
    }

    public function scopeWhereSimulated(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('is_simulated'), true);
    }

    public function scopeWhereSimulation(Builder $query, bool $simulated): Builder
    {
        return $query->where($this->qualifyColumn('is_simulated'), $simulated);
    }
}
