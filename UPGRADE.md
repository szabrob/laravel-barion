# Upgrade Guide

## Upgrading to 1.0 from 0.3

### Payment state: funding sources and locale are enums

`PaymentStateData` returns enums instead of strings for three fields:

| Property | 0.3 | 1.0 |
| --- | --- | --- |
| `fundingSource` | `?string` | `?FundingSource` |
| `allowedFundingSources` | `array<int, string>` | `array<int, FundingSource>` |
| `suggestedLocale` | `?string` | `?Locale` |

Values match case-insensitively, so the `BankCard` that PaymentState returns becomes `FundingSource::BankCard`. A value the enum does not know becomes `null`, and in `allowedFundingSources` it is left out. Compare with the enum, or read `->value` where you need the string:

```diff
-if ($state->fundingSource === 'BankCard') {
+if ($state->fundingSource === FundingSource::BankCard) {

-$label = $state->suggestedLocale;
+$label = $state->suggestedLocale?->value;
```

### Barion errors: `endpoint` and `happenedAt`

`ApiErrorData` (the items of `BarionApiException::$errors`) changed:

- `$endPoint` is renamed to `$endpoint`.
- `$happenedAt` is a `?CarbonImmutable` instead of a `?string`, like the other timestamps of the package.

```diff
-$exception->errors[0]->endPoint;
+$exception->errors[0]->endpoint;
```

### Internal APIs

These are marked `@internal` and may change in any release: the `Data\Casts` classes, the `Data\Concerns\IgnoresNullInput` trait, `CallbackController`, `LaravelBarion::idempotencyKeyFor()` (removed from the facade docblock), `BarionException::redactSecrets()`, `SECRET_FIELDS` and `REDACTED`, and the named constructors of the exceptions (`invalidEnvironment()`, `missingPosKey()`, `missingPayee()`, `fromResponse()`, `unmappable()`). Nothing about them changed in 1.0; only stop relying on them.

## Upgrading to 0.2 from 0.1

### Namespace

The package namespace changed from `LaravelBarion\LaravelBarion` to `Szabrob\LaravelBarion`, to match the package name. Update every import:

```diff
-use LaravelBarion\LaravelBarion\Data\Requests\PaymentRequestData;
+use Szabrob\LaravelBarion\Data\Requests\PaymentRequestData;
```

Find and replace `LaravelBarion\LaravelBarion\` with `Szabrob\LaravelBarion\` in your application. If you registered the service provider by hand (for example in `bootstrap/providers.php`), update it too. Package auto-discovery picks up the new name after `composer update`.

### Facade

The facade was renamed from `LaravelBarion` to `Barion`, and its auto-alias is now `Barion`:

```diff
-use LaravelBarion\LaravelBarion\Facades\LaravelBarion;
+use Szabrob\LaravelBarion\Facades\Barion;

-LaravelBarion::startPayment($request);
+Barion::startPayment($request);
```

The client class keeps its name (`Szabrob\LaravelBarion\LaravelBarion`), so code that injects it only needs the new namespace.
