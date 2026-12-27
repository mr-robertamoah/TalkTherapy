<?php

namespace App\Http\Controllers;

use App\Actions\PaymentHistory\ApplyPaymentHistoryFiltersAction;
use App\Actions\PaymentHistory\ExportCounsellorEarningHistoryAction;
use App\Actions\PaymentHistory\GetCounsellorEarningHistoryAction;
use App\Actions\Payout\GetCounsellorPendingBalancesAction;
use App\DTOs\PaymentHistoryDTO;
use App\Http\Requests\ShowCounsellorEarningHistoryRequest;
use App\Http\Resources\PaymentHistoryRowResource;
use App\Models\CounsellorPayout;
use App\Support\Csv;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

// SCRUM-532: a counsellor's full earnings and payouts history -- every status, every currency's pending balance, a
// payout's own earnings, and a CSV of what the page shows. Linked from the Payouts section of their settings page.
// Only the counsellor themselves (ShowCounsellorEarningHistoryRequest, then GetCounsellorEarningHistoryAction checks
// again); read-only, GET only.
class CounsellorEarningHistoryController extends Controller
{
    public function index(ShowCounsellorEarningHistoryRequest $request): Response
    {
        $counsellor = $request->counsellor();
        $kind = $request->kind();
        $filters = $request->filters();

        $paginator = GetCounsellorEarningHistoryAction::new()->execute($this->dto($request, [
            'kind' => $kind,
            'page' => $request->validated('page') ? (int) $request->validated('page') : null,
        ]))->appends([...$filters, 'kind' => $kind]);

        return Inertia::render('Counsellor/Earnings', [
            'counsellor' => ['id' => $counsellor->id, 'name' => $counsellor->name],
            'kind' => $kind,
            'rows' => PaymentHistoryRowResource::collection($paginator),
            // The fields each row shows -- the CSV's own columns. A payout's earnings show the earnings ones.
            'columns' => ExportCounsellorEarningHistoryAction::columns($kind),
            'earningColumns' => ExportCounsellorEarningHistoryAction::EARNING_COLUMNS,
            'filters' => (object) $filters,
            'pendingBalances' => GetCounsellorPendingBalancesAction::new()->execute($counsellor, $counsellor->payoutAccount?->currency),
            // SCRUM-565: what simulated payments "earned" and is not yet paid out -- shown on its own, labelled, never in
            // the real balances above.
            'simulatedPendingBalances' => GetCounsellorPendingBalancesAction::new()->execute($counsellor, $counsellor->payoutAccount?->currency, simulated: true),
            // SCRUM-544: with none, no balance is labelled "not in your payout currency" (there is no payout currency).
            'hasPayoutDestination' => ! is_null($counsellor->payoutAccount),
        ]);
    }

    // The earnings one payout claims (its "show earnings"), JSON, MAX_PER_PAGE (50) a page. A payout that isn't this counsellor's
    // is a 404, like one that doesn't exist.
    public function payoutEarnings(ShowCounsellorEarningHistoryRequest $request, string $counsellorId, string $payoutId): JsonResponse
    {
        $payout = CounsellorPayout::query()->where('counsellor_id', $request->counsellor()->id)->findOrFail($payoutId);

        $earnings = PaymentHistoryRowResource::collection(GetCounsellorEarningHistoryAction::new()->execute(PaymentHistoryDTO::new()->fromArray([
            'user' => $request->user(),
            'counsellor' => $request->counsellor(),
            'kind' => GetCounsellorEarningHistoryAction::KIND_EARNINGS,
            'payoutId' => $payout->id,
            'perPage' => ApplyPaymentHistoryFiltersAction::MAX_PER_PAGE,
            'page' => $request->validated('page') ? (int) $request->validated('page') : null,
        ])));

        // Private money data: never kept by a browser or shared cache.
        return $earnings->response()->header('Cache-Control', 'no-store, private');
    }

    public function export(ShowCounsellorEarningHistoryRequest $request): StreamedResponse
    {
        $kind = $request->kind();
        $dto = $this->dto($request, ['kind' => $kind]);
        $rows = ExportCounsellorEarningHistoryAction::new()->execute($dto);
        // Run up to the header (the first page read, access checked) before streaming, so a refusal is a real error
        // response rather than a half-written file.
        $rows->current();

        return response()->streamDownload(function () use ($rows) {
            set_time_limit(300);
            $out = fopen('php://output', 'w');
            fwrite($out, Csv::BOM);

            foreach ($rows as $cells) {
                Csv::put($out, $cells);
            }

            fclose($out);
        }, "talktherapy-{$kind}-".now()->toDateString().'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function dto(ShowCounsellorEarningHistoryRequest $request, array $data): PaymentHistoryDTO
    {
        // Built from validated input only; who is looking and whose rows are set here, never from the request.
        return PaymentHistoryDTO::new()->fromArray([
            ...$request->filters(),
            ...$data,
            'user' => $request->user(),
            'counsellor' => $request->counsellor(),
        ]);
    }
}
