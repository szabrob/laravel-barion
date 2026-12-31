<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Szabrob\LaravelBarion\Data\Responses\PaymentStateData;
use Szabrob\LaravelBarion\Enums\PaymentStatus;
use Szabrob\LaravelBarion\Events\PaymentRefunded;
use Szabrob\LaravelBarion\Events\PaymentStateReceived;
use Szabrob\LaravelBarion\Events\PaymentSucceeded;
use Szabrob\LaravelBarion\Facades\Barion;

// The events run for real here (no Event::fake()): these tests pin down what
// listeners see when Barion repeats a callback.

it('dispatches the events again for every repeated callback', function (): void {
    Barion::fake()->withPaymentState(PAYMENT_ID, PaymentStatus::Succeeded);
    $dispatched = 0;
    Event::listen(function (PaymentSucceeded $event) use (&$dispatched): void {
        $dispatched++;
    });

    $this->post('/barion/callback', ['paymentId' => PAYMENT_ID])->assertOk();
    $this->post('/barion/callback', ['paymentId' => PAYMENT_ID])->assertOk();

    expect($dispatched)->toBe(2);
});

it('dispatches the received event first, then the status event, then the refunded event', function (): void {
    Barion::fake()->withPaymentState(PAYMENT_ID, PaymentStateData::from(refundedPaymentStateResponse()));
    $order = [];
    Event::listen(PaymentStateReceived::class, function () use (&$order): void {
        $order[] = 'received';
    });
    Event::listen(PaymentSucceeded::class, function () use (&$order): void {
        $order[] = 'succeeded';
    });
    Event::listen(PaymentRefunded::class, function () use (&$order): void {
        $order[] = 'refunded';
    });

    $this->post('/barion/callback', ['paymentId' => PAYMENT_ID])->assertOk();

    expect($order)->toBe(['received', 'succeeded', 'refunded']);
});

it('answers with an error when a listener fails, and the retried callback runs every listener again', function (): void {
    Barion::fake()->withPaymentState(PAYMENT_ID, PaymentStatus::Succeeded);
    $first = 0;
    $failures = 1;
    Event::listen(function (PaymentSucceeded $event) use (&$first): void {
        $first++;
    });
    Event::listen(function (PaymentSucceeded $event) use (&$failures): void {
        if ($failures-- > 0) {
            throw new RuntimeException('The mail server is down.');
        }
    });

    $this->post('/barion/callback', ['paymentId' => PAYMENT_ID])->assertServerError();
    $this->post('/barion/callback', ['paymentId' => PAYMENT_ID])->assertOk();

    expect($first)->toBe(2);
});
