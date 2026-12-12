<?php

declare(strict_types=1);

namespace App\Actions\LastFm;

use App\Clients\LastFmClient;
use App\Data\LastFm\ChartWindowData;
use App\Data\LastFm\UserChartWindowsData;
use App\Enums\LastFm\ChartPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class DiscoverMonthlyChartsAction
{
    public function __construct(
        private readonly LastFmClient $client,
    ) {}

    public function execute(string $user): UserChartWindowsData
    {
        $profile = $this->client->getUserInfo($user);

        $registeredAt = CarbonImmutable::createFromTimestampUTC($profile->registeredAt);
        $cursor = $registeredAt->startOfMonth();
        $currentMonthStart = CarbonImmutable::now('UTC')->startOfMonth();

        /** @var Collection<int, ChartWindowData> $windows */
        $windows = new Collection;

        while ($cursor->lt($currentMonthStart)) {
            $windows->push(new ChartWindowData(
                from: $cursor->startOfMonth()->timestamp,
                to: $cursor->endOfMonth()->timestamp,
            ));

            $cursor = $cursor->addMonthNoOverflow();
        }

        return new UserChartWindowsData(
            profile: $profile,
            windows: $windows,
            period: ChartPeriod::Monthly,
        );
    }
}
