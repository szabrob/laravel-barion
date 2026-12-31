---
name: laravel-barion-development
description: >
  Integrate Barion Smart Gateway payments into a Laravel application with the szabrob/laravel-barion
  package: starting payments, verified callbacks and events, payment state, refunds, reservations,
  delayed capture and the Barion Pixel, all through spatie/laravel-data DTOs.
license: MIT
metadata:
  author: Szabó Róbert
---

# Laravel Barion

Use this skill when a Laravel application takes payments through Barion with `szabrob/laravel-barion`.

## Primary Goal

- start, verify and settle Barion payments through the package's DTO-based API, and let order state change only from the verified PaymentState result

## Workflow

### 1. Install and configure

- `composer require szabrob/laravel-barion`, optionally `php artisan vendor:publish --tag="laravel-barion-config"`
- set `BARION_ENVIRONMENT` (`test` or `production`), and the POS key and payee of that environment: `BARION_TEST_POS_KEY` / `BARION_TEST_PAYEE` or `BARION_POS_KEY` / `BARION_PAYEE`
- the test shop and the live shop have separate POS keys. Never copy one into the other's slot.

### 2. Start the payment

- create a new payment attempt for every "Pay" click, and use it in `paymentRequestId` and `posTransactionId` (e.g. `order-1001-2`). The same request returns the same Barion payment, so reusing the id after a cancel or expiry brings back the old payment.
- build `PaymentRequestData` with `PaymentTransactionData` and `ItemData` (namespace `Szabrob\LaravelBarion\Data\...`)
- call the API through the `Szabrob\LaravelBarion\Facades\Barion` facade (auto-aliased as `Barion`) or inject `Szabrob\LaravelBarion\LaravelBarion`
- call `Barion::startPayment($request)`, store `$response->paymentId` on the order, and redirect to `$response->gatewayUrl`
- `payee` defaults to the configured payee, and `callbackUrl` defaults to the package route `laravel-barion.callback`

### 3. React to the verified state

- listen to the events in `Szabrob\LaravelBarion\Events`. Each has `->paymentState` (`PaymentStateData`) from the v4 PaymentState API:
  - `PaymentStateReceived`: every callback
  - `PaymentSucceeded` / `PaymentFailed`: final success, or canceled / failed / expired
  - `PaymentPartiallySucceeded`: a reservation was finished only partly. Check the transactions and `total` before fulfilling.
  - `PaymentReserved`: then call `finishReservation()`. `PaymentAuthorized`: then call `capture()` or `cancelAuthorization()`.
  - `PaymentRefunded`: comes next to the status event. A refunded payment stays `Succeeded`. Read `refundTransactions()` and `refundedAmount()`, and deduplicate by refund `transactionId`.
- look up the order by `paymentState->paymentId` and keep the listener idempotent, because callbacks repeat
- on the return page, call `Barion::paymentState($paymentId)`. Don't trust query parameters.

### Token payments (saved cards)

- a premium feature: Barion has to enable it for the shop, otherwise `startPayment()` fails with `RecurringPaymentNotAllowed`
- `RecurrenceType`: `OneClickPayment` (the customer pays with the saved card on the shop's site, every charge needs 3D Secure), `MerchantInitiatedPayment` (the shop charges any amount at any time without the customer, no 3D Secure, the merchant carries the fraud liability), `RecurringPayment` (fixed schedule: not more than the first amount, at least `recurringFrequency` days apart, before `recurringExpiry`; Barion does not check these, the issuer declines). Use the same type for the first payment and every later charge.
- first payment: `initiateRecurrence: true`, a unique `recurrenceId` generated and stored by the shop, the `recurrenceType`, and for `RecurringPayment` `purchaseInformation` with `recurringExpiry` and `recurringFrequency` (days). The customer pays on the gateway.
- after it succeeds, store `$paymentState->traceId` with the `recurrenceId` and the `recurrenceType` (only bank card payments have one). Barion does not return the `recurrenceId` in the PaymentState, so keep your own copy.
- `MerchantInitiatedPayment` / `RecurringPayment` charges (e.g. from a scheduled job): `startPayment()` with `initiateRecurrence: false`, the stored `recurrenceId`, `recurrenceType` and `traceId`, and a new `paymentRequestId` per billing period. No redirect. `recurrenceResult` `Successful` means charged. `ThreeDSAuthenticationRequired` here means the `traceId` is missing or wrong. Fulfil from the callback events.
- `OneClickPayment` charges: no `traceId`. The response is `Prepared` with `ThreeDSAuthenticationRequired` and `threeDSAuthClientData`. Load `https://secure.barion.com/static/barion.offsitegw.min.js` and `.css` (`secure.test.barion.com` in test), run `new Barion.OffsiteGw({onAuthenticationSucceeded, onAuthenticationFailed})`, `gw.init()` on DOMContentLoaded and `gw.authenticate(threeDSAuthClientData)`. On success the backend calls `Barion::completePayment(CompletePaymentRequestData)`, which does the charge.
- token errors are `BarionApiException` codes: `InvalidRecurrenceId`, `CardExpired`, `ThreeDsNotEnabled`, `InvalidTraceId`, `TooManyUnsuccessfulRecurringPaymentAttempts` (5 failures block the token until the next day)
- Barion test cards always get a frictionless 3D Secure flow. A challenge only appears with a real card.

### 4. Settle when needed

- `Barion::refund(RefundRequestData)` with a unique `posTransactionId` for each refund
- `Barion::finishReservation(FinishReservationRequestData)` for `PaymentType::Reservation`
- `Barion::capture(CaptureRequestData)` and `cancelAuthorization(CancelAuthorizationRequestData)` for `PaymentType::DelayedCapture`
- `Barion::completePayment(CompletePaymentRequestData)` (v2 Payment/Complete) for a `OneClickPayment` charge, after the off-site 3D Secure authentication succeeded. It returns `CompletePaymentResponseData` (`status`, `isSuccessful`, `traceId`).

## Rules, References, and Templates

- auth uses the `x-pos-key` header, set by the package. Never add `POSKey` to request bodies yourself: for Payment/Complete, which needs it in the body too, the package adds it.
- idempotency keys are sent automatically and derived from the request. Pass `idempotencyKey:` only when you need your own key.
- errors: `BarionApiException` (`status`, `errors`, `hasErrorCode()`), `BarionConnectionException`, `BarionResponseException` (unexpected response shape, has the raw `body`), and `BarionException` for configuration problems. The exception `body` has the POS key (`AuthData`, `POSKey`) replaced by `[redacted]`.
- the callback route is rate limited per IP and paymentId (`callback.rate_limit`, default 120 per minute) and per IP in total (`callback.rate_limit_per_ip`, default 1000 per minute). Unknown payment ids get a 404.
- hide the `x-pos-key` header in Telescope and other HTTP request loggers
- Barion Pixel: `<x-laravel-barion::pixel />` in the layout `<head>`. It needs `BARION_PIXEL_ID` and accepts an optional `:nonce`.
- callbacks repeat and can run at the same time; the package does not deduplicate. Events for one callback: `PaymentStateReceived`, then the status event, then `PaymentRefunded`, synchronously. A throwing listener gives an error response, Barion retries, and every listener runs again. Make listeners idempotent with one atomic write (conditional `update()` returning the affected rows, or a unique index with `createOrFirst()`), queue slow work, and don't rely on the callback alone: also check `Barion::paymentState()` on the redirect page
- tests: `Barion::fake()`, then `Barion::assertSent(PaymentRequestData::class, fn ($r) => ...)`, `assertSentTimes()`, `assertNotSent()`, `assertNothingSent()`, `assertPaymentStateQueried()`. Set the state with `Barion::fake()->withPaymentState($paymentId, PaymentStatus::Succeeded)` and post to `/barion/callback`: the real events are dispatched. Unknown payment ids throw `NotExistingPaymentId` (callback 404). Errors: `->respondWith(RefundRequestData::class, $responseOrClosureOrException)`. The fake skips config (no POS key, payee or default URLs); use `Http::fake()` only to test the exact JSON sent
- full docs: the package `README.md`

## Examples

```php
$payment = Barion::startPayment(new PaymentRequestData(
    paymentRequestId: "order-{$order->id}-{$attempt->id}",
    transactions: [new PaymentTransactionData(
        posTransactionId: "order-{$order->id}-{$attempt->id}",
        total: $order->total,
        items: $order->lines->map(fn ($line) => new ItemData(
            name: $line->name, description: $line->name, quantity: $line->qty,
            unit: 'pcs', unitPrice: $line->price, itemTotal: $line->total, sku: $line->sku,
        ))->all(),
    )],
    redirectUrl: route('checkout.barion.return', $order),
));

return redirect()->away($payment->gatewayUrl);
```

## Anti-patterns

- marking an order paid from the callback request or the redirect query string instead of `PaymentStateData`
- calling the deprecated v2 `GetPaymentState` endpoint or building Barion HTTP calls by hand
- reusing the same `posTransactionId` for different refunds
- reusing a `paymentRequestId` for a new payment attempt (e.g. `"order-{$order->id}"` alone)
- assuming a payment event arrives exactly once
