<?php

declare(strict_types=1);

namespace App\Actions\LastFm;

use App\Clients\LastFmClient;
use App\Data\LastFm\ChartWindowData;
use App\Data\LastFm\DiscoveredChartsData;

final class DiscoverWeeklyChartsAction
{
    public function __construct(
        private readonly LastFmClient $client,
    ) {}

    public function execute(string $user): DiscoveredChartsData
    {
        $profile = $this->client->getUserInfo($user);

        $windows = $this->client->getWeeklyChartList($user)
            ->filter(static fn (ChartWindowData $window): bool => $window->isOnOrAfter($profile->registeredAt))
            ->values();

        return new DiscoveredChartsData(
            profile: $profile,
            windows: $windows,
        );
    }
}
