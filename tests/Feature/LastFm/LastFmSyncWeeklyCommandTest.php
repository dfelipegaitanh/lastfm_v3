<?php

declare(strict_types=1);

use App\Models\LastFmAlbum;
use App\Models\LastFmArtist;
use App\Models\LastFmChart;
use App\Models\LastFmTag;
use App\Models\LastFmTrack;
use App\Models\LastFmTrackPlaycounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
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

it('syncs eligible weeks after user registration, respects user and limit options, and persists all entities', function (): void {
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

    $this->artisan('lastfm:sync-weekly', ['user' => 'customuser', '--limit' => 2])
        ->expectsOutputToContain('Sincronizando Last.fm para el usuario: customuser')
        ->expectsOutputToContain('Semana sin canciones:')
        ->expectsOutputToContain('Tiempo total:')
        ->assertSuccessful();

    // Chart before registered.unixtime (1702857600 -> 1703462400) must be ignored.
    $charts = LastFmChart::query()->orderBy('from')->get();

    expect($charts)->toHaveCount(2)
        ->and($charts->pluck('user')->unique()->all())->toBe(['customuser'])
        ->and($charts->pluck('play_count_limit')->unique()->all())->toBe([2])
        ->and($charts->every(fn (LastFmChart $chart): bool => (bool) $chart->synced))->toBeTrue()
        ->and($charts->map(fn (LastFmChart $chart): int => $chart->from->timestamp)->all())->toBe([1704067200, 1704672000]);

    // Rank 3 track must be excluded by --limit=2.
    expect(LastFmArtist::query()->pluck('name')->sort()->values()->all())->toBe(['Portishead', 'Radiohead'])
        ->and(LastFmAlbum::query()->pluck('name')->sort()->values()->all())->toBe(['Pablo Honey', 'Unknown Album'])
        ->and(LastFmTrack::query()->pluck('name')->sort()->values()->all())->toBe(['Creep', 'Glory Box'])
        ->and(LastFmTag::query()->pluck('name')->sort()->values()->all())->toBe(['90s', 'alternative rock'])
        ->and(DB::table('last_fm_tag_last_fm_track')->count())->toBe(2)
        ->and(LastFmTrackPlaycounts::query()->count())->toBe(2);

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

    $this->artisan('lastfm:sync-weekly')
        ->expectsOutputToContain('Sincronizando Last.fm para el usuario: configureduser')
        ->assertSuccessful();

    $chart = LastFmChart::query()->first();

    expect($chart)->not->toBeNull()
        ->and($chart?->user)->toBe('configureduser')
        ->and($chart?->play_count_limit)->toBe(1)
        ->and(LastFmTrackPlaycounts::query()->count())->toBe(1);
});

it('outputs an error and performs no HTTP calls when no user is provided or configured', function (): void {
    LastFmTestHelper::configure(['user' => null]);

    Http::fake();

    $this->artisan('lastfm:sync-weekly')
        ->expectsOutput('No se especificó un usuario')
        ->assertSuccessful();

    Http::assertNothingSent();
    expect(LastFmChart::query()->count())->toBe(0);
});

it('skips weeks that are already synced for the same user and limit without re-fetching tracks', function (): void {
    $existingChart = LastFmChart::forChart('1704067200', '1704672000', 10, 'testuser');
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

    $this->artisan('lastfm:sync-weekly', ['user' => 'testuser', '--limit' => 10])
        ->expectsOutputToContain('Semana ya sincronizada:')
        ->assertSuccessful();

    Http::assertNotSent(fn (Request $request): bool => $request['method'] === 'user.getweeklytrackchart');
    Http::assertNotSent(fn (Request $request): bool => $request['method'] === 'track.getinfo');
});

it('syncs the same week independently when play_count_limit differs', function (): void {
    $limitTenChart = LastFmChart::forChart('1704067200', '1704672000', 10, 'testuser');
    $limitTenChart->markAsSynced();

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) {
            return match ($request['method']) {
                'user.getinfo' => Http::response(LastFmTestHelper::fixture('user_getinfo')),
                'user.getweeklychartlist' => Http::response(LastFmTestHelper::fixture('user_getweeklychartlist_single')),
                'user.getweeklytrackchart' => Http::response(LastFmTestHelper::fixture('user_getweeklytrackchart')),
                'track.getinfo' => match ($request['track']) {
                    'Creep' => Http::response(LastFmTestHelper::fixture('track_getinfo')),
                    'Glory Box' => Http::response(LastFmTestHelper::fixture('track_getinfo_without_album')),
                    'Hyperballad' => Http::response(LastFmTestHelper::fixture('track_getinfo_without_album')),
                    default => Http::response([], 404),
                },
                default => Http::response([], 404),
            };
        },
    ]);

    $this->artisan('lastfm:sync-weekly', ['user' => 'testuser', '--limit' => 20])
        ->assertSuccessful();

    $charts = LastFmChart::query()
        ->where('user', 'testuser')
        ->orderBy('play_count_limit')
        ->get();

    expect($charts)->toHaveCount(2)
        ->and($charts->pluck('play_count_limit')->all())->toBe([10, 20])
        ->and($charts->every(fn (LastFmChart $chart): bool => (bool) $chart->synced))->toBeTrue()
        ->and(LastFmTrackPlaycounts::query()->where('last_fm_chart_id', $charts[1]->id)->count())->toBe(3);
});

it('logs HTTP errors, leaves the failing week unsynced, and continues syncing remaining weeks', function (): void {
    Sleep::fake();
    Log::spy();

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) {
            return match ($request['method']) {
                'user.getinfo' => Http::response(LastFmTestHelper::fixture('user_getinfo')),
                'user.getweeklychartlist' => Http::response(LastFmTestHelper::fixture('user_getweeklychartlist')),
                'user.getweeklytrackchart' => match ((string) $request['from']) {
                    '1704067200' => Http::response(LastFmTestHelper::fixture('error_operation_failed'), 500),
                    '1704672000' => Http::response(LastFmTestHelper::fixture('user_getweeklytrackchart')),
                    default => Http::response([], 404),
                },
                'track.getinfo' => Http::response(LastFmTestHelper::fixture('track_getinfo')),
                default => Http::response([], 404),
            };
        },
    ]);

    $this->artisan('lastfm:sync-weekly', ['user' => 'testuser', '--limit' => 1])
        ->expectsOutputToContain('Error al sincronizar semana:')
        ->assertSuccessful();

    Log::shouldHaveReceived('error')->once();

    $charts = LastFmChart::existingCharts('testuser', 1);

    expect($charts)->toHaveCount(2)
        ->and((bool) $charts->get(1704067200)?->synced)->toBeFalse()
        ->and((bool) $charts->get(1704672000)?->synced)->toBeTrue()
        ->and(LastFmTrackPlaycounts::query()->where('last_fm_chart_id', $charts->get(1704672000)?->id)->count())->toBe(1);
});

it('renders API and DB telemetry statistics when show_logs is enabled', function (): void {
    LastFmTestHelper::configure(['show_logs' => true]);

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

    $this->artisan('lastfm:sync-weekly', ['user' => 'testuser', '--limit' => 1])
        ->expectsOutputToContain('Estadísticas:')
        ->assertSuccessful();
});
