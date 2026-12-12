<?php

declare(strict_types=1);

use App\Clients\LastFmClient;
use App\Data\LastFm\ChartTrackEntryData;
use App\Data\LastFm\ChartWindowData;
use App\Data\LastFm\TrackMetadataData;
use App\Data\LastFm\UserProfileData;
use App\Exceptions\LastFmApiException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\LastFmTestHelper;

beforeEach(function (): void {
    Http::preventStrayRequests();
    LastFmTestHelper::resetStaticState();
    LastFmTestHelper::configure();
});

it('resolves LastFmClient as a singleton from LastFmServiceProvider', function (): void {
    $first = app(LastFmClient::class);
    $second = app(LastFmClient::class);

    expect($first)->toBeInstanceOf(LastFmClient::class)
        ->and($first)->toBe($second);
});

it('caches track info under lastfm prefix and serves subsequent calls from cache', function (): void {
    $cacheKey = LastFmClient::cacheKey('track.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Creep',
        'autocorrect' => 1,
    ]);

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::sequence()
            ->push(LastFmTestHelper::fixture('track_getinfo'))
            ->push(LastFmTestHelper::fixture('track_getinfo_without_album')),
    ]);

    $client = new LastFmClient;
    $first = $client->getTrackInfo('Radiohead', 'Creep');
    $second = $client->getTrackInfo('Radiohead', 'Creep');

    expect($first)->toBeInstanceOf(TrackMetadataData::class)
        ->and($first->album)->toBe('Pablo Honey')
        ->and($second)->toBeInstanceOf(TrackMetadataData::class)
        ->and($second->album)->toBe('Pablo Honey')
        ->and(str_starts_with($cacheKey, LastFmClient::CACHE_PREFIX))->toBeTrue()
        ->and(Cache::has($cacheKey))->toBeTrue()
        ->and($client->getCallCount())->toBe(1)
        ->and($client->getCacheHitCount())->toBe(1);

    Http::assertSentCount(1);
});

it('never reads or writes cache for getWeeklyChartList and supports single-object chart quirk', function (): void {
    $cacheKey = LastFmClient::cacheKey('user.getweeklychartlist', ['user' => 'testuser']);
    Cache::forever($cacheKey, ['weeklychartlist' => ['chart' => []]]);

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::sequence()
            ->push(LastFmTestHelper::fixture('user_getweeklychartlist'))
            ->push(LastFmTestHelper::fixture('user_getweeklychartlist_single_object')),
    ]);

    $client = new LastFmClient;

    // Even when pre-populated, cache:false must ignore cache and hit HTTP.
    $first = $client->getWeeklyChartList('testuser');

    Cache::forget($cacheKey);
    $second = $client->getWeeklyChartList('testuser');

    expect($first)->toBeInstanceOf(Collection::class)
        ->and($first)->toHaveCount(3)
        ->and($first->first())->toBeInstanceOf(ChartWindowData::class)
        ->and($second)->toBeInstanceOf(Collection::class)
        ->and($second)->toHaveCount(1)
        ->and($second[0])->toBeInstanceOf(ChartWindowData::class)
        ->and($second[0]->from)->toBe(1704067200)
        ->and($second[0]->to)->toBe(1704672000)
        ->and(Cache::has($cacheKey))->toBeFalse()
        ->and($client->getCallCount())->toBe(2)
        ->and($client->getCacheHitCount())->toBe(0);

    Http::assertSentCount(2);
});

it('fetches raw user info and unfiltered weekly track lists supporting single-object track quirk', function (): void {
    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) {
            return match ($request['method']) {
                'user.getinfo' => Http::response(LastFmTestHelper::fixture('user_getinfo')),
                'user.getweeklytrackchart' => match ((string) $request['from']) {
                    '1704067200' => Http::response(LastFmTestHelper::fixture('user_getweeklytrackchart')),
                    '1704672000' => Http::response(LastFmTestHelper::fixture('user_getweeklytrackchart_single')),
                    default => Http::response([], 404),
                },
                default => Http::response([], 404),
            };
        },
    ]);

    $client = new LastFmClient;
    $profile = $client->getUserInfo('testuser');
    $tracks = $client->getWeeklyTrackList('testuser', 1704067200, 1704672000);
    $singleTrack = $client->getWeeklyTrackList('testuser', 1704672000, 1705276800);

    expect($profile)->toBeInstanceOf(UserProfileData::class)
        ->and($profile->username)->toBe('testuser')
        ->and($profile->registeredAt)->toBe(1704067200)
        ->and($tracks)->toBeInstanceOf(Collection::class)
        ->and($tracks)->toHaveCount(3)
        ->and($tracks[0])->toBeInstanceOf(ChartTrackEntryData::class)
        ->and($tracks[0]->track)->toBe('Creep')
        ->and($tracks[2]->track)->toBe('Hyperballad')
        ->and($singleTrack)->toBeInstanceOf(Collection::class)
        ->and($singleTrack)->toHaveCount(1)
        ->and($singleTrack[0])->toBeInstanceOf(ChartTrackEntryData::class)
        ->and($singleTrack[0]->track)->toBe('Creep');
});

it('throws LastFmApiException on HTTP 200 Last.fm logical errors without caching the failure or leaking api_key', function (): void {
    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::sequence()
            ->push(LastFmTestHelper::fixture('error_user_not_found'), 200)
            ->push(LastFmTestHelper::fixture('user_getinfo'), 200),
    ]);

    $client = new LastFmClient;
    $cacheKey = LastFmClient::cacheKey('user.getinfo', ['user' => 'ghostuser']);

    try {
        $client->getUserInfo('ghostuser');
        $this->fail('Expected LastFmApiException was not thrown.');
    } catch (LastFmApiException $exception) {
        expect($exception->method)->toBe('user.getinfo')
            ->and($exception->apiErrorCode)->toBe(6)
            ->and($exception->params)->toBe(['user' => 'ghostuser'])
            ->and($exception->params)->not->toHaveKey('api_key');
    }

    expect(Cache::has($cacheKey))->toBeFalse();

    // Subsequent call must still perform HTTP and succeed once API recovers.
    $recovered = $client->getUserInfo('ghostuser');

    expect($recovered)->toBeInstanceOf(UserProfileData::class)
        ->and($recovered->username)->toBe('testuser');
    Http::assertSentCount(2);
});

it('retries HTTP 500 errors with Sleep::fake and throws LastFmApiException with httpStatus without caching', function (): void {
    Sleep::fake();

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::response(LastFmTestHelper::fixture('error_operation_failed'), 500),
    ]);

    $client = new LastFmClient;
    $cacheKey = LastFmClient::cacheKey('track.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Creep',
        'autocorrect' => 1,
    ]);

    try {
        $client->getTrackInfo('Radiohead', 'Creep');
        $this->fail('Expected LastFmApiException was not thrown.');
    } catch (LastFmApiException $exception) {
        expect($exception->method)->toBe('track.getinfo')
            ->and($exception->httpStatus)->toBe(500)
            ->and($exception->params)->not->toHaveKey('api_key');
    }

    expect(Cache::has($cacheKey))->toBeFalse();
    Http::assertSentCount(2);
});

it('does not throw TypeError on construction when api_key is missing and throws LastFmApiException on API calls', function (): void {
    LastFmTestHelper::configure(['key' => null]);

    Http::fake();

    $client = new LastFmClient;

    expect(fn (): UserProfileData => $client->getUserInfo('testuser'))
        ->toThrow(LastFmApiException::class);

    LastFmTestHelper::configure(['key' => '']);

    $emptyKeyClient = new LastFmClient;

    expect(fn (): TrackMetadataData => $emptyKeyClient->getTrackInfo('Radiohead', 'Creep'))
        ->toThrow(LastFmApiException::class);

    Http::assertNothingSent();
});

it('fetches track info batch concurrently for misses while serving cache hits and caching results', function (): void {
    $cachedKey = LastFmClient::cacheKey('track.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Creep',
        'autocorrect' => 1,
    ]);
    Cache::forever($cachedKey, LastFmTestHelper::fixture('track_getinfo')['track']);

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) {
            return match ($request['track']) {
                'Glory Box' => Http::response(LastFmTestHelper::fixture('track_getinfo_without_album')),
                'Hyperballad' => Http::response(LastFmTestHelper::fixture('track_getinfo_single_tag')),
                default => Http::response([], 404),
            };
        },
    ]);

    $client = new LastFmClient;
    $pairs = [
        "Radiohead\0Creep" => ['artist' => 'Radiohead', 'track' => 'Creep'],
        "Portishead\0Glory Box" => ['artist' => 'Portishead', 'track' => 'Glory Box'],
        "Björk\0Hyperballad" => ['artist' => 'Björk', 'track' => 'Hyperballad'],
    ];

    $results = $client->getTrackInfoBatch($pairs, concurrency: 1);

    $withoutAlbumCacheKey = LastFmClient::cacheKey('track.getinfo', [
        'artist' => 'Portishead',
        'track' => 'Glory Box',
        'autocorrect' => 1,
    ]);

    expect(array_keys($results))->toBe(["Radiohead\0Creep", "Portishead\0Glory Box", "Björk\0Hyperballad"])
        ->and($results["Radiohead\0Creep"])->toBeInstanceOf(TrackMetadataData::class)
        ->and($results["Radiohead\0Creep"]->album)->toBe('Pablo Honey')
        ->and($results["Radiohead\0Creep"]->needsReview)->toBeFalse()
        ->and($results["Portishead\0Glory Box"]->album)->toBe(TrackMetadataData::UNKNOWN_ALBUM)
        ->and($results["Portishead\0Glory Box"]->needsReview)->toBeFalse()
        ->and(Cache::has($withoutAlbumCacheKey))->toBeTrue()
        ->and($results["Björk\0Hyperballad"]->album)->toBe('Post')
        ->and($results["Björk\0Hyperballad"]->tags)->toBe(['electronic'])
        ->and($results["Björk\0Hyperballad"]->needsReview)->toBeFalse()
        ->and($client->getCacheHitCount())->toBe(1)
        ->and($client->getCallCount())->toBe(2);

    Http::assertSentCount(2);

    // Second identical batch must be served 100% from cache with 0 extra HTTP calls.
    $cachedResults = $client->getTrackInfoBatch($pairs, concurrency: 2);

    expect($cachedResults["Björk\0Hyperballad"]->album)->toBe('Post')
        ->and($client->getCacheHitCount())->toBe(4)
        ->and($client->getCallCount())->toBe(2);

    Http::assertSentCount(2);
});

it('keeps telemetry strictly instance-scoped with zero cross-instance leakage', function (): void {
    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) {
            return match ($request['method']) {
                'user.getinfo' => Http::response(LastFmTestHelper::fixture('user_getinfo')),
                'track.getinfo' => Http::response(LastFmTestHelper::fixture('track_getinfo')),
                default => Http::response([], 404),
            };
        },
    ]);

    $firstClient = new LastFmClient;
    $secondClient = new LastFmClient;

    $firstClient->getUserInfo('testuser');
    $firstClient->getTrackInfo('Radiohead', 'Creep');
    $firstClient->getTrackInfo('Radiohead', 'Creep');

    expect($firstClient->getCallCount())->toBe(2)
        ->and($firstClient->getCacheHitCount())->toBe(1)
        ->and($firstClient->getCallLog())->toHaveCount(2)
        ->and($secondClient->getCallCount())->toBe(0)
        ->and($secondClient->getCacheHitCount())->toBe(0)
        ->and($secondClient->getCallLog())->toBeEmpty();

    $secondClient->getTrackInfo('Radiohead', 'Creep');

    expect($secondClient->getCallCount())->toBe(0)
        ->and($secondClient->getCacheHitCount())->toBe(1);

    $firstClient->resetTelemetry();

    expect($firstClient->getCallCount())->toBe(0)
        ->and($firstClient->getCacheHitCount())->toBe(0)
        ->and($firstClient->getCallLog())->toBeEmpty()
        ->and($secondClient->getCacheHitCount())->toBe(1);
});

it('returns fallback with needsReview true without caching when a batch track.getinfo item returns transient error 8', function (): void {
    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) {
            return match ($request['track']) {
                'Creep' => Http::response(LastFmTestHelper::fixture('track_getinfo'), 200),
                'Missing Track' => Http::response(LastFmTestHelper::fixture('error_operation_failed'), 200),
                default => Http::response([], 404),
            };
        },
    ]);

    $client = new LastFmClient;
    $validCacheKey = LastFmClient::cacheKey('track.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Creep',
        'autocorrect' => 1,
    ]);
    $failedCacheKey = LastFmClient::cacheKey('track.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Missing Track',
        'autocorrect' => 1,
    ]);

    $results = $client->getTrackInfoBatch([
        "Radiohead\0Creep" => ['artist' => 'Radiohead', 'track' => 'Creep'],
        "Radiohead\0Missing Track" => ['artist' => 'Radiohead', 'track' => 'Missing Track'],
    ]);

    expect($results)->toHaveCount(2)
        ->and($results["Radiohead\0Creep"]->album)->toBe('Pablo Honey')
        ->and($results["Radiohead\0Creep"]->needsReview)->toBeFalse()
        ->and($results["Radiohead\0Missing Track"])->toEqual(TrackMetadataData::unknown(needsReview: true))
        ->and($results["Radiohead\0Missing Track"]->needsReview)->toBeTrue()
        ->and(Cache::has($validCacheKey))->toBeTrue()
        ->and(Cache::has($failedCacheKey))->toBeFalse();
});

it('returns fallback with needsReview true without caching on error 6 track not found in getTrackInfoBatch', function (): void {
    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) {
            return match ($request['track']) {
                'Creep' => Http::response(LastFmTestHelper::fixture('track_getinfo'), 200),
                'Nonexistent Song' => Http::response([
                    'error' => 6,
                    'message' => 'Track not found',
                ], 200),
                default => Http::response([], 404),
            };
        },
    ]);

    $client = new LastFmClient;
    $validCacheKey = LastFmClient::cacheKey('track.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Creep',
        'autocorrect' => 1,
    ]);
    $missingCacheKey = LastFmClient::cacheKey('track.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Nonexistent Song',
        'autocorrect' => 1,
    ]);

    $pairs = [
        "Radiohead\0Nonexistent Song" => ['artist' => 'Radiohead', 'track' => 'Nonexistent Song'],
        "Radiohead\0Creep" => ['artist' => 'Radiohead', 'track' => 'Creep'],
    ];

    $results = $client->getTrackInfoBatch($pairs);

    expect($results)->toHaveCount(2)
        ->and($results["Radiohead\0Creep"]->album)->toBe('Pablo Honey')
        ->and($results["Radiohead\0Creep"]->needsReview)->toBeFalse()
        ->and($results["Radiohead\0Nonexistent Song"])->toEqual(TrackMetadataData::unknown(needsReview: true))
        ->and($results["Radiohead\0Nonexistent Song"]->needsReview)->toBeTrue()
        ->and(Cache::has($validCacheKey))->toBeTrue()
        ->and(Cache::has($missingCacheKey))->toBeFalse();

    Http::assertSentCount(2);

    // Second call must serve Creep from cache and retry Nonexistent Song over HTTP without caching the error.
    $retriedResults = $client->getTrackInfoBatch($pairs);

    expect($retriedResults["Radiohead\0Nonexistent Song"])->toEqual(TrackMetadataData::unknown(needsReview: true))
        ->and($retriedResults["Radiohead\0Nonexistent Song"]->needsReview)->toBeTrue()
        ->and($client->getCacheHitCount())->toBe(1)
        ->and(Cache::has($missingCacheKey))->toBeFalse();

    Http::assertSentCount(3);
});

it('returns fallback with needsReview true without caching in getTrackInfoBatch on rate limit error 29', function (): void {
    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) {
            return match ($request['track']) {
                'Creep' => Http::response(LastFmTestHelper::fixture('track_getinfo'), 200),
                'Rate Limited Track' => Http::response([
                    'error' => 29,
                    'message' => 'Rate limit exceeded',
                ], 200),
                default => Http::response([], 404),
            };
        },
    ]);

    $client = new LastFmClient;
    $validCacheKey = LastFmClient::cacheKey('track.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Creep',
        'autocorrect' => 1,
    ]);
    $rateLimitedCacheKey = LastFmClient::cacheKey('track.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Rate Limited Track',
        'autocorrect' => 1,
    ]);

    $results = $client->getTrackInfoBatch([
        "Radiohead\0Creep" => ['artist' => 'Radiohead', 'track' => 'Creep'],
        "Radiohead\0Rate Limited Track" => ['artist' => 'Radiohead', 'track' => 'Rate Limited Track'],
    ]);

    expect($results)->toHaveCount(2)
        ->and($results["Radiohead\0Creep"]->album)->toBe('Pablo Honey')
        ->and($results["Radiohead\0Rate Limited Track"])->toEqual(TrackMetadataData::unknown(needsReview: true))
        ->and($results["Radiohead\0Rate Limited Track"]->needsReview)->toBeTrue()
        ->and(Cache::has($validCacheKey))->toBeTrue()
        ->and(Cache::has($rateLimitedCacheKey))->toBeFalse();
});

it('returns fallback with needsReview true without caching in getTrackInfoBatch on HTTP 500 and invalid JSON payloads', function (): void {
    Sleep::fake();

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) {
            return match ($request['track']) {
                'Server Error Track' => Http::response(LastFmTestHelper::fixture('error_operation_failed'), 500),
                'Broken Json Track' => Http::response('not-valid-json', 200, ['Content-Type' => 'text/plain']),
                default => Http::response([], 404),
            };
        },
    ]);

    $client = new LastFmClient;
    $serverErrorCacheKey = LastFmClient::cacheKey('track.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Server Error Track',
        'autocorrect' => 1,
    ]);
    $invalidJsonCacheKey = LastFmClient::cacheKey('track.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Broken Json Track',
        'autocorrect' => 1,
    ]);

    $results = $client->getTrackInfoBatch([
        "Radiohead\0Server Error Track" => ['artist' => 'Radiohead', 'track' => 'Server Error Track'],
        "Radiohead\0Broken Json Track" => ['artist' => 'Radiohead', 'track' => 'Broken Json Track'],
    ]);

    expect($results)->toHaveCount(2)
        ->and($results["Radiohead\0Server Error Track"])->toEqual(TrackMetadataData::unknown(needsReview: true))
        ->and($results["Radiohead\0Broken Json Track"])->toEqual(TrackMetadataData::unknown(needsReview: true))
        ->and(Cache::has($serverErrorCacheKey))->toBeFalse()
        ->and(Cache::has($invalidJsonCacheKey))->toBeFalse();
});
