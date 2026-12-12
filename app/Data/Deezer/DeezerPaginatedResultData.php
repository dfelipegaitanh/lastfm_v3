<?php

declare(strict_types=1);

namespace App\Data\Deezer;

use Illuminate\Support\Collection;

use function array_filter;
use function array_values;
use function count;
use function is_array;
use function is_numeric;
use function is_string;

/**
 * @template TItem
 */
final readonly class DeezerPaginatedResultData
{
    /**
     * @param  Collection<int, TItem>  $items
     */
    public function __construct(
        public Collection $items,
        public int $total,
        public ?string $nextUrl = null,
        public ?string $prevUrl = null,
    ) {}

    /**
     * @template TMapped
     *
     * @param  array<string, mixed>  $payload
     * @param  (callable(array<string, mixed>): TMapped)|null  $mapper
     * @return self<TMapped|array<string, mixed>>
     */
    public static function fromApi(array $payload, ?callable $mapper = null): self
    {
        $rawData = $payload['data'] ?? [];
        /** @var array<int, array<string, mixed>> $list */
        $list = is_array($rawData)
            ? array_values(array_filter($rawData, is_array(...)))
            : [];

        $mapped = $mapper !== null
            ? Collection::make($list)->map($mapper)->values()
            : Collection::make($list);

        $total = isset($payload['total']) && is_numeric($payload['total'])
            ? (int) $payload['total']
            : count($list);

        $nextUrl = self::nullableString($payload['next'] ?? null);
        $prevUrl = self::nullableString($payload['prev'] ?? null);

        return new self(
            items: $mapped,
            total: $total,
            nextUrl: $nextUrl,
            prevUrl: $prevUrl,
        );
    }

    public function hasMore(): bool
    {
        return $this->nextUrl !== null && $this->nextUrl !== '';
    }

    private static function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = mb_trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
