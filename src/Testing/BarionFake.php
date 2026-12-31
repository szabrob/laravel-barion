<?php

declare(strict_types=1);

namespace Szabrob\LaravelBarion\Testing;

use Closure;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Assert as PHPUnit;
use Spatie\LaravelData\Data;
use Szabrob\LaravelBarion\Data\ItemData;
use Szabrob\LaravelBarion\Data\Requests\CancelAuthorizationRequestData;
use Szabrob\LaravelBarion\Data\Requests\CaptureRequestData;
use Szabrob\LaravelBarion\Data\Requests\CompletePaymentRequestData;
use Szabrob\LaravelBarion\Data\Requests\FinishReservationRequestData;
use Szabrob\LaravelBarion\Data\Requests\PaymentRequestData;
use Szabrob\LaravelBarion\Data\Requests\PaymentTransactionData;
use Szabrob\LaravelBarion\Data\Requests\RefundRequestData;
use Szabrob\LaravelBarion\Data\Requests\TransactionToFinishData;
use Szabrob\LaravelBarion\Data\Requests\TransactionToRefundData;
use Szabrob\LaravelBarion\Data\Responses\ApiErrorData;
use Szabrob\LaravelBarion\Data\Responses\CompletePaymentResponseData;
use Szabrob\LaravelBarion\Data\Responses\PaymentOperationResponseData;
use Szabrob\LaravelBarion\Data\Responses\PaymentResponseData;
use Szabrob\LaravelBarion\Data\Responses\PaymentStateData;
use Szabrob\LaravelBarion\Data\Responses\RefundedTransactionData;
use Szabrob\LaravelBarion\Data\Responses\RefundResponseData;
use Szabrob\LaravelBarion\Data\Responses\TransactionDetailData;
use Szabrob\LaravelBarion\Data\Responses\TransactionItemData;
use Szabrob\LaravelBarion\Data\Responses\TransactionResponseData;
use Szabrob\LaravelBarion\Enums\PaymentStatus;
use Szabrob\LaravelBarion\Enums\TransactionStatus;
use Szabrob\LaravelBarion\Exceptions\BarionApiException;
use Szabrob\LaravelBarion\LaravelBarion;
use Throwable;

/**
 * Stands in for the Barion API in tests: Barion::fake(). Nothing is sent to
 * Barion; every request is recorded for the assertions, and every operation
 * answers with a successful response unless respondWith() says otherwise.
 * handleCallback() is not faked: it reads the faked payment state and
 * dispatches the real events.
 */
final class BarionFake extends LaravelBarion
{
    /**
     * The response class of every request class.
     */
    private const array RESPONSES = [
        PaymentRequestData::class => PaymentResponseData::class,
        RefundRequestData::class => RefundResponseData::class,
        FinishReservationRequestData::class => PaymentOperationResponseData::class,
        CaptureRequestData::class => PaymentOperationResponseData::class,
        CancelAuthorizationRequestData::class => PaymentOperationResponseData::class,
        CompletePaymentRequestData::class => CompletePaymentResponseData::class,
    ];

    /**
     * @var array<int, Data>
     */
    private array $sent = [];

    /**
     * @var array<int, string>
     */
    private array $queriedPaymentIds = [];

    /**
     * @var array<string, Data|Closure|Throwable>
     */
    private array $responses = [];

    /**
     * @var array<string, PaymentStatus|PaymentStateData|Throwable>
     */
    private array $paymentStates = [];

    /**
     * The payments started on the fake, with the Barion transaction id of each transaction.
     *
     * @var array<string, array{request: PaymentRequestData, transactionIds: array<int, string>}>
     */
    private array $startedPayments = [];

    /**
     * Answer every request of the given class with this response: a response
     * DTO, a closure that gets the request and returns one, or an exception to throw.
     *
     * @param  class-string<Data>  $requestClass
     */
    public function respondWith(string $requestClass, Data|Closure|Throwable $response): self
    {
        $this->ensureRequestClass($requestClass);

        $this->responses[$requestClass] = $response;

        return $this;
    }

    /**
     * The state paymentState() and handleCallback() get for the payment. A
     * status alone is enough: for a payment started on the fake, the state is
     * built from the start request (ids, amounts, currency, transactions).
     */
    public function withPaymentState(string $paymentId, PaymentStatus|PaymentStateData|Throwable $state): self
    {
        $this->paymentStates[$paymentId] = $state;

        return $this;
    }

    public function startPayment(PaymentRequestData $request): PaymentResponseData
    {
        return $this->respond($request, PaymentResponseData::class, function () use ($request): PaymentResponseData {
            $paymentId = self::newId();
            $transactionIds = array_map(fn (): string => self::newId(), $request->transactions);

            $this->startedPayments[$paymentId] = ['request' => $request, 'transactionIds' => $transactionIds];

            return new PaymentResponseData(
                paymentId: $paymentId,
                status: PaymentStatus::Prepared,
                gatewayUrl: $this->gatewayUrl($paymentId),
                paymentRequestId: $request->paymentRequestId,
                transactions: array_map(
                    fn (PaymentTransactionData $transaction, string $transactionId): TransactionResponseData => new TransactionResponseData(
                        posTransactionId: $transaction->posTransactionId,
                        transactionId: $transactionId,
                        status: TransactionStatus::Prepared,
                    ),
                    $request->transactions,
                    $transactionIds,
                ),
                traceId: $request->traceId,
            );
        });
    }

    public function paymentState(string $paymentId): PaymentStateData
    {
        $this->queriedPaymentIds[] = $paymentId;

        $state = $this->paymentStates[$paymentId] ?? (isset($this->startedPayments[$paymentId]) ? PaymentStatus::Prepared : null);

        return match (true) {
            $state instanceof Throwable => throw $state,
            $state instanceof PaymentStateData => $state,
            $state instanceof PaymentStatus => $this->stateOf($paymentId, $state),
            default => throw new BarionApiException(
                "Barion API request to [/v4/Payment/{$paymentId}/PaymentState] failed with status 400. [NotExistingPaymentId] The payment is not known to the Barion fake.",
                400,
                [new ApiErrorData(errorCode: 'NotExistingPaymentId', title: 'The payment is not known to the Barion fake.', paymentId: $paymentId)],
            ),
        };
    }

    public function refund(RefundRequestData $request): RefundResponseData
    {
        return $this->respond($request, RefundResponseData::class, fn (): RefundResponseData => new RefundResponseData(
            paymentId: $request->paymentId,
            refundedTransactions: array_map(
                fn (TransactionToRefundData $transaction): RefundedTransactionData => new RefundedTransactionData(
                    transactionId: self::newId(),
                    total: $transaction->amountToRefund,
                    posTransactionId: $transaction->posTransactionId,
                    comment: $transaction->comment,
                    status: TransactionStatus::Succeeded,
                ),
                $request->transactionsToRefund,
            ),
        ));
    }

    public function finishReservation(FinishReservationRequestData $request): PaymentOperationResponseData
    {
        return $this->respond($request, PaymentOperationResponseData::class, fn (): PaymentOperationResponseData => self::operationResponse($request->paymentId, PaymentStatus::Succeeded, $request->transactions));
    }

    public function capture(CaptureRequestData $request): PaymentOperationResponseData
    {
        return $this->respond($request, PaymentOperationResponseData::class, fn (): PaymentOperationResponseData => self::operationResponse($request->paymentId, PaymentStatus::Succeeded, $request->transactions));
    }

    public function cancelAuthorization(CancelAuthorizationRequestData $request): PaymentOperationResponseData
    {
        return $this->respond($request, PaymentOperationResponseData::class, fn (): PaymentOperationResponseData => self::operationResponse($request->paymentId, PaymentStatus::Canceled, []));
    }

    public function completePayment(CompletePaymentRequestData $request): CompletePaymentResponseData
    {
        return $this->respond($request, CompletePaymentResponseData::class, fn (): CompletePaymentResponseData => new CompletePaymentResponseData(
            paymentId: $request->paymentId,
            status: PaymentStatus::Succeeded,
            isSuccessful: true,
        ));
    }

    /**
     * The recorded requests of the given class, optionally filtered by the callback.
     *
     * @template TRequest of Data
     *
     * @param  class-string<TRequest>  $requestClass
     * @param  (Closure(TRequest): bool)|null  $callback
     * @return array<int, TRequest>
     */
    public function sent(string $requestClass, ?Closure $callback = null): array
    {
        $this->ensureRequestClass($requestClass);

        return array_values(array_filter(
            $this->sent,
            fn (Data $request): bool => $request instanceof $requestClass && ($callback === null || $callback($request)),
        ));
    }

    /**
     * @template TRequest of Data
     *
     * @param  class-string<TRequest>  $requestClass
     * @param  (Closure(TRequest): bool)|null  $callback
     */
    public function assertSent(string $requestClass, ?Closure $callback = null): void
    {
        PHPUnit::assertNotEmpty($this->sent($requestClass, $callback), "The expected [{$requestClass}] request was not sent.");
    }

    /**
     * @template TRequest of Data
     *
     * @param  class-string<TRequest>  $requestClass
     * @param  (Closure(TRequest): bool)|null  $callback
     */
    public function assertNotSent(string $requestClass, ?Closure $callback = null): void
    {
        PHPUnit::assertEmpty($this->sent($requestClass, $callback), "The unexpected [{$requestClass}] request was sent.");
    }

    /**
     * @param  class-string<Data>  $requestClass
     */
    public function assertSentTimes(string $requestClass, int $times): void
    {
        $count = count($this->sent($requestClass));

        PHPUnit::assertSame($times, $count, "The expected [{$requestClass}] request was sent {$count} times instead of {$times} times.");
    }

    public function assertNothingSent(): void
    {
        PHPUnit::assertEmpty($this->sent, 'Barion requests were sent unexpectedly.');
    }

    /**
     * Assert that paymentState() (or handleCallback()) asked for the state of the payment, or of any payment.
     */
    public function assertPaymentStateQueried(?string $paymentId = null): void
    {
        if ($paymentId === null) {
            PHPUnit::assertNotEmpty($this->queriedPaymentIds, 'No payment state was queried.');

            return;
        }

        PHPUnit::assertContains($paymentId, $this->queriedPaymentIds, "The payment state of [{$paymentId}] was not queried.");
    }

    /**
     * @template TResponse of Data
     *
     * @param  class-string<TResponse>  $responseClass
     * @param  Closure(): TResponse  $default
     * @return TResponse
     */
    private function respond(Data $request, string $responseClass, Closure $default): Data
    {
        $this->sent[] = $request;

        $response = $this->responses[$request::class] ?? $default;

        if ($response instanceof Throwable) {
            throw $response;
        }

        if ($response instanceof Closure) {
            $response = $response($request);
        }

        if (! $response instanceof $responseClass) {
            throw new LogicException(sprintf(
                'The fake response for [%s] must be a [%s], [%s] given.',
                $request::class,
                $responseClass,
                get_debug_type($response),
            ));
        }

        return $response;
    }

    private function stateOf(string $paymentId, PaymentStatus $status): PaymentStateData
    {
        $payment = $this->startedPayments[$paymentId] ?? null;

        if ($payment === null) {
            return new PaymentStateData(paymentId: $paymentId, status: $status);
        }

        $request = $payment['request'];

        return new PaymentStateData(
            paymentId: $paymentId,
            status: $status,
            paymentRequestId: $request->paymentRequestId,
            orderNumber: $request->orderNumber,
            paymentType: $request->paymentType,
            total: round(array_sum(array_map(fn (PaymentTransactionData $transaction): float => $transaction->total, $request->transactions)), 2),
            currency: $request->currency,
            transactions: array_map(
                fn (PaymentTransactionData $transaction, string $transactionId): TransactionDetailData => new TransactionDetailData(
                    transactionId: $transactionId,
                    posTransactionId: $transaction->posTransactionId,
                    total: $transaction->total,
                    currency: $request->currency,
                    comment: $transaction->comment,
                    items: array_map(
                        fn (ItemData $item): TransactionItemData => new TransactionItemData(
                            name: $item->name,
                            description: $item->description,
                            quantity: $item->quantity,
                            unit: $item->unit,
                            unitPrice: $item->unitPrice,
                            itemTotal: $item->itemTotal,
                            sku: $item->sku,
                        ),
                        $transaction->items,
                    ),
                    paymentId: $paymentId,
                ),
                $request->transactions,
                $payment['transactionIds'],
            ),
            recurrenceType: $request->recurrenceType,
            traceId: $request->traceId,
        );
    }

    /**
     * @param  array<int, TransactionToFinishData>  $transactions
     */
    private static function operationResponse(string $paymentId, PaymentStatus $status, array $transactions): PaymentOperationResponseData
    {
        return new PaymentOperationResponseData(
            paymentId: $paymentId,
            status: $status,
            isSuccessful: true,
            transactions: array_map(
                fn (TransactionToFinishData $transaction): TransactionResponseData => new TransactionResponseData(
                    transactionId: $transaction->transactionId,
                    status: TransactionStatus::Succeeded,
                ),
                $transactions,
            ),
        );
    }

    /**
     * @param  class-string  $requestClass
     */
    private function ensureRequestClass(string $requestClass): void
    {
        if (! array_key_exists($requestClass, self::RESPONSES)) {
            throw new InvalidArgumentException("[{$requestClass}] is not a Barion request class.");
        }
    }

    /**
     * A Barion style id: 32 lowercase hex characters.
     */
    private static function newId(): string
    {
        return bin2hex(random_bytes(16));
    }
}
