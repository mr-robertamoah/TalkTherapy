{{-- SCRUM-531: a client's receipt for one of their own successful payments (GetPaymentReceiptAction). Every value is
     escaped ({{ }} only, never {!! !!}). No images, links, scripts or remote fonts -- dompdf may fetch nothing. It never
     shows a therapy's or session's own name: "Paid for" is a PaymentSubjectLabel, which for an anonymous therapy names
     no one. The only person named is the holder. A receipt, not a tax invoice -- it says so twice. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('payments.receipt.pdf.title') }}</title>
    <style>
        @page { margin: 2cm 2cm 2.2cm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 11pt; color: #1f2937; line-height: 1.5; }
        h1 { font-size: 18pt; margin: 0 0 4pt; }
        .notice { color: #374151; font-size: 10pt; margin: 0 0 18pt; padding: 6pt 8pt; border: 1px solid #d1d5db; }
        table { width: 100%; border-collapse: collapse; }
        th, td { text-align: left; vertical-align: top; padding: 6pt 0; border-top: 1px solid #e5e7eb; }
        th { width: 38%; color: #4b5563; font-weight: normal; font-size: 10pt; }
        td { word-wrap: break-word; }
        .amount { font-size: 13pt; font-weight: bold; }
        .ref { font-family: "DejaVu Sans Mono", monospace; font-size: 9.5pt; }
        h2 { font-size: 12pt; margin: 18pt 0 4pt; }
        .footer { position: fixed; bottom: -1.4cm; left: 0; right: 0; font-size: 8.5pt; color: #6b7280; text-align: center; }
    </style>
</head>
<body>
    <div class="footer">{{ __('payments.receipt.pdf.footer', ['date' => $issuedOn]) }}</div>

    <h1>{{ __('payments.receipt.pdf.title') }}</h1>
    <p class="notice">{{ __('payments.receipt.pdf.not_invoice') }}</p>

    {{-- The issue date is in the footer, on every page. --}}
    <table>
        <tr><th>{{ __('payments.receipt.pdf.issued_to') }}</th><td>{{ $holder }}</td></tr>
        <tr><th>{{ __('payments.receipt.pdf.reference') }}</th><td class="ref">{{ $reference }}</td></tr>
        <tr><th>{{ __('payments.receipt.pdf.paid_on') }}</th><td>{{ $paidOn }}</td></tr>
        <tr><th>{{ __('payments.receipt.pdf.paid_for') }}</th><td>{{ $subjectLabel }}</td></tr>
        <tr><th>{{ __('payments.receipt.pdf.amount') }}</th><td class="amount">{{ $amount }}</td></tr>
        <tr><th>{{ __('payments.receipt.pdf.currency') }}</th><td>{{ $currency }}</td></tr>
        <tr><th>{{ __('payments.receipt.pdf.status') }}</th><td>{{ __('payments.status.SUCCESS') }}</td></tr>
    </table>

    @if (count($refunds))
        <h2>{{ __('payments.receipt.pdf.refunds') }}</h2>
        <table>
            @foreach ($refunds as $refund)
                {{-- Dated when it completed if it went through, otherwise when it was approved. --}}
                <tr><th>{{ $refund['status'] }}</th><td>{{ $refund['amount'] }}@if ($refund['on']) ({{ $refund['on'] }})@endif</td></tr>
            @endforeach
            @if ($refunded)
                <tr><th>{{ __('payments.receipt.pdf.refunded_total') }}</th><td>{{ $refunded }}</td></tr>
                <tr><th>{{ __('payments.receipt.pdf.net') }}</th><td class="amount">{{ $net }}</td></tr>
            @endif
        </table>
    @endif
</body>
</html>
