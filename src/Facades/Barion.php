<?php

declare(strict_types=1);

namespace Szabrob\LaravelBarion\Facades;

use Illuminate\Support\Facades\Facade;
use RuntimeException;
use Szabrob\LaravelBarion\LaravelBarion;
use Szabrob\LaravelBarion\Testing\BarionFake;

/**
 * @method static \Szabrob\LaravelBarion\Enums\Environment environment()
 * @method static \Szabrob\LaravelBarion\Data\Responses\PaymentResponseData startPayment(\Szabrob\LaravelBarion\Data\Requests\PaymentRequestData $request)
 * @method static \Szabrob\LaravelBarion\Data\Responses\PaymentStateData paymentState(string $paymentId)
 * @method static \Szabrob\LaravelBarion\Data\Responses\RefundResponseData refund(\Szabrob\LaravelBarion\Data\Requests\RefundRequestData $request)
 * @method static \Szabrob\LaravelBarion\Data\Responses\PaymentOperationResponseData finishReservation(\Szabrob\LaravelBarion\Data\Requests\FinishReservationRequestData $request)
 * @method static \Szabrob\LaravelBarion\Data\Responses\PaymentOperationResponseData capture(\Szabrob\LaravelBarion\Data\Requests\CaptureRequestData $request)
 * @method static \Szabrob\LaravelBarion\Data\Responses\PaymentOperationResponseData cancelAuthorization(\Szabrob\LaravelBarion\Data\Requests\CancelAuthorizationRequestData $request)
 * @method static \Szabrob\LaravelBarion\Data\Responses\CompletePaymentResponseData completePayment(\Szabrob\LaravelBarion\Data\Requests\CompletePaymentRequestData $request)
 * @method static \Szabrob\LaravelBarion\Data\Responses\PaymentStateData handleCallback(string $paymentId)
 * @method static string gatewayUrl(string $paymentId)
 * @method static array<int, \Spatie\LaravelData\Data> sent(class-string<\Spatie\LaravelData\Data> $requestClass, \Closure|null $callback = null)
 * @method static void assertSent(class-string<\Spatie\LaravelData\Data> $requestClass, \Closure|null $callback = null)
 * @method static void assertNotSent(class-string<\Spatie\LaravelData\Data> $requestClass, \Closure|null $callback = null)
 * @method static void assertSentTimes(class-string<\Spatie\LaravelData\Data> $requestClass, int $times)
 * @method static void assertNothingSent()
 * @method static void assertPaymentStateQueried(string|null $paymentId = null)
 *
 * @see LaravelBarion
 */
class Barion extends Facade
{
    /**
     * Replace the Barion service with a fake that sends nothing to Barion and
     * records every request for the assertions.
     */
    public static function fake(): BarionFake
    {
        $fake = static::getFacadeApplication()?->make(BarionFake::class) ?? throw new RuntimeException('The Barion facade has no application to fake.');

        static::swap($fake);

        return $fake;
    }

    protected static function getFacadeAccessor(): string
    {
        return LaravelBarion::class;
    }
}
