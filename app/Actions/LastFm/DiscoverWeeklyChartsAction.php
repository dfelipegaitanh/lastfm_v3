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

    public static function run(string $user): DiscoveredChartsData
    {
        return app(self::class)->execute($user);
    }

    public function execute(string $user): DiscoveredChartsData
    {
        $profile = $this->client->fetchUserProfile($user);

        $windows = $this->client
            ->fetchWeeklyChartWindows($user)
            ->filter(static fn (ChartWindowData $window): bool => $window->isOnOrAfter($profile->registeredAt))
            ->values();

        return new DiscoveredChartsData(
            profile: $profile,
            windows: $windows,
        );
    }
}
