<?php

declare(strict_types=1);

use App\Clients\LastFmClient;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\LastFmTestHelper;

beforeEach(function (): void {
    Http::preventStrayRequests();
    LastFmTestHelper::resetStaticState();
    LastFmTestHelper::configure();
});

it('fetches user info with required query parameters and extracts the user data key', function (): void {
    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::response(LastFmTestHelper::fixture('user_getinfo')),
    ]);

    $client = new LastFmClient;
    $user = $client->getUserInfo('testuser');

    expect($user->get('name'))->toBe('testuser')
        ->and(data_get($user->get('registered'), 'unixtime'))->toBe('1704067200');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://ws.audioscrobbler.com/2.0/?api_key=test-api-key&format=json&method=user.getinfo&user=testuser');
});

it('fetches weekly chart list with required query parameters and extracts chart entries', function (): void {
    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::response(LastFmTestHelper::fixture('user_getweeklychartlist')),
    ]);

    $client = new LastFmClient;
    $charts = $client->getWeeklyChartList('testuser');

    expect($charts)->toHaveCount(3)
        ->and($charts->first())->toMatchArray([
            'from' => '1702857600',
            'to' => '1703462400',
        ]);

    Http::assertSent(fn (Request $request): bool => LastFmTestHelper::queryParams($request) === [
        'api_key' => 'test-api-key',
        'format' => 'json',
        'method' => 'user.getweeklychartlist',
        'user' => 'testuser',
    ]);
});

it('fetches weekly track list with from and to timestamps and extracts track entries', function (): void {
    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::response(LastFmTestHelper::fixture('user_getweeklytrackchart')),
    ]);

    $client = new LastFmClient;
    $tracks = $client->getWeeklyTrackList('testuser', 1704067200, 1704672000);

    expect($tracks)->toHaveCount(3)
        ->and($tracks->first()['name'])->toBe('Creep')
        ->and($tracks->first()['artist']['#text'])->toBe('Radiohead')
        ->and($tracks->first()['@attr']['rank'])->toBe('1');

    Http::assertSent(fn (Request $request): bool => LastFmTestHelper::queryParams($request) === [
        'api_key' => 'test-api-key',
        'format' => 'json',
        'method' => 'user.getweeklytrackchart',
        'user' => 'testuser',
        'from' => '1704067200',
        'to' => '1704672000',
    ]);
});

it('fetches track info with artist and track parameters and extracts the track data key', function (): void {
    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::response(LastFmTestHelper::fixture('track_getinfo')),
    ]);

    $client = new LastFmClient;
    $track = $client->getTrackInfo('Radiohead', 'Creep');

    expect($track->get('name'))->toBe('Creep')
        ->and(data_get($track->get('album'), 'title'))->toBe('Pablo Honey')
        ->and(data_get($track, 'toptags.tag'))->toHaveCount(2);

    Http::assertSent(fn (Request $request): bool => LastFmTestHelper::queryParams($request) === [
        'api_key' => 'test-api-key',
        'format' => 'json',
        'method' => 'track.getinfo',
        'artist' => 'Radiohead',
        'track' => 'Creep',
    ]);
});

it('fetches album info with artist and album parameters and extracts the album data key', function (): void {
    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::response(LastFmTestHelper::fixture('album_getinfo')),
    ]);

    $client = new LastFmClient;
    $album = $client->getAlbumInfo('Radiohead', 'Pablo Honey');

    expect($album->get('name'))->toBe('Pablo Honey')
        ->and($album->get('artist'))->toBe('Radiohead')
        ->and(data_get($album, 'tracks.track'))->toHaveCount(2);

    Http::assertSent(fn (Request $request): bool => LastFmTestHelper::queryParams($request) === [
        'api_key' => 'test-api-key',
        'format' => 'json',
        'method' => 'album.getinfo',
        'artist' => 'Radiohead',
        'album' => 'Pablo Honey',
    ]);
});

it('caches responses forever on cached methods without repeating HTTP requests or call log entries', function (): void {
    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::sequence()
            ->push(LastFmTestHelper::fixture('track_getinfo'))
            ->push(LastFmTestHelper::fixture('track_getinfo_without_album')),
    ]);

    $client = new LastFmClient;
    $first = $client->getTrackInfo('Radiohead', 'Creep');
    $second = $client->getTrackInfo('Radiohead', 'Creep');

    expect($first->toArray())->toBe($second->toArray())
        ->and(data_get($second->get('album'), 'title'))->toBe('Pablo Honey')
        ->and(LastFmClient::getCallCount())->toBe(1);

    Http::assertSentCount(1);
});

it('bypasses cache on getWeeklyChartList and fetches fresh responses on each call', function (): void {
    $firstFixture = LastFmTestHelper::fixture('user_getweeklychartlist');
    $secondFixture = $firstFixture;
    $secondFixture['weeklychartlist']['chart'][] = [
        '#text' => '',
        'from' => '1705276800',
        'to' => '1705881600',
    ];

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::sequence()
            ->push($firstFixture)
            ->push($secondFixture),
    ]);

    $client = new LastFmClient;
    $first = $client->getWeeklyChartList('testuser');
    $second = $client->getWeeklyChartList('testuser');

    expect($first)->toHaveCount(3)
        ->and($second)->toHaveCount(4)
        ->and(LastFmClient::getCallCount())->toBe(2);

    Http::assertSentCount(2);
});

it('throws an exception when Last.fm returns an HTTP 500 error', function (): void {
    Sleep::fake();

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::response(LastFmTestHelper::fixture('error_operation_failed'), 500),
    ]);

    $client = new LastFmClient;

    expect(fn () => $client->getTrackInfo('Radiohead', 'Creep'))
        ->toThrow(Exception::class);

    // Confirm the concrete exception thrown due to PendingRequest::retry(2, 200) default $throw = true.
    try {
        $client->getUserInfo('testuser');
        $this->fail('Expected exception was not thrown.');
    } catch (RequestException $exception) {
        expect($exception->response->status())->toBe(500)
            ->and($exception->getMessage())->toContain('500');
    }

    Http::assertSentCount(4);
});

it('tracks call log, call count, resets call log, and returns configured default user', function (): void {
    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::sequence()
            ->push(LastFmTestHelper::fixture('user_getinfo'))
            ->push(LastFmTestHelper::fixture('album_getinfo')),
    ]);

    $client = new LastFmClient;
    $client->getUserInfo('testuser');
    $client->getAlbumInfo('Radiohead', 'Pablo Honey');

    expect($client->getDefaultUser())->toBe('testuser')
        ->and(LastFmClient::getCallCount())->toBe(2)
        ->and(LastFmClient::getCallLog()->all())->toBe([
            [
                'method' => 'user.getinfo',
                'params' => ['user' => 'testuser'],
            ],
            [
                'method' => 'album.getinfo',
                'params' => ['artist' => 'Radiohead', 'album' => 'Pablo Honey'],
            ],
        ]);

    LastFmClient::resetCallLog();

    expect(LastFmClient::getCallCount())->toBe(0)
        ->and(LastFmClient::getCallLog()->isEmpty())->toBeTrue();
});
