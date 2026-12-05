<?php

declare(strict_types=1);

use App\Actions\LastFm\PersistWeeklyChartAction;
use App\Models\LastFmAlbum;
use App\Models\LastFmArtist;
use App\Models\LastFmChart;
use App\Models\LastFmTag;
use App\Models\LastFmTrack;
use App\Models\LastFmTrackPlaycounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Support\LastFmTestHelper;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    LastFmTestHelper::resetStaticState();
});

it('persists artist, album, track, tags, pivot records, and playcounts with rank', function (): void {
    $chart = LastFmChart::forChart('1704067200', '1704672000', 20, 'testuser');

    $tracks = Collection::make([
        [
            'artist' => 'Radiohead',
            'artist_mbid' => 'a74b1b7f-71a5-4011-9441-d0b5e4122711',
            'track' => 'Creep',
            'track_mbid' => 'd11fcceb-dfc5-4d19-b45d-f4e8f6d3eaa6',
            'playcount' => 14,
            'rank' => 1,
            'album' => 'Pablo Honey',
            'album_mbid' => '6f7d2f0e-4a7e-3c3e-8d9f-1a2b3c4d5e6f',
            'tags' => [
                ['name' => 'alternative rock'],
                ['name' => '90s'],
            ],
        ],
    ]);

    PersistWeeklyChartAction::run($chart, $tracks);

    $artist = LastFmArtist::query()->where('name', 'Radiohead')->first();
    $album = LastFmAlbum::query()->where('name', 'Pablo Honey')->first();
    $track = LastFmTrack::query()->where('name', 'Creep')->first();
    $playcount = LastFmTrackPlaycounts::query()
        ->where('last_fm_chart_id', $chart->id)
        ->where('last_fm_track_id', $track?->id)
        ->first();

    expect($artist)->not->toBeNull()
        ->and($artist?->mbid)->toBe('a74b1b7f-71a5-4011-9441-d0b5e4122711')
        ->and($album)->not->toBeNull()
        ->and($album?->last_fm_artist_id)->toBe($artist?->id)
        ->and($album?->mbid)->toBe('6f7d2f0e-4a7e-3c3e-8d9f-1a2b3c4d5e6f')
        ->and($track)->not->toBeNull()
        ->and($track?->last_fm_artist_id)->toBe($artist?->id)
        ->and($track?->last_fm_album_id)->toBe($album?->id)
        ->and($playcount)->not->toBeNull()
        ->and($playcount?->playcount)->toBe(14)
        ->and($playcount?->rank)->toBe(1)
        ->and(LastFmTag::query()->pluck('name')->sort()->values()->all())->toBe(['90s', 'alternative rock'])
        ->and(DB::table('last_fm_tag_last_fm_track')->count())->toBe(2);
});

it('is idempotent and updates playcount and rank via upsert without duplicating entities or pivot rows', function (): void {
    $chart = LastFmChart::forChart('1704067200', '1704672000', 20, 'testuser');

    $initialTracks = Collection::make([
        [
            'artist' => 'Radiohead',
            'artist_mbid' => 'a74b1b7f-71a5-4011-9441-d0b5e4122711',
            'track' => 'Creep',
            'track_mbid' => 'd11fcceb-dfc5-4d19-b45d-f4e8f6d3eaa6',
            'playcount' => 14,
            'rank' => 2,
            'album' => 'Pablo Honey',
            'album_mbid' => '6f7d2f0e-4a7e-3c3e-8d9f-1a2b3c4d5e6f',
            'tags' => [
                ['name' => 'alternative rock'],
                ['name' => '90s'],
            ],
        ],
    ]);

    PersistWeeklyChartAction::run($chart, $initialTracks);

    // Reset static maps to verify database-level idempotency (firstOrCreate, insertOrIgnore, upsert).
    LastFmTestHelper::resetPersistState();

    $updatedTracks = Collection::make([
        [
            'artist' => 'Radiohead',
            'artist_mbid' => 'a74b1b7f-71a5-4011-9441-d0b5e4122711',
            'track' => 'Creep',
            'track_mbid' => 'd11fcceb-dfc5-4d19-b45d-f4e8f6d3eaa6',
            'playcount' => 22,
            'rank' => 1,
            'album' => 'Pablo Honey',
            'album_mbid' => '6f7d2f0e-4a7e-3c3e-8d9f-1a2b3c4d5e6f',
            'tags' => [
                ['name' => 'alternative rock'],
                ['name' => '90s'],
            ],
        ],
    ]);

    PersistWeeklyChartAction::run($chart, $updatedTracks);

    expect(LastFmArtist::query()->count())->toBe(1)
        ->and(LastFmAlbum::query()->count())->toBe(1)
        ->and(LastFmTrack::query()->count())->toBe(1)
        ->and(LastFmTag::query()->count())->toBe(2)
        ->and(DB::table('last_fm_tag_last_fm_track')->count())->toBe(2)
        ->and(LastFmTrackPlaycounts::query()->count())->toBe(1);

    $playcount = LastFmTrackPlaycounts::query()->first();

    expect($playcount?->playcount)->toBe(22)
        ->and($playcount?->rank)->toBe(1);
});

it('handles an empty track collection without inserting rows or failing', function (): void {
    $chart = LastFmChart::forChart('1704067200', '1704672000', 20, 'testuser');

    PersistWeeklyChartAction::run($chart, Collection::make());

    expect(LastFmArtist::query()->count())->toBe(0)
        ->and(LastFmAlbum::query()->count())->toBe(0)
        ->and(LastFmTrack::query()->count())->toBe(0)
        ->and(LastFmTag::query()->count())->toBe(0)
        ->and(DB::table('last_fm_tag_last_fm_track')->count())->toBe(0)
        ->and(LastFmTrackPlaycounts::query()->count())->toBe(0);
});

it('persists tracks without tags and creates no pivot rows', function (): void {
    $chart = LastFmChart::forChart('1704067200', '1704672000', 20, 'testuser');

    $tracks = Collection::make([
        [
            'artist' => 'Portishead',
            'artist_mbid' => '8f6bd1e4-fbe1-4f50-aa9b-94c450ec0f11',
            'track' => 'Glory Box',
            'track_mbid' => 'b908f90f-4f51-4e7b-8a0f-6e7b8f0a21c1',
            'playcount' => 9,
            'rank' => 1,
            'album' => 'Unknown Album',
            'album_mbid' => null,
            'tags' => [],
        ],
    ]);

    PersistWeeklyChartAction::run($chart, $tracks);

    expect(LastFmArtist::query()->count())->toBe(1)
        ->and(LastFmAlbum::query()->where('name', 'Unknown Album')->count())->toBe(1)
        ->and(LastFmTrack::query()->count())->toBe(1)
        ->and(LastFmTag::query()->count())->toBe(0)
        ->and(DB::table('last_fm_tag_last_fm_track')->count())->toBe(0)
        ->and(LastFmTrackPlaycounts::query()->count())->toBe(1);
});

it('reuses master entities across different charts and creates separate playcounts per chart', function (): void {
    $firstChart = LastFmChart::forChart('1704067200', '1704672000', 20, 'testuser');
    $secondChart = LastFmChart::forChart('1704672000', '1705276800', 20, 'testuser');

    $baseTrack = [
        'artist' => 'Radiohead',
        'artist_mbid' => 'a74b1b7f-71a5-4011-9441-d0b5e4122711',
        'track' => 'Creep',
        'track_mbid' => 'd11fcceb-dfc5-4d19-b45d-f4e8f6d3eaa6',
        'album' => 'Pablo Honey',
        'album_mbid' => '6f7d2f0e-4a7e-3c3e-8d9f-1a2b3c4d5e6f',
        'tags' => [
            ['name' => 'alternative rock'],
        ],
    ];

    PersistWeeklyChartAction::run($firstChart, Collection::make([
        [...$baseTrack, 'playcount' => 14, 'rank' => 1],
    ]));

    PersistWeeklyChartAction::run($secondChart, Collection::make([
        [...$baseTrack, 'playcount' => 6, 'rank' => 3],
    ]));

    expect(LastFmArtist::query()->count())->toBe(1)
        ->and(LastFmAlbum::query()->count())->toBe(1)
        ->and(LastFmTrack::query()->count())->toBe(1)
        ->and(LastFmTag::query()->count())->toBe(1)
        ->and(DB::table('last_fm_tag_last_fm_track')->count())->toBe(1)
        ->and(LastFmTrackPlaycounts::query()->count())->toBe(2);

    $firstPlaycount = LastFmTrackPlaycounts::query()->where('last_fm_chart_id', $firstChart->id)->first();
    $secondPlaycount = LastFmTrackPlaycounts::query()->where('last_fm_chart_id', $secondChart->id)->first();

    expect($firstPlaycount?->playcount)->toBe(14)
        ->and($firstPlaycount?->rank)->toBe(1)
        ->and($secondPlaycount?->playcount)->toBe(6)
        ->and($secondPlaycount?->rank)->toBe(3)
        ->and($firstPlaycount?->last_fm_track_id)->toBe($secondPlaycount?->last_fm_track_id);
});
