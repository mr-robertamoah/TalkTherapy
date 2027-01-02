<?php

namespace App\Http\Controllers;

use App\DTOs\TransactionDTO;
use App\Enums\TransactionStatusEnum;
use App\Exceptions\TransactionException;
use App\Http\Requests\RequestRefundRequest;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionService;
use App\Support\FailureResponse;
use App\Support\SimulatedPayments;
use App\Support\TherapyLink;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Throwable;

class TransactionController extends Controller
{
    public function initiate(Request $request)
    {
        try {
            // Unlike `for` (resolved from a route param -- see getFor()'s comment on why that
            // must never come from the body), organizationId doesn't identify *what* is being
            // charged, only an additional payer credential that EnsureOrganizationCanPayForModelAction
            // independently and fully re-verifies -- so accepting it from the body carries none of
            // getFor()'s spoofing risk. Read raw and unresolved here; the DTO keeps both the raw
            // id and the resolved model so the gate action can tell "not supplied" apart from
            // "supplied but invalid" (see TransactionDTO's own comment).
            $organizationId = $request->input('organizationId');

            // A malformed value (e.g. organizationId[]=1, which Organization::find() would
            // otherwise resolve to a Collection instead of a model, tripping a TypeError deep
            // inside the DTO) is rejected cleanly here rather than surfacing as an uncaught 500.
            if (! is_null($organizationId) && ! is_numeric($organizationId)) {
                throw new TransactionException('The organizationId must be a valid number.', 422);
            }

            $result = TransactionService::new()->initiateCharge(
                TransactionDTO::new()->fromArray([
                    'user' => $request->user(),
                    'for' => $this->getFor($request),
                    'callbackUrl' => route('transactions.callback'),
                    'organizationId' => $organizationId,
                    'organization' => $organizationId ? Organization::find($organizationId) : null,
                    'beneficiary' => $this->getWard($request, $organizationId),
                ])
            );

            return response()->json([
                'transaction' => $result['transaction'],
                'authorizationUrl' => $result['authorizationUrl'],
            ]);
        } catch (Throwable $th) {
            // SCRUM-288: with the code (e.g. guardian_required) when the refusal has one.
            return FailureResponse::json($th);
        }
    }

    // The browser lands here after Paystack's checkout, regardless of whether the webhook has
    // already processed this reference or not -- RecordTransactionStatusAction's idempotency is
    // what makes it safe for both to race for the same reference.
    public function callback(Request $request)
    {
        $reference = $request->query('reference') ?: $request->query('trxref');

        try {
            $transaction = TransactionService::new()->verifyTransaction(
                TransactionDTO::new()->fromArray([
                    'user' => $request->user(),
                    'reference' => $reference,
                ])
            );

            // SCRUM-564 (SCRUM-561): a real payment made just before payments were switched to simulated can't be
            // checked with Paystack now (VerifyPaystackTransactionAction leaves it PENDING for the webhook). Say it will
            // be confirmed -- not the usual "not confirmed yet, feel free to try again", which would invite paying twice.
            if (
                $transaction->status === TransactionStatusEnum::pending->value
                && ! $transaction->is_simulated
                && SimulatedPayments::isOn()
            ) {
                return Redirect::to($this->redirectUrlFor($transaction))
                    ->with('successAlert', __('payments.callback.confirm_shortly'));
            }

            return Redirect::to($this->redirectUrlFor($transaction))
                ->with(['transactionStatus' => $transaction->status]);
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return Redirect::to('/')->withErrors(['alert' => $message]);
        }
    }

    // Unauthenticated by design -- this is Paystack's server calling us, not a browser. The
    // trust boundary is the signature check inside TransactionService::handleWebhook(), not
    // session/Sanctum auth.
    public function webhook(Request $request)
    {
        try {
            TransactionService::new()->handleWebhook(
                TransactionDTO::new()->fromArray([
                    'signature' => $request->header('x-paystack-signature'),
                    'payload' => $request->all(),
                    'rawBody' => $request->getContent(),
                ])
            );

            return response()->json(['message' => 'ok']);
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return response()->json(['message' => $message], $status);
        }
    }

    // TT-7.7b/SCRUM-250: mirrors initiate()'s own JSON try/catch shape -- the frontend's
    // usePayment.js composable calls this via axios, the same way it calls transactions.initiate.*.
    public function requestRefund(RequestRefundRequest $request, int $transactionId)
    {
        try {
            $refundRequest = TransactionService::new()->requestRefund(
                $request->user(),
                Transaction::find($transactionId),
                $request->validated('reason')
            );

            return response()->json([
                'message' => 'Your refund request has been submitted for review.',
                'refundRequestStatus' => $refundRequest->status,
            ]);
        } catch (Throwable $th) {
            $status = $this->statusFor($th);
            $message = $this->messageFor($th, $status);

            return response()->json(['message' => $message], $status);
        }
    }

    // Deliberately reads $request->route(...) rather than the magic ->sessionId/etc. properties
    // SessionController/TherapyController use elsewhere: Request::__get() prefers a same-named
    // key from the parsed body/query over the route parameter, so a client could otherwise send
    // e.g. {"therapyId": null, "sessionId": 42} to a /therapies/{id}/transactions URL and have
    // this resolve to an entirely different Session than the URL says -- making the URL purely
    // decorative and the actual charge target fully client-controlled.
    private function getFor(Request $request)
    {
        if ($request->route('sessionId')) {
            return Session::find($request->route('sessionId'));
        }

        if ($request->route('groupTherapyId')) {
            return GroupTherapy::find($request->route('groupTherapyId'));
        }

        if ($request->route('therapyId')) {
            return Therapy::find($request->route('therapyId'));
        }

        return null;
    }

    // SCRUM-620 (SCRUM-593 M2): a guardian paying for their ward's place sends the ward's id as `wardId` -- the only input
    // a payment's beneficiary is ever taken from. Like organizationId it names no charge target (that's the route's), and
    // EnsureCanPayForModelAction decides whether this payer may pay for this person's place at all (their guardian that
    // counts, the ward a minor and a participant). A guardian pays as themselves: never together with an organisation.
    // An id that matches no account is refused the same way as one that isn't their ward (403 there), so it says nothing
    // about which accounts exist.
    private function getWard(Request $request, mixed $organizationId): ?User
    {
        $wardId = $request->input('wardId');

        if (is_null($wardId)) {
            return null;
        }

        // An int or a string of digits only -- never a boolean (filter_var would read true as 1), a float or an array.
        $valid = (is_int($wardId) && $wardId > 0)
            || (is_string($wardId) && ctype_digit($wardId) && (int) $wardId > 0 && strlen($wardId) <= 18);

        if (! $valid) {
            throw new TransactionException('The wardId must be a valid number.', 422);
        }

        // Their own id is simply paying for themselves (the beneficiary defaults to the payer) -- with an organisation too.
        if ((int) $wardId === (int) $request->user()?->id) {
            return null;
        }

        if (! is_null($organizationId)) {
            throw new TransactionException(__('payments.errors.ward_with_organisation'), 422);
        }

        return User::query()->find((int) $wardId)
            ?? throw new TransactionException('You are not authorized to pay for this.', 403);
    }

    private function redirectUrlFor(Transaction $transaction): string
    {
        $for = $transaction->for instanceof Session
            ? $transaction->for->for
            : $transaction->for;

        // TT-7.3b-a/SCRUM-231 (security-engineer finding): an org-payment-instrument-registration
        // charge's subject is the Organization itself, not a Therapy/Session/GroupTherapy -- without
        // this branch, $for->id (the organization's id) would be sent to therapies.get as though
        // it were a therapyId. TT-7.3b-i's own page is the natural landing spot -- the admin came
        // from there to start this charge, and it's what re-renders the now-captured instrument.
        if ($for instanceof Organization) {
            return route('organizations.payment_instrument', ['organizationId' => $for->id]);
        }

        // SCRUM-620 (SCRUM-593): a guardian who paid for their ward's place goes back to the Guardian Hub, where they
        // paid from -- they have no page in the ward's therapy or group.
        if ($transaction->paidForSomeoneElse()) {
            return route('guardian.wards');
        }

        return TherapyLink::to($for);
    }
}
