<?php

declare(strict_types=1);

namespace App\Actions\LastFm;

use App\Clients\LastFmClient;
use App\Data\LastFm\ChartSyncResultData;
use App\Data\LastFm\ChartTrackEntryData;
use App\Data\LastFm\ChartWindowData;
use App\Data\LastFm\EnrichedChartTrackData;
use App\Data\LastFm\SyncRunSummaryData;
use App\Enums\LastFm\ChartPeriod;
use App\Enums\LastFm\ChartSyncStatus;
use App\Models\LastFmChart;
use App\Services\LastFm\ChartCatalogWriter;
use App\Services\LastFm\LastFmSyncTelemetry;
use App\Services\LastFm\TrackMetadataResolver;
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
     * @param  ?Closure(ChartSyncResultData): void  $onWeekProcessed
     */
    public function execute(
        string $user,
        int $limit,
        ?Closure $onWeekProcessed = null,
        bool $trackDbQueries = false,
    ): SyncRunSummaryData {
        $telemetry = new LastFmSyncTelemetry($this->client);
        $metadataResolver = new TrackMetadataResolver($this->client);
        $catalogWriter = new ChartCatalogWriter;

        $startedAt = microtime(true);
        $telemetry->start($trackDbQueries);

        $registeredAt = 0;
        $totalCharts = 0;
        $syncedCount = 0;
        $skippedCount = 0;
        $emptyCount = 0;
        $failedCount = 0;

        try {
            $discovered = $this->discoverCharts->execute($user);
            $registeredAt = $discovered->profile->registeredAt;
            $totalCharts = $discovered->windows->count();
            $existingCharts = $this->getExistingCharts($user, $limit);

            foreach ($discovered->windows as $window) {

                $chart = $existingCharts->get($window->from);

                if ($chart instanceof LastFmChart && $chart->synced) {
                    $skippedCount++;
                    $this->notify($onWeekProcessed, $this->weekSyncResultDataCallback($chart));

                    continue;
                }

                if (! $chart instanceof LastFmChart) {
                    $chart = LastFmChart::forChart($window->from, $window->to, $limit, $user, ChartPeriod::Weekly);
                    $existingCharts->put($window->from, $chart);
                }

                try {

                    $entries = $this->client->getWeeklyTrackList($user, $window->from, $window->to)
                        ->filter(fn (ChartTrackEntryData $entry): bool => $this->isWithinTopRank($entry, $limit))
                        ->values();

                    if ($entries->isEmpty()) {
                        $chart->markAsSynced();
                        $emptyCount++;

                        $this->notify($onWeekProcessed, new ChartSyncResultData(
                            chart: $chart,
                            status: ChartSyncStatus::Empty,
                            tracks: $this->emptyTracks(),
                        ));

                        continue;
                    }

                    $enrichedTracks = $metadataResolver->resolveBatch($entries);
                    $catalogWriter->write($chart, $enrichedTracks);
                    $syncedCount++;

                    $this->notify($onWeekProcessed, new ChartSyncResultData(
                        chart: $chart,
                        status: ChartSyncStatus::Synced,
                        tracks: $enrichedTracks,
                    ));
                } catch (Throwable $exception) {
                    $this->logError($exception, $user, $limit, $chart, $window);

                    $failedCount++;

                    $this->notify($onWeekProcessed, new ChartSyncResultData(
                        chart: $chart,
                        status: ChartSyncStatus::Failed,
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
            totalCharts: $totalCharts,
            syncedCount: $syncedCount,
            skippedCount: $skippedCount,
            emptyCount: $emptyCount,
            failedCount: $failedCount,
            elapsedSeconds: microtime(true) - $startedAt,
            telemetry: $telemetry->snapshot(),
            period: ChartPeriod::Weekly,
        );
    }

    /**
     * @return Collection<int, EnrichedChartTrackData>
     */
    private function emptyTracks(): Collection
    {
        return new Collection;
    }

    private function getExistingCharts(string $user, int $limit): Collection
    {
        return LastFmChart::existingCharts($user, $limit, ChartPeriod::Weekly);
    }

    private function isWithinTopRank(ChartTrackEntryData $entry, int $limit): bool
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
     * @param  ?Closure(ChartSyncResultData): void  $onWeekProcessed
     */
    private function notify(?Closure $onWeekProcessed, ChartSyncResultData $result): void
    {
        if ($onWeekProcessed instanceof Closure) {
            $onWeekProcessed($result);
        }
    }

    private function weekSyncResultDataCallback(LastFmChart $chart): ChartSyncResultData
    {
        return new ChartSyncResultData(
            chart: $chart,
            status: ChartSyncStatus::AlreadySynced,
            tracks: $this->emptyTracks(),
        );
    }
}
