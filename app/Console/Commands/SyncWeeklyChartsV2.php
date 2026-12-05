<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\LastFm\SyncUserWeeklyChartsAction;
use App\Clients\LastFmClient;
use App\Data\LastFm\EnrichedWeeklyTrackData;
use App\Data\LastFm\SyncTelemetrySnapshotData;
use App\Data\LastFm\WeekSyncResultData;
use App\Data\LastFm\WeekSyncStatus;
use App\Models\LastFmChart;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

use function is_numeric;
use function is_string;
use function mb_trim;
use function sprintf;

#[Signature('lastfm:sync-weekly-v2 {user?} {--limit=}')]
#[Description('Sync weekly charts from Last.fm using v2 bulk pipeline')]
final class SyncWeeklyChartsV2 extends Command
{
    public function handle(SyncUserWeeklyChartsAction $syncAction, LastFmClient $client): int
    {

        $user = $this->getUser($client);

        if (! is_string($user) || mb_trim($user) === '') {
            $this->error('No se especificó un usuario');

            return self::FAILURE;
        }

        $limitOption = $this->option('limit');
        $rawLimit = $limitOption !== null ? $limitOption : config('services.lastfm.top_songs');

        if (! is_numeric($rawLimit) || (int) $rawLimit <= 0) {
            $this->error('El límite debe ser mayor a 0');

            return self::FAILURE;
        }

        $limit = (int) $rawLimit;
        $showLogs = (bool) config('services.lastfm.show_logs', false);

        $this->info('Sincronizando Last.fm para el usuario: '.$user);

        $summary = $syncAction->execute(
            user: $user,
            limit: $limit,
            onWeekProcessed: function (WeekSyncResultData $result): void {
                $this->renderWeekResult($result);
            },
            trackDbQueries: $showLogs,
        );

        $this->info('Usuario registrado desde: '.$summary->registeredAt);
        $this->info(sprintf(
            'Resumen: %d semanas (%d sincronizadas, %d omitidas, %d vacías, %d fallidas)',
            $summary->totalWeeks,
            $summary->syncedCount,
            $summary->skippedCount,
            $summary->emptyCount,
            $summary->failedCount,
        ));
        $this->info('Tiempo total: '.sprintf('%.2f', $summary->elapsedSeconds).' segundos');

        if ($showLogs) {
            $this->renderTelemetry($summary->telemetry);
        }

        return self::SUCCESS;
    }

    private function chartPeriod(LastFmChart $chart): string
    {
        return sprintf('%s - %s', $chart->from->format('Y-m-d'), $chart->to->format('Y-m-d'));
    }

    private function getUser(LastFmClient $client): ?string
    {

        $userArgument = $this->argument('user');

        return is_string($userArgument) && mb_trim($userArgument) !== ''
        ? mb_trim($userArgument)
        : $client->getDefaultUser();
    }

    private function renderEmptyWeek(string $period): void
    {
        $this->newLine();
        $this->warn('Semana sin canciones: '.$period);
        $this->newLine();
    }

    private function renderFailedWeek(string $period, ?string $errorMessage): void
    {
        if ($errorMessage !== null && $errorMessage !== '') {
            $this->error($errorMessage);
        }

        $this->error('Error al sincronizar semana: '.$period);
        $this->newLine();
    }

    private function renderSyncedWeek(WeekSyncResultData $result, string $period): void
    {
        $this->newLine();
        $this->warn(sprintf('Semana # %s: %s. Songs %d', $result->chart->id, $period, $result->tracks->count()));

        $this->table(
            ['Artist', 'Album', 'Track', 'Playcount'],
            $result->tracks->map(
                static fn (EnrichedWeeklyTrackData $track): array => $track->toTableRow(),
            )->all(),
            'borderless',
        );

        $this->newLine();
    }

    private function renderTelemetry(SyncTelemetrySnapshotData $telemetry): void
    {
        $this->info(sprintf(
            'Estadísticas: 📡 %d llamadas a la API | ⚡ %d hits de caché | 🗄️ %d consultas a la BD',
            $telemetry->apiCalls,
            $telemetry->cacheHits,
            $telemetry->dbQueries,
        ));

        if ($telemetry->dbQueriesByType !== []) {
            $this->table(
                ['Type', 'Count'],
                collect($telemetry->dbQueriesByType)
                    ->map(static fn (int $count, string $type): array => ['🗄️ '.$type, $count])
                    ->values()
                    ->all(),
                'borderless',
            );
        }

        if ($telemetry->apiCallsByMethod !== []) {
            $this->table(
                ['Operación', 'Cantidad'],
                collect($telemetry->apiCallsByMethod)
                    ->map(static fn (int $count, string $method): array => ['📡 '.$method, $count])
                    ->values()
                    ->all(),
                'borderless',
            );
        }

        $this->newLine();
    }

    private function renderWeekResult(WeekSyncResultData $result): void
    {
        $period = $this->chartPeriod($result->chart);

        match ($result->status) {
            WeekSyncStatus::AlreadySynced => $this->info('Semana ya sincronizada: '.$period),
            WeekSyncStatus::Empty => $this->renderEmptyWeek($period),
            WeekSyncStatus::Failed => $this->renderFailedWeek($period, $result->errorMessage),
            WeekSyncStatus::Synced => $this->renderSyncedWeek($result, $period),
        };
    }
}
