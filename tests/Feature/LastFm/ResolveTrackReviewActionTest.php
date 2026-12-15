<?php

declare(strict_types=1);

use App\Actions\LastFm\ResolveTrackReviewAction;
use App\Enums\LastFm\CatalogReviewStatus;
use App\Enums\LastFm\ChartPeriod;
use App\Models\LastFmAlbum;
use App\Models\LastFmArtist;
use App\Models\LastFmChart;
use App\Models\LastFmTag;
use App\Models\LastFmTrack;
use App\Models\LastFmTrackPlaycounts;
use App\Models\LastFmTrackReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('approves without collision, creates target artist and album, clears needs_review, and deletes orphaned old album', function (): void {
    $oldArtist = LastFmArtist::query()->create(['name' => 'Radiohead (Live)']);
    $oldAlbum = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $oldArtist->id,
        'name' => 'Unknown Album',
    ]);
    $track = LastFmTrack::query()->create([
        'last_fm_artist_id' => $oldArtist->id,
        'last_fm_album_id' => $oldAlbum->id,
        'name' => 'Creep (Acoustic)',
        'needs_review' => true,
    ]);

    $review = LastFmTrackReview::query()->create([
        'last_fm_track_id' => $track->id,
        'status' => CatalogReviewStatus::Pending,
        'suggested_artist_name' => 'Radiohead',
        'suggested_album_name' => 'Pablo Honey',
        'suggested_track_name' => 'Creep',
        'reason' => 'Normalize artist, album, and track',
        'confidence' => 0.96,
    ]);

    $resolved = app(ResolveTrackReviewAction::class)->approve($review);

    expect($resolved->id)->toBe($track->id)
        ->and($resolved->artist->name)->toBe('Radiohead')
        ->and($resolved->album?->name)->toBe('Pablo Honey')
        ->and($resolved->name)->toBe('Creep')
        ->and($resolved->needs_review)->toBeFalse()
        ->and($review->fresh()?->status)->toBe(CatalogReviewStatus::Approved)
        ->and(LastFmAlbum::query()->find($oldAlbum->id))->toBeNull();
});

it('preserves previous album on approve without collision when other tracks remain on it', function (): void {
    $artist = LastFmArtist::query()->create(['name' => 'Radiohead']);
    $sharedOldAlbum = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $artist->id,
        'name' => 'Pablo Honey (Deluxe Edition)',
    ]);

    $trackToFix = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $sharedOldAlbum->id,
        'name' => 'Creep (Remastered)',
        'needs_review' => true,
    ]);
    $siblingTrack = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $sharedOldAlbum->id,
        'name' => 'You',
        'needs_review' => false,
    ]);

    $review = LastFmTrackReview::query()->create([
        'last_fm_track_id' => $trackToFix->id,
        'status' => CatalogReviewStatus::Pending,
        'suggested_artist_name' => null,
        'suggested_album_name' => 'Pablo Honey',
        'suggested_track_name' => 'Creep',
        'reason' => 'Remove deluxe and remaster tags',
        'confidence' => 0.94,
    ]);

    $resolved = app(ResolveTrackReviewAction::class)->approve($review);

    expect($resolved->id)->toBe($trackToFix->id)
        ->and($resolved->artist->id)->toBe($artist->id)
        ->and($resolved->album?->name)->toBe('Pablo Honey')
        ->and($resolved->name)->toBe('Creep')
        ->and($resolved->needs_review)->toBeFalse()
        ->and(LastFmAlbum::query()->find($sharedOldAlbum->id))->not->toBeNull()
        ->and($siblingTrack->fresh()?->last_fm_album_id)->toBe($sharedOldAlbum->id);
});

it('merges playcounts, tags, and reviews transactionally when approve collides with an existing target track', function (): void {
    $artist = LastFmArtist::query()->create(['name' => 'Radiohead']);

    $targetAlbum = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $artist->id,
        'name' => 'Pablo Honey',
    ]);
    $orphanSourceAlbum = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $artist->id,
        'name' => 'Pablo Honey (Explicit)',
    ]);

    $targetTrack = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $targetAlbum->id,
        'name' => 'Creep',
        'needs_review' => true,
    ]);
    $sourceTrack = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $orphanSourceAlbum->id,
        'name' => 'Creep (Explicit)',
        'needs_review' => true,
    ]);

    // Charts across distinct user, period, and play_count_limit combinations.
    $sharedWeeklyChart = LastFmChart::forChart(1704067200, 1704672000, 20, 'alice', ChartPeriod::Weekly);
    $sharedMonthlyNullTargetRankChart = LastFmChart::forChart(1704067200, 1706745600, 50, 'alice', ChartPeriod::Monthly);
    $sharedWeeklyNullSourceRankChart = LastFmChart::forChart(1704672000, 1705276800, 20, 'bob', ChartPeriod::Weekly);
    $exclusiveSourceChart = LastFmChart::forChart(1705276800, 1705881600, 50, 'bob', ChartPeriod::Monthly);

    LastFmTrackPlaycounts::query()->create([
        'last_fm_chart_id' => $sharedWeeklyChart->id,
        'last_fm_track_id' => $targetTrack->id,
        'playcount' => 12,
        'rank' => 5,
    ]);
    LastFmTrackPlaycounts::query()->create([
        'last_fm_chart_id' => $sharedWeeklyChart->id,
        'last_fm_track_id' => $sourceTrack->id,
        'playcount' => 8,
        'rank' => 2,
    ]);

    LastFmTrackPlaycounts::query()->create([
        'last_fm_chart_id' => $sharedMonthlyNullTargetRankChart->id,
        'last_fm_track_id' => $targetTrack->id,
        'playcount' => 30,
        'rank' => null,
    ]);
    LastFmTrackPlaycounts::query()->create([
        'last_fm_chart_id' => $sharedMonthlyNullTargetRankChart->id,
        'last_fm_track_id' => $sourceTrack->id,
        'playcount' => 15,
        'rank' => 3,
    ]);

    LastFmTrackPlaycounts::query()->create([
        'last_fm_chart_id' => $sharedWeeklyNullSourceRankChart->id,
        'last_fm_track_id' => $targetTrack->id,
        'playcount' => 10,
        'rank' => 4,
    ]);
    LastFmTrackPlaycounts::query()->create([
        'last_fm_chart_id' => $sharedWeeklyNullSourceRankChart->id,
        'last_fm_track_id' => $sourceTrack->id,
        'playcount' => 7,
        'rank' => null,
    ]);

    LastFmTrackPlaycounts::query()->create([
        'last_fm_chart_id' => $exclusiveSourceChart->id,
        'last_fm_track_id' => $sourceTrack->id,
        'playcount' => 19,
        'rank' => 1,
    ]);

    $sharedTag = LastFmTag::query()->create(['name' => 'alternative rock']);
    $sourceOnlyTag = LastFmTag::query()->create(['name' => '90s']);
    $targetTrack->tags()->attach($sharedTag->id);
    $sourceTrack->tags()->attach([$sharedTag->id, $sourceOnlyTag->id]);

    $earlierReview = LastFmTrackReview::query()->create([
        'last_fm_track_id' => $sourceTrack->id,
        'status' => CatalogReviewStatus::Approved,
        'reason' => 'Earlier review on source track',
        'confidence' => 0.7,
    ]);
    $activeReview = LastFmTrackReview::query()->create([
        'last_fm_track_id' => $sourceTrack->id,
        'status' => CatalogReviewStatus::Pending,
        'suggested_artist_name' => 'Radiohead',
        'suggested_album_name' => 'Pablo Honey',
        'suggested_track_name' => 'Creep',
        'reason' => 'Merge explicit duplicate into canonical track',
        'confidence' => 0.98,
    ]);

    $resolved = app(ResolveTrackReviewAction::class)->approve($activeReview);

    expect($resolved->id)->toBe($targetTrack->id)
        ->and($resolved->needs_review)->toBeFalse()
        ->and(LastFmTrack::query()->find($sourceTrack->id))->toBeNull()
        ->and(LastFmAlbum::query()->find($orphanSourceAlbum->id))->toBeNull();

    // Playcounts merged per last_fm_chart_id without altering chart dimensions.
    expect(LastFmTrackPlaycounts::query()->where('last_fm_track_id', $sourceTrack->id)->count())->toBe(0);

    $mergedSharedWeekly = LastFmTrackPlaycounts::query()
        ->where('last_fm_chart_id', $sharedWeeklyChart->id)
        ->where('last_fm_track_id', $targetTrack->id)
        ->firstOrFail();
    $mergedNullTargetRank = LastFmTrackPlaycounts::query()
        ->where('last_fm_chart_id', $sharedMonthlyNullTargetRankChart->id)
        ->where('last_fm_track_id', $targetTrack->id)
        ->firstOrFail();
    $mergedNullSourceRank = LastFmTrackPlaycounts::query()
        ->where('last_fm_chart_id', $sharedWeeklyNullSourceRankChart->id)
        ->where('last_fm_track_id', $targetTrack->id)
        ->firstOrFail();
    $reassignedExclusive = LastFmTrackPlaycounts::query()
        ->where('last_fm_chart_id', $exclusiveSourceChart->id)
        ->where('last_fm_track_id', $targetTrack->id)
        ->firstOrFail();

    expect($mergedSharedWeekly->playcount)->toBe(20)
        ->and($mergedSharedWeekly->rank)->toBe(2)
        ->and($mergedNullTargetRank->playcount)->toBe(45)
        ->and($mergedNullTargetRank->rank)->toBe(3)
        ->and($mergedNullSourceRank->playcount)->toBe(17)
        ->and($mergedNullSourceRank->rank)->toBe(4)
        ->and($reassignedExclusive->playcount)->toBe(19)
        ->and($reassignedExclusive->rank)->toBe(1);

    // Chart dimensions remain strictly intact.
    expect($sharedWeeklyChart->fresh()?->user)->toBe('alice')
        ->and($sharedWeeklyChart->fresh()?->period)->toBe(ChartPeriod::Weekly)
        ->and($sharedWeeklyChart->fresh()?->play_count_limit)->toBe(20)
        ->and($sharedMonthlyNullTargetRankChart->fresh()?->user)->toBe('alice')
        ->and($sharedMonthlyNullTargetRankChart->fresh()?->period)->toBe(ChartPeriod::Monthly)
        ->and($sharedMonthlyNullTargetRankChart->fresh()?->play_count_limit)->toBe(50)
        ->and($sharedWeeklyNullSourceRankChart->fresh()?->user)->toBe('bob')
        ->and($sharedWeeklyNullSourceRankChart->fresh()?->period)->toBe(ChartPeriod::Weekly)
        ->and($sharedWeeklyNullSourceRankChart->fresh()?->play_count_limit)->toBe(20)
        ->and($exclusiveSourceChart->fresh()?->user)->toBe('bob')
        ->and($exclusiveSourceChart->fresh()?->period)->toBe(ChartPeriod::Monthly)
        ->and($exclusiveSourceChart->fresh()?->play_count_limit)->toBe(50);

    // Tags migrated without duplicates and source pivots deleted.
    expect(DB::table('last_fm_tag_last_fm_track')->where('last_fm_track_id', $sourceTrack->id)->count())->toBe(0)
        ->and($targetTrack->tags()->orderBy('name')->pluck('name')->all())->toBe(['90s', 'alternative rock']);

    // Reviews reassigned and active review approved on target track.
    expect($earlierReview->fresh()?->last_fm_track_id)->toBe($targetTrack->id)
        ->and($earlierReview->fresh()?->status)->toBe(CatalogReviewStatus::Approved)
        ->and($activeReview->fresh()?->last_fm_track_id)->toBe($targetTrack->id)
        ->and($activeReview->fresh()?->status)->toBe(CatalogReviewStatus::Approved);
});

it('dismisses a review and clears needs_review without altering track catalog metadata', function (): void {
    $artist = LastFmArtist::query()->create(['name' => 'Radiohead']);
    $album = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $artist->id,
        'name' => 'In Rainbows',
    ]);
    $track = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $album->id,
        'name' => 'Weird Fishes / Arpeggi',
        'needs_review' => true,
    ]);

    $review = LastFmTrackReview::query()->create([
        'last_fm_track_id' => $track->id,
        'status' => CatalogReviewStatus::Pending,
        'suggested_artist_name' => 'Different Artist',
        'suggested_album_name' => 'Different Album',
        'suggested_track_name' => 'Weird Fishes',
        'reason' => 'Slash looked suspicious',
        'confidence' => 0.45,
    ]);

    app(ResolveTrackReviewAction::class)->dismiss($review);

    $freshTrack = $track->fresh(['artist', 'album']);

    expect($review->fresh()?->status)->toBe(CatalogReviewStatus::Dismissed)
        ->and($freshTrack)->not->toBeNull()
        ->and($freshTrack->needs_review)->toBeFalse()
        ->and($freshTrack->artist->name)->toBe('Radiohead')
        ->and($freshTrack->album?->name)->toBe('In Rainbows')
        ->and($freshTrack->name)->toBe('Weird Fishes / Arpeggi');
});
