<?php

declare(strict_types=1);

namespace App\Services\LastFm;

use App\Clients\LastFmClient;
use App\Data\LastFm\SyncTelemetrySnapshotData;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

use function array_sum;
use function mb_strtoupper;
use function mb_trim;
use function str_contains;
use function strtok;

final class LastFmSyncTelemetry
{
    private bool $active = false;

    /** @var array<string, int> */
    private array $dbQueriesByType = [];

    private bool $listenerAttached = false;

    private bool $trackingDbQueries = false;

    public function __construct(
        private readonly LastFmClient $client,
    ) {}

    public function snapshot(): SyncTelemetrySnapshotData
    {
        /** @var array<string, int> $apiCallsByMethod */
        $apiCallsByMethod = $this->client
            ->getV2CallLog()
            ->countBy('method')
            ->map(static fn (int|string $count): int => (int) $count)
            ->all();

        return new SyncTelemetrySnapshotData(
            apiCalls: $this->client->getV2CallCount(),
            cacheHits: $this->client->getV2CacheHitCount(),
            apiCallsByMethod: $apiCallsByMethod,
            dbQueries: array_sum($this->dbQueriesByType),
            dbQueriesByType: $this->dbQueriesByType,
        );
    }

    public function start(bool $trackDbQueries = false): void
    {
        $this->client->resetV2Telemetry();
        $this->dbQueriesByType = [];
        $this->trackingDbQueries = $trackDbQueries;
        $this->active = true;

        if ($trackDbQueries && ! $this->listenerAttached) {
            $this->attachDatabaseListener();
        }
    }

    public function stop(): void
    {
        $this->active = false;
        $this->trackingDbQueries = false;
    }

    private function attachDatabaseListener(): void
    {
        $this->listenerAttached = true;

        DB::listen(function (QueryExecuted $query): void {
            if (! $this->active || ! $this->trackingDbQueries) {
                return;
            }

            $sql = mb_trim($query->sql);
            $type = mb_strtoupper(strtok($sql, " \t\n\r") ?: 'OTHER');

            if (str_contains($sql, '`cache`') || str_contains($sql, '"cache"')) {
                $type = 'CACHE '.$type;
            }

            $this->dbQueriesByType[$type] = ($this->dbQueriesByType[$type] ?? 0) + 1;
        });
    }
}
