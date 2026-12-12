<?php

declare(strict_types=1);

use App\Enums\LastFm\ChartPeriod;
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

it('isolates existingCharts strictly by user, play_count_limit, and period and keys by from timestamp', function (): void {
    $matchingFirst = LastFmChart::forChart('1704067200', '1704672000', 20, 'alice');
    $matchingSecond = LastFmChart::forChart('1704672000', '1705276800', 20, 'alice', ChartPeriod::Weekly);
    $monthlySameWindow = LastFmChart::forChart('1704067200', '1706745600', 20, 'alice', ChartPeriod::Monthly);
    LastFmChart::forChart('1704067200', '1704672000', 10, 'alice');
    LastFmChart::forChart('1704067200', '1704672000', 20, 'bob');

    $existingDefaultWeekly = LastFmChart::existingCharts('alice', 20);
    $existingMonthly = LastFmChart::existingCharts('alice', 20, ChartPeriod::Monthly);

    expect($existingDefaultWeekly)->toHaveCount(2)
        ->and($existingDefaultWeekly->keys()->all())->toBe([1704067200, 1704672000])
        ->and($existingDefaultWeekly->get(1704067200)?->id)->toBe($matchingFirst->id)
        ->and($existingDefaultWeekly->get(1704067200)?->period)->toBe(ChartPeriod::Weekly)
        ->and($existingDefaultWeekly->get(1704672000)?->id)->toBe($matchingSecond->id)
        ->and($existingMonthly)->toHaveCount(1)
        ->and($existingMonthly->keys()->all())->toBe([1704067200])
        ->and($existingMonthly->get(1704067200)?->id)->toBe($monthlySameWindow->id)
        ->and($existingMonthly->get(1704067200)?->period)->toBe(ChartPeriod::Monthly);
});

it('creates charts from unix timestamps with forChart defaulting to weekly period and persists synced state with markAsSynced', function (): void {
    $chart = LastFmChart::forChart('1704067200', '1704672000', 20, 'testuser');

    expect($chart->from->timestamp)->toBe(1704067200)
        ->and($chart->to->timestamp)->toBe(1704672000)
        ->and($chart->user)->toBe('testuser')
        ->and($chart->play_count_limit)->toBe(20)
        ->and($chart->period)->toBe(ChartPeriod::Weekly)
        ->and($chart->fresh()->period)->toBe(ChartPeriod::Weekly)
        ->and((bool) $chart->fresh()->synced)->toBeFalse();

    $chart->markAsSynced();

    expect((bool) $chart->fresh()->synced)->toBeTrue();
});

it('enforces uniqueness on user, period, from, and play_count_limit while allowing different periods, limits, or users', function (): void {
    LastFmChart::forChart('1704067200', '1704672000', 20, 'alice', ChartPeriod::Weekly);

    // Different period for same user, from, and play_count_limit is allowed.
    $differentPeriod = LastFmChart::forChart('1704067200', '1706745600', 20, 'alice', ChartPeriod::Monthly);
    // Different play_count_limit for same user, period, and week is allowed.
    $differentLimit = LastFmChart::forChart('1704067200', '1704672000', 10, 'alice', ChartPeriod::Weekly);
    // Different user for same period, week, and limit is allowed.
    $differentUser = LastFmChart::forChart('1704067200', '1704672000', 20, 'bob', ChartPeriod::Weekly);

    expect($differentPeriod->exists)->toBeTrue()
        ->and($differentPeriod->period)->toBe(ChartPeriod::Monthly)
        ->and($differentLimit->exists)->toBeTrue()
        ->and($differentUser->exists)->toBeTrue()
        ->and(LastFmChart::query()->count())->toBe(4);

    // Exact duplicate (user, period, from, play_count_limit) violates lfm_charts_user_period_from_limit_unique.
    expect(fn (): LastFmChart => LastFmChart::forChart('1704067200', '1704672000', 20, 'alice', ChartPeriod::Weekly))
        ->toThrow(QueryException::class)
        ->and(fn (): LastFmChart => LastFmChart::forChart('1704067200', '1706745600', 20, 'alice', ChartPeriod::Monthly))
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
