<?php

declare(strict_types=1);

use App\Models\LastFmAlbum;
use App\Models\LastFmArtist;
use App\Models\LastFmChart;
use App\Models\LastFmTag;
use App\Models\LastFmTrack;
use App\Models\LastFmTrackPlaycounts;
use App\Models\User;
use Database\Seeders\ResetLastFm;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\LastFmTestHelper;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    LastFmTestHelper::resetStaticState();
});

it('isolates existingCharts strictly by user and play_count_limit and keys by from timestamp', function (): void {
    $matchingFirst = LastFmChart::forChart('1704067200', '1704672000', 20, 'alice');
    $matchingSecond = LastFmChart::forChart('1704672000', '1705276800', 20, 'alice');
    LastFmChart::forChart('1704067200', '1704672000', 10, 'alice');
    LastFmChart::forChart('1704067200', '1704672000', 20, 'bob');

    $existing = LastFmChart::existingCharts('alice', 20);

    expect($existing)->toHaveCount(2)
        ->and($existing->keys()->all())->toBe([1704067200, 1704672000])
        ->and($existing->get(1704067200)?->id)->toBe($matchingFirst->id)
        ->and($existing->get(1704672000)?->id)->toBe($matchingSecond->id);
});

it('creates charts from unix timestamps with forChart and persists synced state with markAsSynced', function (): void {
    $chart = LastFmChart::forChart('1704067200', '1704672000', 20, 'testuser');

    expect($chart->from->timestamp)->toBe(1704067200)
        ->and($chart->to->timestamp)->toBe(1704672000)
        ->and($chart->user)->toBe('testuser')
        ->and($chart->play_count_limit)->toBe(20)
        ->and((bool) $chart->fresh()->synced)->toBeFalse();

    $chart->markAsSynced();

    expect((bool) $chart->fresh()->synced)->toBeTrue();
});

it('enforces uniqueness on user, from, and play_count_limit while allowing different limits or users', function (): void {
    LastFmChart::forChart('1704067200', '1704672000', 20, 'alice');

    // Different play_count_limit for same user and week is allowed.
    $differentLimit = LastFmChart::forChart('1704067200', '1704672000', 10, 'alice');
    // Different user for same week and limit is allowed.
    $differentUser = LastFmChart::forChart('1704067200', '1704672000', 20, 'bob');

    expect($differentLimit->exists)->toBeTrue()
        ->and($differentUser->exists)->toBeTrue()
        ->and(LastFmChart::query()->count())->toBe(3);

    // Exact duplicate (user, from, play_count_limit) violates lfm_charts_user_from_limit_unique.
    expect(fn (): LastFmChart => LastFmChart::forChart('1704067200', '1704672000', 20, 'alice'))
        ->toThrow(QueryException::class);
});

it('truncates all 7 last_fm tables while preserving users when running ResetLastFm seeder', function (): void {
    $user = User::factory()->create();
    $chart = LastFmChart::forChart('1704067200', '1704672000', 20, 'testuser');

    $artist = LastFmArtist::query()->create([
        'name' => 'Radiohead',
        'mbid' => 'a74b1b7f-71a5-4011-9441-d0b5e4122711',
    ]);
    $album = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $artist->id,
        'name' => 'Pablo Honey',
        'mbid' => '6f7d2f0e-4a7e-3c3e-8d9f-1a2b3c4d5e6f',
    ]);
    $track = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $album->id,
        'name' => 'Creep',
        'mbid' => 'd11fcceb-dfc5-4d19-b45d-f4e8f6d3eaa6',
    ]);
    $tag = LastFmTag::query()->create([
        'name' => 'alternative rock',
    ]);
    $track->tags()->attach($tag->id);
    LastFmTrackPlaycounts::query()->create([
        'last_fm_chart_id' => $chart->id,
        'last_fm_track_id' => $track->id,
        'playcount' => 14,
        'rank' => 1,
    ]);

    expect(LastFmChart::query()->count())->toBe(1)
        ->and(LastFmArtist::query()->count())->toBe(1)
        ->and(LastFmAlbum::query()->count())->toBe(1)
        ->and(LastFmTrack::query()->count())->toBe(1)
        ->and(LastFmTrackPlaycounts::query()->count())->toBe(1)
        ->and(LastFmTag::query()->count())->toBe(1)
        ->and(DB::table('last_fm_tag_last_fm_track')->count())->toBe(1)
        ->and(User::query()->count())->toBe(1);

    (new ResetLastFm)->run();

    expect(LastFmChart::query()->count())->toBe(0)
        ->and(LastFmArtist::query()->count())->toBe(0)
        ->and(LastFmAlbum::query()->count())->toBe(0)
        ->and(LastFmTrack::query()->count())->toBe(0)
        ->and(LastFmTrackPlaycounts::query()->count())->toBe(0)
        ->and(LastFmTag::query()->count())->toBe(0)
        ->and(DB::table('last_fm_tag_last_fm_track')->count())->toBe(0)
        ->and(User::query()->whereKey($user->id)->exists())->toBeTrue();
});
