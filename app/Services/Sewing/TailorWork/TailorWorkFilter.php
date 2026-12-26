<?php

namespace App\Services\Sewing\TailorWork;

use Carbon\CarbonImmutable;

/** Resolved request window for the tailor work history (dates are Asia/Jakarta calendar days). */
final class TailorWorkFilter
{
    public const DEFAULT_LOOKBACK_DAYS = 60;

    public function __construct(
        public readonly CarbonImmutable $periodsFrom,
        public readonly CarbonImmutable $to,
        public readonly bool $explicitFrom,
        public readonly int $page,
        public readonly int $perPage,
        public readonly ?string $search,
    ) {}

    /**
     * @param  array{from?: ?string, to?: ?string, page?: ?int, per_page?: ?int, q?: ?string}  $input
     */
    public static function resolve(array $input, ?CarbonImmutable $lastPaidCutoff, CarbonImmutable $today): self
    {
        $to = isset($input['to']) ? CarbonImmutable::parse($input['to'])->startOfDay() : $today->startOfDay();
        $explicitFrom = isset($input['from']);
        $defaultFrom = $lastPaidCutoff?->addDay() ?? $to->subDays(self::DEFAULT_LOOKBACK_DAYS);

        return new self(
            periodsFrom: $explicitFrom ? CarbonImmutable::parse($input['from'])->startOfDay() : $defaultFrom,
            to: $to,
            explicitFrom: $explicitFrom,
            page: (int) ($input['page'] ?? 1),
            perPage: (int) ($input['per_page'] ?? TailorWorkHistory::DEFAULT_PER_PAGE),
            search: $input['q'] ?? null,
        );
    }
}
