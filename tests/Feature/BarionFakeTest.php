<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\AssertionFailedError;
use Szabrob\LaravelBarion\Data\Requests\CancelAuthorizationRequestData;
use Szabrob\LaravelBarion\Data\Requests\CaptureRequestData;
use Szabrob\LaravelBarion\Data\Requests\CompletePaymentRequestData;
use Szabrob\LaravelBarion\Data\Requests\FinishReservationRequestData;
use Szabrob\LaravelBarion\Data\Requests\PaymentRequestData;
use Szabrob\LaravelBarion\Data\Requests\RefundRequestData;
use Szabrob\LaravelBarion\Data\Requests\TransactionToFinishData;
use Szabrob\LaravelBarion\Data\Requests\TransactionToRefundData;
use Szabrob\LaravelBarion\Data\Responses\ApiErrorData;
use Szabrob\LaravelBarion\Data\Responses\PaymentStateData;
use Szabrob\LaravelBarion\Data\Responses\RefundResponseData;
use Szabrob\LaravelBarion\Enums\Currency;
use Szabrob\LaravelBarion\Enums\PaymentStatus;
use Szabrob\LaravelBarion\Enums\PaymentType;
use Szabrob\LaravelBarion\Enums\TransactionStatus;
use Szabrob\LaravelBarion\Events\PaymentFailed;
use Szabrob\LaravelBarion\Events\PaymentStateReceived;
use Szabrob\LaravelBarion\Events\PaymentSucceeded;
use Szabrob\LaravelBarion\Exceptions\BarionApiException;
use Szabrob\LaravelBarion\Facades\Barion;
use Szabrob\LaravelBarion\LaravelBarion;
use Szabrob\LaravelBarion\Testing\BarionFake;

beforeEach(function (): void {
    Http::preventStrayRequests();
});

it('swaps the Barion service for the fake', function (): void {
    $fake = Barion::fake();

    expect($fake)->toBeInstanceOf(BarionFake::class)
        ->and(app(LaravelBarion::class))->toBe($fake);
});

it('starts a payment without calling Barion', function (): void {
    Barion::fake();

    $response = Barion::startPayment(paymentRequest());

    expect($response->paymentId)->toMatch('/^[0-9a-f]{32}$/')
        ->and($response->status)->toBe(PaymentStatus::Prepared)
        ->and($response->paymentRequestId)->toBe('order-1001')
        ->and($response->gatewayUrl)->toBe("https://secure.test.barion.com/Pay?id={$response->paymentId}")
        ->and($response->transactions)->toHaveCount(1)
        ->and($response->transactions[0]->posTransactionId)->toBe('order-1001-t1')
        ->and($response->transactions[0]->transactionId)->toMatch('/^[0-9a-f]{32}$/')
        ->and($response->transactions[0]->status)->toBe(TransactionStatus::Prepared);

    Http::assertNothingSent();
});

it('asserts the sent requests by their request class', function (): void {
    Barion::fake();

    Barion::startPayment(paymentRequest('order-1'));
    Barion::startPayment(paymentRequest('order-2'));

    Barion::assertSent(PaymentRequestData::class);
    Barion::assertSent(PaymentRequestData::class, fn (PaymentRequestData $request): bool => $request->paymentRequestId === 'order-2');
    Barion::assertSentTimes(PaymentRequestData::class, 2);
    Barion::assertNotSent(PaymentRequestData::class, fn (PaymentRequestData $request): bool => $request->paymentRequestId === 'order-3');
    Barion::assertNotSent(RefundRequestData::class);

    expect(Barion::sent(PaymentRequestData::class))->toHaveCount(2)
        ->and(Barion::sent(PaymentRequestData::class, fn (PaymentRequestData $request): bool => $request->paymentRequestId === 'order-1'))->toHaveCount(1);
});

it('fails the assertions with a clear message', function (Closure $assertion, string $message): void {
    Barion::fake();
    Barion::startPayment(paymentRequest());

    expect($assertion)->toThrow(AssertionFailedError::class, $message);
})->with([
    'not sent' => [fn () => Barion::assertSent(RefundRequestData::class), 'The expected ['.RefundRequestData::class.'] request was not sent.'],
    'no match' => [fn () => Barion::assertSent(PaymentRequestData::class, fn (): bool => false), 'The expected ['.PaymentRequestData::class.'] request was not sent.'],
    'sent' => [fn () => Barion::assertNotSent(PaymentRequestData::class), 'The unexpected ['.PaymentRequestData::class.'] request was sent.'],
    'times' => [fn () => Barion::assertSentTimes(PaymentRequestData::class, 2), 'The expected ['.PaymentRequestData::class.'] request was sent 1 times instead of 2 times.'],
    'nothing' => [fn () => Barion::assertNothingSent(), 'Barion requests were sent unexpectedly.'],
    'state' => [fn () => Barion::assertPaymentStateQueried(PAYMENT_ID), 'The payment state of ['.PAYMENT_ID.'] was not queried.'],
    'any state' => [fn () => Barion::assertPaymentStateQueried(), 'No payment state was queried.'],
]);

it('passes assertNothingSent when nothing was sent', function (): void {
    Barion::fake();

    Barion::assertNothingSent();
});

it('rejects an assertion for a class that is not a request', function (): void {
    Barion::fake();

    expect(fn () => Barion::assertSent(RefundResponseData::class))
        ->toThrow(InvalidArgumentException::class, '['.RefundResponseData::class.'] is not a Barion request class.');
});

it('returns the state of a payment started on the fake', function (): void {
    $fake = Barion::fake();
    $payment = Barion::startPayment(paymentRequest());

    expect(Barion::paymentState($payment->paymentId)->status)->toBe(PaymentStatus::Prepared);

    $fake->withPaymentState($payment->paymentId, PaymentStatus::Succeeded);
    $state = Barion::paymentState($payment->paymentId);

    expect($state->status)->toBe(PaymentStatus::Succeeded)
        ->and($state->paymentRequestId)->toBe('order-1001')
        ->and($state->paymentType)->toBe(PaymentType::Immediate)
        ->and($state->total)->toBe(1500.0)
        ->and($state->currency)->toBe(Currency::HUF)
        ->and($state->transactions)->toHaveCount(1)
        ->and($state->transactions[0]->transactionId)->toBe($payment->transactions[0]->transactionId)
        ->and($state->transactions[0]->posTransactionId)->toBe('order-1001-t1')
        ->and($state->transactions[0]->total)->toBe(1500.0);

    Barion::assertPaymentStateQueried($payment->paymentId);
    Barion::assertPaymentStateQueried();
});

it('fakes the state of a payment it did not start', function (): void {
    Barion::fake()->withPaymentState(PAYMENT_ID, PaymentStatus::Failed);

    $state = Barion::paymentState(PAYMENT_ID);

    expect($state->paymentId)->toBe(PAYMENT_ID)
        ->and($state->status)->toBe(PaymentStatus::Failed)
        ->and($state->transactions)->toBe([]);
});

it('returns a payment state given in full', function (): void {
    $state = PaymentStateData::from(paymentStateResponse());

    Barion::fake()->withPaymentState(PAYMENT_ID, $state);

    expect(Barion::paymentState(PAYMENT_ID))->toBe($state);
});

it('throws NotExistingPaymentId for an unknown payment', function (): void {
    Barion::fake();

    try {
        Barion::paymentState(PAYMENT_ID);
        $this->fail('Expected exception.');
    } catch (BarionApiException $exception) {
        expect($exception->hasErrorCode('NotExistingPaymentId'))->toBeTrue()
            ->and($exception->status)->toBe(400);
    }
});

it('throws the exception given for a payment state', function (): void {
    $exception = new BarionApiException('Barion is down.', 503);

    Barion::fake()->withPaymentState(PAYMENT_ID, $exception);

    expect(fn () => Barion::paymentState(PAYMENT_ID))->toThrow($exception);
});

it('handles a callback on the fake and dispatches the events', function (): void {
    Event::fake([PaymentStateReceived::class, PaymentSucceeded::class, PaymentFailed::class]);
    Barion::fake()->withPaymentState(PAYMENT_ID, PaymentStatus::Succeeded);

    $this->post('/barion/callback', ['paymentId' => PAYMENT_ID])->assertOk();

    Event::assertDispatched(PaymentSucceeded::class, fn (PaymentSucceeded $event): bool => $event->paymentState->paymentId === PAYMENT_ID);
    Event::assertNotDispatched(PaymentFailed::class);
    Barion::assertPaymentStateQueried(PAYMENT_ID);
});

it('answers 404 to a callback for a payment the fake does not know', function (): void {
    Barion::fake();

    $this->post('/barion/callback', ['paymentId' => PAYMENT_ID])->assertNotFound();
});

it('fakes the payment operations', function (): void {
    Barion::fake();

    $refund = Barion::refund(new RefundRequestData(PAYMENT_ID, [
        new TransactionToRefundData(transactionId: 'trx-1', posTransactionId: 'refund-1', amountToRefund: 500, comment: 'Returned'),
    ]));
    $finish = Barion::finishReservation(new FinishReservationRequestData(PAYMENT_ID, [new TransactionToFinishData('trx-1', 1200)]));
    $capture = Barion::capture(new CaptureRequestData(PAYMENT_ID, [new TransactionToFinishData('trx-1', 1200)]));
    $cancel = Barion::cancelAuthorization(new CancelAuthorizationRequestData(PAYMENT_ID));
    $complete = Barion::completePayment(new CompletePaymentRequestData(PAYMENT_ID));

    expect($refund->paymentId)->toBe(PAYMENT_ID)
        ->and($refund->refundedTransactions)->toHaveCount(1)
        ->and($refund->refundedTransactions[0]->posTransactionId)->toBe('refund-1')
        ->and($refund->refundedTransactions[0]->total)->toBe(500.0)
        ->and($refund->refundedTransactions[0]->comment)->toBe('Returned')
        ->and($refund->refundedTransactions[0]->status)->toBe(TransactionStatus::Succeeded)
        ->and($finish->status)->toBe(PaymentStatus::Succeeded)
        ->and($finish->isSuccessful)->toBeTrue()
        ->and($finish->transactions[0]->transactionId)->toBe('trx-1')
        ->and($finish->transactions[0]->status)->toBe(TransactionStatus::Succeeded)
        ->and($capture->status)->toBe(PaymentStatus::Succeeded)
        ->and($cancel->status)->toBe(PaymentStatus::Canceled)
        ->and($cancel->isSuccessful)->toBeTrue()
        ->and($complete->status)->toBe(PaymentStatus::Succeeded)
        ->and($complete->isSuccessful)->toBeTrue();

    foreach ([RefundRequestData::class, FinishReservationRequestData::class, CaptureRequestData::class, CancelAuthorizationRequestData::class, CompletePaymentRequestData::class] as $class) {
        Barion::assertSentTimes($class, 1);
    }

    Http::assertNothingSent();
});

it('returns the response given for a request class', function (): void {
    $response = new RefundResponseData(PAYMENT_ID);

    Barion::fake()->respondWith(RefundRequestData::class, $response);

    expect(Barion::refund(new RefundRequestData(PAYMENT_ID, [])))->toBe($response);
});

it('builds the response with the closure given for a request class', function (): void {
    Barion::fake()->respondWith(
        RefundRequestData::class,
        fn (RefundRequestData $request): RefundResponseData => new RefundResponseData($request->paymentId.'-x'),
    );

    expect(Barion::refund(new RefundRequestData(PAYMENT_ID, []))->paymentId)->toBe(PAYMENT_ID.'-x');
});

it('throws the exception given for a request class and still records the request', function (): void {
    $exception = new BarionApiException('Refund failed.', 400, [new ApiErrorData(errorCode: 'RefundFailed')]);

    Barion::fake()->respondWith(RefundRequestData::class, $exception);

    expect(fn () => Barion::refund(new RefundRequestData(PAYMENT_ID, [])))->toThrow($exception);

    Barion::assertSentTimes(RefundRequestData::class, 1);
});

it('rejects a response of the wrong type', function (): void {
    Barion::fake()->respondWith(RefundRequestData::class, fn (): PaymentStateData => PaymentStateData::from(paymentStateResponse()));

    expect(fn () => Barion::refund(new RefundRequestData(PAYMENT_ID, [])))
        ->toThrow(LogicException::class, 'The fake response for ['.RefundRequestData::class.'] must be a ['.RefundResponseData::class.'], ['.PaymentStateData::class.'] given.');
});

it('rejects a fake response for a class that is not a request', function (): void {
    expect(fn () => Barion::fake()->respondWith(RefundResponseData::class, new RefundResponseData(PAYMENT_ID)))
        ->toThrow(InvalidArgumentException::class, '['.RefundResponseData::class.'] is not a Barion request class.');
});
