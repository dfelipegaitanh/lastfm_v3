<?php

declare(strict_types=1);

namespace App\Actions\LastFm;

use App\Clients\LastFmClient;
use App\Data\LastFm\ChartWindowData;
use App\Data\LastFm\DiscoveredChartsData;
use App\Data\LastFm\LastFmUserProfileData;
use Illuminate\Support\Collection;

final class DiscoverWeeklyChartsAction
{
    public function __construct(
        private readonly LastFmClient $client,
    ) {}

    public function execute(string $user): DiscoveredChartsData
    {
        $rawProfile = $this->client->getUserInfo($user);
        $profile = LastFmUserProfileData::fromApi($rawProfile, $user);

        $windows = Collection::make($this->client->getWeeklyChartList($user))
            ->map(static fn (array $item): ChartWindowData => ChartWindowData::fromApi($item))
            ->filter(static fn (ChartWindowData $window): bool => $window->isOnOrAfter($profile->registeredAt))
            ->values();

        return new DiscoveredChartsData(
            profile: $profile,
            windows: $windows,
        );
    }
}
