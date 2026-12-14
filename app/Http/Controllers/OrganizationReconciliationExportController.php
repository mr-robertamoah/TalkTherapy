<?php

namespace App\Http\Controllers;

use App\Actions\Organization\GetOrganizationFinancedTransactionsAction;
use App\Actions\Organization\GetOrganizationRetainerInvoicesAction;
use App\DTOs\OrganizationDTO;
use App\Enums\OrganizationInvoiceStatusEnum;
use App\Exceptions\OrganizationException;
use App\Exceptions\PaymentHistoryException;
use App\Http\Requests\OrganizationReconciliationRequest;
use App\Http\Resources\OrganizationFinancedTransactionResource;
use App\Http\Resources\OrganizationInvoiceResource;
use App\Models\Organization;
use App\Support\OrganizationReconciliationCsv;
use App\Support\PdfTextWeight;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

// SCRUM-533: what an organisation's admins can take away from the reconciliation page -- either list as CSV (the
// filters in force, the fields the page shows: OrganizationReconciliationCsv), and a settled retainer invoice as a PDF.
// The same people as the page: this organisation's owners and admins (the actions check, as for the page's lists);
// anyone else gets a 403, whether or not the organisation exists (SCRUM-170). Both routes are rate-limited
// (routes/web.php). Made in memory and sent at once: never stored, never emailed, never cached.
//
// The PDF uses the journal export's locked-down dompdf (config/dompdf.php: no network, scripts or PHP, only
// resources/views/pdf) with every value escaped, and is capped like it (lines and PdfTextWeight characters).
// It is a statement of a settled invoice, not a tax invoice: OrganizationInvoice has no tax, number or issuer fields.
class OrganizationReconciliationExportController extends Controller
{
    // About two seconds of CSV; past it, a narrower date range.
    public const MAX_CSV_ROWS = 5000;

    public function csv(OrganizationReconciliationRequest $request): Response
    {
        // By name: a route parameter given as a method argument is matched by position, not name.
        $section = $request->route('section');
        $dto = $this->dto($request);
        $limit = self::MAX_CSV_ROWS + 1;

        try {
            $csv = $section === OrganizationReconciliationCsv::SECTION_CHARGES
                ? OrganizationReconciliationCsv::charges($this->page(OrganizationFinancedTransactionResource::class, $this->capped(
                    GetOrganizationFinancedTransactionsAction::new()->all($dto, $request->chargeFilters(), $limit)
                )))
                : OrganizationReconciliationCsv::invoices($this->page(OrganizationInvoiceResource::class, $this->capped(
                    GetOrganizationRetainerInvoicesAction::new()->all($dto, $request->invoiceFilters(), $limit)
                )));
        } catch (OrganizationException|PaymentHistoryException $exception) {
            abort(in_array($exception->getCode(), [401, 422], true) ? $exception->getCode() : 403);
        }

        Log::notice('Organization reconciliation exported', [
            'organization_id' => $dto->organization->id,
            'user_id' => $request->user()->id,
            'section' => $section,
        ]);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="talktherapy-reconciliation-'.$section.'-'.now()->toDateString().'.csv"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function invoicePdf(Request $request): Response
    {
        $dto = $this->dto($request);

        // This organisation's own invoice (the list's query: its admins only, the same rows and relations), and only
        // once settled -- anything else is the same 404.
        try {
            $invoice = GetOrganizationRetainerInvoicesAction::new()->query($dto)
                ->whereKey((int) $request->route('invoiceId'))
                ->where('organization_invoices.status', OrganizationInvoiceStatusEnum::settled->value)
                ->first();
        } catch (OrganizationException $exception) {
            abort($exception->getCode() === 401 ? 401 : 403);
        }

        abort_if(is_null($invoice), 404);

        // The row exactly as the page gets it -- the PDF shows nothing the page doesn't.
        $row = $this->asJson(new OrganizationInvoiceResource($invoice));
        $this->ensurePdfFits($row['lines']);

        set_time_limit(60);

        $file = Pdf::loadView('pdf.organization-invoice', [
            'organizationName' => $dto->organization->name,
            'invoice' => $row,
            'refunds' => OrganizationReconciliationCsv::refunds($row['refunds'], $row['refundOutcome'], $row['currency']),
            'period' => OrganizationReconciliationCsv::period($row),
            'money' => fn (?int $minor) => OrganizationReconciliationCsv::money($minor, $row['currency']),
            'exportedOn' => now()->toFormattedDateString(),
        ])->setPaper('a4')->output();

        Log::notice('Organization invoice PDF exported', [
            'organization_id' => $dto->organization->id,
            'user_id' => $request->user()->id,
            'organization_invoice_id' => $invoice->id,
        ]);

        return response($file, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="talktherapy-retainer-statement-'.OrganizationReconciliationCsv::day($row['periodStart']).'-to-'.OrganizationReconciliationCsv::day($row['periodEnd']).'.pdf"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function dto(Request $request): OrganizationDTO
    {
        return OrganizationDTO::new()->fromArray([
            'user' => $request->user(),
            'organization' => Organization::find($request->route('organizationId')),
        ]);
    }

    // The rows exactly as the page's lists send them (the resources' JSON) -- the export shows nothing the page doesn't.
    private function page(string $resource, Collection $rows): array
    {
        return $this->asJson($resource::collection($rows));
    }

    // A resource as its JSON, decoded -- not ->response()['data']: whether a resource is wrapped in `data` is
    // process-wide state (HandleInertiaRequestsV2 turns it off).
    private function asJson(JsonResource $resource): array
    {
        return json_decode(json_encode($resource), true);
    }

    private function capped(Collection $rows): Collection
    {
        if ($rows->count() > self::MAX_CSV_ROWS) {
            throw ValidationException::withMessages(['export' => __('organizations.reconciliation.export.too_many', ['max' => self::MAX_CSV_ROWS])]);
        }

        return $rows;
    }

    // As the journal PDF: dompdf's time grows with what it lays out, so a statement is capped by lines and characters.
    private function ensurePdfFits(array $lines): void
    {
        $weight = array_sum(array_map(fn (array $line) => PdfTextWeight::of($line['sessionLabel'] ?? '', $line['counsellorName'] ?? '', $line['memberLabel'] ?? ''), $lines));

        if (count($lines) > (int) config('limits.invoice_pdf_max_lines') || $weight > (int) config('limits.invoice_pdf_max_characters')) {
            throw ValidationException::withMessages(['export' => __('organizations.reconciliation.export.pdf_too_large')]);
        }
    }
}
