<?php

declare(strict_types=1);

use App\Models\LastFmAlbum;
use App\Models\LastFmArtist;
use App\Models\LastFmChart;
use App\Models\LastFmTag;
use App\Models\LastFmTrack;
use App\Models\LastFmTrackPlaycounts;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('casts LastFmChart synced strictly as boolean and resolves tracks and trackPlaycounts relations', function (): void {
    $chart = LastFmChart::forChart(1704067200, 1704672000, 20, 'testuser');

    expect($chart->fresh()->synced)->toBeFalse();

    $chart->markAsSynced();

    expect($chart->fresh()->synced)->toBeTrue();

    $artist = LastFmArtist::query()->create(['name' => 'Radiohead', 'mbid' => 'artist-mbid-1']);
    $album = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $artist->id,
        'name' => 'Pablo Honey',
        'mbid' => 'album-mbid-1',
    ]);
    $track = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $album->id,
        'name' => 'Creep',
        'mbid' => 'track-mbid-1',
    ]);

    $playcount = LastFmTrackPlaycounts::query()->create([
        'last_fm_chart_id' => $chart->id,
        'last_fm_track_id' => $track->id,
        'playcount' => 14,
        'rank' => 1,
    ]);

    $chartTracks = $chart->tracks()->get();

    expect($chartTracks)->toHaveCount(1)
        ->and($chartTracks->first()?->id)->toBe($track->id)
        ->and($chartTracks->first()?->pivot?->playcount)->toBe(14)
        ->and($chartTracks->first()?->pivot?->rank)->toBe(1)
        ->and($chartTracks->first()?->pivot?->created_at)->not->toBeNull()
        ->and($chart->trackPlaycounts()->get()->pluck('id')->all())->toBe([$playcount->id])
        ->and($playcount->chart()->first()?->id)->toBe($chart->id)
        ->and($playcount->track()->first()?->id)->toBe($track->id);
});

it('resolves catalog model relationships and LastFmTrack byArtistName scope', function (): void {
    $radiohead = LastFmArtist::query()->create(['name' => 'Radiohead', 'mbid' => 'artist-1']);
    $portishead = LastFmArtist::query()->create(['name' => 'Portishead', 'mbid' => 'artist-2']);

    $pabloHoney = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $radiohead->id,
        'name' => 'Pablo Honey',
        'mbid' => 'album-1',
    ]);
    $dummy = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $portishead->id,
        'name' => 'Dummy',
        'mbid' => 'album-2',
    ]);

    $creep = LastFmTrack::query()->create([
        'last_fm_artist_id' => $radiohead->id,
        'last_fm_album_id' => $pabloHoney->id,
        'name' => 'Creep',
        'mbid' => 'track-1',
    ]);
    LastFmTrack::query()->create([
        'last_fm_artist_id' => $portishead->id,
        'last_fm_album_id' => $dummy->id,
        'name' => 'Glory Box',
        'mbid' => 'track-2',
    ]);

    $tag = LastFmTag::query()->create(['name' => 'alternative rock']);
    $creep->tags()->attach($tag->id);

    expect($creep->artist()->first()?->id)->toBe($radiohead->id)
        ->and($creep->album()->first()?->id)->toBe($pabloHoney->id)
        ->and($pabloHoney->artist()->first()?->id)->toBe($radiohead->id)
        ->and($pabloHoney->tracks()->pluck('name')->all())->toBe(['Creep'])
        ->and($radiohead->albums()->pluck('name')->all())->toBe(['Pablo Honey'])
        ->and($radiohead->tracks()->pluck('name')->all())->toBe(['Creep'])
        ->and($creep->tags()->pluck('name')->all())->toBe(['alternative rock'])
        ->and($tag->tracks()->pluck('name')->all())->toBe(['Creep'])
        ->and(LastFmTrack::byArtistName('Radiohead')->pluck('name')->all())->toBe(['Creep']);
});

it('enforces unique constraints on last_fm_albums and last_fm_tracks regardless of mbid', function (): void {
    $radiohead = LastFmArtist::query()->create(['name' => 'Radiohead', 'mbid' => 'artist-1']);
    $otherArtist = LastFmArtist::query()->create(['name' => 'Other Artist', 'mbid' => 'artist-2']);

    $album = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $radiohead->id,
        'name' => 'Greatest Hits',
        'mbid' => 'mbid-original',
    ]);

    // Same album name for a different artist is allowed.
    $otherArtistAlbum = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $otherArtist->id,
        'name' => 'Greatest Hits',
        'mbid' => 'mbid-other-artist',
    ]);

    expect($otherArtistAlbum->exists)->toBeTrue();

    // Duplicate (last_fm_artist_id, name) must fail even with a different mbid.
    expect(fn (): LastFmAlbum => LastFmAlbum::query()->create([
        'last_fm_artist_id' => $radiohead->id,
        'name' => 'Greatest Hits',
        'mbid' => 'mbid-changed',
    ]))->toThrow(QueryException::class);

    $secondAlbum = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $radiohead->id,
        'name' => 'Live Sessions',
        'mbid' => null,
    ]);

    LastFmTrack::query()->create([
        'last_fm_artist_id' => $radiohead->id,
        'last_fm_album_id' => $album->id,
        'name' => 'Creep',
        'mbid' => 'track-mbid-original',
    ]);

    // Same track name on a different album for the same artist is allowed.
    $liveTrack = LastFmTrack::query()->create([
        'last_fm_artist_id' => $radiohead->id,
        'last_fm_album_id' => $secondAlbum->id,
        'name' => 'Creep',
        'mbid' => 'track-mbid-live',
    ]);

    expect($liveTrack->exists)->toBeTrue();

    // Duplicate (last_fm_artist_id, last_fm_album_id, name) must fail even when mbid differs.
    expect(fn (): LastFmTrack => LastFmTrack::query()->create([
        'last_fm_artist_id' => $radiohead->id,
        'last_fm_album_id' => $album->id,
        'name' => 'Creep',
        'mbid' => 'track-mbid-changed',
    ]))->toThrow(QueryException::class);
});

it('defaults LastFmTrack needs_review to false and casts it strictly as boolean', function (): void {
    $artist = LastFmArtist::query()->create(['name' => 'Radiohead', 'mbid' => 'artist-1']);
    $album = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $artist->id,
        'name' => 'Unknown Album',
        'mbid' => null,
    ]);

    $defaultTrack = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $album->id,
        'name' => 'Creep',
        'mbid' => null,
    ]);

    $flaggedTrack = LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $album->id,
        'name' => 'Unresolved Song',
        'mbid' => null,
        'needs_review' => true,
    ]);

    expect($defaultTrack->fresh()->needs_review)->toBeFalse()
        ->and($flaggedTrack->fresh()->needs_review)->toBeTrue();
});
