<?php

declare(strict_types=1);

use App\Actions\LastFm\DiscoverWeeklyChartsAction;
use App\Actions\LastFm\SyncUserWeeklyChartsAction;
use App\Clients\LastFmClient;
use App\Data\LastFm\ChartSyncResultData;
use App\Data\LastFm\SyncRunSummaryData;
use App\Enums\LastFm\ChartSyncStatus;
use App\Models\LastFmChart;
use App\Models\LastFmTrackPlaycounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Tests\Support\LastFmTestHelper;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    LastFmTestHelper::resetStaticState();
    LastFmTestHelper::configure();
});

it('orchestrates weekly sync decoupled from CLI with accurate statuses, callback events, and telemetry', function (): void {
    // Pre-sync the second eligible week (1704672000 -> 1705276800) to exercise AlreadySynced status.
    $existingChart = LastFmChart::forChart(1704672000, 1705276800, 2, 'testuser');
    $existingChart->markAsSynced();

    $chartList = LastFmTestHelper::fixture('user_getweeklychartlist');
    // Add a third eligible empty week after 1705276800.
    $chartList['weeklychartlist']['chart'][] = [
        '#text' => '',
        'from' => '1705276800',
        'to' => '1705881600',
    ];

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) use ($chartList) {
            return match ($request['method']) {
                'user.getinfo' => Http::response(LastFmTestHelper::fixture('user_getinfo')),
                'user.getweeklychartlist' => Http::response($chartList),
                'user.getweeklytrackchart' => match ((string) $request['from']) {
                    '1704067200' => Http::response(LastFmTestHelper::fixture('user_getweeklytrackchart')),
                    '1705276800' => Http::response(LastFmTestHelper::fixture('user_getweeklytrackchart_empty')),
                    default => Http::response([], 404),
                },
                'track.getinfo' => match ($request['track']) {
                    'Creep' => Http::response(LastFmTestHelper::fixture('track_getinfo')),
                    'Glory Box' => Http::response(LastFmTestHelper::fixture('track_getinfo_without_album')),
                    default => Http::response([], 404),
                },
                default => Http::response([], 404),
            };
        },
    ]);

    $client = new LastFmClient;
    $action = new SyncUserWeeklyChartsAction($client, new DiscoverWeeklyChartsAction($client));

    /** @var array<int, ChartSyncResultData> $events */
    $events = [];

    $summary = $action->execute(
        user: 'testuser',
        limit: 2,
        onWeekProcessed: function (ChartSyncResultData $result) use (&$events): void {
            $events[] = $result;
        },
        trackDbQueries: true,
    );

    expect($summary)->toBeInstanceOf(SyncRunSummaryData::class)
        ->and($summary->user)->toBe('testuser')
        ->and($summary->limit)->toBe(2)
        ->and($summary->registeredAt)->toBe(1704067200)
        ->and($summary->totalCharts)->toBe(3)
        ->and($summary->syncedCount)->toBe(1)
        ->and($summary->skippedCount)->toBe(1)
        ->and($summary->emptyCount)->toBe(1)
        ->and($summary->failedCount)->toBe(0)
        ->and($summary->elapsedSeconds)->toBeGreaterThanOrEqual(0.0)
        ->and($summary->telemetry->apiCalls)->toBe(6)
        ->and($summary->telemetry->dbQueries)->toBeGreaterThan(0)
        ->and($summary->telemetry->dbQueriesByType)->not->toBeEmpty()
        ->and($events)->toHaveCount(3)
        ->and($events[0]->status)->toBe(ChartSyncStatus::Synced)
        ->and($events[0]->tracks)->toHaveCount(2)
        ->and($events[1]->status)->toBe(ChartSyncStatus::AlreadySynced)
        ->and($events[2]->status)->toBe(ChartSyncStatus::Empty)
        ->and($events[2]->chart->fresh()->synced)->toBeTrue();

    // Ensure stopped telemetry listener does not alter the immutable snapshot after execution.
    $recordedQueries = $summary->telemetry->dbQueries;
    LastFmChart::query()->count();

    expect($summary->telemetry->dbQueries)->toBe($recordedQueries);
});

it('recovers from per-week API failures, logs errors, and continues processing remaining weeks', function (): void {
    Sleep::fake();
    Log::spy();

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) {
            return match ($request['method']) {
                'user.getinfo' => Http::response(LastFmTestHelper::fixture('user_getinfo')),
                'user.getweeklychartlist' => Http::response(LastFmTestHelper::fixture('user_getweeklychartlist')),
                'user.getweeklytrackchart' => match ((string) $request['from']) {
                    '1704067200' => Http::response(LastFmTestHelper::fixture('error_operation_failed'), 200),
                    '1704672000' => Http::response(LastFmTestHelper::fixture('user_getweeklytrackchart_single')),
                    default => Http::response([], 404),
                },
                'track.getinfo' => Http::response(LastFmTestHelper::fixture('track_getinfo')),
                default => Http::response([], 404),
            };
        },
    ]);

    $client = new LastFmClient;
    $action = new SyncUserWeeklyChartsAction($client, new DiscoverWeeklyChartsAction($client));

    /** @var array<int, ChartSyncResultData> $events */
    $events = [];

    $summary = $action->execute(
        user: 'testuser',
        limit: 1,
        onWeekProcessed: function (ChartSyncResultData $result) use (&$events): void {
            $events[] = $result;
        },
        trackDbQueries: false,
    );

    Log::shouldHaveReceived('error')->once();

    expect($summary->totalCharts)->toBe(2)
        ->and($summary->failedCount)->toBe(1)
        ->and($summary->syncedCount)->toBe(1)
        ->and($summary->telemetry->dbQueries)->toBe(0)
        ->and($events)->toHaveCount(2)
        ->and($events[0]->status)->toBe(ChartSyncStatus::Failed)
        ->and($events[0]->errorMessage)->not->toBeNull()
        ->and($events[0]->chart->fresh()->synced)->toBeFalse()
        ->and($events[1]->status)->toBe(ChartSyncStatus::Synced)
        ->and($events[1]->chart->fresh()->synced)->toBeTrue()
        ->and(LastFmTrackPlaycounts::query()->count())->toBe(1);
});

it('reuses resolved track metadata across weeks so track.getinfo is only fetched once per unique track', function (): void {
    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) {
            return match ($request['method']) {
                'user.getinfo' => Http::response(LastFmTestHelper::fixture('user_getinfo')),
                'user.getweeklychartlist' => Http::response(LastFmTestHelper::fixture('user_getweeklychartlist')),
                'user.getweeklytrackchart' => Http::response(LastFmTestHelper::fixture('user_getweeklytrackchart_single')),
                'track.getinfo' => Http::response(LastFmTestHelper::fixture('track_getinfo')),
                default => Http::response([], 404),
            };
        },
    ]);

    $client = new LastFmClient;
    $action = new SyncUserWeeklyChartsAction($client, new DiscoverWeeklyChartsAction($client));

    $summary = $action->execute(user: 'testuser', limit: 5);

    expect($summary->syncedCount)->toBe(2)
        ->and($summary->telemetry->apiCallsByMethod['track.getinfo'] ?? 0)->toBe(1)
        ->and(LastFmTrackPlaycounts::query()->count())->toBe(2);
});

it('filters weekly track entries strictly by rank between 1 and limit, excluding rank 0 and ranks above limit', function (): void {
    $weeklyTracks = LastFmTestHelper::fixture('user_getweeklytrackchart');
    array_unshift($weeklyTracks['weeklytrackchart']['track'], [
        'artist' => ['mbid' => '', '#text' => 'Unknown Artist'],
        'mbid' => '',
        'name' => 'Zero Rank Track',
        '@attr' => ['rank' => '0'],
        'playcount' => '99',
    ]);

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) use ($weeklyTracks) {
            return match ($request['method']) {
                'user.getinfo' => Http::response(LastFmTestHelper::fixture('user_getinfo')),
                'user.getweeklychartlist' => Http::response(LastFmTestHelper::fixture('user_getweeklychartlist_single_object')),
                'user.getweeklytrackchart' => Http::response($weeklyTracks),
                'track.getinfo' => match ($request['track']) {
                    'Creep' => Http::response(LastFmTestHelper::fixture('track_getinfo')),
                    'Glory Box' => Http::response(LastFmTestHelper::fixture('track_getinfo_without_album')),
                    default => Http::response([], 404),
                },
                default => Http::response([], 404),
            };
        },
    ]);

    $client = new LastFmClient;
    $action = new SyncUserWeeklyChartsAction($client, new DiscoverWeeklyChartsAction($client));

    /** @var array<int, ChartSyncResultData> $events */
    $events = [];

    $summary = $action->execute(
        user: 'testuser',
        limit: 2,
        onWeekProcessed: function (ChartSyncResultData $result) use (&$events): void {
            $events[] = $result;
        },
    );

    expect($summary->syncedCount)->toBe(1)
        ->and($events)->toHaveCount(1)
        ->and($events[0]->tracks->map(static fn ($enriched): int => $enriched->entry->rank)->all())->toBe([1, 2])
        ->and($events[0]->tracks->map(static fn ($enriched): string => $enriched->entry->track)->all())->toBe(['Creep', 'Glory Box'])
        ->and(LastFmTrackPlaycounts::query()->orderBy('rank')->pluck('rank')->all())->toBe([1, 2]);
});
