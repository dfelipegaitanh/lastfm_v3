<?php

declare(strict_types=1);

namespace App\Data\LastFm;

final readonly class SyncTelemetrySnapshotData
{
    /**
     * @param  array<string, int>  $apiCallsByMethod
     * @param  array<string, int>  $dbQueriesByType
     */
    public function __construct(
        public int $apiCalls,
        public int $cacheHits,
        public array $apiCallsByMethod,
        public int $dbQueries,
        public array $dbQueriesByType,
    ) {}
}
