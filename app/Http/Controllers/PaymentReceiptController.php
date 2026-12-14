<?php

namespace App\Http\Controllers;

use App\Actions\PaymentHistory\GetPaymentReceiptAction;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

// SCRUM-531 (P3): a PDF receipt for one of the signed-in person's own successful payments (GetPaymentReceiptAction
// decides). Anything else -- someone else's payment, a ward's, an organisation's, a failed or pending one, an id that
// doesn't exist -- is the same 404, so an id can't be probed. Made in memory and sent at once, never stored; dompdf runs
// locked down as for the journal export (config/dompdf.php: no network, scripts or PHP, only its own template folder),
// and every value in the template is escaped. Rate-limited on the route.
class PaymentReceiptController extends Controller
{
    public function __invoke(Request $request, string $transaction): Response
    {
        $receipt = GetPaymentReceiptAction::new()->execute($request->user(), (int) $transaction);

        abort_if(is_null($receipt), 404);

        $file = Pdf::loadView('pdf.receipt', $receipt)->setPaper('a4')->output();
        // Who downloaded which receipt, as the journal export logs its exports -- ids only, nothing from the receipt.
        Log::info('Payment receipt downloaded', ['user_id' => $request->user()->id, 'transaction_id' => (int) $transaction]);

        $name = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $receipt['reference']) ?: $transaction;

        return response($file, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="talktherapy-receipt-'.$name.'.pdf"',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
