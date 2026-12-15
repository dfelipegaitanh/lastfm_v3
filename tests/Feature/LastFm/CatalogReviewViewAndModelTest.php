<?php

declare(strict_types=1);

use App\Data\LastFm\CatalogAuditSummaryData;
use App\Data\LastFm\CatalogReviewCandidateData;
use App\Enums\LastFm\CatalogReviewStatus;
use App\Models\LastFmAlbum;
use App\Models\LastFmArtist;
use App\Models\LastFmChart;
use App\Models\LastFmTag;
use App\Models\LastFmTrack;
use App\Models\LastFmTrackPlaycounts;
use App\Models\LastFmTrackReview;
use App\Models\User;
use Database\Seeders\ResetLastFm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('casts LastFmTrackReview attributes, resolves track relation, and hides timestamps in toArray', function (): void {
    $artist = LastFmArtist::query()->create(['name' => 'Radiohead', 'mbid' => null]);
    $album = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $artist->id,
        'name' => 'Pablo Honey',
        'mbid' => null,
    ]);
    $track = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $album->id,
        'name' => 'Creep (Explicit)',
        'mbid' => null,
        'needs_review' => true,
    ]);

    $review = LastFmTrackReview::query()->create([
        'last_fm_track_id' => $track->id,
        'status' => 'pending',
        'suggested_artist_name' => 'Radiohead',
        'suggested_album_name' => 'Pablo Honey',
        'suggested_track_name' => 'Creep',
        'reason' => 'Remove explicit tag',
        'confidence' => '0.925',
        'deezer_track_id' => '138545995',
        'deezer_artist_name' => 'Radiohead',
        'deezer_album_name' => 'Pablo Honey',
        'deezer_track_title' => 'Creep',
        'deezer_verified' => 1,
    ]);

    $fresh = $review->fresh();

    expect($fresh)->not->toBeNull()
        ->and($fresh->status)->toBe(CatalogReviewStatus::Pending)
        ->and($fresh->confidence)->toBeFloat()->toBe(0.925)
        ->and($fresh->deezer_verified)->toBeBool()->toBeTrue()
        ->and($fresh->deezer_track_id)->toBeInt()->toBe(138545995)
        ->and($fresh->track()->first()?->id)->toBe($track->id)
        ->and($track->reviews()->pluck('id')->all())->toBe([$fresh->id]);

    $serialized = $fresh->toArray();

    expect($serialized)->not->toHaveKey('created_at')
        ->and($serialized)->not->toHaveKey('updated_at')
        ->and($serialized['status'])->toBe('pending');
});

it('maps CatalogReviewCandidateData fromRow and instantiates CatalogAuditSummaryData', function (): void {
    $candidateWithSpacesAlbum = CatalogReviewCandidateData::fromRow((object) [
        'track_id' => '42',
        'artist_id' => '7',
        'artist_name' => 'Daft Punk',
        'album_id' => null,
        'album_name' => '   ',
        'track_name' => 'One More Time (Club Mix)',
        'needs_review' => 1,
    ]);

    $candidateWithEmptyAlbum = CatalogReviewCandidateData::fromRow((object) [
        'track_id' => 43,
        'artist_id' => 8,
        'artist_name' => 'Portishead',
        'album_id' => '15',
        'album_name' => '',
        'track_name' => 'Glory Box',
        'needs_review' => 0,
    ]);

    $summary = new CatalogAuditSummaryData(
        candidatesInspected: 25,
        skippedByDeezer: 10,
        sentToGemini: 15,
        keptByGemini: 6,
        reviewsCreated: 6,
        deezerVerifiedCount: 5,
        dryRun: false,
    );

    expect($candidateWithSpacesAlbum->trackId)->toBe(42)
        ->and($candidateWithSpacesAlbum->artistId)->toBe(7)
        ->and($candidateWithSpacesAlbum->albumId)->toBeNull()
        ->and($candidateWithSpacesAlbum->albumName)->toBeNull()
        ->and($candidateWithSpacesAlbum->trackName)->toBe('One More Time (Club Mix)')
        ->and($candidateWithSpacesAlbum->needsReview)->toBeTrue()
        ->and($candidateWithEmptyAlbum->albumId)->toBe(15)
        ->and($candidateWithEmptyAlbum->albumName)->toBeNull()
        ->and($candidateWithEmptyAlbum->needsReview)->toBeFalse()
        ->and($summary->candidatesInspected)->toBe(25)
        ->and($summary->skippedByDeezer)->toBe(10)
        ->and($summary->sentToGemini)->toBe(15)
        ->and($summary->keptByGemini)->toBe(6)
        ->and($summary->reviewsCreated)->toBe(6)
        ->and($summary->deezerVerifiedCount)->toBe(5)
        ->and($summary->dryRun)->toBeFalse();
});

it('filters catalog review candidates accurately in last_fm_catalog_review_candidates view', function (): void {
    $artist = LastFmArtist::query()->create(['name' => 'Radiohead', 'mbid' => null]);

    $cleanAlbum = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $artist->id,
        'name' => 'Pablo Honey',
        'mbid' => null,
    ]);
    $parenOpenAlbum = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $artist->id,
        'name' => 'OK Computer (Deluxe',
        'mbid' => null,
    ]);
    $parenCloseAlbum = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $artist->id,
        'name' => 'The Bends Remaster)',
        'mbid' => null,
    ]);
    $bracketOpenAlbum = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $artist->id,
        'name' => 'In Rainbows [Disc 1',
        'mbid' => null,
    ]);
    $bracketCloseAlbum = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $artist->id,
        'name' => 'Kid A Bonus]',
        'mbid' => null,
    ]);

    $needsReviewTrack = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $cleanAlbum->id,
        'name' => 'Clean Title With Flag',
        'needs_review' => true,
    ]);
    $trackParenOpen = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $cleanAlbum->id,
        'name' => 'Creep (Live',
        'needs_review' => false,
    ]);
    $trackParenClose = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $cleanAlbum->id,
        'name' => 'Creep Live)',
        'needs_review' => false,
    ]);
    $trackBracketOpen = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $cleanAlbum->id,
        'name' => 'Creep [Remix',
        'needs_review' => false,
    ]);
    $trackBracketClose = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $cleanAlbum->id,
        'name' => 'Creep Remix]',
        'needs_review' => false,
    ]);
    $albumParenOpenTrack = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $parenOpenAlbum->id,
        'name' => 'Airbag',
        'needs_review' => false,
    ]);
    $albumParenCloseTrack = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $parenCloseAlbum->id,
        'name' => 'Planet Telex',
        'needs_review' => false,
    ]);
    $albumBracketOpenTrack = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $bracketOpenAlbum->id,
        'name' => '15 Step',
        'needs_review' => false,
    ]);
    $albumBracketCloseTrack = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $bracketCloseAlbum->id,
        'name' => 'Everything In Its Right Place',
        'needs_review' => false,
    ]);

    // Clean track must be excluded.
    $cleanTrack = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $cleanAlbum->id,
        'name' => 'Anyone Can Play Guitar',
        'needs_review' => false,
    ]);

    // Pending and dismissed reviews exclude matching tracks.
    $pendingTrack = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $cleanAlbum->id,
        'name' => 'Creep (Pending)',
        'needs_review' => true,
    ]);
    LastFmTrackReview::query()->create([
        'last_fm_track_id' => $pendingTrack->id,
        'status' => CatalogReviewStatus::Pending,
        'reason' => 'Pending check',
        'confidence' => 0.8,
    ]);

    $dismissedTrack = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $cleanAlbum->id,
        'name' => 'Creep (Dismissed)',
        'needs_review' => false,
    ]);
    LastFmTrackReview::query()->create([
        'last_fm_track_id' => $dismissedTrack->id,
        'status' => CatalogReviewStatus::Dismissed,
        'reason' => 'False positive',
        'confidence' => 0.4,
    ]);

    // Approved review keeps track eligible ONLY if it still meets view criteria.
    $approvedStillDirtyTrack = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $cleanAlbum->id,
        'name' => 'Creep (Still Dirty)',
        'needs_review' => false,
    ]);
    LastFmTrackReview::query()->create([
        'last_fm_track_id' => $approvedStillDirtyTrack->id,
        'status' => CatalogReviewStatus::Approved,
        'reason' => 'Previous approval',
        'confidence' => 0.9,
    ]);

    $approvedNowCleanTrack = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $cleanAlbum->id,
        'name' => 'Blow Out',
        'needs_review' => false,
    ]);
    LastFmTrackReview::query()->create([
        'last_fm_track_id' => $approvedNowCleanTrack->id,
        'status' => CatalogReviewStatus::Approved,
        'reason' => 'Cleaned earlier',
        'confidence' => 0.95,
    ]);

    $rows = DB::table('last_fm_catalog_review_candidates')
        ->orderBy('track_id')
        ->get();

    $candidateIds = $rows->pluck('track_id')->map(static fn (mixed $id): int => (int) $id)->all();

    expect($candidateIds)->toBe([
        $needsReviewTrack->id,
        $trackParenOpen->id,
        $trackParenClose->id,
        $trackBracketOpen->id,
        $trackBracketClose->id,
        $albumParenOpenTrack->id,
        $albumParenCloseTrack->id,
        $albumBracketOpenTrack->id,
        $albumBracketCloseTrack->id,
        $approvedStillDirtyTrack->id,
    ])
        ->and($candidateIds)->not->toContain($cleanTrack->id)
        ->and($candidateIds)->not->toContain($pendingTrack->id)
        ->and($candidateIds)->not->toContain($dismissedTrack->id)
        ->and($candidateIds)->not->toContain($approvedNowCleanTrack->id);

    $firstCandidate = CatalogReviewCandidateData::fromRow($rows->first());
    expect($firstCandidate->trackId)->toBe($needsReviewTrack->id)
        ->and($firstCandidate->artistName)->toBe('Radiohead')
        ->and($firstCandidate->albumName)->toBe('Pablo Honey')
        ->and($firstCandidate->needsReview)->toBeTrue();
});

it('truncates all 8 last_fm tables including reviews in ResetLastFm without deleting users', function (): void {
    $user = User::factory()->create(['email' => 'keep@example.com']);
    $chart = LastFmChart::forChart(1704067200, 1704672000, 20, 'testuser');
    $artist = LastFmArtist::query()->create(['name' => 'Radiohead']);
    $album = LastFmAlbum::query()->create(['last_fm_artist_id' => $artist->id, 'name' => 'Pablo Honey']);
    $track = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $album->id,
        'name' => 'Creep',
    ]);
    LastFmTrackPlaycounts::query()->create([
        'last_fm_chart_id' => $chart->id,
        'last_fm_track_id' => $track->id,
        'playcount' => 10,
        'rank' => 1,
    ]);
    $tag = LastFmTag::query()->create(['name' => 'rock']);
    $track->tags()->attach($tag->id);
    LastFmTrackReview::query()->create([
        'last_fm_track_id' => $track->id,
        'status' => CatalogReviewStatus::Pending,
        'reason' => 'Test review',
        'confidence' => 0.75,
    ]);

    app(ResetLastFm::class)->run();

    expect(LastFmChart::query()->count())->toBe(0)
        ->and(LastFmArtist::query()->count())->toBe(0)
        ->and(LastFmTrack::query()->count())->toBe(0)
        ->and(LastFmTrackPlaycounts::query()->count())->toBe(0)
        ->and(LastFmTrackReview::query()->count())->toBe(0)
        ->and(LastFmAlbum::query()->count())->toBe(0)
        ->and(LastFmTag::query()->count())->toBe(0)
        ->and(DB::table('last_fm_tag_last_fm_track')->count())->toBe(0)
        ->and(User::query()->count())->toBe(1)
        ->and(User::query()->first()?->id)->toBe($user->id);
});
