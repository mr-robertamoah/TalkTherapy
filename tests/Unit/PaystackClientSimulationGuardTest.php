<?php

use App\Exceptions\PaymentsSimulatedException;
use App\Services\Paystack\PaystackClient;
use App\Services\Paystack\SimulatedPaystackClient;
use App\Support\SimulatedPayments;
use Illuminate\Support\Facades\Http;

// SCRUM-561 (TT-7.12): the Paystack client fails closed while payments are simulated -- no call at all while the switch
// is on, and never a simulated record's identifier once it is off -- and the simulated client never makes an HTTP call.
// Helpers are file-local and pcsg-prefixed (--parallel).

function pcsgSwitch(bool $on): void
{
    config(['payments.simulated' => $on, 'services.paystack.secret_key' => 'sk_test_pcsg', 'services.paystack.public_key' => 'pk_test_pcsg']);
}

// Every Paystack method, called with real-looking identifiers, or with $identifier where the method takes one.
/** @return array<string, Closure(PaystackClient): mixed> */
function pcsgCalls(?string $identifier = null): array
{
    $id = $identifier ?? 'ref_pcsg_real';
    $authorization = $identifier ?? 'AUTH_pcsg';
    $recipient = $identifier ?? 'RCP_pcsg';

    return [
        'initializeTransaction' => fn (PaystackClient $client) => $client->initializeTransaction(['email' => 'a@example.com', 'amount' => 100, 'reference' => $identifier]),
        'verifyTransaction' => fn (PaystackClient $client) => $client->verifyTransaction($id),
        'resolveAccountNumber' => fn (PaystackClient $client) => $client->resolveAccountNumber('0123456789', '057'),
        'createTransferRecipient' => fn (PaystackClient $client) => $client->createTransferRecipient(['type' => 'nuban']),
        'fetchTransferRecipient' => fn (PaystackClient $client) => $client->fetchTransferRecipient($recipient),
        'initiateTransfer' => fn (PaystackClient $client) => $client->initiateTransfer(['reference' => $id, 'recipient' => $recipient, 'amount' => 100]),
        'verifyTransfer' => fn (PaystackClient $client) => $client->verifyTransfer($id),
        'chargeAuthorization' => fn (PaystackClient $client) => $client->chargeAuthorization(['reference' => $id, 'authorization_code' => $authorization, 'amount' => 100]),
        'refundTransaction' => fn (PaystackClient $client) => $client->refundTransaction(['transaction' => $id]),
        'fetchRefund' => fn (PaystackClient $client) => $client->fetchRefund($id),
    ];
}

// The methods that take a reference, an authorization code, a recipient code or a refund id.
const PCSG_IDENTIFIED = ['verifyTransaction', 'fetchTransferRecipient', 'initiateTransfer', 'verifyTransfer', 'chargeAuthorization', 'refundTransaction', 'fetchRefund', 'initializeTransaction'];

test('for() picks the client by the record: the real one, or the simulated one', function () {
    expect(PaystackClient::for(false))->toBeInstanceOf(PaystackClient::class)
        ->and(PaystackClient::for(false))->not->toBeInstanceOf(SimulatedPaystackClient::class)
        ->and(PaystackClient::for(true))->toBeInstanceOf(SimulatedPaystackClient::class)
        ->and(SimulatedPaystackClient::for(false))->not->toBeInstanceOf(SimulatedPaystackClient::class);
});

test('with the switch on, the real client refuses every call and nothing reaches Paystack', function (string $method) {
    pcsgSwitch(true);
    Http::fake();

    expect(fn () => pcsgCalls()[$method](PaystackClient::new()))
        ->toThrow(PaymentsSimulatedException::class, PaymentsSimulatedException::SWITCHED_ON);

    Http::assertNothingSent();
})->with(array_keys(pcsgCalls()));

test('with the switch off, the real client refuses a simulated record\'s identifier and nothing reaches Paystack', function (string $method, string $identifier) {
    pcsgSwitch(false);
    Http::fake();

    expect(fn () => pcsgCalls($identifier)[$method](PaystackClient::new()))
        ->toThrow(PaymentsSimulatedException::class, PaymentsSimulatedException::SIMULATED_RECORD);

    Http::assertNothingSent();
})->with(PCSG_IDENTIFIED)->with(['sim_0b6c1b4e', 'org_charge_sim_0b6c1b4e', 'sim_AUTH_0b6c1b4e']);

test('with the switch off, the real client still calls Paystack for real identifiers', function (string $method) {
    pcsgSwitch(false);
    Http::fake(['*' => Http::response(['status' => true, 'data' => []])]);

    pcsgCalls()[$method](PaystackClient::new());

    Http::assertSentCount(1);
})->with(array_keys(pcsgCalls()));

test('the simulated client never makes an HTTP call, switch on or off', function (string $method, bool $on) {
    pcsgSwitch($on);
    Http::fake();

    $call = fn () => pcsgCalls()[$method](PaystackClient::for(true));

    // A converted method answers like Paystack (SCRUM-564: a checkout with no reference of its own gets a simulated
    // one; SCRUM-565: resolveAccountNumber, createTransferRecipient); one not converted yet, or handed a real-looking
    // identifier, throws. Neither ever reaches HTTP.
    try {
        $response = $call();
        expect($response)->toBeArray()->toHaveKey('data');

        if ($method === 'initializeTransaction') {
            expect(SimulatedPayments::isSimulatedIdentifier($response['data']['reference']))->toBeTrue();
        }
    } catch (LogicException) {
        expect($method)->not->toBe('initializeTransaction');
    }

    Http::assertNothingSent();
})->with(array_keys(pcsgCalls()))->with([true, false]);

test('a refusal is a message for people, not a gateway error', function () {
    expect(PaymentsSimulatedException::switchedOn()->getCode())->toBe(503)
        ->and(PaymentsSimulatedException::simulatedRecord()->getCode())->toBe(409);
});
