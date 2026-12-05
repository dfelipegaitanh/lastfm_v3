<?php

declare(strict_types=1);

use App\Clients\LastFmClient;
use App\Models\LastFmAlbum;
use App\Models\LastFmArtist;
use App\Models\LastFmChart;
use App\Models\LastFmTag;
use App\Models\LastFmTrack;
use App\Models\LastFmTrackPlaycounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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

it('syncs eligible weeks via lastfm:sync-weekly-v2, respects user and limit, and uses isolated v2 cache', function (): void {
    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) {
            return match ($request['method']) {
                'user.getinfo' => Http::response(LastFmTestHelper::fixture('user_getinfo')),
                'user.getweeklychartlist' => Http::response(LastFmTestHelper::fixture('user_getweeklychartlist')),
                'user.getweeklytrackchart' => match ((string) $request['from']) {
                    '1704067200' => Http::response(LastFmTestHelper::fixture('user_getweeklytrackchart')),
                    '1704672000' => Http::response(LastFmTestHelper::fixture('user_getweeklytrackchart_empty')),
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

    $this->artisan('lastfm:sync-weekly-v2', ['user' => 'customuser', '--limit' => 2])
        ->assertSuccessful();

    // Chart before registered.unixtime (1702857600 -> 1703462400) must be excluded.
    $charts = LastFmChart::query()->orderBy('from')->get();

    expect($charts)->toHaveCount(2)
        ->and($charts->pluck('user')->unique()->all())->toBe(['customuser'])
        ->and($charts->pluck('play_count_limit')->unique()->all())->toBe([2])
        ->and($charts->every(fn (LastFmChart $chart): bool => $chart->synced === true))->toBeTrue()
        ->and($charts->map(fn (LastFmChart $chart): int => $chart->from->timestamp)->all())->toBe([1704067200, 1704672000])
        ->and(LastFmArtist::query()->pluck('name')->sort()->values()->all())->toBe(['Portishead', 'Radiohead'])
        ->and(LastFmAlbum::query()->pluck('name')->sort()->values()->all())->toBe(['Pablo Honey', 'Unknown Album'])
        ->and(LastFmTrack::query()->pluck('name')->sort()->values()->all())->toBe(['Creep', 'Glory Box'])
        ->and(LastFmTag::query()->pluck('name')->sort()->values()->all())->toBe(['90s', 'alternative rock'])
        ->and(DB::table('last_fm_tag_last_fm_track')->count())->toBe(2)
        ->and(LastFmTrackPlaycounts::query()->count())->toBe(2);

    // Confirm v2 cache key exists and legacy lfm.* key was never written.
    $v2TrackKey = LastFmClient::v2CacheKey('track.getinfo', ['artist' => 'Radiohead', 'track' => 'Creep']);
    $legacyTrackKey = 'lfm.track.getinfo.'.md5(serialize(['artist' => 'Radiohead', 'track' => 'Creep']));
    $v2ChartListKey = LastFmClient::v2CacheKey('user.getweeklychartlist', ['user' => 'customuser']);

    expect(Cache::has($v2TrackKey))->toBeTrue()
        ->and(Cache::has($legacyTrackKey))->toBeFalse()
        ->and(Cache::has($v2ChartListKey))->toBeFalse();

    Http::assertNotSent(fn (Request $request): bool => $request['method'] === 'user.getweeklytrackchart' && (string) $request['from'] === '1702857600');
});

it('uses configured default user and top_songs limit when arguments are omitted', function (): void {
    LastFmTestHelper::configure([
        'user' => 'configureduser',
        'top_songs' => 1,
    ]);

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) {
            return match ($request['method']) {
                'user.getinfo' => Http::response(LastFmTestHelper::fixture('user_getinfo')),
                'user.getweeklychartlist' => Http::response(LastFmTestHelper::fixture('user_getweeklychartlist_single')),
                'user.getweeklytrackchart' => Http::response(LastFmTestHelper::fixture('user_getweeklytrackchart')),
                'track.getinfo' => Http::response(LastFmTestHelper::fixture('track_getinfo')),
                default => Http::response([], 404),
            };
        },
    ]);

    $this->artisan('lastfm:sync-weekly-v2')
        ->assertSuccessful();

    $chart = LastFmChart::query()->first();

    expect($chart)->not->toBeNull()
        ->and($chart?->user)->toBe('configureduser')
        ->and($chart?->play_count_limit)->toBe(1)
        ->and($chart?->synced)->toBeTrue()
        ->and(LastFmTrackPlaycounts::query()->count())->toBe(1);
});

it('returns FAILURE exit code with zero HTTP calls when no user is provided or configured', function (): void {
    LastFmTestHelper::configure(['user' => null]);

    Http::fake();

    $this->artisan('lastfm:sync-weekly-v2')
        ->expectsOutput('No se especificó un usuario')
        ->assertFailed();

    Http::assertNothingSent();
    expect(LastFmChart::query()->count())->toBe(0);
});

it('returns FAILURE exit code with zero HTTP calls when limit is zero or negative', function (int $invalidLimit): void {
    Http::fake();

    $this->artisan('lastfm:sync-weekly-v2', ['user' => 'testuser', '--limit' => $invalidLimit])
        ->expectsOutput('El límite debe ser mayor a 0')
        ->assertFailed();

    Http::assertNothingSent();
    expect(LastFmChart::query()->count())->toBe(0);
})->with([0, -5]);

it('skips weeks already synced for the same user and play_count_limit without re-fetching tracks', function (): void {
    $existingChart = LastFmChart::forChart(1704067200, 1704672000, 10, 'testuser');
    $existingChart->markAsSynced();

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) {
            return match ($request['method']) {
                'user.getinfo' => Http::response(LastFmTestHelper::fixture('user_getinfo')),
                'user.getweeklychartlist' => Http::response(LastFmTestHelper::fixture('user_getweeklychartlist_single')),
                default => Http::response([], 500),
            };
        },
    ]);

    $this->artisan('lastfm:sync-weekly-v2', ['user' => 'testuser', '--limit' => 10])
        ->assertSuccessful();

    Http::assertNotSent(fn (Request $request): bool => $request['method'] === 'user.getweeklytrackchart');
    Http::assertNotSent(fn (Request $request): bool => $request['method'] === 'track.getinfo');
});

it('isolates synced weeks strictly by user and play_count_limit', function (): void {
    $limitTenChart = LastFmChart::forChart(1704067200, 1704672000, 10, 'testuser');
    $limitTenChart->markAsSynced();

    $otherUserChart = LastFmChart::forChart(1704067200, 1704672000, 20, 'otheruser');
    $otherUserChart->markAsSynced();

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) {
            return match ($request['method']) {
                'user.getinfo' => Http::response(LastFmTestHelper::fixture('user_getinfo')),
                'user.getweeklychartlist' => Http::response(LastFmTestHelper::fixture('user_getweeklychartlist_single')),
                'user.getweeklytrackchart' => Http::response(LastFmTestHelper::fixture('user_getweeklytrackchart')),
                'track.getinfo' => match ($request['track']) {
                    'Creep' => Http::response(LastFmTestHelper::fixture('track_getinfo')),
                    'Glory Box' => Http::response(LastFmTestHelper::fixture('track_getinfo_without_album')),
                    'Hyperballad' => Http::response(LastFmTestHelper::fixture('track_getinfo_single_tag')),
                    default => Http::response([], 404),
                },
                default => Http::response([], 404),
            };
        },
    ]);

    $this->artisan('lastfm:sync-weekly-v2', ['user' => 'testuser', '--limit' => 20])
        ->assertSuccessful();

    $testuserCharts = LastFmChart::query()
        ->where('user', 'testuser')
        ->orderBy('play_count_limit')
        ->get();

    expect($testuserCharts)->toHaveCount(2)
        ->and($testuserCharts->pluck('play_count_limit')->all())->toBe([10, 20])
        ->and($testuserCharts->every(fn (LastFmChart $chart): bool => $chart->synced === true))->toBeTrue()
        ->and(LastFmTrackPlaycounts::query()->where('last_fm_chart_id', $testuserCharts[1]->id)->count())->toBe(3);
});

it('handles HTTP 500 and logical API errors resiliently while syncing remaining weeks', function (): void {
    Sleep::fake();
    Log::spy();

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) {
            return match ($request['method']) {
                'user.getinfo' => Http::response(LastFmTestHelper::fixture('user_getinfo')),
                'user.getweeklychartlist' => Http::response(LastFmTestHelper::fixture('user_getweeklychartlist')),
                'user.getweeklytrackchart' => match ((string) $request['from']) {
                    '1704067200' => Http::response(LastFmTestHelper::fixture('error_operation_failed'), 500),
                    '1704672000' => Http::response(LastFmTestHelper::fixture('user_getweeklytrackchart_single')),
                    default => Http::response([], 404),
                },
                'track.getinfo' => Http::response(LastFmTestHelper::fixture('track_getinfo')),
                default => Http::response([], 404),
            };
        },
    ]);

    $this->artisan('lastfm:sync-weekly-v2', ['user' => 'testuser', '--limit' => 1])
        ->assertSuccessful();

    Log::shouldHaveReceived('error')->once();

    $charts = LastFmChart::existingCharts('testuser', 1);

    expect($charts)->toHaveCount(2)
        ->and($charts->get(1704067200)?->synced)->toBeFalse()
        ->and($charts->get(1704672000)?->synced)->toBeTrue()
        ->and(LastFmTrackPlaycounts::query()->where('last_fm_chart_id', $charts->get(1704672000)?->id)->count())->toBe(1);
});

it('renders telemetry statistics when show_logs is enabled', function (): void {
    LastFmTestHelper::configure(['show_logs' => true]);

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) {
            return match ($request['method']) {
                'user.getinfo' => Http::response(LastFmTestHelper::fixture('user_getinfo')),
                'user.getweeklychartlist' => Http::response(LastFmTestHelper::fixture('user_getweeklychartlist_single')),
                'user.getweeklytrackchart' => Http::response(LastFmTestHelper::fixture('user_getweeklytrackchart_single')),
                'track.getinfo' => Http::response(LastFmTestHelper::fixture('track_getinfo')),
                default => Http::response([], 404),
            };
        },
    ]);

    $this->artisan('lastfm:sync-weekly-v2', ['user' => 'testuser', '--limit' => 1])
        ->expectsOutputToContain('Estadísticas')
        ->assertSuccessful();
});
