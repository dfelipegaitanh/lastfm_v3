<?php

declare(strict_types=1);

namespace App\Clients;

use const JSON_THROW_ON_ERROR;

use App\Data\LastFm\ChartWindowData;
use App\Data\LastFm\LastFmUserProfileData;
use App\Data\LastFm\TrackMetadataData;
use App\Data\LastFm\WeeklyTrackEntryData;
use App\Exceptions\LastFmApiException;
use Deprecated;
use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

use function array_chunk;
use function array_filter;
use function array_is_list;
use function array_key_exists;
use function array_merge;
use function array_values;
use function count;
use function hash;
use function is_array;
use function is_numeric;
use function is_string;
use function json_encode;
use function ksort;
use function max;
use function md5;
use function serialize;
use function sprintf;

final class LastFmClient
{
    public const string CACHE_PREFIX = 'lastfm:';

    private ?string $apiKey;

    private string $baseUrl;

    private int $cacheHits = 0;

    /**
     * @var array<int, array{method: string, params: array<string, mixed>}>
     */
    private array $callLog = [];

    private ?string $defaultUser;

    /**
     * @var array<int, array{method: string, params: array<string, mixed>}>
     */
    private static array $legacyCallLog = [];

    public function __construct()
    {
        $url = config('services.lastfm.url', 'http://ws.audioscrobbler.com/2.0/');
        $key = config('services.lastfm.key');
        $user = config('services.lastfm.user');

        $this->baseUrl = is_string($url) && $url !== ''
            ? $url
            : 'http://ws.audioscrobbler.com/2.0/';
        $this->apiKey = is_string($key) ? $key : null;
        $this->defaultUser = is_string($user) ? $user : null;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public static function cacheKey(string $method, array $params): string
    {
        ksort($params);

        return self::CACHE_PREFIX.$method.':'.hash('sha256', json_encode($params, JSON_THROW_ON_ERROR));
    }

    #[Deprecated('Use the typed LastFmClient::fetch*() / getCallLog() methods instead.')]
    /**
     * @deprecated Use the typed LastFmClient::fetch*() / getCallLog() methods instead.
     */
    public static function legacyGetCallCount(): int
    {
        return count(self::$legacyCallLog);
    }

    #[Deprecated('Use the typed LastFmClient::fetch*() / getCallLog() methods instead.')]
    /**
     * @deprecated Use the typed LastFmClient::fetch*() / getCallLog() methods instead.
     *
     * @return Collection<int, array{method: string, params: array<string, mixed>}>
     */
    public static function legacyGetCallLog(): Collection
    {
        return Collection::make(self::$legacyCallLog);
    }

    #[Deprecated('Use the typed LastFmClient::fetch*() / getCallLog() methods instead.')]
    /**
     * @deprecated Use the typed LastFmClient::fetch*() / getCallLog() methods instead.
     */
    public static function legacyResetCallLog(): void
    {
        self::$legacyCallLog = [];
    }

    public function fetchTrackMetadata(string $artist, string $track): TrackMetadataData
    {
        $data = $this->resolve(
            method: 'track.getinfo',
            params: ['artist' => $artist, 'track' => $track],
            dataKey: 'track',
            cache: true,
        );

        return TrackMetadataData::fromApi($data);
    }

    /**
     * @param  array<string, array{artist: string, track: string}>  $pairs
     * @return array<string, TrackMetadataData>
     */
    public function fetchTrackMetadataBatch(array $pairs, int $concurrency = 10): array
    {
        if ($pairs === []) {
            return [];
        }

        $results = [];
        /** @var array<string, array{params: array{artist: string, track: string}, keys: array<int, string>}> $missesByCacheKey */
        $missesByCacheKey = [];

        foreach ($pairs as $key => $pair) {
            $params = [
                'artist' => $pair['artist'],
                'track' => $pair['track'],
            ];
            $cacheKey = self::cacheKey('track.getinfo', $params);
            $cached = Cache::get($cacheKey);

            if (is_array($cached)) {
                $this->cacheHits++;
                $results[$key] = TrackMetadataData::fromApi($cached);

                continue;
            }

            if (! array_key_exists($cacheKey, $missesByCacheKey)) {
                $missesByCacheKey[$cacheKey] = [
                    'params' => $params,
                    'keys' => [],
                ];
            }

            $missesByCacheKey[$cacheKey]['keys'][] = $key;
        }

        if ($missesByCacheKey !== []) {
            $apiKey = $this->requireApiKey('track.getinfo', []);
            $chunkSize = max(1, $concurrency);

            foreach (array_chunk($missesByCacheKey, $chunkSize, true) as $chunk) {
                $responses = Http::pool(function (Pool $pool) use ($chunk, $apiKey): void {
                    foreach ($chunk as $cacheKey => $item) {
                        $this->callLog[] = [
                            'method' => 'track.getinfo',
                            'params' => $this->sanitizeParams($item['params']),
                        ];

                        $pool->as($cacheKey)
                            ->baseUrl($this->baseUrl)
                            ->connectTimeout(5)
                            ->timeout(8)
                            ->retry(2, 200, throw: false)
                            ->withQueryParameters([
                                'api_key' => $apiKey,
                                'format' => 'json',
                            ])
                            ->get('', array_merge([
                                'method' => 'track.getinfo',
                            ], $item['params']));
                    }
                });

                foreach ($chunk as $cacheKey => $item) {
                    $response = $responses[$cacheKey] ?? null;

                    if ($response instanceof Throwable) {
                        throw new LastFmApiException(
                            message: sprintf('Last.fm request failed on track.getinfo: %s', $response->getMessage()),
                            method: 'track.getinfo',
                            params: $this->sanitizeParams($item['params']),
                            previous: $response,
                        );
                    }

                    if (! $response instanceof Response) {
                        throw new LastFmApiException(
                            message: 'Last.fm pool did not return a response for track.getinfo.',
                            method: 'track.getinfo',
                            params: $this->sanitizeParams($item['params']),
                        );
                    }

                    $data = $this->parseResponse($response, 'track.getinfo', $item['params'], 'track');
                    Cache::forever($cacheKey, $data);

                    $metadata = TrackMetadataData::fromApi($data);

                    foreach ($item['keys'] as $originalKey) {
                        $results[$originalKey] = $metadata;
                    }
                }
            }
        }

        $ordered = [];

        foreach ($pairs as $key => $pair) {
            if (array_key_exists($key, $results)) {
                $ordered[$key] = $results[$key];
            }
        }

        return $ordered;
    }

    public function fetchUserProfile(string $user): LastFmUserProfileData
    {
        $data = $this->resolve(
            method: 'user.getinfo',
            params: ['user' => $user],
            dataKey: 'user',
            cache: true,
        );

        return LastFmUserProfileData::fromApi($data, $user);
    }

    /**
     * @return Collection<int, ChartWindowData>
     */
    public function fetchWeeklyChartWindows(string $user): Collection
    {
        $data = $this->resolve(
            method: 'user.getweeklychartlist',
            params: ['user' => $user],
            dataKey: 'weeklychartlist.chart',
            cache: false,
        );

        return Collection::make($this->normalizeItemList($data))
            ->map(static fn (array $item): ChartWindowData => ChartWindowData::fromApi($item))
            ->values();
    }

    /**
     * @return Collection<int, WeeklyTrackEntryData>
     */
    public function fetchWeeklyTrackEntries(string $user, int $from, int $to, int $limit): Collection
    {
        $data = $this->resolve(
            method: 'user.getweeklytrackchart',
            params: ['user' => $user, 'from' => $from, 'to' => $to],
            dataKey: 'weeklytrackchart.track',
            cache: true,
        );

        return Collection::make($this->normalizeItemList($data))
            ->map(static fn (array $item): WeeklyTrackEntryData => WeeklyTrackEntryData::fromApi($item))
            ->filter(static fn (WeeklyTrackEntryData $entry): bool => $entry->rank >= 1 && $entry->rank <= $limit)
            ->values();
    }

    public function getCacheHitCount(): int
    {
        return $this->cacheHits;
    }

    public function getCallCount(): int
    {
        return count($this->callLog);
    }

    /**
     * @return Collection<int, array{method: string, params: array<string, mixed>}>
     */
    public function getCallLog(): Collection
    {
        return Collection::make($this->callLog);
    }

    public function getDefaultUser(): ?string
    {
        return $this->defaultUser;
    }

    #[Deprecated('Use the typed LastFmClient::fetch*() / getCallLog() methods instead.')]
    /**
     * @deprecated Use the typed LastFmClient::fetch*() / getCallLog() methods instead.
     */
    public function legacyGetAlbumInfo(string $artist, string $album): Collection
    {
        return $this->legacyResolve(
            'album.getinfo',
            ['artist' => $artist, 'album' => $album],
            'album'
        );
    }

    #[Deprecated('Use the typed LastFmClient::fetch*() / getCallLog() methods instead.')]
    /**
     * @deprecated Use the typed LastFmClient::fetch*() / getCallLog() methods instead.
     */
    public function legacyGetTrackInfo(string $artist, string $track): Collection
    {
        return $this->legacyResolve(
            'track.getinfo',
            ['artist' => $artist, 'track' => $track],
            'track'
        );
    }

    #[Deprecated('Use the typed LastFmClient::fetch*() / getCallLog() methods instead.')]
    /**
     * @deprecated Use the typed LastFmClient::fetch*() / getCallLog() methods instead.
     */
    public function legacyGetUserInfo(string $user): Collection
    {
        return $this->legacyResolve('user.getinfo', ['user' => $user], 'user');
    }

    #[Deprecated('Use the typed LastFmClient::fetch*() / getCallLog() methods instead.')]
    /**
     * @deprecated Use the typed LastFmClient::fetch*() / getCallLog() methods instead.
     */
    public function legacyGetWeeklyChartList(string $user): Collection
    {
        return $this->legacyResolve(
            method: 'user.getweeklychartlist',
            params: ['user' => $user],
            dataKey: 'weeklychartlist.chart',
            cache: false
        );
    }

    #[Deprecated('Use the typed LastFmClient::fetch*() / getCallLog() methods instead.')]
    /**
     * @deprecated Use the typed LastFmClient::fetch*() / getCallLog() methods instead.
     */
    public function legacyGetWeeklyTrackList(string $user, int $from, int $to): Collection
    {
        return $this->legacyResolve(
            'user.getweeklytrackchart',
            ['user' => $user, 'from' => $from, 'to' => $to],
            'weeklytrackchart.track'
        );
    }

    public function resetTelemetry(): void
    {
        $this->callLog = [];
        $this->cacheHits = 0;
    }

    private function client(string $apiKey): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->connectTimeout(5)
            ->timeout(8)
            ->retry(2, 200, throw: false)
            ->withQueryParameters([
                'api_key' => $apiKey,
                'format' => 'json',
            ]);
    }

    private function legacyClient(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->connectTimeout(5)
            ->timeout(8)
            ->retry(2, 200)
            ->withQueryParameters([
                'api_key' => $this->apiKey,
                'format' => 'json',
            ]);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<mixed>
     *
     * @throws Exception
     */
    private function legacyGetRequest(string $method, array $params, ?string $dataKey): array
    {
        self::$legacyCallLog[] = [
            'method' => $method,
            'params' => $params,
        ];

        $response = $this->legacyClient()->get('', array_merge([
            'method' => $method,
        ], $params));

        if (! $response->successful()) {
            throw new Exception('Error al obtener datos de Last.fm Method: '.$method.' Params: '.json_encode($params).' Response: '.$response->body());
        }

        $data = $dataKey !== null ? $response->json($dataKey) : $response->json();

        return is_array($data) ? $data : [];
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function legacyResolve(string $method, array $params, ?string $dataKey, ?string $customKey = null, bool $cache = true): Collection
    {
        $cacheKey = $customKey ?? 'lfm.'.md5($method.serialize($params));

        if ($cache === false) {
            Cache::forget($cacheKey);
        }

        return Collection::make(Cache::rememberForever($cacheKey, function () use ($method, $params, $dataKey): array {
            return $this->legacyGetRequest($method, $params, $dataKey);
        }));
    }

    /**
     * @param  array<mixed>  $data
     * @return array<int, array<string, mixed>>
     */
    private function normalizeItemList(array $data): array
    {
        if ($data === []) {
            return [];
        }

        if (! array_is_list($data)) {
            /** @var array<string, mixed> $data */
            return [$data];
        }

        /** @var array<int, array<string, mixed>> $items */
        $items = array_values(array_filter($data, is_array(...)));

        return $items;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<mixed>
     */
    private function parseResponse(Response $response, string $method, array $params, ?string $dataKey): array
    {
        $safeParams = $this->sanitizeParams($params);
        $payload = $response->json();

        if (! $response->successful()) {
            $apiErrorCode = is_array($payload) && isset($payload['error']) && is_numeric($payload['error'])
                ? (int) $payload['error']
                : null;
            $apiMessage = is_array($payload) && is_string($payload['message'] ?? null)
                ? $payload['message']
                : $response->body();

            throw new LastFmApiException(
                message: sprintf('Last.fm HTTP %d error on %s: %s', $response->status(), $method, $apiMessage),
                method: $method,
                params: $safeParams,
                apiErrorCode: $apiErrorCode,
                httpStatus: $response->status(),
            );
        }

        if (! is_array($payload)) {
            throw new LastFmApiException(
                message: sprintf('Last.fm returned an invalid JSON payload on %s.', $method),
                method: $method,
                params: $safeParams,
                httpStatus: $response->status(),
            );
        }

        if (array_key_exists('error', $payload)) {
            $apiErrorCode = is_numeric($payload['error']) ? (int) $payload['error'] : null;
            $apiMessage = is_string($payload['message'] ?? null)
                ? $payload['message']
                : 'Unknown Last.fm API error';

            throw new LastFmApiException(
                message: sprintf('Last.fm API error %s on %s: %s', (string) ($apiErrorCode ?? 'unknown'), $method, $apiMessage),
                method: $method,
                params: $safeParams,
                apiErrorCode: $apiErrorCode,
                httpStatus: $response->status(),
            );
        }

        $data = $dataKey !== null ? data_get($payload, $dataKey, []) : $payload;

        return is_array($data) ? $data : [];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<mixed>
     */
    private function request(string $method, array $params, ?string $dataKey): array
    {
        $apiKey = $this->requireApiKey($method, $params);
        $safeParams = $this->sanitizeParams($params);

        $this->callLog[] = [
            'method' => $method,
            'params' => $safeParams,
        ];

        try {
            $response = $this->client($apiKey)->get('', array_merge([
                'method' => $method,
            ], $safeParams));
        } catch (ConnectionException $connectionException) {
            throw new LastFmApiException(
                message: sprintf('Last.fm connection error on %s: %s', $method, $connectionException->getMessage()),
                method: $method,
                params: $safeParams,
                previous: $connectionException,
            );
        }

        return $this->parseResponse($response, $method, $safeParams, $dataKey);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function requireApiKey(string $method, array $params): string
    {
        if ($this->apiKey === null || mb_trim($this->apiKey) === '') {
            throw new LastFmApiException(
                message: 'Last.fm API key is not configured.',
                method: $method,
                params: $this->sanitizeParams($params),
            );
        }

        return $this->apiKey;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<mixed>
     */
    private function resolve(string $method, array $params, ?string $dataKey, bool $cache = true): array
    {
        if ($cache === false) {
            return $this->request($method, $params, $dataKey);
        }

        $cacheKey = self::cacheKey($method, $params);
        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            $this->cacheHits++;

            return $cached;
        }

        $data = $this->request($method, $params, $dataKey);
        Cache::forever($cacheKey, $data);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function sanitizeParams(array $params): array
    {
        unset($params['api_key']);

        return $params;
    }
}
