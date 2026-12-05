<?php

declare(strict_types=1);

namespace App\Data\LastFm;

use App\Models\LastFmChart;
use Illuminate\Support\Collection;

final readonly class WeekSyncResultData
{
    /**
     * @param  Collection<int, EnrichedWeeklyTrackData>  $tracks
     */
    public function __construct(
        public LastFmChart $chart,
        public WeekSyncStatus $status,
        public Collection $tracks,
        public ?string $errorMessage = null,
    ) {}
}
