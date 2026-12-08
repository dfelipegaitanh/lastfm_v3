<?php

declare(strict_types=1);

namespace App\Actions\LastFm;

use App\Clients\LastFmClient;
use App\Data\LastFm\ChartWindowData;
use App\Data\LastFm\EnrichedWeeklyTrackData;
use App\Data\LastFm\SyncRunSummaryData;
use App\Data\LastFm\WeeklyTrackEntryData;
use App\Data\LastFm\WeekSyncResultData;
use App\Data\LastFm\WeekSyncStatus;
use App\Models\LastFmChart;
use App\Services\LastFm\LastFmSyncTelemetry;
use App\Services\LastFm\TrackMetadataResolver;
use App\Services\LastFm\WeeklyChartCatalogWriter;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

use function microtime;

final class SyncUserWeeklyChartsAction
{
    public function __construct(
        private readonly LastFmClient $client,
        private readonly DiscoverWeeklyChartsAction $discoverCharts,
    ) {}

    /**
     * @param  ?Closure(WeekSyncResultData): void  $onWeekProcessed
     */
    public function execute(
        string $user,
        int $limit,
        ?Closure $onWeekProcessed = null,
        bool $trackDbQueries = false,
    ): SyncRunSummaryData {
        $telemetry = new LastFmSyncTelemetry($this->client);
        $metadataResolver = new TrackMetadataResolver($this->client);
        $catalogWriter = new WeeklyChartCatalogWriter;

        $startedAt = microtime(true);
        $telemetry->start($trackDbQueries);

        $registeredAt = 0;
        $totalWeeks = 0;
        $syncedCount = 0;
        $skippedCount = 0;
        $emptyCount = 0;
        $failedCount = 0;

        try {
            $discovered = $this->discoverCharts->execute($user);
            $registeredAt = $discovered->profile->registeredAt;
            $totalWeeks = $discovered->windows->count();
            $existingCharts = $this->getExistingCharts($user, $limit);

            foreach ($discovered->windows as $window) {

                $chart = $existingCharts->get($window->from);

                if ($chart instanceof LastFmChart && $chart->synced) {
                    $skippedCount++;
                    $this->notify($onWeekProcessed, $this->weekSyncResultDataCallback($chart));

                    continue;
                }

                if (! $chart instanceof LastFmChart) {
                    $chart = LastFmChart::forChart($window->from, $window->to, $limit, $user);
                    $existingCharts->put($window->from, $chart);
                }

                try {

                    $weeklyTracks = $this->client->getWeeklyTrackList($user, $window->from, $window->to);

                    $entries = Collection::make($weeklyTracks)
                        ->map(WeeklyTrackEntryData::fromApi(...))
                        ->filter(fn (WeeklyTrackEntryData $entry): bool => $this->isWithinTopRank($entry, $limit))
                        ->values();

                    if ($entries->isEmpty()) {
                        $chart->markAsSynced();
                        $emptyCount++;

                        $this->notify($onWeekProcessed, new WeekSyncResultData(
                            chart: $chart,
                            status: WeekSyncStatus::Empty,
                            tracks: $this->emptyTracks(),
                        ));

                        continue;
                    }

                    $enrichedTracks = $metadataResolver->resolveBatch($entries);
                    $catalogWriter->write($chart, $enrichedTracks);
                    $syncedCount++;

                    $this->notify($onWeekProcessed, new WeekSyncResultData(
                        chart: $chart,
                        status: WeekSyncStatus::Synced,
                        tracks: $enrichedTracks,
                    ));
                } catch (Throwable $exception) {
                    $this->logError($exception, $user, $limit, $chart, $window);

                    $failedCount++;

                    $this->notify($onWeekProcessed, new WeekSyncResultData(
                        chart: $chart,
                        status: WeekSyncStatus::Failed,
                        tracks: $this->emptyTracks(),
                        errorMessage: $exception->getMessage(),
                    ));
                }
            }
        } finally {
            $telemetry->stop();
        }

        return new SyncRunSummaryData(
            user: $user,
            limit: $limit,
            registeredAt: $registeredAt,
            totalWeeks: $totalWeeks,
            syncedCount: $syncedCount,
            skippedCount: $skippedCount,
            emptyCount: $emptyCount,
            failedCount: $failedCount,
            elapsedSeconds: microtime(true) - $startedAt,
            telemetry: $telemetry->snapshot(),
        );
    }

    /**
     * @return Collection<int, EnrichedWeeklyTrackData>
     */
    private function emptyTracks(): Collection
    {
        return new Collection;
    }

    private function getExistingCharts(string $user, int $limit): Collection
    {
        return LastFmChart::existingCharts($user, $limit);
    }

    private function isWithinTopRank(WeeklyTrackEntryData $entry, int $limit): bool
    {
        return $entry->rank >= 1 && $entry->rank <= $limit;
    }

    private function logError(Throwable $exception, string $user, int $limit, LastFmChart $chart, ChartWindowData $window): void
    {
        Log::error($exception->getMessage(), [
            'user' => $user,
            'limit' => $limit,
            'chart_id' => $chart->id,
            'from' => $window->from,
            'to' => $window->to,
            'exception' => $exception,
        ]);
    }

    /**
     * @param  ?Closure(WeekSyncResultData): void  $onWeekProcessed
     */
    private function notify(?Closure $onWeekProcessed, WeekSyncResultData $result): void
    {
        if ($onWeekProcessed instanceof Closure) {
            $onWeekProcessed($result);
        }
    }

    private function weekSyncResultDataCallback(LastFmChart $chart): WeekSyncResultData
    {
        return new WeekSyncResultData(
            chart: $chart,
            status: WeekSyncStatus::AlreadySynced,
            tracks: $this->emptyTracks(),
        );
    }
}
