<?php

declare(strict_types=1);

use App\Clients\LastFmClient;
use App\Data\LastFm\ChartWindowData;
use App\Data\LastFm\LastFmUserProfileData;
use App\Data\LastFm\TrackMetadataData;
use App\Data\LastFm\WeeklyTrackEntryData;
use App\Exceptions\LastFmApiException;
use Illuminate\Http\Client\Request;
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

it('isolates v2 cache keys under lastfm:v2 prefix from legacy lfm cache keys', function (): void {
    $legacyKey = 'lfm.track.getinfo.'.md5(serialize(['artist' => 'Radiohead', 'track' => 'Creep']));
    Cache::forever($legacyKey, ['track' => ['album' => ['title' => 'Legacy Cached Album']]]);

    $v2Key = LastFmClient::v2CacheKey('track.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Creep',
    ]);

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::sequence()
            ->push(LastFmTestHelper::fixture('track_getinfo'))
            ->push(LastFmTestHelper::fixture('track_getinfo_without_album')),
    ]);

    $client = new LastFmClient;
    $first = $client->fetchTrackMetadata('Radiohead', 'Creep');
    $second = $client->fetchTrackMetadata('Radiohead', 'Creep');

    expect($first)->toBeInstanceOf(TrackMetadataData::class)
        ->and($first->album)->toBe('Pablo Honey')
        ->and($second->album)->toBe('Pablo Honey')
        ->and(Cache::has($v2Key))->toBeTrue()
        ->and($client->getV2CallCount())->toBe(1)
        ->and($client->getV2CacheHitCount())->toBe(1);

    Http::assertSentCount(1);
});

it('never reads or writes cache for fetchWeeklyChartWindows and supports single-object chart quirk', function (): void {
    $cacheKey = LastFmClient::v2CacheKey('user.getweeklychartlist', ['user' => 'testuser']);
    Cache::forever($cacheKey, ['weeklychartlist' => ['chart' => []]]);

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::sequence()
            ->push(LastFmTestHelper::fixture('user_getweeklychartlist'))
            ->push(LastFmTestHelper::fixture('user_getweeklychartlist_single_object')),
    ]);

    $client = new LastFmClient;

    // Even when pre-populated, cache:false must ignore cache and hit HTTP.
    $first = $client->fetchWeeklyChartWindows('testuser');

    Cache::forget($cacheKey);
    $second = $client->fetchWeeklyChartWindows('testuser');

    expect($first)->toHaveCount(3)
        ->and($first->first())->toBeInstanceOf(ChartWindowData::class)
        ->and($second)->toHaveCount(1)
        ->and($second->first()?->from)->toBe(1704067200)
        ->and($second->first()?->to)->toBe(1704672000)
        ->and(Cache::has($cacheKey))->toBeFalse()
        ->and($client->getV2CallCount())->toBe(2)
        ->and($client->getV2CacheHitCount())->toBe(0);

    Http::assertSentCount(2);
});

it('fetches typed user profile and weekly track entries supporting single-object track quirk and strict rank limit', function (): void {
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
    $profile = $client->fetchUserProfile('testuser');
    $limitedTracks = $client->fetchWeeklyTrackEntries('testuser', 1704067200, 1704672000, 2);
    $singleTrack = $client->fetchWeeklyTrackEntries('testuser', 1704672000, 1705276800, 10);

    expect($profile)->toBeInstanceOf(LastFmUserProfileData::class)
        ->and($profile->username)->toBe('testuser')
        ->and($profile->registeredAt)->toBe(1704067200)
        ->and($limitedTracks)->toHaveCount(2)
        ->and($limitedTracks->first())->toBeInstanceOf(WeeklyTrackEntryData::class)
        ->and($limitedTracks->pluck('rank')->all())->toBe([1, 2])
        ->and($singleTrack)->toHaveCount(1)
        ->and($singleTrack->first()?->track)->toBe('Creep');
});

it('throws LastFmApiException on HTTP 200 Last.fm logical errors without caching the failure or leaking api_key', function (): void {
    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::sequence()
            ->push(LastFmTestHelper::fixture('error_user_not_found'), 200)
            ->push(LastFmTestHelper::fixture('user_getinfo'), 200),
    ]);

    $client = new LastFmClient;
    $cacheKey = LastFmClient::v2CacheKey('user.getinfo', ['user' => 'ghostuser']);

    try {
        $client->fetchUserProfile('ghostuser');
        $this->fail('Expected LastFmApiException was not thrown.');
    } catch (LastFmApiException $exception) {
        expect($exception->method)->toBe('user.getinfo')
            ->and($exception->apiErrorCode)->toBe(6)
            ->and($exception->params)->toBe(['user' => 'ghostuser'])
            ->and($exception->params)->not->toHaveKey('api_key');
    }

    expect(Cache::has($cacheKey))->toBeFalse();

    // Subsequent call must still perform HTTP and succeed once API recovers.
    $recovered = $client->fetchUserProfile('ghostuser');

    expect($recovered->username)->toBe('testuser');
    Http::assertSentCount(2);
});

it('retries HTTP 500 errors with Sleep::fake and throws LastFmApiException with httpStatus without caching', function (): void {
    Sleep::fake();

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::response(LastFmTestHelper::fixture('error_operation_failed'), 500),
    ]);

    $client = new LastFmClient;
    $cacheKey = LastFmClient::v2CacheKey('track.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Creep',
    ]);

    try {
        $client->fetchTrackMetadata('Radiohead', 'Creep');
        $this->fail('Expected LastFmApiException was not thrown.');
    } catch (LastFmApiException $exception) {
        expect($exception->method)->toBe('track.getinfo')
            ->and($exception->httpStatus)->toBe(500)
            ->and($exception->params)->not->toHaveKey('api_key');
    }

    expect(Cache::has($cacheKey))->toBeFalse();
    Http::assertSentCount(2);
});

it('does not throw TypeError on construction when api_key is missing and throws LastFmApiException on v2 calls', function (): void {
    LastFmTestHelper::configure(['key' => null]);

    Http::fake();

    $client = new LastFmClient;

    expect(fn (): LastFmUserProfileData => $client->fetchUserProfile('testuser'))
        ->toThrow(LastFmApiException::class);

    LastFmTestHelper::configure(['key' => '']);

    $emptyKeyClient = new LastFmClient;

    expect(fn (): TrackMetadataData => $emptyKeyClient->fetchTrackMetadata('Radiohead', 'Creep'))
        ->toThrow(LastFmApiException::class);

    Http::assertNothingSent();
});

it('fetches track metadata batch concurrently for misses while serving cache hits and caching results', function (): void {
    $cachedKey = LastFmClient::v2CacheKey('track.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Creep',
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

    $results = $client->fetchTrackMetadataBatch($pairs, concurrency: 1);

    expect($results)->toHaveKeys(["Radiohead\0Creep", "Portishead\0Glory Box", "Björk\0Hyperballad"])
        ->and($results["Radiohead\0Creep"]->album)->toBe('Pablo Honey')
        ->and($results["Portishead\0Glory Box"]->album)->toBe(TrackMetadataData::UNKNOWN_ALBUM)
        ->and($results["Björk\0Hyperballad"]->album)->toBe('Post')
        ->and($results["Björk\0Hyperballad"]->tags)->toBe(['electronic'])
        ->and($client->getV2CacheHitCount())->toBe(1)
        ->and($client->getV2CallCount())->toBe(2);

    Http::assertSentCount(2);

    // Second identical batch must be served 100% from v2 cache with 0 extra HTTP calls.
    $cachedResults = $client->fetchTrackMetadataBatch($pairs, concurrency: 2);

    expect($cachedResults["Björk\0Hyperballad"]->album)->toBe('Post')
        ->and($client->getV2CacheHitCount())->toBe(4)
        ->and($client->getV2CallCount())->toBe(2);

    Http::assertSentCount(2);
});

it('keeps v2 telemetry strictly instance-scoped with zero cross-instance leakage', function (): void {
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

    $firstClient->fetchUserProfile('testuser');
    $firstClient->fetchTrackMetadata('Radiohead', 'Creep');
    $firstClient->fetchTrackMetadata('Radiohead', 'Creep');

    expect($firstClient->getV2CallCount())->toBe(2)
        ->and($firstClient->getV2CacheHitCount())->toBe(1)
        ->and($firstClient->getV2CallLog())->toHaveCount(2)
        ->and($secondClient->getV2CallCount())->toBe(0)
        ->and($secondClient->getV2CacheHitCount())->toBe(0)
        ->and($secondClient->getV2CallLog())->toBeEmpty();

    $secondClient->fetchTrackMetadata('Radiohead', 'Creep');

    expect($secondClient->getV2CallCount())->toBe(0)
        ->and($secondClient->getV2CacheHitCount())->toBe(1);

    $firstClient->resetV2Telemetry();

    expect($firstClient->getV2CallCount())->toBe(0)
        ->and($firstClient->getV2CacheHitCount())->toBe(0)
        ->and($firstClient->getV2CallLog())->toBeEmpty()
        ->and($secondClient->getV2CacheHitCount())->toBe(1);
});

it('throws LastFmApiException when a batch track.getinfo item returns a logical error without caching it', function (): void {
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
    $failedCacheKey = LastFmClient::v2CacheKey('track.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Missing Track',
    ]);

    try {
        $client->fetchTrackMetadataBatch([
            "Radiohead\0Creep" => ['artist' => 'Radiohead', 'track' => 'Creep'],
            "Radiohead\0Missing Track" => ['artist' => 'Radiohead', 'track' => 'Missing Track'],
        ]);
        $this->fail('Expected LastFmApiException was not thrown.');
    } catch (LastFmApiException $exception) {
        expect($exception->method)->toBe('track.getinfo')
            ->and($exception->apiErrorCode)->toBe(8)
            ->and($exception->params)->not->toHaveKey('api_key');
    }

    expect(Cache::has($failedCacheKey))->toBeFalse();
});
