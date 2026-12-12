<?php

declare(strict_types=1);

namespace App\Data\LastFm;

use App\Enums\LastFm\ChartSyncStatus;
use App\Models\LastFmChart;
use Illuminate\Support\Collection;

final readonly class ChartSyncResultData
{
    /**
     * @param  Collection<int, EnrichedChartTrackData>  $tracks
     */
    public function __construct(
        public LastFmChart $chart,
        public ChartSyncStatus $status,
        public Collection $tracks,
        public ?string $errorMessage = null,
    ) {}
}
