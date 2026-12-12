<?php

declare(strict_types=1);

use App\Clients\LastFmClient;
use App\Data\LastFm\ChartTrackEntryData;
use App\Data\LastFm\EnrichedChartTrackData;
use App\Data\LastFm\TrackMetadataData;
use App\Models\LastFmAlbum;
use App\Models\LastFmArtist;
use App\Models\LastFmTag;
use App\Models\LastFmTrack;
use App\Services\LastFm\TrackMetadataResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\LastFmTestHelper;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    LastFmTestHelper::resetStaticState();
    LastFmTestHelper::configure();
});

it('returns an empty collection with zero HTTP or DB queries when input is empty', function (): void {
    Http::fake();

    $queryCount = 0;
    DB::listen(function () use (&$queryCount): void {
        $queryCount++;
    });

    $resolver = new TrackMetadataResolver(new LastFmClient);
    $result = $resolver->resolveBatch(Collection::make());

    expect($result)->toBeEmpty()
        ->and($queryCount)->toBe(0);

    Http::assertNothingSent();
});

it('resolves known tracks from local DB with zero HTTP calls', function (): void {
    $artist = LastFmArtist::query()->create(['name' => 'Radiohead', 'mbid' => 'a74b1b7f-71a5-4011-9441-d0b5e4122711']);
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
    $rockTag = LastFmTag::query()->create(['name' => 'alternative rock']);
    $ninetiesTag = LastFmTag::query()->create(['name' => '90s']);
    $track->tags()->attach([$rockTag->id, $ninetiesTag->id]);

    Http::fake();

    $entry = ChartTrackEntryData::fromApi(LastFmTestHelper::fixture('user_getweeklytrackchart')['weeklytrackchart']['track'][0]);

    $resolver = new TrackMetadataResolver(new LastFmClient);
    $enriched = $resolver->resolveBatch(Collection::make([$entry]));

    expect($enriched)->toHaveCount(1)
        ->and($enriched->first())->toBeInstanceOf(EnrichedChartTrackData::class)
        ->and($enriched->first()?->entry->track)->toBe('Creep')
        ->and($enriched->first()?->metadata->album)->toBe('Pablo Honey')
        ->and($enriched->first()?->metadata->albumMbid)->toBe('6f7d2f0e-4a7e-3c3e-8d9f-1a2b3c4d5e6f')
        ->and(collect($enriched->first()?->metadata->tags)->sort()->values()->all())->toBe(['90s', 'alternative rock']);

    Http::assertNothingSent();
});

it('serves tier-1 memory cache hits across weeks with zero extra HTTP or DB queries', function (): void {
    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::response(LastFmTestHelper::fixture('track_getinfo')),
    ]);

    $entry = ChartTrackEntryData::fromApi(LastFmTestHelper::fixture('user_getweeklytrackchart')['weeklytrackchart']['track'][0]);

    $resolver = new TrackMetadataResolver(new LastFmClient);
    $firstWeek = $resolver->resolveBatch(Collection::make([$entry]));

    expect($firstWeek->first()?->metadata->album)->toBe('Pablo Honey');
    Http::assertSentCount(1);

    $secondWeekQueryCount = 0;
    DB::listen(function () use (&$secondWeekQueryCount): void {
        $secondWeekQueryCount++;
    });

    $secondWeek = $resolver->resolveBatch(Collection::make([$entry]));

    expect($secondWeek)->toHaveCount(1)
        ->and($secondWeek->first()?->metadata->album)->toBe('Pablo Honey')
        ->and($secondWeekQueryCount)->toBe(0);

    Http::assertSentCount(1);
});

it('combines memory cache, local DB lookup, and API batch fetch only for genuinely missing tracks', function (): void {
    // Track 2 ("Glory Box") exists in local DB.
    $portishead = LastFmArtist::query()->create(['name' => 'Portishead', 'mbid' => '8f6bd1e4-fbe1-4f50-aa9b-94c450ec0f11']);
    $dummy = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $portishead->id,
        'name' => 'Dummy',
        'mbid' => 'dummy-mbid',
    ]);
    $gloryBox = LastFmTrack::query()->create([
        'last_fm_artist_id' => $portishead->id,
        'last_fm_album_id' => $dummy->id,
        'name' => 'Glory Box',
        'mbid' => 'b908f90f-4f51-4e7b-8a0f-6e7b8f0a21c1',
    ]);
    $tripHop = LastFmTag::query()->create(['name' => 'trip-hop']);
    $gloryBox->tags()->attach($tripHop->id);

    $rawTracks = LastFmTestHelper::fixture('user_getweeklytrackchart')['weeklytrackchart']['track'];
    $creepEntry = ChartTrackEntryData::fromApi($rawTracks[0]);
    $gloryBoxEntry = ChartTrackEntryData::fromApi($rawTracks[1]);
    $hyperballadEntry = ChartTrackEntryData::fromApi($rawTracks[2]);

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) {
            return match ($request['track']) {
                'Creep' => Http::response(LastFmTestHelper::fixture('track_getinfo')),
                'Hyperballad' => Http::response(LastFmTestHelper::fixture('track_getinfo_single_tag')),
                default => Http::response([], 404),
            };
        },
    ]);

    $resolver = new TrackMetadataResolver(new LastFmClient);

    // Warm Tier 1 memory cache with "Creep".
    $resolver->resolveBatch(Collection::make([$creepEntry]));
    Http::assertSentCount(1);

    // Resolve all 3: Creep (Tier 1 memory), Glory Box (Tier 2 DB), Hyperballad (Tier 3 API).
    $resolved = $resolver->resolveBatch(Collection::make([$creepEntry, $gloryBoxEntry, $hyperballadEntry]));

    expect($resolved)->toHaveCount(3)
        ->and($resolved[0]->metadata->album)->toBe('Pablo Honey')
        ->and($resolved[1]->metadata->album)->toBe('Dummy')
        ->and($resolved[1]->metadata->tags)->toBe(['trip-hop'])
        ->and($resolved[2]->metadata->album)->toBe('Post')
        ->and($resolved[2]->metadata->tags)->toBe(['electronic']);

    Http::assertSentCount(2);
    Http::assertNotSent(fn (Request $request): bool => $request['track'] === 'Glory Box');
});

it('keeps resolver state strictly instance-scoped with zero static properties', function (): void {
    $reflection = new ReflectionClass(TrackMetadataResolver::class);

    expect($reflection->getStaticProperties())->toBeEmpty();

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::response(LastFmTestHelper::fixture('track_getinfo_without_album')),
    ]);

    $entry = ChartTrackEntryData::fromApi(LastFmTestHelper::fixture('user_getweeklytrackchart')['weeklytrackchart']['track'][1]);

    $firstResolver = new TrackMetadataResolver(new LastFmClient);
    $firstResult = $firstResolver->resolveBatch(Collection::make([$entry]));

    expect($firstResult->first()?->metadata->album)->toBe(TrackMetadataData::UNKNOWN_ALBUM)
        ->and($firstResult->first()?->metadata->needsReview)->toBeFalse();
});

it('reuses local DB tracks flagged with needs_review true without repeating API calls', function (): void {
    $artist = LastFmArtist::query()->create(['name' => 'Radiohead', 'mbid' => 'artist-1']);
    $album = LastFmAlbum::query()->create([
        'last_fm_artist_id' => $artist->id,
        'name' => TrackMetadataData::UNKNOWN_ALBUM,
        'mbid' => null,
    ]);
    LastFmTrack::query()->create([
        'last_fm_artist_id' => $artist->id,
        'last_fm_album_id' => $album->id,
        'name' => 'Creep',
        'mbid' => null,
        'needs_review' => true,
    ]);

    Http::fake();

    $entry = ChartTrackEntryData::fromApi(LastFmTestHelper::fixture('user_getweeklytrackchart')['weeklytrackchart']['track'][0]);

    $resolver = new TrackMetadataResolver(new LastFmClient);
    $enriched = $resolver->resolveBatch(Collection::make([$entry]));

    expect($enriched)->toHaveCount(1)
        ->and($enriched->first()?->metadata->album)->toBe(TrackMetadataData::UNKNOWN_ALBUM)
        ->and($enriched->first()?->metadata->needsReview)->toBeTrue();

    Http::assertNothingSent();
});

it('marks entries with blank artist or track as unknown with needsReview true without querying DB or API', function (): void {
    Http::fake();

    $queryCount = 0;
    DB::listen(function () use (&$queryCount): void {
        $queryCount++;
    });

    $blankArtist = new ChartTrackEntryData(
        artist: '   ',
        artistMbid: null,
        track: 'Ghost Track',
        trackMbid: null,
        playcount: 3,
        rank: 1,
    );
    $blankTrack = new ChartTrackEntryData(
        artist: 'Radiohead',
        artistMbid: null,
        track: '',
        trackMbid: null,
        playcount: 2,
        rank: 2,
    );

    $resolver = new TrackMetadataResolver(new LastFmClient);
    $enriched = $resolver->resolveBatch(Collection::make([$blankArtist, $blankTrack]));

    expect($enriched)->toHaveCount(2)
        ->and($enriched[0]->metadata)->toEqual(TrackMetadataData::unknown(needsReview: true))
        ->and($enriched[1]->metadata)->toEqual(TrackMetadataData::unknown(needsReview: true))
        ->and($queryCount)->toBe(0);

    Http::assertNothingSent();
});
