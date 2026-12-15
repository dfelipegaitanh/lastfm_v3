<?php

declare(strict_types=1);

use App\Data\Deezer\DeezerAlbumData;
use App\Data\Deezer\DeezerArtistData;
use App\Data\Deezer\DeezerTrackData;
use App\Data\Gemini\TrackNormalizationSuggestionData;
use App\Data\LastFm\CatalogReviewCandidateData;
use App\Services\LastFm\CatalogDeezerVerifier;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\DeezerTestHelper;

beforeEach(function (): void {
    Sleep::fake();
    Http::preventStrayRequests();
    DeezerTestHelper::resetStaticState();
    DeezerTestHelper::configure();
});

it('identifies missing or unknown albums across null, whitespace, and Unknown Album', function (?string $albumName, bool $expectedMissing): void {
    $verifier = app(CatalogDeezerVerifier::class);

    expect($verifier->isMissingOrUnknownAlbum($albumName))->toBe($expectedMissing);
})->with([
    'null album' => [null, true],
    'empty string' => ['', true],
    'whitespace only' => ['   ', true],
    'exact Unknown Album' => ['Unknown Album', true],
    'lowercase unknown album with spaces' => ['  unknown album  ', true],
    'valid studio album' => ['Pablo Honey', false],
]);

it('rejects missing, unknown, and edition-tagged albums in hasValidAlbum and canSkip', function (string $albumName): void {
    $verifier = app(CatalogDeezerVerifier::class);
    $candidate = new CatalogReviewCandidateData(
        trackId: 10,
        artistId: 1,
        artistName: 'Radiohead',
        albumId: 2,
        albumName: $albumName,
        trackName: 'Creep',
        needsReview: false,
    );

    expect($verifier->hasValidAlbum($albumName))->toBeFalse()
        ->and($verifier->canSkip($candidate))->toBeFalse();
})->with([
    'empty' => [''],
    'spaces' => ['   '],
    'unknown album' => ['Unknown Album'],
    'deluxe' => ['OK Computer (Deluxe Edition)'],
    'remaster' => ['Pablo Honey (2009 Remaster)'],
    'explicit' => ['In Rainbows [Explicit]'],
    'clean' => ['In Rainbows (Clean Version)'],
    'edition' => ['Kid A (Collector Edition)'],
    're-issue' => ['The Bends (Re-Issue)'],
    'disc space' => ['Hail to the Thief (Disc 2)'],
    'bonus track' => ['Amnesiac (Bonus Track Version)'],
]);

it('blocks skipping when needsReview is true and allows skipping valid non-edition albums', function (): void {
    $verifier = app(CatalogDeezerVerifier::class);

    $needsReviewCandidate = new CatalogReviewCandidateData(
        trackId: 1,
        artistId: 1,
        artistName: 'Radiohead',
        albumId: 1,
        albumName: 'Pablo Honey',
        trackName: 'Creep (Acoustic)',
        needsReview: true,
    );

    $nullAlbumCandidate = new CatalogReviewCandidateData(
        trackId: 2,
        artistId: 1,
        artistName: 'Radiohead',
        albumId: null,
        albumName: null,
        trackName: 'Creep',
        needsReview: false,
    );

    $cleanCandidate = new CatalogReviewCandidateData(
        trackId: 3,
        artistId: 1,
        artistName: 'Radiohead',
        albumId: 3,
        albumName: 'Discourse',
        trackName: 'Creep',
        needsReview: false,
    );

    expect($verifier->hasValidAlbum(null))->toBeFalse()
        ->and($verifier->hasValidAlbum('Discourse'))->toBeTrue()
        ->and($verifier->canSkip($needsReviewCandidate))->toBeFalse()
        ->and($verifier->canSkip($nullAlbumCandidate))->toBeFalse()
        ->and($verifier->canSkip($cleanCandidate))->toBeTrue();
});

it('matches Deezer tracks case-insensitively with multibyte trimming in findExactMatch', function (): void {
    $verifier = app(CatalogDeezerVerifier::class);

    $wrongTrack = new DeezerTrackData(
        id: 1,
        title: 'Creep (Acoustic)',
        artist: new DeezerArtistData(id: 399, name: 'Radiohead'),
        album: new DeezerAlbumData(id: 14881167, title: 'Pablo Honey'),
    );

    $exactTrack = new DeezerTrackData(
        id: 2,
        title: '  Jóga  ',
        artist: new DeezerArtistData(id: 100, name: '  Björk '),
        album: new DeezerAlbumData(id: 200, title: 'Homogenic'),
    );

    $noArtistTrack = new DeezerTrackData(
        id: 3,
        title: 'Creep',
    );

    $items = Collection::make([$wrongTrack, $noArtistTrack, $exactTrack]);

    expect($verifier->findExactMatch($items, '  BJÖRK ', '  jóga  ')?->id)->toBe(2)
        ->and($verifier->findExactMatch($items, 'Radiohead', 'Creep'))->toBeNull()
        ->and($verifier->findExactMatch(Collection::make(), 'Radiohead', 'Creep'))->toBeNull();
});

it('filters only eligible exact matches in a single batch and emits deezer_prefilter progress', function (): void {
    Http::fake([
        'api.deezer.com/search/track*' => function (Request $request) {
            $params = DeezerTestHelper::queryParams($request);

            return match ($params['q'] ?? '') {
                'artist:"Radiohead" track:"Creep"' => Http::response(DeezerTestHelper::fixture('search_tracks'), 200),
                'artist:"Portishead" track:"Glory Box"' => Http::response([
                    'data' => [
                        [
                            'id' => 999,
                            'title' => 'Glory Box (Live)',
                            'artist' => ['id' => 50, 'name' => 'Portishead'],
                            'album' => ['id' => 60, 'title' => 'Dummy'],
                        ],
                    ],
                    'total' => 1,
                ], 200),
                default => Http::response(['data' => [], 'total' => 0], 200),
            };
        },
    ]);

    $eligibleMatched = new CatalogReviewCandidateData(
        trackId: 101,
        artistId: 1,
        artistName: 'Radiohead',
        albumId: 10,
        albumName: 'Pablo Honey',
        trackName: 'Creep',
        needsReview: false,
    );
    $eligibleNoMatch = new CatalogReviewCandidateData(
        trackId: 102,
        artistId: 2,
        artistName: 'Portishead',
        albumId: 11,
        albumName: 'Dummy',
        trackName: 'Glory Box',
        needsReview: false,
    );
    $ineligibleNeedsReview = new CatalogReviewCandidateData(
        trackId: 103,
        artistId: 1,
        artistName: 'Radiohead',
        albumId: 10,
        albumName: 'Pablo Honey',
        trackName: 'Creep (Remix)',
        needsReview: true,
    );
    $ineligibleUnknownAlbum = new CatalogReviewCandidateData(
        trackId: 104,
        artistId: 3,
        artistName: 'Air',
        albumId: 12,
        albumName: 'Unknown Album',
        trackName: "La Femme d'Argent",
        needsReview: false,
    );

    $candidates = Collection::make([
        $eligibleMatched,
        $eligibleNoMatch,
        $ineligibleNeedsReview,
        $ineligibleUnknownAlbum,
    ]);

    $progressEvents = [];
    $verifier = app(CatalogDeezerVerifier::class);

    [$remaining, $skipped] = $verifier->filterVerified(
        $candidates,
        function (string $stage, int $processed, int $total) use (&$progressEvents): void {
            $progressEvents[] = [$stage, $processed, $total];
        },
    );

    expect($skipped)->toBe(1)
        ->and($remaining->pluck('trackId')->all())->toBe([102, 103, 104])
        ->and($progressEvents)->toBe([
            ['deezer_prefilter', 0, 2],
            ['deezer_prefilter', 2, 2],
        ]);

    Http::assertSentCount(2);

    $sentParams = [];
    foreach (Http::recorded() as [$request]) {
        $sentParams[] = DeezerTestHelper::queryParams($request);
    }

    expect(array_column($sentParams, 'q'))->toBe([
        'artist:"Radiohead" track:"Creep"',
        'artist:"Portishead" track:"Glory Box"',
    ]);
    expect(array_column($sentParams, 'limit'))->toBe(['3', '3']);
});

it('skips HTTP calls when filterVerified receives no eligible candidates', function (): void {
    Http::fake();

    $candidates = Collection::make([
        new CatalogReviewCandidateData(
            trackId: 201,
            artistId: 1,
            artistName: 'Radiohead',
            albumId: 1,
            albumName: 'Pablo Honey (Deluxe)',
            trackName: 'Creep',
            needsReview: false,
        ),
    ]);

    $verifier = app(CatalogDeezerVerifier::class);
    [$remaining, $skipped] = $verifier->filterVerified($candidates);

    expect($skipped)->toBe(0)
        ->and($remaining->pluck('trackId')->all())->toBe([201]);

    Http::assertNothingSent();
});

it('falls back gracefully in filterVerified when Deezer throws DeezerApiException', function (): void {
    Http::fake([
        'api.deezer.com/search/track*' => Http::response(DeezerTestHelper::fixture('error_not_found'), 200),
    ]);

    $candidates = Collection::make([
        new CatalogReviewCandidateData(
            trackId: 301,
            artistId: 1,
            artistName: 'Radiohead',
            albumId: 1,
            albumName: 'Pablo Honey',
            trackName: 'Creep',
            needsReview: false,
        ),
        new CatalogReviewCandidateData(
            trackId: 302,
            artistId: 2,
            artistName: 'Daft Punk',
            albumId: 2,
            albumName: 'Unknown Album',
            trackName: 'One More Time',
            needsReview: false,
        ),
    ]);

    $verifier = app(CatalogDeezerVerifier::class);
    [$remaining, $skipped] = $verifier->filterVerified($candidates);

    expect($skipped)->toBe(0)
        ->and($remaining->pluck('trackId')->all())->toBe([301, 302]);
});

it('reverifies proposals with structured queries, fills missing or unknown suggested albums, and emits deezer_reverify', function (): void {
    Http::fake([
        'api.deezer.com/search/track*' => function (Request $request) {
            $params = DeezerTestHelper::queryParams($request);

            return match ($params['q'] ?? '') {
                'artist:"Radiohead" track:"Creep"' => Http::response(DeezerTestHelper::fixture('search_tracks'), 200),
                'artist:"Daft Punk" track:"One More Time"' => Http::response([
                    'data' => [
                        [
                            'id' => 3135556,
                            'title' => 'One More Time',
                            'artist' => ['id' => 27, 'name' => 'Daft Punk'],
                            'album' => ['id' => 302127, 'title' => '  Discovery  '],
                        ],
                    ],
                    'total' => 1,
                ], 200),
                'artist:"Portishead" track:"Sour Times"' => Http::response(['data' => [], 'total' => 0], 200),
                default => Http::response([], 404),
            };
        },
    ]);

    $proposals = [
        [
            'candidate' => new CatalogReviewCandidateData(
                trackId: 1,
                artistId: 10,
                artistName: 'Radiohead (Band)',
                albumId: 20,
                albumName: 'Unknown Album',
                trackName: 'Creep (Explicit)',
                needsReview: true,
            ),
            'suggestion' => new TrackNormalizationSuggestionData(
                trackId: 1,
                action: 'normalize',
                suggestedArtist: 'Radiohead',
                suggestedAlbum: 'Unknown Album',
                suggestedTrack: 'Creep',
                reason: 'Removed explicit tag',
                confidence: 0.95,
            ),
        ],
        [
            'candidate' => new CatalogReviewCandidateData(
                trackId: 2,
                artistId: 11,
                artistName: 'Daft Punk',
                albumId: null,
                albumName: null,
                trackName: 'One More Time (Radio Edit)',
                needsReview: true,
            ),
            'suggestion' => new TrackNormalizationSuggestionData(
                trackId: 2,
                action: 'normalize',
                suggestedArtist: null,
                suggestedAlbum: null,
                suggestedTrack: 'One More Time',
                reason: 'Removed radio edit suffix',
                confidence: 0.9,
            ),
        ],
        [
            'candidate' => new CatalogReviewCandidateData(
                trackId: 3,
                artistId: 12,
                artistName: 'Portishead',
                albumId: 21,
                albumName: 'Dummy (Deluxe)',
                trackName: 'Sour Times',
                needsReview: false,
            ),
            'suggestion' => new TrackNormalizationSuggestionData(
                trackId: 3,
                action: 'normalize',
                suggestedArtist: 'Portishead',
                suggestedAlbum: 'Dummy',
                suggestedTrack: 'Sour Times',
                reason: 'Cleaned deluxe album',
                confidence: 0.85,
            ),
        ],
    ];

    $progressEvents = [];
    $verifier = app(CatalogDeezerVerifier::class);

    [$finalProposals, $verifiedCount] = $verifier->reverifyProposals(
        $proposals,
        function (string $stage, int $processed, int $total) use (&$progressEvents): void {
            $progressEvents[] = [$stage, $processed, $total];
        },
    );

    expect($verifiedCount)->toBe(2)
        ->and($progressEvents)->toBe([
            ['deezer_reverify', 0, 3],
            ['deezer_reverify', 3, 3],
        ])
        ->and($finalProposals)->toHaveCount(3)
        ->and($finalProposals[0])->toMatchArray([
            'track_id' => 1,
            'suggested_artist_name' => 'Radiohead',
            'suggested_album_name' => 'Pablo Honey',
            'suggested_track_name' => 'Creep',
            'deezer_track_id' => 138545995,
            'deezer_artist_name' => 'Radiohead',
            'deezer_album_name' => 'Pablo Honey',
            'deezer_track_title' => 'Creep',
            'deezer_verified' => true,
        ])
        ->and($finalProposals[1])->toMatchArray([
            'track_id' => 2,
            'suggested_artist_name' => null,
            'suggested_album_name' => 'Discovery',
            'suggested_track_name' => 'One More Time',
            'deezer_track_id' => 3135556,
            'deezer_artist_name' => 'Daft Punk',
            'deezer_album_name' => 'Discovery',
            'deezer_track_title' => 'One More Time',
            'deezer_verified' => true,
        ])
        ->and($finalProposals[2])->toMatchArray([
            'track_id' => 3,
            'suggested_album_name' => 'Dummy',
            'deezer_track_id' => null,
            'deezer_artist_name' => null,
            'deezer_album_name' => null,
            'deezer_track_title' => null,
            'deezer_verified' => false,
        ]);

    $sentParams = [];
    foreach (Http::recorded() as [$request]) {
        $sentParams[] = DeezerTestHelper::queryParams($request);
    }

    expect(array_column($sentParams, 'q'))->toBe([
        'artist:"Radiohead" track:"Creep"',
        'artist:"Daft Punk" track:"One More Time"',
        'artist:"Portishead" track:"Sour Times"',
    ]);
    expect(array_column($sentParams, 'limit'))->toBe(['3', '3', '3']);
});

it('keeps proposals unverified when reverifyProposals encounters DeezerApiException', function (): void {
    Http::fake([
        'api.deezer.com/search/track*' => Http::response(DeezerTestHelper::fixture('error_not_found'), 200),
    ]);

    $proposals = [
        [
            'candidate' => new CatalogReviewCandidateData(
                trackId: 10,
                artistId: 1,
                artistName: 'Radiohead',
                albumId: 2,
                albumName: 'Unknown Album',
                trackName: 'Creep (Live)',
                needsReview: true,
            ),
            'suggestion' => new TrackNormalizationSuggestionData(
                trackId: 10,
                action: 'normalize',
                suggestedArtist: 'Radiohead',
                suggestedAlbum: 'Pablo Honey',
                suggestedTrack: 'Creep',
                reason: 'Normalized title',
                confidence: 0.92,
            ),
        ],
    ];

    $verifier = app(CatalogDeezerVerifier::class);
    [$finalProposals, $verifiedCount] = $verifier->reverifyProposals($proposals);

    expect($verifiedCount)->toBe(0)
        ->and($finalProposals)->toHaveCount(1)
        ->and($finalProposals[0]['deezer_verified'])->toBeFalse()
        ->and($finalProposals[0]['deezer_track_id'])->toBeNull()
        ->and($finalProposals[0]['suggested_album_name'])->toBe('Pablo Honey')
        ->and($verifier->reverifyProposals([]))->toBe([[], 0]);
});
