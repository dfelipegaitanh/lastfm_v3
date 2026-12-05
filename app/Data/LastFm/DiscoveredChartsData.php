<?php

declare(strict_types=1);

namespace App\Data\LastFm;

use Illuminate\Support\Collection;

final readonly class DiscoveredChartsData
{
    /**
     * @param  Collection<int, ChartWindowData>  $windows
     */
    public function __construct(
        public LastFmUserProfileData $profile,
        public Collection $windows,
    ) {}
}
