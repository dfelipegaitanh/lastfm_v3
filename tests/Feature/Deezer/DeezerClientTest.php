<?php

declare(strict_types=1);

use App\Clients\DeezerClient;
use App\Data\Deezer\DeezerAlbumData;
use App\Data\Deezer\DeezerArtistData;
use App\Data\Deezer\DeezerOAuthTokenData;
use App\Data\Deezer\DeezerPaginatedResultData;
use App\Data\Deezer\DeezerPlaylistData;
use App\Data\Deezer\DeezerTrackData;
use App\Enums\Deezer\DeezerSearchOrder;
use App\Exceptions\DeezerApiException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\DeezerTestHelper;

beforeEach(function (): void {
    Sleep::fake();
    Http::preventStrayRequests();
    DeezerTestHelper::resetStaticState();
    DeezerTestHelper::configure();
});

it('resolves DeezerClient as a singleton from DeezerServiceProvider', function (): void {
    $first = app(DeezerClient::class);
    $second = app(DeezerClient::class);

    expect($first)->toBeInstanceOf(DeezerClient::class)
        ->and($first)->toBe($second)
        ->and($first->getDefaultUserId())->toBe('me');
});

it('fetches and caches track, album, and artist endpoints under deezer prefix', function (): void {
    $trackCacheKey = DeezerClient::cacheKey('track/3135556');
    $albumCacheKey = DeezerClient::cacheKey('album/302127');
    $artistCacheKey = DeezerClient::cacheKey('artist/27');

    Http::fake([
        'api.deezer.com/track/3135556*' => Http::response(DeezerTestHelper::fixture('track')),
        'api.deezer.com/album/302127/tracks*' => Http::response(DeezerTestHelper::fixture('album_tracks')),
        'api.deezer.com/album/302127*' => Http::response(DeezerTestHelper::fixture('album')),
        'api.deezer.com/artist/27/top*' => Http::response(DeezerTestHelper::fixture('artist_top')),
        'api.deezer.com/artist/27/albums*' => Http::response(DeezerTestHelper::fixture('artist_albums')),
        'api.deezer.com/artist/27*' => Http::response(DeezerTestHelper::fixture('artist')),
    ]);

    $client = new DeezerClient;

    $track = $client->getTrack(3135556);
    $cachedTrack = $client->getTrack(3135556);
    $album = $client->getAlbum(302127);
    $albumTracks = $client->getAlbumTracks(302127);
    $artist = $client->getArtist(27);
    $artistTop = $client->getArtistTopTracks(27);
    $artistAlbums = $client->getArtistAlbums(27);

    expect($track)->toBeInstanceOf(DeezerTrackData::class)
        ->and($track->title)->toBe('Harder, Better, Faster, Stronger')
        ->and($cachedTrack->id)->toBe($track->id)
        ->and($album)->toBeInstanceOf(DeezerAlbumData::class)
        ->and($album->tracks)->toHaveCount(2)
        ->and($albumTracks)->toBeInstanceOf(DeezerPaginatedResultData::class)
        ->and($albumTracks->items)->toHaveCount(2)
        ->and($artist)->toBeInstanceOf(DeezerArtistData::class)
        ->and($artistTop->items)->toHaveCount(1)
        ->and($artistAlbums->items)->toHaveCount(2)
        ->and(Cache::has($trackCacheKey))->toBeTrue()
        ->and(Cache::has($albumCacheKey))->toBeTrue()
        ->and(Cache::has($artistCacheKey))->toBeTrue()
        ->and($client->getCallCount())->toBe(6)
        ->and($client->getCacheHitCount())->toBe(1);

    Http::assertSentCount(6);
});

it('disables cache reads and writes when cache_ttl is zero', function (): void {
    DeezerTestHelper::configure(['cache_ttl' => 0]);

    $cacheKey = DeezerClient::cacheKey('track/3135556');
    Cache::put($cacheKey, DeezerTestHelper::fixture('track'), 600);

    Http::fake([
        'api.deezer.com/track/3135556*' => Http::response(DeezerTestHelper::fixture('track')),
    ]);

    $client = new DeezerClient;
    $client->getTrack(3135556);
    $client->getTrack(3135556);

    expect($client->getCallCount())->toBe(2)
        ->and($client->getCacheHitCount())->toBe(0);

    Http::assertSentCount(2);
});

it('supports all search endpoints and only sends strict=on when strict is true', function (): void {
    Http::fake([
        'api.deezer.com/search/track*' => Http::response(DeezerTestHelper::fixture('search_tracks')),
        'api.deezer.com/search/album*' => Http::response(DeezerTestHelper::fixture('search_albums')),
        'api.deezer.com/search/artist*' => Http::response(DeezerTestHelper::fixture('search_artists')),
        'api.deezer.com/search/playlist*' => Http::response(DeezerTestHelper::fixture('search_playlists')),
        'api.deezer.com/search*' => Http::response(DeezerTestHelper::fixture('search_tracks')),
    ]);

    $client = new DeezerClient;

    $general = $client->search('Creep');
    $tracks = $client->searchTracks('Creep', order: DeezerSearchOrder::RANKING, strict: true, limit: 10, index: 5);
    $byMetadata = $client->searchTrackByMetadata('Radiohead', 'Creep "Live"', 'Pablo Honey');
    $albums = $client->searchAlbums('Pablo Honey');
    $artists = $client->searchArtists('Radiohead');
    $playlists = $client->searchPlaylists('90s Alternative');

    expect($general->items)->toHaveCount(1)
        ->and($tracks->items->first())->toBeInstanceOf(DeezerTrackData::class)
        ->and($byMetadata->total)->toBe(42)
        ->and($albums->items->first())->toBeInstanceOf(DeezerAlbumData::class)
        ->and($artists->items->first())->toBeInstanceOf(DeezerArtistData::class)
        ->and($playlists->items->first())->toBeInstanceOf(DeezerPlaylistData::class);

    Http::assertSent(function (Request $request): bool {
        $params = DeezerTestHelper::queryParams($request);

        return str_contains($request->url(), '/search?')
            && ($params['q'] ?? null) === 'Creep'
            && ! array_key_exists('strict', $params);
    });

    Http::assertSent(function (Request $request): bool {
        $params = DeezerTestHelper::queryParams($request);

        return str_contains($request->url(), '/search/track?')
            && ($params['order'] ?? null) === 'RANKING'
            && ($params['strict'] ?? null) === 'on'
            && ($params['limit'] ?? null) === '10'
            && ($params['index'] ?? null) === '5';
    });

    Http::assertSent(function (Request $request): bool {
        $params = DeezerTestHelper::queryParams($request);

        return str_contains($request->url(), '/search/track?')
            && ($params['q'] ?? null) === 'artist:"Radiohead" track:"Creep Live" album:"Pablo Honey"'
            && ! array_key_exists('strict', $params);
    });

    expect(fn (): DeezerPaginatedResultData => $client->searchTrackByMetadata(' ', '""'))
        ->toThrow(InvalidArgumentException::class);
});

it('executes searchTracksBatch preserving key order, deduplicating misses, and serving cache hits', function (): void {
    $cachedParams = [
        'q' => 'artist:"Radiohead" track:"Creep"',
        'limit' => 25,
        'index' => 0,
    ];
    $cachedKey = DeezerClient::cacheKey('search/track', $cachedParams);
    Cache::put($cachedKey, DeezerTestHelper::fixture('search_tracks'), 86400);

    Http::fake([
        'api.deezer.com/search/track*' => function (Request $request) {
            $params = DeezerTestHelper::queryParams($request);

            return match ($params['q'] ?? '') {
                'artist:"Daft Punk" track:"One More Time"' => Http::response(DeezerTestHelper::fixture('search_tracks')),
                'artist:"Portishead" track:"Glory Box"' => Http::response(DeezerTestHelper::fixture('search_tracks')),
                default => Http::response([], 404),
            };
        },
    ]);

    $client = new DeezerClient;
    $results = $client->searchTracksBatch([
        'first' => ['artist' => 'Radiohead', 'track' => 'Creep'],
        'second' => ['artist' => 'Daft Punk', 'track' => 'One More Time'],
        'duplicate_second' => ['q' => 'artist:"Daft Punk" track:"One More Time"'],
        'third' => ['artist' => 'Portishead', 'track' => 'Glory Box', 'order' => DeezerSearchOrder::RANKING],
    ], concurrency: 1);

    expect(array_keys($results))->toBe(['first', 'second', 'duplicate_second', 'third'])
        ->and($results['first'])->toBeInstanceOf(DeezerPaginatedResultData::class)
        ->and($results['second']->items)->toHaveCount(1)
        ->and($results['duplicate_second']->items)->toHaveCount(1)
        ->and($client->getCacheHitCount())->toBe(1)
        ->and($client->getCallCount())->toBe(2);

    Http::assertSentCount(2);

    // Second identical batch must be served 100% from cache with zero HTTP calls.
    $client->searchTracksBatch([
        'first' => ['artist' => 'Radiohead', 'track' => 'Creep'],
        'second' => ['artist' => 'Daft Punk', 'track' => 'One More Time'],
    ]);

    expect($client->getCacheHitCount())->toBe(3)
        ->and($client->getCallCount())->toBe(2);
    Http::assertSentCount(2);
});

it('propagates DeezerApiException from searchTracksBatch without caching errors', function (): void {
    Http::fake([
        'api.deezer.com/search/track*' => function (Request $request) {
            $params = DeezerTestHelper::queryParams($request);

            return match ($params['q'] ?? '') {
                'valid' => Http::response(DeezerTestHelper::fixture('search_tracks')),
                'quota' => Http::response(DeezerTestHelper::fixture('error_quota'), 200),
                default => Http::response([], 404),
            };
        },
    ]);

    $quotaCacheKey = DeezerClient::cacheKey('search/track', [
        'q' => 'quota',
        'limit' => 25,
        'index' => 0,
    ]);

    $client = new DeezerClient;

    try {
        $client->searchTracksBatch([
            'ok' => ['q' => 'valid'],
            'fail' => ['q' => 'quota'],
        ]);
        $this->fail('Expected DeezerApiException was not thrown.');
    } catch (DeezerApiException $deezerApiException) {
        expect($deezerApiException->isQuotaExceeded())->toBeTrue()
            ->and($deezerApiException->apiErrorCode)->toBe(4)
            ->and($deezerApiException->endpoint)->toBe('search/track');
    }

    expect(Cache::has($quotaCacheKey))->toBeFalse();
});

it('recovers partially within the same sub-pool on quota error and caches the successful sibling once', function (): void {
    $retrySequence = Http::sequence()
        ->push(DeezerTestHelper::fixture('error_quota'), 200)
        ->push(DeezerTestHelper::fixture('search_tracks'), 200);

    Http::fake([
        'api.deezer.com/search/track*' => function (Request $request) use ($retrySequence) {
            $params = DeezerTestHelper::queryParams($request);

            return match ($params['q'] ?? '') {
                'artist:"Daft Punk" track:"One More Time"' => $retrySequence($request),
                'artist:"Radiohead" track:"Creep"' => Http::response(DeezerTestHelper::fixture('search_tracks'), 200),
                default => Http::response([], 404),
            };
        },
    ]);

    $firstCacheKey = DeezerClient::cacheKey('search/track', [
        'q' => 'artist:"Daft Punk" track:"One More Time"',
        'limit' => 25,
        'index' => 0,
    ]);
    $secondCacheKey = DeezerClient::cacheKey('search/track', [
        'q' => 'artist:"Radiohead" track:"Creep"',
        'limit' => 25,
        'index' => 0,
    ]);

    $client = new DeezerClient;
    $results = $client->searchTracksBatch([
        'quota_first' => ['artist' => 'Daft Punk', 'track' => 'One More Time'],
        'ok_second' => ['artist' => 'Radiohead', 'track' => 'Creep'],
    ], concurrency: 2);

    expect(array_keys($results))->toBe(['quota_first', 'ok_second'])
        ->and($results['quota_first'])->toBeInstanceOf(DeezerPaginatedResultData::class)
        ->and($results['ok_second'])->toBeInstanceOf(DeezerPaginatedResultData::class)
        ->and(Cache::has($firstCacheKey))->toBeTrue()
        ->and(Cache::has($secondCacheKey))->toBeTrue()
        ->and($client->getCallCount())->toBe(3);

    Http::assertSentCount(3);
    Sleep::assertSleptTimes(1);

    $recordedQueries = [];
    foreach (Http::recorded() as [$request]) {
        $params = DeezerTestHelper::queryParams($request);
        $recordedQueries[] = $params['q'] ?? null;
    }

    expect($recordedQueries)->toBe([
        'artist:"Daft Punk" track:"One More Time"',
        'artist:"Radiohead" track:"Creep"',
        'artist:"Daft Punk" track:"One More Time"',
    ]);
});

it('caches successful siblings in the same sub-pool before throwing a non-quota DeezerApiException', function (): void {
    Http::fake([
        'api.deezer.com/search/track*' => function (Request $request) {
            $params = DeezerTestHelper::queryParams($request);

            return match ($params['q'] ?? '') {
                'valid_before', 'valid_after' => Http::response(DeezerTestHelper::fixture('search_tracks'), 200),
                'missing' => Http::response(DeezerTestHelper::fixture('error_not_found'), 200),
                default => Http::response([], 404),
            };
        },
    ]);

    $validBeforeKey = DeezerClient::cacheKey('search/track', [
        'q' => 'valid_before',
        'limit' => 25,
        'index' => 0,
    ]);
    $missingKey = DeezerClient::cacheKey('search/track', [
        'q' => 'missing',
        'limit' => 25,
        'index' => 0,
    ]);
    $validAfterKey = DeezerClient::cacheKey('search/track', [
        'q' => 'valid_after',
        'limit' => 25,
        'index' => 0,
    ]);

    $client = new DeezerClient;

    try {
        $client->searchTracksBatch([
            'before' => ['q' => 'valid_before'],
            'fail' => ['q' => 'missing'],
            'after' => ['q' => 'valid_after'],
        ], concurrency: 5);
        $this->fail('Expected DeezerApiException was not thrown.');
    } catch (DeezerApiException $deezerApiException) {
        expect($deezerApiException->isNotFound())->toBeTrue()
            ->and($deezerApiException->apiErrorCode)->toBe(800)
            ->and($deezerApiException->endpoint)->toBe('search/track');
    }

    expect(Cache::has($validBeforeKey))->toBeTrue()
        ->and(Cache::has($validAfterKey))->toBeTrue()
        ->and(Cache::has($missingKey))->toBeFalse();
});

it('reports searchTracksBatch progress after initial cache hits and after each sub-pool until total', function (): void {
    $cachedKey = DeezerClient::cacheKey('search/track', [
        'q' => 'cached_track',
        'limit' => 25,
        'index' => 0,
    ]);
    Cache::put($cachedKey, DeezerTestHelper::fixture('search_tracks'), 86400);

    Http::fake([
        'api.deezer.com/search/track*' => Http::response(DeezerTestHelper::fixture('search_tracks'), 200),
    ]);

    $progressLog = [];
    $client = new DeezerClient;

    $results = $client->searchTracksBatch(
        queries: [
            'one' => ['q' => 'cached_track'],
            'two' => ['q' => 'miss_one'],
            'three' => ['q' => 'miss_two'],
            'four' => ['q' => 'miss_three'],
        ],
        concurrency: 2,
        onProgress: function (int $processed, int $total) use (&$progressLog): void {
            $progressLog[] = [$processed, $total];
        },
    );

    expect($results)->toHaveCount(4)
        ->and($progressLog)->toBe([
            [1, 4],
            [3, 4],
            [4, 4],
        ]);
});

it('never reads or writes cache for playlist read endpoints and requires token only for user me', function (): void {
    DeezerTestHelper::configure(['access_token' => null]);

    $playlistCacheKey = DeezerClient::cacheKey('playlist/908622995');
    Cache::put($playlistCacheKey, DeezerTestHelper::fixture('playlist'), 86400);

    Http::fake([
        'api.deezer.com/playlist/908622995/tracks*' => Http::response(DeezerTestHelper::fixture('playlist_tracks')),
        'api.deezer.com/playlist/908622995*' => Http::response(DeezerTestHelper::fixture('playlist')),
        'api.deezer.com/user/778899/playlists*' => Http::response(DeezerTestHelper::fixture('user_playlists')),
        'api.deezer.com/user/me/playlists*' => Http::response(DeezerTestHelper::fixture('user_playlists')),
    ]);

    $client = new DeezerClient;

    // Public playlist & explicit numeric user work without access token and bypass cache.
    $playlist = $client->getPlaylist(908622995);
    $tracks = $client->getPlaylistTracks(908622995);
    $publicUserPlaylists = $client->getUserPlaylists('778899');

    expect($playlist)->toBeInstanceOf(DeezerPlaylistData::class)
        ->and($tracks->items)->toHaveCount(1)
        ->and($publicUserPlaylists->items)->toHaveCount(1)
        ->and($client->getCacheHitCount())->toBe(0)
        ->and($client->getCallCount())->toBe(3);

    // Calling 'me' without configured or passed token must throw without hitting HTTP.
    expect(fn (): DeezerPaginatedResultData => $client->getUserPlaylists('me'))
        ->toThrow(DeezerApiException::class);

    Http::assertSentCount(3);

    // Passing explicit token allows 'me' without leaking token into callLog.
    $mePlaylists = $client->getUserPlaylists('me', accessToken: 'explicit-me-token');

    expect($mePlaylists->items)->toHaveCount(1)
        ->and($client->getCallLog()->last()['params'])->not->toHaveKey('access_token');
    Http::assertSentCount(4);
});

it('creates, updates, and deletes playlists with strict boolean parsing and no token leakage', function (): void {
    Http::fake([
        'api.deezer.com/user/me/playlists*' => Http::response(['id' => 555777]),
        'api.deezer.com/playlist/555777*' => function (Request $request) {
            return match ($request->method()) {
                'POST' => Http::response('true', 200, ['Content-Type' => 'application/json']),
                'DELETE' => Http::response(['data' => true], 200, ['Content-Type' => 'application/json']),
                default => Http::response([], 404),
            };
        },
    ]);

    $client = new DeezerClient;

    $playlistId = $client->createPlaylist('Weekly Top 20');
    $updated = $client->updatePlaylist($playlistId, title: 'Weekly Top 20 Updated', public: false);
    $deleted = $client->deletePlaylist($playlistId);

    expect($playlistId)->toBe(555777)
        ->and($updated)->toBeTrue()
        ->and($deleted)->toBeTrue()
        ->and($client->getCallCount())->toBe(3);

    foreach ($client->getCallLog() as $entry) {
        expect($entry['params'])->not->toHaveKey('access_token');
    }

    expect(fn (): int => $client->createPlaylist('   '))
        ->toThrow(InvalidArgumentException::class);
    expect(fn (): bool => $client->updatePlaylist(555777))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects false or invalid responses on boolean mutations and missing id on createPlaylist', function (): void {
    Http::fake([
        'api.deezer.com/user/me/playlists*' => Http::response(['id' => 0]),
        'api.deezer.com/playlist/10*' => Http::response('false', 200, ['Content-Type' => 'application/json']),
        'api.deezer.com/playlist/11*' => Http::response(['data' => false], 200, ['Content-Type' => 'application/json']),
    ]);

    $client = new DeezerClient;

    expect(fn (): int => $client->createPlaylist('Broken'))
        ->toThrow(DeezerApiException::class);
    expect(fn (): bool => $client->updatePlaylist(10, title: 'Nope'))
        ->toThrow(DeezerApiException::class);
    expect(fn (): bool => $client->deletePlaylist(11))
        ->toThrow(DeezerApiException::class);
});

it('validates, deduplicates, and chunks track IDs in batches of 50 for add and remove playlist tracks', function (): void {
    Http::fake([
        'api.deezer.com/playlist/908622995/tracks*' => function (Request $request) {
            if ($request->method() === 'POST') {
                return Http::response('true', 200, ['Content-Type' => 'application/json']);
            }

            if ($request->method() === 'DELETE') {
                return Http::response(['data' => true], 200, ['Content-Type' => 'application/json']);
            }

            return Http::response([], 404);
        },
    ]);

    $client = new DeezerClient;

    expect(fn (): bool => $client->addTracksToPlaylist(908622995, [0, -10]))
        ->toThrow(InvalidArgumentException::class);

    // 105 unique positive IDs + duplicates and invalid entries -> 3 chunks (50, 50, 5).
    $trackIds = array_merge([0, -5], range(1, 50), [10, 20], range(51, 105));

    expect($client->addTracksToPlaylist(908622995, $trackIds))->toBeTrue()
        ->and($client->removeTracksFromPlaylist(908622995, $trackIds))->toBeTrue();

    $recorded = Http::recorded();
    $addedChunks = [];
    $removedChunks = [];

    foreach ($recorded as [$request]) {
        $query = DeezerTestHelper::queryParams($request);

        if ($request->method() === 'POST') {
            $addedChunks[] = (string) $request['songs'];
            expect($query['access_token'] ?? null)->toBe('test-access-token');
        } elseif ($request->method() === 'DELETE') {
            $removedChunks[] = (string) ($query['songs'] ?? '');
            expect($query['access_token'] ?? null)->toBe('test-access-token');
        }
    }

    expect($addedChunks)->toHaveCount(3)
        ->and(explode(',', $addedChunks[0]))->toHaveCount(50)
        ->and(explode(',', $addedChunks[1]))->toHaveCount(50)
        ->and(explode(',', $addedChunks[2]))->toHaveCount(5)
        ->and($addedChunks[2])->toBe('101,102,103,104,105')
        ->and($removedChunks)->toBe($addedChunks);

    Http::assertSentCount(6);
});

it('retries GET requests on HTTP 500 with Sleep::fake but never retries POST or DELETE mutations', function (): void {
    Sleep::fake();

    Http::fake([
        'api.deezer.com/track/3135556*' => Http::response(['error' => ['type' => 'Exception', 'message' => 'Server error', 'code' => 500]], 500),
        'api.deezer.com/user/me/playlists*' => Http::response(['error' => ['type' => 'Exception', 'message' => 'Server error', 'code' => 500]], 500),
        'api.deezer.com/playlist/333*' => Http::response(['error' => ['type' => 'Exception', 'message' => 'Server error', 'code' => 500]], 500),
    ]);

    $client = new DeezerClient;
    $trackCacheKey = DeezerClient::cacheKey('track/3135556');

    expect(fn (): DeezerTrackData => $client->getTrack(3135556))
        ->toThrow(DeezerApiException::class);
    expect(Cache::has($trackCacheKey))->toBeFalse();
    Http::assertSentCount(2);

    expect(fn (): int => $client->createPlaylist('No Retry'))
        ->toThrow(DeezerApiException::class);
    Http::assertSentCount(3);

    expect(fn (): bool => $client->deletePlaylist(333))
        ->toThrow(DeezerApiException::class);
    Http::assertSentCount(4);
});

it('throws DeezerApiException on HTTP 200 API error payloads without caching or leaking tokens', function (): void {
    Http::fake([
        'api.deezer.com/track/999999999*' => Http::response(DeezerTestHelper::fixture('error_not_found'), 200),
        'api.deezer.com/user/me/playlists*' => Http::response(DeezerTestHelper::fixture('error_oauth'), 200),
    ]);

    $client = new DeezerClient;
    $cacheKey = DeezerClient::cacheKey('track/999999999');

    try {
        $client->getTrack(999999999);
        $this->fail('Expected DeezerApiException for not found.');
    } catch (DeezerApiException $deezerApiException) {
        expect($deezerApiException->isNotFound())->toBeTrue()
            ->and($deezerApiException->apiErrorCode)->toBe(800)
            ->and($deezerApiException->apiErrorType)->toBe('DataException')
            ->and(Cache::has($cacheKey))->toBeFalse();
    }

    try {
        $client->getUserPlaylists('me', accessToken: 'sensitive-token-value');
        $this->fail('Expected DeezerApiException for oauth error.');
    } catch (DeezerApiException $deezerApiException) {
        expect($deezerApiException->isAuthError())->toBeTrue()
            ->and($deezerApiException->apiErrorCode)->toBe(300)
            ->and($deezerApiException->apiErrorType)->toBe('OAuthException')
            ->and($deezerApiException->params)->not->toHaveKey('access_token');
    }
});

it('builds OAuth authorization URL and exchanges authorization code without exposing secrets in logs or exceptions', function (): void {
    Http::fake([
        'connect.deezer.com/oauth/access_token.php*' => Http::sequence()
            ->push(DeezerTestHelper::fixture('oauth_token'), 200)
            ->push('wrong code', 200, ['Content-Type' => 'text/html'])
            ->push(DeezerTestHelper::fixture('error_oauth'), 200),
    ]);

    $client = new DeezerClient;
    $authUrl = $client->getAuthorizationUrl(['basic_access', 'manage_library']);

    expect($authUrl)->toStartWith('https://connect.deezer.com/oauth/auth.php?')
        ->and($authUrl)->toContain('app_id=123456')
        ->and($authUrl)->toContain('redirect_uri='.urlencode('https://lastfm-v3.test/deezer/callback'))
        ->and($authUrl)->toContain('perms='.urlencode('basic_access,manage_library'));

    $tokenData = $client->exchangeAuthorizationCode('valid-auth-code');

    expect($tokenData)->toBeInstanceOf(DeezerOAuthTokenData::class)
        ->and($tokenData->accessToken)->toBe('fr1234567890abcdef1234567890abcdef')
        ->and($tokenData->isPermanent())->toBeTrue();

    Http::assertSent(function (Request $request): bool {
        $params = DeezerTestHelper::queryParams($request);

        return str_contains($request->url(), 'access_token.php')
            && ($params['app_id'] ?? null) === '123456'
            && ($params['secret'] ?? null) === 'test-app-secret'
            && ($params['code'] ?? null) === 'valid-auth-code'
            && ($params['output'] ?? null) === 'json';
    });

    try {
        $client->exchangeAuthorizationCode('bad-code-secret');
        $this->fail('Expected DeezerApiException for wrong code.');
    } catch (DeezerApiException $deezerApiException) {
        expect($deezerApiException->params)->toBe([])
            ->and($deezerApiException->getMessage())->toContain('wrong code');
    }

    try {
        $client->exchangeAuthorizationCode('another-bad-code');
        $this->fail('Expected DeezerApiException for JSON OAuth error.');
    } catch (DeezerApiException $deezerApiException) {
        expect($deezerApiException->params)->toBe([])
            ->and($deezerApiException->isAuthError())->toBeTrue();
    }

    foreach ($client->getCallLog() as $entry) {
        expect($entry['params'])->toBe([])
            ->and($entry['params'])->not->toHaveKey('secret')
            ->and($entry['params'])->not->toHaveKey('code');
    }

    expect(fn (): DeezerOAuthTokenData => $client->exchangeAuthorizationCode('  '))
        ->toThrow(InvalidArgumentException::class);

    DeezerTestHelper::configure(['app_secret' => null]);
    $missingSecretClient = new DeezerClient;

    expect(fn (): DeezerOAuthTokenData => $missingSecretClient->exchangeAuthorizationCode('code'))
        ->toThrow(DeezerApiException::class);
});

it('keeps telemetry strictly isolated per DeezerClient instance', function (): void {
    Http::fake([
        'api.deezer.com/track/3135556*' => Http::response(DeezerTestHelper::fixture('track')),
    ]);

    $first = new DeezerClient;
    $second = new DeezerClient;

    $first->getTrack(3135556);
    $first->getTrack(3135556);

    expect($first->getCallCount())->toBe(1)
        ->and($first->getCacheHitCount())->toBe(1)
        ->and($second->getCallCount())->toBe(0)
        ->and($second->getCacheHitCount())->toBe(0);

    $second->getTrack(3135556);

    expect($second->getCallCount())->toBe(0)
        ->and($second->getCacheHitCount())->toBe(1);

    $first->resetTelemetry();

    expect($first->getCallCount())->toBe(0)
        ->and($first->getCacheHitCount())->toBe(0)
        ->and($first->getCallLog())->toBeEmpty()
        ->and($second->getCacheHitCount())->toBe(1);
});
