<?php

namespace App\Console\Commands;

use App\Models\CounsellorPayoutAccount;
use App\Models\OrganizationPayoutAccount;
use App\Services\Paystack\PaystackClient;
use App\Support\PayoutRecipientFingerprint;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\RequestException;
use Throwable;

// SCRUM-553: fills recipient_fingerprint on payout destinations made before it existed (organisation payout accounts
// and counsellor payout accounts). The full account number was never stored, so it asks Paystack for each recipient's
// details (GET /transferrecipient/{code}) and hashes them at once (PayoutRecipientFingerprint::fromPaystackDetails, the
// same canonical values registration hashes) -- nothing from Paystack is stored or logged.
// Safe to stop and re-run: it only touches rows still without a fingerprint, in chunks by id, writing each row with a
// guarded update (still null, same recipient code) that never changes updated_at. --refresh recomputes every row
// (after APP_KEY is rotated). On a 429 it waits (exponential, capped) and retries the row; after several rows in a row
// that stay throttled it stops. It exits non-zero when anything was skipped (devops review D1) -- run it again later.
// Run on the production host, with the production APP_KEY and the live Paystack key that created the recipients.
class BackfillPayoutRecipientFingerprints extends Command
{
    protected $signature = 'payouts:backfill-recipient-fingerprints
                            {--chunk=100 : Rows read per batch}
                            {--sleep=200 : Milliseconds to wait between Paystack calls}
                            {--backoff=2000 : Milliseconds to wait after the first 429, doubling each retry (capped at 30s)}
                            {--retries=4 : Retries of one row after a 429}
                            {--refresh : Recompute every row, not only those without a fingerprint}
                            {--dry-run : Count the rows that would be filled; call nobody, write nothing}';

    protected $description = 'Fill the keyed recipient fingerprint on payout destinations made before SCRUM-553 (asks Paystack for each recipient).';

    // Rows in a row that stayed throttled after every retry before the run stops.
    private const THROTTLED_ROWS_BEFORE_STOPPING = 3;

    private const BACKOFF_CAP_MS = 30000;

    private const FILLED = 'filled';

    private const SKIPPED = 'skipped';

    private const NO_RECIPIENT = 'no_recipient';

    private const THROTTLED = 'throttled';

    private int $throttledInARow = 0;

    public function handle(): int
    {
        $totals = [self::FILLED => 0, self::SKIPPED => 0, self::NO_RECIPIENT => 0, self::THROTTLED => 0];
        $stopped = false;

        foreach ([OrganizationPayoutAccount::class, CounsellorPayoutAccount::class] as $model) {
            // SCRUM-565: never a simulated account -- its recipient was never registered with Paystack (its fingerprint
            // is made from the typed details when it is saved).
            $query = $model::query()->whereReal()->when(! $this->option('refresh'), fn ($query) => $query->whereNull('recipient_fingerprint'));

            if ($this->option('dry-run')) {
                $this->line(class_basename($model).': '.$query->count().' to fill.');

                continue;
            }

            if ($stopped) {
                break;
            }

            $query->select(['id', 'recipient_code'])->chunkById(max(1, (int) $this->option('chunk')), function ($rows) use ($model, &$totals, &$stopped) {
                foreach ($rows as $row) {
                    $totals[$this->fill($model, $row)]++;

                    if ($this->throttledInARow >= self::THROTTLED_ROWS_BEFORE_STOPPING) {
                        $this->error('Paystack kept answering 429 (too many requests); stopping. Run it again later.');
                        $stopped = true;

                        return false;
                    }

                    usleep(max(0, (int) $this->option('sleep')) * 1000);
                }
            });
        }

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Filled %d; skipped %d (Paystack gave no usable answer), %d with no recipient code, %d still throttled.',
            $totals[self::FILLED], $totals[self::SKIPPED], $totals[self::NO_RECIPIENT], $totals[self::THROTTLED],
        ));

        $left = $totals[self::SKIPPED] + $totals[self::NO_RECIPIENT] + $totals[self::THROTTLED];

        if ($left > 0 || $stopped) {
            $this->warn('Not every row was filled -- run it again later (rows with no recipient code never will be).');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  class-string<Model>  $model
     */
    private function fill(string $model, Model $row): string
    {
        $label = class_basename($model)." #{$row->id}";

        if (! is_string($row->recipient_code) || trim($row->recipient_code) === '') {
            $this->warn("{$label}: no recipient code -- nothing to ask Paystack about.");

            return self::NO_RECIPIENT;
        }

        $details = $this->fetchDetails($row->recipient_code, $label);

        if (! is_array($details)) {
            return $details;
        }

        $bankCode = $details['bank_code'] ?? null;
        $accountNumber = $details['account_number'] ?? null;

        if (! is_string($bankCode) || $bankCode === '' || ! is_string($accountNumber) || $accountNumber === '') {
            $this->warn("{$label}: Paystack's answer had no account details.");

            return self::SKIPPED;
        }

        $model::query()
            ->whereKey($row->id)
            ->where('recipient_code', $row->recipient_code)
            ->when(! $this->option('refresh'), fn ($query) => $query->whereNull('recipient_fingerprint'))
            // toBase(): never touches updated_at (an organisation account's "submitted" time and review order).
            ->toBase()
            ->update(['recipient_fingerprint' => PayoutRecipientFingerprint::fromPaystackDetails($details, $bankCode, $accountNumber)]);

        return self::FILLED;
    }

    // Paystack's details for the recipient, or why there are none (SKIPPED, THROTTLED).
    private function fetchDetails(string $recipientCode, string $label): array|string
    {
        $retries = max(0, (int) $this->option('retries'));
        $wait = max(0, (int) $this->option('backoff'));

        for ($attempt = 0; ; $attempt++) {
            try {
                $details = PaystackClient::new()->fetchTransferRecipient($recipientCode)['data']['details'] ?? null;
                $this->throttledInARow = 0;

                return is_array($details) ? $details : [];
            } catch (RequestException $exception) {
                if ($exception->response?->status() !== 429) {
                    $this->warn("{$label}: Paystack did not answer ({$exception->response?->status()}).");
                    $this->throttledInARow = 0;

                    return self::SKIPPED;
                }

                if ($attempt >= $retries) {
                    $this->warn("{$label}: still throttled after {$retries} retries.");
                    $this->throttledInARow++;

                    return self::THROTTLED;
                }

                usleep(min(self::BACKOFF_CAP_MS, $wait * (2 ** $attempt)) * 1000);
            } catch (Throwable) {
                // Never the exception's message: a response body could carry the account details.
                $this->warn("{$label}: Paystack did not answer.");
                $this->throttledInARow = 0;

                return self::SKIPPED;
            }
        }
    }
}
