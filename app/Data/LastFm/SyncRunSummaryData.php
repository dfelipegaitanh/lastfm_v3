<?php

declare(strict_types=1);

namespace App\Data\LastFm;

use App\Enums\LastFm\ChartPeriod;

final readonly class SyncRunSummaryData
{
    public function __construct(
        public string $user,
        public int $limit,
        public int $registeredAt,
        public int $totalCharts,
        public int $syncedCount,
        public int $skippedCount,
        public int $emptyCount,
        public int $failedCount,
        public float $elapsedSeconds,
        public SyncTelemetrySnapshotData $telemetry,
        public ChartPeriod $period = ChartPeriod::Weekly,
    ) {}
}
