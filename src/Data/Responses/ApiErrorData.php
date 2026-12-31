<?php

declare(strict_types=1);

namespace Szabrob\LaravelBarion\Data\Responses;

use Carbon\CarbonImmutable;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\StudlyCaseMapper;
use Szabrob\LaravelBarion\Data\Casts\BarionDateTimeCast;
use Szabrob\LaravelBarion\Data\Concerns\IgnoresNullInput;

#[MapInputName(StudlyCaseMapper::class)]
final class ApiErrorData extends Data
{
    use IgnoresNullInput;

    public function __construct(
        public readonly ?string $errorCode = null,
        public readonly ?string $title = null,
        public readonly ?string $description = null,
        #[MapInputName('EndPoint')]
        public readonly ?string $endpoint = null,
        public readonly ?string $paymentId = null,
        #[WithCast(BarionDateTimeCast::class)]
        public readonly ?CarbonImmutable $happenedAt = null,
    ) {}
}
