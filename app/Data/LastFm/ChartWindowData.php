<?php

declare(strict_types=1);

namespace App\Data\LastFm;

use Carbon\CarbonImmutable;

use function sprintf;

final readonly class ChartWindowData
{
    public function __construct(
        public int $from,
        public int $to,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromApi(array $payload): self
    {
        return new self(
            from: (int) ($payload['from'] ?? 0),
            to: (int) ($payload['to'] ?? 0),
        );
    }

    public function isOnOrAfter(int $timestamp): bool
    {
        return $this->to >= $timestamp;
    }

    public function periodLabel(): string
    {
        return sprintf(
            '%s - %s',
            CarbonImmutable::createFromTimestamp($this->from)->format('Y-m-d'),
            CarbonImmutable::createFromTimestamp($this->to)->format('Y-m-d'),
        );
    }
}
