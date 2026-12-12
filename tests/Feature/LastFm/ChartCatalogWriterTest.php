<?php

declare(strict_types=1);

use App\Data\LastFm\ChartTrackEntryData;
use App\Data\LastFm\EnrichedChartTrackData;
use App\Data\LastFm\TrackMetadataData;
use App\Models\LastFmAlbum;
use App\Models\LastFmArtist;
use App\Models\LastFmChart;
use App\Models\LastFmTag;
use App\Models\LastFmTrack;
use App\Models\LastFmTrackPlaycounts;
use App\Services\LastFm\ChartCatalogWriter;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * @return Collection<int, EnrichedChartTrackData>
 */
function buildSyntheticTracks(int $count): Collection
{
    return Collection::times($count, function (int $index): EnrichedChartTrackData {
        return new EnrichedChartTrackData(
            entry: new ChartTrackEntryData(
                artist: 'Artist '.$index,
                artistMbid: 'artist-mbid-'.$index,
                track: 'Track '.$index,
                trackMbid: 'track-mbid-'.$index,
                playcount: 100 - $index,
                rank: $index,
            ),
            metadata: new TrackMetadataData(
                album: 'Album '.$index,
                albumMbid: 'album-mbid-'.$index,
                tags: ['tag-a-'.$index, 'tag-shared'],
            ),
        );
    });
}

it('persists weekly catalog with set-based O(1) query count regardless of track volume', function (): void {
    $smallChart = LastFmChart::forChart(1704067200, 1704672000, 20, 'testuser');
    $largeChart = LastFmChart::forChart(1704672000, 1705276800, 20, 'testuser');

    $active = false;
    $queryCount = 0;

    DB::listen(function () use (&$active, &$queryCount): void {
        if ($active) {
            $queryCount++;
        }
    });

    $smallWriter = new ChartCatalogWriter;
    $active = true;
    $smallWriter->write($smallChart, buildSyntheticTracks(5));
    $active = false;
    $smallQueries = $queryCount;

    // Reset counts and write 20 distinct new tracks (4x volume) with a fresh writer instance.
    $queryCount = 0;
    $largeWriter = new ChartCatalogWriter;
    $largeTracks = Collection::times(20, function (int $index): EnrichedChartTrackData {
        $offset = $index + 100;

        return new EnrichedChartTrackData(
            entry: new ChartTrackEntryData(
                artist: 'Artist '.$offset,
                artistMbid: 'artist-mbid-'.$offset,
                track: 'Track '.$offset,
                trackMbid: 'track-mbid-'.$offset,
                playcount: 200 - $index,
                rank: $index,
            ),
            metadata: new TrackMetadataData(
                album: 'Album '.$offset,
                albumMbid: 'album-mbid-'.$offset,
                tags: ['tag-b-'.$offset, 'tag-shared-large'],
            ),
        );
    });

    $active = true;
    $largeWriter->write($largeChart, $largeTracks);
    $active = false;
    $largeQueries = $queryCount;

    // Both 5-track and 20-track writes must execute the exact same constant O(1) query count.
    expect($smallQueries)->toBeGreaterThan(0)
        ->and($largeQueries)->toBe($smallQueries)
        ->and($largeQueries)->toBeLessThanOrEqual(20)
        ->and($smallChart->fresh()->synced)->toBeTrue()
        ->and($largeChart->fresh()->synced)->toBeTrue()
        ->and(LastFmArtist::query()->count())->toBe(25)
        ->and(LastFmAlbum::query()->count())->toBe(25)
        ->and(LastFmTrack::query()->count())->toBe(25)
        ->and(LastFmTrackPlaycounts::query()->count())->toBe(25);
});

it('is idempotent on repeated writes and deduplicates repeated tracks within the same week', function (): void {
    $chart = LastFmChart::forChart(1704067200, 1704672000, 20, 'testuser');
    $writer = new ChartCatalogWriter;

    $firstTrack = new EnrichedChartTrackData(
        entry: new ChartTrackEntryData(
            artist: 'Radiohead',
            artistMbid: 'artist-1',
            track: 'Creep',
            trackMbid: 'track-1',
            playcount: 14,
            rank: 1,
        ),
        metadata: new TrackMetadataData(
            album: 'Pablo Honey',
            albumMbid: 'album-1',
            tags: ['alternative rock', '90s'],
        ),
    );

    $duplicateInSameWeek = new EnrichedChartTrackData(
        entry: new ChartTrackEntryData(
            artist: 'Radiohead',
            artistMbid: 'artist-1',
            track: 'Creep',
            trackMbid: 'track-1',
            playcount: 14,
            rank: 2,
        ),
        metadata: new TrackMetadataData(
            album: 'Pablo Honey',
            albumMbid: 'album-1',
            tags: ['alternative rock', '90s'],
        ),
    );

    $writer->write($chart, Collection::make([$firstTrack, $duplicateInSameWeek]));

    // Re-write same chart with updated playcount to verify upsert idempotency.
    $updatedTrack = new EnrichedChartTrackData(
        entry: new ChartTrackEntryData(
            artist: 'Radiohead',
            artistMbid: 'artist-1',
            track: 'Creep',
            trackMbid: 'track-1',
            playcount: 25,
            rank: 1,
        ),
        metadata: new TrackMetadataData(
            album: 'Pablo Honey',
            albumMbid: 'album-1',
            tags: ['alternative rock', '90s'],
        ),
    );

    $writer->write($chart, Collection::make([$updatedTrack]));

    $playcount = LastFmTrackPlaycounts::query()->first();

    expect(LastFmArtist::query()->count())->toBe(1)
        ->and(LastFmAlbum::query()->count())->toBe(1)
        ->and(LastFmTrack::query()->count())->toBe(1)
        ->and(LastFmTag::query()->count())->toBe(2)
        ->and(DB::table('last_fm_tag_last_fm_track')->count())->toBe(2)
        ->and(LastFmTrackPlaycounts::query()->count())->toBe(1)
        ->and($playcount?->playcount)->toBe(25)
        ->and($playcount?->rank)->toBe(1);
});

it('creates zero duplicate albums or tracks when mbid changes across weeks', function (): void {
    $weekOne = LastFmChart::forChart(1704067200, 1704672000, 20, 'testuser');
    $weekTwo = LastFmChart::forChart(1704672000, 1705276800, 20, 'testuser');

    $writerOne = new ChartCatalogWriter;
    $writerOne->write($weekOne, Collection::make([
        new EnrichedChartTrackData(
            entry: new ChartTrackEntryData(
                artist: 'Radiohead',
                artistMbid: 'artist-mbid-first',
                track: 'Creep',
                trackMbid: 'track-mbid-first',
                playcount: 14,
                rank: 1,
            ),
            metadata: new TrackMetadataData(
                album: 'Pablo Honey',
                albumMbid: 'album-mbid-first',
                tags: ['alternative rock'],
            ),
        ),
    ]));

    // Fresh writer instance with completely different mbids for the exact same artist/album/track.
    $writerTwo = new ChartCatalogWriter;
    $writerTwo->write($weekTwo, Collection::make([
        new EnrichedChartTrackData(
            entry: new ChartTrackEntryData(
                artist: 'Radiohead',
                artistMbid: 'artist-mbid-second',
                track: 'Creep',
                trackMbid: 'track-mbid-second',
                playcount: 8,
                rank: 1,
            ),
            metadata: new TrackMetadataData(
                album: 'Pablo Honey',
                albumMbid: null,
                tags: ['alternative rock'],
            ),
        ),
    ]));

    expect(LastFmArtist::query()->count())->toBe(1)
        ->and(LastFmAlbum::query()->count())->toBe(1)
        ->and(LastFmTrack::query()->count())->toBe(1)
        ->and(LastFmTrackPlaycounts::query()->count())->toBe(2);
});

it('rolls back all catalog writes and leaves chart unsynced when an error occurs inside the transaction', function (): void {
    $chart = LastFmChart::forChart(1704067200, 1704672000, 20, 'testuser');

    // Inject a deterministic SQLite failure during playcounts insert to verify atomic transaction rollback.
    DB::statement("CREATE TRIGGER fail_playcounts_insert BEFORE INSERT ON last_fm_track_playcounts BEGIN SELECT RAISE(ABORT, 'simulated playcount failure'); END");

    $writer = new ChartCatalogWriter;

    try {
        expect(fn () => $writer->write($chart, buildSyntheticTracks(3)))
            ->toThrow(QueryException::class);
    } finally {
        DB::statement('DROP TRIGGER IF EXISTS fail_playcounts_insert');
    }

    expect(LastFmArtist::query()->count())->toBe(0)
        ->and(LastFmAlbum::query()->count())->toBe(0)
        ->and(LastFmTrack::query()->count())->toBe(0)
        ->and(LastFmTag::query()->count())->toBe(0)
        ->and(DB::table('last_fm_tag_last_fm_track')->count())->toBe(0)
        ->and(LastFmTrackPlaycounts::query()->count())->toBe(0)
        ->and($chart->fresh()->synced)->toBeFalse();
});

it('has zero static mutable properties and suffers no cross-instance leakage', function (): void {
    $reflection = new ReflectionClass(ChartCatalogWriter::class);

    expect($reflection->getStaticProperties())->toBeEmpty();

    $firstChart = LastFmChart::forChart(1704067200, 1704672000, 20, 'alice');
    $firstWriter = new ChartCatalogWriter;
    $firstWriter->write($firstChart, buildSyntheticTracks(2));

    // Wipe catalog tables to simulate a fresh DB state between runs.
    DB::table('last_fm_track_playcounts')->delete();
    DB::table('last_fm_tag_last_fm_track')->delete();
    DB::table('last_fm_tracks')->delete();
    DB::table('last_fm_albums')->delete();
    DB::table('last_fm_artists')->delete();
    DB::table('last_fm_tags')->delete();

    $secondChart = LastFmChart::forChart(1704672000, 1705276800, 20, 'alice');
    $secondWriter = new ChartCatalogWriter;
    $secondWriter->write($secondChart, buildSyntheticTracks(2));

    expect($secondChart->fresh()->synced)->toBeTrue()
        ->and(LastFmTrackPlaycounts::query()->where('last_fm_chart_id', $secondChart->id)->count())->toBe(2);
});

it('resolves numeric-string names and case variants without undefined array key errors', function (): void {
    $firstChart = LastFmChart::forChart(1704067200, 1704672000, 20, 'testuser');
    $secondChart = LastFmChart::forChart(1704672000, 1705276800, 20, 'testuser');

    $writer = new ChartCatalogWriter;

    $writer->write($firstChart, Collection::make([
        new EnrichedChartTrackData(
            entry: new ChartTrackEntryData(
                artist: '5',
                artistMbid: 'artist-5',
                track: '5',
                trackMbid: 'track-5',
                playcount: 10,
                rank: 1,
            ),
            metadata: new TrackMetadataData(
                album: '5',
                albumMbid: 'album-5',
                tags: ['5', 'Electronic'],
            ),
        ),
    ]));

    // Fresh writer instance with case variants of existing catalog records.
    $freshWriter = new ChartCatalogWriter;
    $freshWriter->write($secondChart, Collection::make([
        new EnrichedChartTrackData(
            entry: new ChartTrackEntryData(
                artist: '5',
                artistMbid: 'artist-5',
                track: '5',
                trackMbid: 'track-5',
                playcount: 12,
                rank: 1,
            ),
            metadata: new TrackMetadataData(
                album: '5',
                albumMbid: 'album-5',
                tags: ['5', 'electronic'],
            ),
        ),
        new EnrichedChartTrackData(
            entry: new ChartTrackEntryData(
                artist: 'Radiohead',
                artistMbid: 'artist-rh',
                track: 'Creep',
                trackMbid: 'track-creep',
                playcount: 8,
                rank: 2,
            ),
            metadata: new TrackMetadataData(
                album: 'Pablo Honey',
                albumMbid: 'album-ph',
                tags: ['Rock'],
            ),
        ),
        new EnrichedChartTrackData(
            entry: new ChartTrackEntryData(
                artist: 'radiohead',
                artistMbid: 'artist-rh',
                track: 'creep',
                trackMbid: 'track-creep',
                playcount: 5,
                rank: 3,
            ),
            metadata: new TrackMetadataData(
                album: 'pablo honey',
                albumMbid: 'album-ph',
                tags: ['rock'],
            ),
        ),
    ]));

    expect($firstChart->fresh()->synced)->toBeTrue()
        ->and($secondChart->fresh()->synced)->toBeTrue()
        ->and(LastFmTrackPlaycounts::query()->where('last_fm_chart_id', $secondChart->id)->count())->toBe(3)
        ->and(LastFmArtist::query()->where('name', '5')->count())->toBe(1)
        ->and(LastFmAlbum::query()->where('name', '5')->count())->toBe(1)
        ->and(LastFmTrack::query()->where('name', '5')->count())->toBe(1);
});

it('persists needs_review in syncTracks and merges duplicate keys in the same batch with logical OR', function (): void {
    $chart = LastFmChart::forChart(1704067200, 1704672000, 20, 'testuser');
    $writer = new ChartCatalogWriter;

    $writer->write($chart, Collection::make([
        new EnrichedChartTrackData(
            entry: new ChartTrackEntryData(
                artist: 'Radiohead',
                artistMbid: 'artist-1',
                track: 'Creep',
                trackMbid: 'track-1',
                playcount: 14,
                rank: 1,
            ),
            metadata: new TrackMetadataData(
                album: 'Pablo Honey',
                albumMbid: 'album-1',
                tags: ['rock'],
                needsReview: false,
            ),
        ),
        new EnrichedChartTrackData(
            entry: new ChartTrackEntryData(
                artist: 'Radiohead',
                artistMbid: 'artist-1',
                track: 'Missing Song',
                trackMbid: null,
                playcount: 5,
                rank: 2,
            ),
            metadata: TrackMetadataData::unknown(needsReview: true),
        ),
        new EnrichedChartTrackData(
            entry: new ChartTrackEntryData(
                artist: 'Radiohead',
                artistMbid: 'artist-1',
                track: 'Merged Duplicate',
                trackMbid: null,
                playcount: 4,
                rank: 3,
            ),
            metadata: TrackMetadataData::unknown(needsReview: false),
        ),
        new EnrichedChartTrackData(
            entry: new ChartTrackEntryData(
                artist: 'Radiohead',
                artistMbid: 'artist-1',
                track: 'Merged Duplicate',
                trackMbid: 'track-merged',
                playcount: 4,
                rank: 4,
            ),
            metadata: TrackMetadataData::unknown(needsReview: true),
        ),
    ]));

    $creep = LastFmTrack::query()->where('name', 'Creep')->first();
    $missing = LastFmTrack::query()->where('name', 'Missing Song')->first();
    $merged = LastFmTrack::query()->where('name', 'Merged Duplicate')->first();

    expect($creep?->needs_review)->toBeFalse()
        ->and($missing?->needs_review)->toBeTrue()
        ->and($merged?->needs_review)->toBeTrue()
        ->and($merged?->mbid)->toBe('track-merged');
});

it('persists needs_review when falling back to resolveTrackId firstOrCreate', function (): void {
    $artist = LastFmArtist::query()->create(['name' => 'Radiohead', 'mbid' => null]);
    $album = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $artist->id,
        'name' => TrackMetadataData::UNKNOWN_ALBUM,
        'mbid' => null,
    ]);

    $enriched = new EnrichedChartTrackData(
        entry: new ChartTrackEntryData(
            artist: 'Radiohead',
            artistMbid: null,
            track: 'Fallback Track',
            trackMbid: 'track-fallback',
            playcount: 2,
            rank: 1,
        ),
        metadata: TrackMetadataData::unknown(needsReview: true),
    );

    $writer = new ChartCatalogWriter;
    $trackIdMap = [];
    $resolver = Closure::bind(
        fn (int $artistId, int $albumId, EnrichedChartTrackData $item, array &$map): int => $this->resolveTrackId($artistId, $albumId, $item, $map),
        $writer,
        ChartCatalogWriter::class,
    );

    $trackId = $resolver($artist->id, $album->id, $enriched, $trackIdMap);
    $track = LastFmTrack::query()->find($trackId);

    expect($track)->not->toBeNull()
        ->and($track?->needs_review)->toBeTrue()
        ->and($track?->mbid)->toBe('track-fallback');
});
