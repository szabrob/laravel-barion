<?php

declare(strict_types=1);

namespace Szabrob\LaravelBarion\Data\Casts;

use BackedEnum;
use Spatie\LaravelData\Casts\Cast;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Creation\CreationContext;
use Spatie\LaravelData\Support\DataProperty;

/**
 * Casts secondary response values to an enum and falls back to null for
 * values Barion may add later, so a new value never breaks callback handling.
 * Values match case-insensitively: Barion spells some of them differently in
 * requests and responses (Bankcard vs BankCard). A list is cast item by item,
 * and the unknown items are dropped.
 *
 * @internal
 */
final class LenientEnumCast implements Cast
{
    /**
     * @param  class-string<BackedEnum>  $enum
     */
    public function __construct(private readonly string $enum) {}

    /**
     * @param  CreationContext<Data>  $context
     * @return BackedEnum|array<int, BackedEnum>|null
     */
    public function cast(DataProperty $property, mixed $value, array $properties, CreationContext $context): BackedEnum|array|null
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map($this->castOne(...), $value)));
        }

        return $this->castOne($value);
    }

    private function castOne(mixed $value): ?BackedEnum
    {
        if ($value instanceof $this->enum) {
            return $value;
        }

        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        // Compared case by case instead of tryFrom(), which throws a TypeError
        // for an int on a string-backed enum (and the other way around).
        $caseInsensitiveMatch = null;

        foreach ($this->enum::cases() as $case) {
            if ($case->value === $value) {
                return $case;
            }

            if (is_string($case->value) && is_string($value) && strcasecmp($case->value, $value) === 0) {
                $caseInsensitiveMatch ??= $case;
            }
        }

        return $caseInsensitiveMatch;
    }
}
