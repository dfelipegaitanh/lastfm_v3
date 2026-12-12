<?php

declare(strict_types=1);

namespace App\Data\LastFm;

final readonly class EnrichedChartTrackData
{
    public function __construct(
        public ChartTrackEntryData $entry,
        public TrackMetadataData $metadata,
    ) {}
}
