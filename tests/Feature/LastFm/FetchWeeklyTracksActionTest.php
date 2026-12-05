<?php

declare(strict_types=1);

use App\Actions\LastFm\FetchWeeklyTracksAction;
use App\Models\LastFmChart;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\LastFmTestHelper;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    LastFmTestHelper::resetStaticState();
    LastFmTestHelper::configure();
});

it('filters tracks by rank limit, enriches with track info, and casts playcount and rank to int', function (): void {
    $chart = LastFmChart::forChart('1704067200', '1704672000', 2, 'testuser');

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) {
            return match ($request['method']) {
                'user.getweeklytrackchart' => Http::response(LastFmTestHelper::fixture('user_getweeklytrackchart')),
                'track.getinfo' => match ($request['track']) {
                    'Creep' => Http::response(LastFmTestHelper::fixture('track_getinfo')),
                    'Glory Box' => Http::response(LastFmTestHelper::fixture('track_getinfo_without_album')),
                    default => Http::response([], 404),
                },
                default => Http::response([], 404),
            };
        },
    ]);

    $tracks = FetchWeeklyTracksAction::run('testuser', 2, $chart);

    expect($tracks)->toHaveCount(2);

    $first = $tracks->values()->get(0);
    $second = $tracks->values()->get(1);

    expect($first)->toBe([
        'artist' => 'Radiohead',
        'artist_mbid' => 'a74b1b7f-71a5-4011-9441-d0b5e4122711',
        'track' => 'Creep',
        'track_mbid' => 'd11fcceb-dfc5-4d19-b45d-f4e8f6d3eaa6',
        'playcount' => 14,
        'rank' => 1,
        'album' => 'Pablo Honey',
        'album_mbid' => '6f7d2f0e-4a7e-3c3e-8d9f-1a2b3c4d5e6f',
        'tags' => [
            [
                'name' => 'alternative rock',
                'url' => 'https://www.last.fm/tag/alternative+rock',
            ],
            [
                'name' => '90s',
                'url' => 'https://www.last.fm/tag/90s',
            ],
        ],
    ]);

    expect($second['artist'])->toBe('Portishead')
        ->and($second['track'])->toBe('Glory Box')
        ->and($second['playcount'])->toBe(9)
        ->and($second['rank'])->toBe(2)
        ->and($second['album'])->toBe('Unknown Album')
        ->and($second['album_mbid'])->toBeNull()
        ->and($second['tags'])->toBe([]);

    // Rank 3 (Hyperballad) must be filtered out and never trigger track.getinfo.
    Http::assertSentCount(3);
    Http::assertNotSent(fn (Request $request): bool => $request['method'] === 'track.getinfo' && $request['track'] === 'Hyperballad');
});

it('uses chart from and to unix timestamps when querying weekly tracks', function (): void {
    $chart = LastFmChart::forChart('1704067200', '1704672000', 1, 'testuser');

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) {
            return match ($request['method']) {
                'user.getweeklytrackchart' => Http::response(LastFmTestHelper::fixture('user_getweeklytrackchart')),
                'track.getinfo' => Http::response(LastFmTestHelper::fixture('track_getinfo')),
                default => Http::response([], 404),
            };
        },
    ]);

    FetchWeeklyTracksAction::run('testuser', 1, $chart);

    Http::assertSent(fn (Request $request): bool => $request['method'] === 'user.getweeklytrackchart'
        && $request['user'] === 'testuser'
        && (int) $request['from'] === $chart->from->timestamp
        && (int) $request['to'] === $chart->to->timestamp);
});

it('returns an empty collection for an empty week and never calls track.getinfo', function (): void {
    $chart = LastFmChart::forChart('1704672000', '1705276800', 20, 'testuser');

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::response(LastFmTestHelper::fixture('user_getweeklytrackchart_empty')),
    ]);

    $tracks = FetchWeeklyTracksAction::run('testuser', 20, $chart);

    expect($tracks->isEmpty())->toBeTrue();

    Http::assertSentCount(1);
    Http::assertNotSent(fn (Request $request): bool => $request['method'] === 'track.getinfo');
});
