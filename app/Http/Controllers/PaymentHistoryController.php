<?php

namespace App\Http\Controllers;

use App\Actions\PaymentHistory\GetUserTransactionHistoryAction;
use App\DTOs\PaymentHistoryDTO;
use App\Enums\TransactionStatusEnum;
use App\Exceptions\PaymentHistoryException;
use App\Http\Requests\ShowPaymentHistoryRequest;
use App\Http\Resources\PaymentHistoryRowResource;
use App\Models\User;
use Inertia\Inertia;
use Inertia\Response;

// SCRUM-530: "Your payments" -- the signed-in person's own payments, never anyone else's (no user in the route).
// SCRUM-534: a guardian's read-only view of a minor ward's payments. Both are GetUserTransactionHistoryAction, which
// decides who may see what; nothing here pays or asks for a refund.
class PaymentHistoryController extends Controller
{
    public function index(ShowPaymentHistoryRequest $request): Response
    {
        return Inertia::render('Payments/Index', $this->props($request, $request->user(), own: true));
    }

    // A ward that doesn't exist, isn't theirs, is an adult now, or whose guardianship no longer counts (and the viewer's
    // own id) all answer the same 404 -- the page never says which (nor that the account exists).
    public function ward(ShowPaymentHistoryRequest $request, User $ward): Response
    {
        // Their own payments are on /payments -- this page is only ever a ward's.
        abort_if($ward->is($request->user()), 404);

        try {
            $props = $this->props($request, $ward);
        } catch (PaymentHistoryException $exception) {
            abort_if($exception->getCode() === 403, 404);

            throw $exception;
        }

        return Inertia::render('Payments/Ward', [
            ...$props,
            'ward' => ['id' => $ward->id, 'name' => $ward->name, 'username' => $ward->username],
        ]);
    }

    private function props(ShowPaymentHistoryRequest $request, User $subject, bool $own = false): array
    {
        $filters = $request->filters();
        $paginator = GetUserTransactionHistoryAction::new()->execute(PaymentHistoryDTO::new()->fromArray([
            ...$filters,
            'user' => $request->user(),
            'subject' => $subject,
            'page' => $request->validated('page') ? (int) $request->validated('page') : null,
        ]))->appends($filters);

        return [
            // SCRUM-531: only the person's own page says which payments have a receipt.
            'payments' => $own ? PaymentHistoryRowResource::ownPayments($paginator) : PaymentHistoryRowResource::collection($paginator),
            'filters' => (object) $filters,
            'statuses' => TransactionStatusEnum::values(),
        ];
    }
}
