<?php

declare(strict_types=1);

namespace App\Data\LastFm;

use Illuminate\Support\Collection;

final readonly class UserChartWindowsData
{
    /**
     * @param  Collection<int, ChartWindowData>  $windows
     */
    public function __construct(
        public UserProfileData $profile,
        public Collection $windows,
    ) {}
}
