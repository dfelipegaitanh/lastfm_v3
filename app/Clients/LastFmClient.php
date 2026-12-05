<?php

declare(strict_types=1);

namespace App\Clients;

use const JSON_THROW_ON_ERROR;

use App\Data\LastFm\ChartWindowData;
use App\Data\LastFm\LastFmUserProfileData;
use App\Data\LastFm\TrackMetadataData;
use App\Data\LastFm\WeeklyTrackEntryData;
use App\Exceptions\LastFmApiException;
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
    public const string V2_CACHE_PREFIX = 'lastfm:v2:';

    private ?string $apiKey;

    private string $baseUrl;

    private static array $callLog = [];

    private ?string $defaultUser;

    private int $v2CacheHits = 0;

    /**
     * @var array<int, array{method: string, params: array<string, mixed>}>
     */
    private array $v2CallLog = [];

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

    public static function getCallCount(): int
    {
        return count(self::$callLog);
    }

    public static function getCallLog(): Collection
    {
        return Collection::make(self::$callLog);
    }

    public static function resetCallLog(): void
    {
        self::$callLog = [];
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public static function v2CacheKey(string $method, array $params): string
    {
        ksort($params);

        return self::V2_CACHE_PREFIX.$method.':'.hash('sha256', json_encode($params, JSON_THROW_ON_ERROR));
    }

    public function fetchTrackMetadata(string $artist, string $track): TrackMetadataData
    {
        $data = $this->resolveV2(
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
            $cacheKey = self::v2CacheKey('track.getinfo', $params);
            $cached = Cache::get($cacheKey);

            if (is_array($cached)) {
                $this->v2CacheHits++;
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
                        $this->v2CallLog[] = [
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

                    $data = $this->parseV2Response($response, 'track.getinfo', $item['params'], 'track');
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
        $data = $this->resolveV2(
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
        $data = $this->resolveV2(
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
        $data = $this->resolveV2(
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

    public function getAlbumInfo(string $artist, string $album): Collection
    {
        return $this->resolve(
            'album.getinfo',
            ['artist' => $artist, 'album' => $album],
            'album'
        );
    }

    public function getDefaultUser(): ?string
    {
        return $this->defaultUser;
    }

    public function getTrackInfo(string $artist, string $track): Collection
    {
        return $this->resolve(
            'track.getinfo',
            ['artist' => $artist, 'track' => $track],
            'track'
        );
    }

    public function getUserInfo(string $user): Collection
    {
        return $this->resolve('user.getinfo', ['user' => $user], 'user');
    }

    public function getV2CacheHitCount(): int
    {
        return $this->v2CacheHits;
    }

    public function getV2CallCount(): int
    {
        return count($this->v2CallLog);
    }

    /**
     * @return Collection<int, array{method: string, params: array<string, mixed>}>
     */
    public function getV2CallLog(): Collection
    {
        return Collection::make($this->v2CallLog);
    }

    public function getWeeklyChartList(string $user): Collection
    {
        return $this->resolve(method: 'user.getweeklychartlist', params: ['user' => $user], dataKey: 'weeklychartlist.chart', cache: false);
    }

    public function getWeeklyTrackList(string $user, int $from, int $to): Collection
    {
        return $this->resolve(
            'user.getweeklytrackchart',
            ['user' => $user, 'from' => $from, 'to' => $to],
            'weeklytrackchart.track'
        );
    }

    public function resetV2Telemetry(): void
    {
        $this->v2CallLog = [];
        $this->v2CacheHits = 0;
    }

    private function client(): PendingRequest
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
     * @throws Exception
     */
    private function getRequest(string $method, array $params, ?string $dataKey): array
    {
        self::$callLog[] = [
            'method' => $method,
            'params' => $params,
        ];

        $response = $this->client()->get('', array_merge([
            'method' => $method,
        ], $params));

        if (! $response->successful()) {
            throw new Exception('Error al obtener datos de Last.fm Method: '.$method.' Params: '.json_encode($params).' Response: '.$response->body());
        }

        $data = $dataKey ? $response->json($dataKey) : $response->json();

        return is_array($data) ? $data : [];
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
    private function parseV2Response(Response $response, string $method, array $params, ?string $dataKey): array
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

    private function resolve(string $method, array $params, ?string $dataKey, ?string $customKey = null, bool $cache = true): Collection
    {
        $cacheKey = $customKey ?? 'lfm.'.md5($method.serialize($params));

        if ($cache === false) {
            Cache::forget($cacheKey);
        }

        return Collection::make(Cache::rememberForever($cacheKey, function () use ($method, $params, $dataKey): array {
            return $this->getRequest($method, $params, $dataKey);
        }));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<mixed>
     */
    private function resolveV2(string $method, array $params, ?string $dataKey, bool $cache = true): array
    {
        if ($cache === false) {
            return $this->v2Request($method, $params, $dataKey);
        }

        $cacheKey = self::v2CacheKey($method, $params);
        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            $this->v2CacheHits++;

            return $cached;
        }

        $data = $this->v2Request($method, $params, $dataKey);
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

    private function v2Client(string $apiKey): PendingRequest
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

    /**
     * @param  array<string, mixed>  $params
     * @return array<mixed>
     */
    private function v2Request(string $method, array $params, ?string $dataKey): array
    {
        $apiKey = $this->requireApiKey($method, $params);
        $safeParams = $this->sanitizeParams($params);

        $this->v2CallLog[] = [
            'method' => $method,
            'params' => $safeParams,
        ];

        try {
            $response = $this->v2Client($apiKey)->get('', array_merge([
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

        return $this->parseV2Response($response, $method, $safeParams, $dataKey);
    }
}
