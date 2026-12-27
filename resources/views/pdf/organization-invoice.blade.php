{{-- SCRUM-533: a settled retainer invoice as a PDF statement, for the organisation's admins. Every value is escaped
     ({{ }} only, never {!! !!}) and comes from the invoice row the reconciliation page itself gets
     (OrganizationInvoiceResource): sessions by date only, members never named, no therapy or session names. No images,
     links, scripts or remote fonts -- dompdf may fetch nothing. Not a tax invoice (the decision log, SCRUM-533). --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('organizations.reconciliation.pdf.title') }}</title>
    <style>
        @page { margin: 2cm 2cm 2.2cm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 10pt; color: #1f2937; line-height: 1.45; }
        h1 { font-size: 17pt; margin: 0 0 2pt; }
        .organization { font-size: 12pt; margin: 0 0 10pt; }
        .notice { border: 1px solid #d1d5db; background: #f9fafb; padding: 6pt 8pt; margin: 0 0 14pt; font-size: 9.5pt; }
        .simulated { border: 1px dashed #a78bfa; background: #f5f3ff; color: #4c1d95; font-weight: bold; }
        .summary { width: 100%; border-collapse: collapse; margin: 0 0 16pt; }
        .summary th { text-align: left; font-weight: normal; color: #4b5563; padding: 2pt 12pt 2pt 0; width: 35%; }
        .summary td { padding: 2pt 0; }
        h2 { font-size: 12pt; margin: 0 0 6pt; }
        .lines { width: 100%; border-collapse: collapse; }
        .lines th { text-align: left; font-size: 8.5pt; text-transform: uppercase; color: #4b5563; border-bottom: 1px solid #9ca3af; padding: 4pt 6pt 4pt 0; }
        .lines td { border-bottom: 1px solid #e5e7eb; padding: 4pt 6pt 4pt 0; vertical-align: top; }
        .lines .money { text-align: right; white-space: nowrap; }
        .lines tfoot td { border-bottom: none; font-weight: bold; padding-top: 6pt; }
        .footer { position: fixed; bottom: -1.4cm; left: 0; right: 0; font-size: 8pt; color: #6b7280; text-align: center; }
    </style>
</head>
<body>
    <div class="footer">{{ __('organizations.reconciliation.pdf.footer', ['date' => $exportedOn]) }}</div>

    <h1>{{ __('organizations.reconciliation.pdf.title') }}</h1>
    <p class="organization">{{ $organizationName }}</p>

    {{-- SCRUM-566 (SCRUM-561): a simulated invoice says so first -- nothing was charged. --}}
    @if ($invoice['isSimulated'] ?? false)
        <p class="notice simulated">{{ __('organizations.reconciliation.simulated.pdf_notice') }}</p>
    @endif

    <p class="notice">{{ __('organizations.reconciliation.pdf.not_tax_invoice') }}</p>

    <table class="summary">
        <tr>
            <th>{{ __('organizations.reconciliation.column_period') }}</th>
            <td>{{ $period }}</td>
        </tr>
        <tr>
            <th>{{ __('organizations.reconciliation.column_status') }}</th>
            <td>{{ ($invoice['isSimulated'] ?? false) ? __('organizations.reconciliation.simulated.nothing_to_pay') : __('organizations.reconciliation.invoice.paid') }}</td>
        </tr>
        <tr>
            <th>{{ __('organizations.reconciliation.column_amount') }}</th>
            <td>{{ $money($invoice['amount']) }}</td>
        </tr>
        <tr>
            <th>{{ __('organizations.reconciliation.column_members') }}</th>
            <td>{{ $invoice['memberLabel'] ?? '--' }}</td>
        </tr>
        <tr>
            <th>{{ __('organizations.reconciliation.column_refunds') }}</th>
            <td>{{ $refunds !== '' ? $refunds : __('organizations.reconciliation.no_refunds') }}</td>
        </tr>
    </table>

    <h2>{{ __('organizations.reconciliation.pdf.sessions') }}</h2>
    <table class="lines">
        <thead>
            <tr>
                <th>{{ __('organizations.reconciliation.line_session') }}</th>
                <th>{{ __('organizations.reconciliation.column_member') }}</th>
                <th>{{ __('organizations.reconciliation.column_counsellor') }}</th>
                <th class="money">{{ __('organizations.reconciliation.line_net') }}</th>
                <th class="money">{{ __('organizations.reconciliation.line_fee') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($invoice['lines'] as $line)
                <tr>
                    <td>{{ $line['sessionLabel'] ?? '--' }}</td>
                    <td>{{ $line['memberLabel'] ?? '--' }}</td>
                    <td>{{ $line['counsellorName'] ?? '--' }}</td>
                    <td class="money">{{ $money($line['netAmount']) }}</td>
                    <td class="money">
                        {{ $money($line['feeAmount']) }}
                        @if ($line['feeWaived'])
                            ({{ __('organizations.reconciliation.waived') }} {{ $money($line['waivedFeeAmount']) }})
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5">{{ __('organizations.reconciliation.no_lines') }}</td></tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr>
                <td colspan="3">{{ __('organizations.reconciliation.pdf.total') }}</td>
                <td colspan="2" class="money">{{ $money($invoice['amount']) }}</td>
            </tr>
        </tfoot>
    </table>
</body>
</html>
