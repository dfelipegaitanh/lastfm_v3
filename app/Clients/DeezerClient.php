<?php

declare(strict_types=1);

namespace App\Clients;

use const JSON_ERROR_NONE;
use const JSON_THROW_ON_ERROR;

use App\Data\Deezer\DeezerAlbumData;
use App\Data\Deezer\DeezerArtistData;
use App\Data\Deezer\DeezerOAuthTokenData;
use App\Data\Deezer\DeezerPaginatedResultData;
use App\Data\Deezer\DeezerPlaylistData;
use App\Data\Deezer\DeezerTrackData;
use App\Enums\Deezer\DeezerSearchOrder;
use App\Exceptions\DeezerApiException;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Throwable;

use function array_chunk;
use function array_key_exists;
use function array_merge;
use function array_unique;
use function array_values;
use function count;
use function hash;
use function http_build_query;
use function implode;
use function is_array;
use function is_int;
use function is_numeric;
use function is_string;
use function json_decode;
use function json_encode;
use function json_last_error;
use function ksort;
use function max;
use function mb_trim;
use function sprintf;
use function str_replace;

final class DeezerClient
{
    public const string CACHE_PREFIX = 'deezer:';

    public const int PLAYLIST_TRACK_BATCH_SIZE = 50;

    private const int BATCH_PACING_INTERVAL_MS = 250;

    /**
     * @var array<int, int>
     */
    private const array BATCH_QUOTA_BACKOFF_SECONDS = [2, 5];

    private const int BATCH_QUOTA_MAX_RETRIES = 2;

    private ?string $accessToken;

    private ?string $appId;

    private ?string $appSecret;

    private string $baseUrl;

    private int $cacheHits = 0;

    private int $cacheTtl;

    /**
     * @var array<int, array{http_method: string, endpoint: string, params: array<string, mixed>}>
     */
    private array $callLog = [];

    private string $defaultUserId;

    private string $oauthUrl;

    private ?string $redirectUri;

    public function __construct()
    {
        $url = config('services.deezer.url', 'https://api.deezer.com');
        $oauthUrl = config('services.deezer.oauth_url', 'https://connect.deezer.com/oauth');
        $userId = config('services.deezer.user_id', 'me');
        $cacheTtl = config('services.deezer.cache_ttl', 86400);

        $this->baseUrl = is_string($url) && mb_trim($url) !== ''
            ? mb_rtrim(mb_trim($url), '/')
            : 'https://api.deezer.com';
        $this->oauthUrl = is_string($oauthUrl) && mb_trim($oauthUrl) !== ''
            ? mb_rtrim(mb_trim($oauthUrl), '/')
            : 'https://connect.deezer.com/oauth';
        $this->appId = $this->normalizeConfigScalar(config('services.deezer.app_id'));
        $this->appSecret = $this->normalizeConfigScalar(config('services.deezer.app_secret'));
        $this->redirectUri = $this->normalizeConfigScalar(config('services.deezer.redirect_uri'));
        $this->accessToken = $this->normalizeConfigScalar(config('services.deezer.access_token'));
        $this->defaultUserId = is_string($userId) && mb_trim($userId) !== ''
            ? mb_trim($userId)
            : 'me';
        $this->cacheTtl = is_numeric($cacheTtl) ? max(0, (int) $cacheTtl) : 86400;
    }

    public static function buildSearchQuery(?string $artist = null, ?string $track = null, ?string $album = null): string
    {
        $parts = [];
        $fields = [
            'artist' => $artist,
            'track' => $track,
            'album' => $album,
        ];

        foreach ($fields as $key => $value) {
            if (! is_string($value)) {
                continue;
            }

            $cleaned = mb_trim(str_replace('"', '', $value));

            if ($cleaned === '') {
                continue;
            }

            $parts[] = sprintf('%s:"%s"', $key, $cleaned);
        }

        return implode(' ', $parts);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public static function cacheKey(string $endpoint, array $params = []): string
    {
        $normalizedEndpoint = mb_trim($endpoint, '/');
        $safeParams = self::sanitizeParams($params);
        ksort($safeParams);

        return self::CACHE_PREFIX.$normalizedEndpoint.':'.hash('sha256', json_encode($safeParams, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<int, int>  $trackIds
     */
    public function addTracksToPlaylist(int $playlistId, array $trackIds, ?string $accessToken = null): bool
    {
        $endpoint = sprintf('playlist/%d/tracks', $playlistId);
        $token = $this->requireAccessToken($accessToken, $endpoint, 'POST', []);
        $normalizedIds = $this->normalizeTrackIds($trackIds);

        foreach (array_chunk($normalizedIds, self::PLAYLIST_TRACK_BATCH_SIZE) as $chunk) {
            $params = ['songs' => implode(',', $chunk)];
            $response = $this->sendMutation('POST', $endpoint, $params, $token);
            $this->parseBooleanResponse($response, $endpoint, 'POST', $params);
        }

        return true;
    }

    public function createPlaylist(string $title, ?string $userId = null, ?string $accessToken = null): int
    {
        $resolvedUserId = $this->resolveUserId($userId);
        $endpoint = sprintf('user/%s/playlists', $resolvedUserId);
        $trimmedTitle = mb_trim($title);

        if ($trimmedTitle === '') {
            throw new InvalidArgumentException('Playlist title cannot be empty.');
        }

        $params = ['title' => $trimmedTitle];
        $token = $this->requireAccessToken($accessToken, $endpoint, 'POST', $params);
        $response = $this->sendMutation('POST', $endpoint, $params, $token);
        $payload = $this->parseJsonResponse($response, $endpoint, 'POST', $params);

        if (! isset($payload['id']) || ! is_numeric($payload['id']) || (int) $payload['id'] <= 0) {
            throw new DeezerApiException(
                message: sprintf('Deezer did not return a valid playlist ID on %s.', $endpoint),
                endpoint: $endpoint,
                httpMethod: 'POST',
                params: self::sanitizeParams($params),
                httpStatus: $response->status(),
            );
        }

        return (int) $payload['id'];
    }

    public function deletePlaylist(int $playlistId, ?string $accessToken = null): bool
    {
        $endpoint = sprintf('playlist/%d', $playlistId);
        $token = $this->requireAccessToken($accessToken, $endpoint, 'DELETE', []);
        $response = $this->sendMutation('DELETE', $endpoint, [], $token);

        return $this->parseBooleanResponse($response, $endpoint, 'DELETE', []);
    }

    public function exchangeAuthorizationCode(string $code): DeezerOAuthTokenData
    {
        $endpoint = 'access_token.php';

        if ($this->appId === null) {
            throw new DeezerApiException(
                message: 'Deezer app_id is not configured.',
                endpoint: $endpoint,
                httpMethod: 'GET',
                params: [],
            );
        }

        if ($this->appSecret === null) {
            throw new DeezerApiException(
                message: 'Deezer app_secret is not configured.',
                endpoint: $endpoint,
                httpMethod: 'GET',
                params: [],
            );
        }

        $trimmedCode = mb_trim($code);

        if ($trimmedCode === '') {
            throw new InvalidArgumentException('Authorization code cannot be empty.');
        }

        $this->callLog[] = [
            'http_method' => 'GET',
            'endpoint' => $endpoint,
            'params' => [],
        ];

        try {
            $response = Http::baseUrl($this->oauthUrl)
                ->connectTimeout(5)
                ->timeout(8)
                ->get($endpoint, [
                    'app_id' => $this->appId,
                    'secret' => $this->appSecret,
                    'code' => $trimmedCode,
                    'output' => 'json',
                ]);
        } catch (ConnectionException $connectionException) {
            throw new DeezerApiException(
                message: sprintf('Deezer OAuth connection error on %s: %s', $endpoint, $connectionException->getMessage()),
                endpoint: $endpoint,
                httpMethod: 'GET',
                params: [],
                previous: $connectionException,
            );
        }

        $payload = $this->parseJsonResponse($response, $endpoint, 'GET', []);

        if (! isset($payload['access_token']) || ! is_string($payload['access_token']) || mb_trim($payload['access_token']) === '') {
            throw new DeezerApiException(
                message: sprintf('Deezer OAuth response on %s did not contain an access_token.', $endpoint),
                endpoint: $endpoint,
                httpMethod: 'GET',
                params: [],
                httpStatus: $response->status(),
            );
        }

        return DeezerOAuthTokenData::fromApi($payload);
    }

    public function getAlbum(int $albumId): DeezerAlbumData
    {
        $payload = $this->resolveGet(sprintf('album/%d', $albumId), cache: true);

        return DeezerAlbumData::fromApi($payload);
    }

    /**
     * @return DeezerPaginatedResultData<DeezerTrackData>
     */
    public function getAlbumTracks(int $albumId, int $limit = 50, int $index = 0): DeezerPaginatedResultData
    {
        $payload = $this->resolveGet(
            endpoint: sprintf('album/%d/tracks', $albumId),
            params: ['limit' => $limit, 'index' => $index],
            cache: true,
        );

        return DeezerPaginatedResultData::fromApi($payload, DeezerTrackData::fromApi(...));
    }

    public function getArtist(int $artistId): DeezerArtistData
    {
        $payload = $this->resolveGet(sprintf('artist/%d', $artistId), cache: true);

        return DeezerArtistData::fromApi($payload);
    }

    /**
     * @return DeezerPaginatedResultData<DeezerAlbumData>
     */
    public function getArtistAlbums(int $artistId, int $limit = 25, int $index = 0): DeezerPaginatedResultData
    {
        $payload = $this->resolveGet(
            endpoint: sprintf('artist/%d/albums', $artistId),
            params: ['limit' => $limit, 'index' => $index],
            cache: true,
        );

        return DeezerPaginatedResultData::fromApi($payload, DeezerAlbumData::fromApi(...));
    }

    /**
     * @return DeezerPaginatedResultData<DeezerTrackData>
     */
    public function getArtistTopTracks(int $artistId, int $limit = 10, int $index = 0): DeezerPaginatedResultData
    {
        $payload = $this->resolveGet(
            endpoint: sprintf('artist/%d/top', $artistId),
            params: ['limit' => $limit, 'index' => $index],
            cache: true,
        );

        return DeezerPaginatedResultData::fromApi($payload, DeezerTrackData::fromApi(...));
    }

    /**
     * @param  array<int, string>  $permissions
     */
    public function getAuthorizationUrl(
        array $permissions = ['basic_access', 'manage_library', 'offline_access'],
        ?string $redirectUri = null,
    ): string {
        if ($this->appId === null) {
            throw new DeezerApiException(
                message: 'Deezer app_id is not configured.',
                endpoint: 'auth.php',
                httpMethod: 'GET',
                params: [],
            );
        }

        $resolvedRedirectUri = $this->normalizeConfigScalar($redirectUri) ?? $this->redirectUri;

        if ($resolvedRedirectUri === null) {
            throw new DeezerApiException(
                message: 'Deezer redirect_uri is not configured.',
                endpoint: 'auth.php',
                httpMethod: 'GET',
                params: [],
            );
        }

        $normalizedPermissions = [];

        foreach ($permissions as $permission) {
            $trimmed = mb_trim($permission);

            if ($trimmed !== '') {
                $normalizedPermissions[] = $trimmed;
            }
        }

        $query = http_build_query([
            'app_id' => $this->appId,
            'redirect_uri' => $resolvedRedirectUri,
            'perms' => implode(',', array_values(array_unique($normalizedPermissions))),
        ]);

        return $this->oauthUrl.'/auth.php?'.$query;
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
     * @return Collection<int, array{http_method: string, endpoint: string, params: array<string, mixed>}>
     */
    public function getCallLog(): Collection
    {
        return Collection::make($this->callLog);
    }

    public function getDefaultUserId(): string
    {
        return $this->defaultUserId;
    }

    public function getPlaylist(int $playlistId, ?string $accessToken = null): DeezerPlaylistData
    {
        $payload = $this->resolveGet(
            endpoint: sprintf('playlist/%d', $playlistId),
            cache: false,
            accessToken: $this->resolveOptionalAccessToken($accessToken),
        );

        return DeezerPlaylistData::fromApi($payload);
    }

    /**
     * @return DeezerPaginatedResultData<DeezerTrackData>
     */
    public function getPlaylistTracks(int $playlistId, int $limit = 50, int $index = 0, ?string $accessToken = null): DeezerPaginatedResultData
    {
        $payload = $this->resolveGet(
            endpoint: sprintf('playlist/%d/tracks', $playlistId),
            params: ['limit' => $limit, 'index' => $index],
            cache: false,
            accessToken: $this->resolveOptionalAccessToken($accessToken),
        );

        return DeezerPaginatedResultData::fromApi($payload, DeezerTrackData::fromApi(...));
    }

    public function getTrack(int $trackId): DeezerTrackData
    {
        $payload = $this->resolveGet(sprintf('track/%d', $trackId), cache: true);

        return DeezerTrackData::fromApi($payload);
    }

    /**
     * @return DeezerPaginatedResultData<DeezerPlaylistData>
     */
    public function getUserPlaylists(
        ?string $userId = null,
        int $limit = 25,
        int $index = 0,
        ?string $accessToken = null,
    ): DeezerPaginatedResultData {
        $resolvedUserId = $this->resolveUserId($userId);
        $endpoint = sprintf('user/%s/playlists', $resolvedUserId);
        $params = ['limit' => $limit, 'index' => $index];

        $token = $resolvedUserId === 'me'
            ? $this->requireAccessToken($accessToken, $endpoint, 'GET', $params)
            : $this->resolveOptionalAccessToken($accessToken);

        $payload = $this->resolveGet(
            endpoint: $endpoint,
            params: $params,
            cache: false,
            accessToken: $token,
        );

        return DeezerPaginatedResultData::fromApi($payload, DeezerPlaylistData::fromApi(...));
    }

    /**
     * @param  array<int, int>  $trackIds
     */
    public function removeTracksFromPlaylist(int $playlistId, array $trackIds, ?string $accessToken = null): bool
    {
        $endpoint = sprintf('playlist/%d/tracks', $playlistId);
        $token = $this->requireAccessToken($accessToken, $endpoint, 'DELETE', []);
        $normalizedIds = $this->normalizeTrackIds($trackIds);

        foreach (array_chunk($normalizedIds, self::PLAYLIST_TRACK_BATCH_SIZE) as $chunk) {
            $params = ['songs' => implode(',', $chunk)];
            $response = $this->sendMutation('DELETE', $endpoint, $params, $token);
            $this->parseBooleanResponse($response, $endpoint, 'DELETE', $params);
        }

        return true;
    }

    public function resetTelemetry(): void
    {
        $this->callLog = [];
        $this->cacheHits = 0;
    }

    /**
     * @return DeezerPaginatedResultData<DeezerTrackData>
     */
    public function search(
        string $query,
        ?DeezerSearchOrder $order = null,
        bool $strict = false,
        int $limit = 25,
        int $index = 0,
    ): DeezerPaginatedResultData {
        return $this->executeSearch('search', $query, $order, $strict, $limit, $index, DeezerTrackData::fromApi(...));
    }

    /**
     * @return DeezerPaginatedResultData<DeezerAlbumData>
     */
    public function searchAlbums(
        string $query,
        ?DeezerSearchOrder $order = null,
        bool $strict = false,
        int $limit = 25,
        int $index = 0,
    ): DeezerPaginatedResultData {
        return $this->executeSearch('search/album', $query, $order, $strict, $limit, $index, DeezerAlbumData::fromApi(...));
    }

    /**
     * @return DeezerPaginatedResultData<DeezerArtistData>
     */
    public function searchArtists(
        string $query,
        ?DeezerSearchOrder $order = null,
        bool $strict = false,
        int $limit = 25,
        int $index = 0,
    ): DeezerPaginatedResultData {
        return $this->executeSearch('search/artist', $query, $order, $strict, $limit, $index, DeezerArtistData::fromApi(...));
    }

    /**
     * @return DeezerPaginatedResultData<DeezerPlaylistData>
     */
    public function searchPlaylists(
        string $query,
        ?DeezerSearchOrder $order = null,
        bool $strict = false,
        int $limit = 25,
        int $index = 0,
    ): DeezerPaginatedResultData {
        return $this->executeSearch('search/playlist', $query, $order, $strict, $limit, $index, DeezerPlaylistData::fromApi(...));
    }

    /**
     * @return DeezerPaginatedResultData<DeezerTrackData>
     */
    public function searchTrackByMetadata(
        string $artist,
        string $track,
        ?string $album = null,
        bool $strict = false,
        int $limit = 10,
        int $index = 0,
    ): DeezerPaginatedResultData {
        $query = self::buildSearchQuery($artist, $track, $album);

        if ($query === '') {
            throw new InvalidArgumentException('Search query cannot be empty.');
        }

        return $this->searchTracks($query, strict: $strict, limit: $limit, index: $index);
    }

    /**
     * @return DeezerPaginatedResultData<DeezerTrackData>
     */
    public function searchTracks(
        string $query,
        ?DeezerSearchOrder $order = null,
        bool $strict = false,
        int $limit = 25,
        int $index = 0,
    ): DeezerPaginatedResultData {
        return $this->executeSearch('search/track', $query, $order, $strict, $limit, $index, DeezerTrackData::fromApi(...));
    }

    /**
     * @param  array<string, array{q?: string, artist?: string, track?: string, album?: string, strict?: bool, order?: DeezerSearchOrder|string, limit?: int, index?: int}>  $queries
     * @param  ?Closure(int, int): void  $onProgress
     * @return array<string, DeezerPaginatedResultData<DeezerTrackData>>
     */
    public function searchTracksBatch(array $queries, int $concurrency = 5, ?Closure $onProgress = null): array
    {
        if ($queries === []) {
            return [];
        }

        $endpoint = 'search/track';
        $totalQueries = count($queries);
        /** @var array<string, array<string, mixed>> $results */
        $results = [];
        /** @var array<string, array{params: array<string, mixed>, keys: array<int, string>}> $missesByCacheKey */
        $missesByCacheKey = [];

        foreach ($queries as $key => $entry) {
            $params = $this->buildBatchSearchParams($entry);
            $cacheKey = self::cacheKey($endpoint, $params);

            if ($this->cacheTtl > 0) {
                $cached = Cache::get($cacheKey);

                if (is_array($cached)) {
                    $this->cacheHits++;
                    $results[$key] = $cached;

                    continue;
                }
            }

            if (! array_key_exists($cacheKey, $missesByCacheKey)) {
                $missesByCacheKey[$cacheKey] = [
                    'params' => $params,
                    'keys' => [],
                ];
            }

            $missesByCacheKey[$cacheKey]['keys'][] = $key;
        }

        if ($onProgress instanceof Closure) {
            $onProgress(count($results), $totalQueries);
        }

        if ($missesByCacheKey !== []) {
            $chunkSize = max(1, $concurrency);
            $pendingMisses = $missesByCacheKey;
            $attempt = 0;

            while ($pendingMisses !== []) {
                $chunks = array_values(array_chunk($pendingMisses, $chunkSize, true));
                $totalChunks = count($chunks);
                /** @var array<string, array{params: array<string, mixed>, keys: array<int, string>}> $quotaFailedMisses */
                $quotaFailedMisses = [];
                $lastQuotaException = null;

                foreach ($chunks as $chunkIndex => $chunk) {
                    $responses = Http::pool(function (Pool $pool) use ($chunk, $endpoint): void {
                        foreach ($chunk as $cacheKey => $item) {
                            $this->callLog[] = [
                                'http_method' => 'GET',
                                'endpoint' => $endpoint,
                                'params' => $item['params'],
                            ];

                            $pool->as($cacheKey)
                                ->baseUrl($this->baseUrl)
                                ->connectTimeout(5)
                                ->timeout(8)
                                ->retry(2, 200, throw: false)
                                ->get($endpoint, $item['params']);
                        }
                    });

                    $nonQuotaException = null;

                    foreach ($chunk as $cacheKey => $item) {
                        $response = $responses[$cacheKey] ?? null;

                        try {
                            if ($response instanceof Throwable) {
                                throw new DeezerApiException(
                                    message: sprintf('Deezer request failed on %s: %s', $endpoint, $response->getMessage()),
                                    endpoint: $endpoint,
                                    httpMethod: 'GET',
                                    params: $item['params'],
                                    previous: $response,
                                );
                            }

                            if (! $response instanceof Response) {
                                throw new DeezerApiException(
                                    message: sprintf('Deezer pool did not return a response for %s.', $endpoint),
                                    endpoint: $endpoint,
                                    httpMethod: 'GET',
                                    params: $item['params'],
                                );
                            }

                            $data = $this->parseJsonResponse($response, $endpoint, 'GET', $item['params']);

                            if ($this->cacheTtl > 0) {
                                Cache::put($cacheKey, $data, $this->cacheTtl);
                            }

                            foreach ($item['keys'] as $originalKey) {
                                $results[$originalKey] = $data;
                            }
                        } catch (DeezerApiException $exception) {
                            if ($exception->isQuotaExceeded()) {
                                $quotaFailedMisses[$cacheKey] = $item;
                                $lastQuotaException = $exception;

                                continue;
                            }

                            $nonQuotaException ??= $exception;
                        }
                    }

                    if ($nonQuotaException instanceof DeezerApiException) {
                        throw $nonQuotaException;
                    }

                    if ($onProgress instanceof Closure) {
                        $onProgress(count($results), $totalQueries);
                    }

                    if ($chunkIndex < $totalChunks - 1) {
                        Sleep::for(self::BATCH_PACING_INTERVAL_MS)->milliseconds();
                    }
                }

                if ($quotaFailedMisses === []) {
                    break;
                }

                if ($attempt >= self::BATCH_QUOTA_MAX_RETRIES && $lastQuotaException instanceof DeezerApiException) {
                    throw $lastQuotaException;
                }

                Sleep::for(self::BATCH_QUOTA_BACKOFF_SECONDS[$attempt] ?? 5)->seconds();
                $pendingMisses = $quotaFailedMisses;
                $attempt++;
            }
        }

        /** @var array<string, DeezerPaginatedResultData<DeezerTrackData>> $ordered */
        $ordered = [];

        foreach ($queries as $key => $entry) {
            if (array_key_exists($key, $results)) {
                $ordered[$key] = DeezerPaginatedResultData::fromApi($results[$key], DeezerTrackData::fromApi(...));
            }
        }

        return $ordered;
    }

    public function updatePlaylist(
        int $playlistId,
        ?string $title = null,
        ?string $description = null,
        ?bool $public = null,
        ?bool $collaborative = null,
        ?string $accessToken = null,
    ): bool {
        if ($title === null && $description === null && $public === null && $collaborative === null) {
            throw new InvalidArgumentException('At least one playlist attribute must be provided for update.');
        }

        $endpoint = sprintf('playlist/%d', $playlistId);
        $params = [];

        if ($title !== null) {
            $params['title'] = $title;
        }

        if ($description !== null) {
            $params['description'] = $description;
        }

        if ($public !== null) {
            $params['public'] = $public ? 'true' : 'false';
        }

        if ($collaborative !== null) {
            $params['collaborative'] = $collaborative ? 'true' : 'false';
        }

        $token = $this->requireAccessToken($accessToken, $endpoint, 'POST', $params);
        $response = $this->sendMutation('POST', $endpoint, $params, $token);

        return $this->parseBooleanResponse($response, $endpoint, 'POST', $params);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function sanitizeParams(array $params): array
    {
        unset($params['access_token'], $params['secret'], $params['code']);

        return $params;
    }

    /**
     * @param  array{q?: string, artist?: string, track?: string, album?: string, strict?: bool, order?: DeezerSearchOrder|string, limit?: int, index?: int}  $entry
     * @return array<string, mixed>
     */
    private function buildBatchSearchParams(array $entry): array
    {
        $rawQuery = $entry['q'] ?? null;
        $query = is_string($rawQuery) && mb_trim($rawQuery) !== ''
            ? mb_trim($rawQuery)
            : self::buildSearchQuery($entry['artist'] ?? null, $entry['track'] ?? null, $entry['album'] ?? null);

        if ($query === '') {
            throw new InvalidArgumentException('Batch search entry produced an empty query.');
        }

        $order = null;

        if (isset($entry['order'])) {
            if ($entry['order'] instanceof DeezerSearchOrder) {
                $order = $entry['order'];
            } elseif (is_string($entry['order'])) {
                $order = DeezerSearchOrder::tryFrom($entry['order']);

                if ($order === null) {
                    throw new InvalidArgumentException(sprintf('Invalid Deezer search order: %s', $entry['order']));
                }
            }
        }

        return $this->buildSearchParams(
            query: $query,
            order: $order,
            strict: (bool) ($entry['strict'] ?? false),
            limit: (int) ($entry['limit'] ?? 25),
            index: (int) ($entry['index'] ?? 0),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSearchParams(
        string $query,
        ?DeezerSearchOrder $order,
        bool $strict,
        int $limit,
        int $index,
    ): array {
        $trimmedQuery = mb_trim($query);

        if ($trimmedQuery === '') {
            throw new InvalidArgumentException('Search query cannot be empty.');
        }

        $params = [
            'q' => $trimmedQuery,
            'limit' => $limit,
            'index' => $index,
        ];

        if ($order instanceof DeezerSearchOrder) {
            $params['order'] = $order->value;
        }

        if ($strict) {
            $params['strict'] = 'on';
        }

        return $params;
    }

    /**
     * @param  array<string, mixed>  $safeParams
     */
    private function decodeAndValidateResponse(Response $response, string $endpoint, string $httpMethod, array $safeParams): mixed
    {
        $body = $response->body();
        $decoded = null;
        $hasValidJson = false;

        if ($body !== '') {
            $decoded = json_decode($body, true);
            $hasValidJson = json_last_error() === JSON_ERROR_NONE;
        }

        if (! $response->successful()) {
            $details = is_array($decoded)
                ? $this->extractErrorDetails($decoded, $body !== '' ? $body : sprintf('HTTP %d', $response->status()))
                : ['code' => null, 'type' => null, 'message' => $body !== '' ? $body : sprintf('HTTP %d', $response->status())];

            throw new DeezerApiException(
                message: sprintf('Deezer HTTP %d error on %s %s: %s', $response->status(), $httpMethod, $endpoint, $details['message']),
                endpoint: $endpoint,
                httpMethod: $httpMethod,
                params: $safeParams,
                apiErrorCode: $details['code'],
                apiErrorType: $details['type'],
                httpStatus: $response->status(),
            );
        }

        if (! $hasValidJson) {
            $reason = $body !== '' ? mb_trim($body) : 'empty response body';

            throw new DeezerApiException(
                message: sprintf('Deezer returned an invalid JSON payload on %s %s: %s', $httpMethod, $endpoint, $reason),
                endpoint: $endpoint,
                httpMethod: $httpMethod,
                params: $safeParams,
                httpStatus: $response->status(),
            );
        }

        if (is_array($decoded) && array_key_exists('error', $decoded)) {
            $details = $this->extractErrorDetails($decoded, 'Unknown Deezer API error');

            throw new DeezerApiException(
                message: sprintf(
                    'Deezer API error %s on %s %s: %s',
                    (string) ($details['code'] ?? 'unknown'),
                    $httpMethod,
                    $endpoint,
                    $details['message'],
                ),
                endpoint: $endpoint,
                httpMethod: $httpMethod,
                params: $safeParams,
                apiErrorCode: $details['code'],
                apiErrorType: $details['type'],
                httpStatus: $response->status(),
            );
        }

        return $decoded;
    }

    /**
     * @template TItem
     *
     * @param  callable(array<string, mixed>): TItem  $mapper
     * @return DeezerPaginatedResultData<TItem>
     */
    private function executeSearch(
        string $endpoint,
        string $query,
        ?DeezerSearchOrder $order,
        bool $strict,
        int $limit,
        int $index,
        callable $mapper,
    ): DeezerPaginatedResultData {
        $params = $this->buildSearchParams($query, $order, $strict, $limit, $index);
        $payload = $this->resolveGet($endpoint, $params, cache: true);

        return DeezerPaginatedResultData::fromApi($payload, $mapper);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{code: ?int, type: ?string, message: string}
     */
    private function extractErrorDetails(array $payload, string $fallbackMessage): array
    {
        $error = $payload['error'] ?? null;

        if (is_array($error)) {
            return [
                'code' => isset($error['code']) && is_numeric($error['code']) ? (int) $error['code'] : null,
                'type' => is_string($error['type'] ?? null) ? $error['type'] : null,
                'message' => is_string($error['message'] ?? null) ? $error['message'] : $fallbackMessage,
            ];
        }

        if (is_string($error)) {
            $description = is_string($payload['error_description'] ?? null)
                ? $payload['error_description']
                : $error;

            return [
                'code' => null,
                'type' => $error,
                'message' => $description,
            ];
        }

        return [
            'code' => null,
            'type' => null,
            'message' => $fallbackMessage,
        ];
    }

    private function getPendingRequest(bool $withRetry, ?string $accessToken = null): PendingRequest
    {
        $client = Http::baseUrl($this->baseUrl)
            ->connectTimeout(5)
            ->timeout(8);

        if ($withRetry) {
            $client = $client->retry(2, 200, throw: false);
        }

        if ($accessToken !== null) {
            $client = $client->withQueryParameters(['access_token' => $accessToken]);
        }

        return $client;
    }

    private function normalizeConfigScalar(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (! is_string($value)) {
            return null;
        }

        $trimmed = mb_trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param  array<int, int>  $trackIds
     * @return array<int, int>
     */
    private function normalizeTrackIds(array $trackIds): array
    {
        $normalized = [];

        foreach ($trackIds as $trackId) {
            if (! is_int($trackId) || $trackId <= 0) {
                continue;
            }

            $normalized[] = $trackId;
        }

        $normalized = array_values(array_unique($normalized));

        if ($normalized === []) {
            throw new InvalidArgumentException('At least one positive integer track ID is required.');
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function parseBooleanResponse(Response $response, string $endpoint, string $httpMethod, array $params): bool
    {
        $safeParams = self::sanitizeParams($params);
        $payload = $this->decodeAndValidateResponse($response, $endpoint, $httpMethod, $safeParams);

        if ($payload === true) {
            return true;
        }

        if (is_array($payload) && array_key_exists('data', $payload) && $payload['data'] === true) {
            return true;
        }

        throw new DeezerApiException(
            message: sprintf('Deezer mutation %s %s did not return boolean true.', $httpMethod, $endpoint),
            endpoint: $endpoint,
            httpMethod: $httpMethod,
            params: $safeParams,
            httpStatus: $response->status(),
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function parseJsonResponse(Response $response, string $endpoint, string $httpMethod, array $params): array
    {
        $safeParams = self::sanitizeParams($params);
        $payload = $this->decodeAndValidateResponse($response, $endpoint, $httpMethod, $safeParams);

        if (! is_array($payload)) {
            throw new DeezerApiException(
                message: sprintf('Deezer returned an unexpected non-object JSON payload on %s.', $endpoint),
                endpoint: $endpoint,
                httpMethod: $httpMethod,
                params: $safeParams,
                httpStatus: $response->status(),
            );
        }

        /** @var array<string, mixed> $payload */
        return $payload;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function requestGet(string $endpoint, array $params, ?string $accessToken = null): array
    {
        $normalizedEndpoint = mb_trim($endpoint, '/');
        $safeParams = self::sanitizeParams($params);

        $this->callLog[] = [
            'http_method' => 'GET',
            'endpoint' => $normalizedEndpoint,
            'params' => $safeParams,
        ];

        try {
            $response = $this->getPendingRequest(withRetry: true, accessToken: $accessToken)
                ->get($normalizedEndpoint, $safeParams);
        } catch (ConnectionException $connectionException) {
            throw new DeezerApiException(
                message: sprintf('Deezer connection error on GET %s: %s', $normalizedEndpoint, $connectionException->getMessage()),
                endpoint: $normalizedEndpoint,
                httpMethod: 'GET',
                params: $safeParams,
                previous: $connectionException,
            );
        }

        return $this->parseJsonResponse($response, $normalizedEndpoint, 'GET', $safeParams);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function requireAccessToken(?string $accessToken, string $endpoint, string $httpMethod, array $params): string
    {
        $token = $this->resolveOptionalAccessToken($accessToken);

        if ($token === null) {
            throw new DeezerApiException(
                message: 'Deezer access token is not configured.',
                endpoint: mb_trim($endpoint, '/'),
                httpMethod: $httpMethod,
                params: self::sanitizeParams($params),
            );
        }

        return $token;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function resolveGet(string $endpoint, array $params = [], bool $cache = true, ?string $accessToken = null): array
    {
        $normalizedEndpoint = mb_trim($endpoint, '/');
        $safeParams = self::sanitizeParams($params);

        if (! $cache || $this->cacheTtl <= 0) {
            return $this->requestGet($normalizedEndpoint, $safeParams, $accessToken);
        }

        $cacheKey = self::cacheKey($normalizedEndpoint, $safeParams);
        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            $this->cacheHits++;

            /** @var array<string, mixed> $cached */
            return $cached;
        }

        $data = $this->requestGet($normalizedEndpoint, $safeParams, $accessToken);
        Cache::put($cacheKey, $data, $this->cacheTtl);

        return $data;
    }

    private function resolveOptionalAccessToken(?string $accessToken): ?string
    {
        $explicit = $this->normalizeConfigScalar($accessToken);

        return $explicit ?? $this->accessToken;
    }

    private function resolveUserId(?string $userId): string
    {
        if (is_string($userId) && mb_trim($userId) !== '') {
            return mb_trim($userId);
        }

        return $this->defaultUserId;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function sendMutation(string $httpMethod, string $endpoint, array $params, string $accessToken): Response
    {
        $normalizedEndpoint = mb_trim($endpoint, '/');
        $safeParams = self::sanitizeParams($params);

        $this->callLog[] = [
            'http_method' => $httpMethod,
            'endpoint' => $normalizedEndpoint,
            'params' => $safeParams,
        ];

        try {
            if ($httpMethod === 'DELETE') {
                return $this->getPendingRequest(withRetry: false)
                    ->withQueryParameters(array_merge($safeParams, ['access_token' => $accessToken]))
                    ->delete($normalizedEndpoint);
            }

            return $this->getPendingRequest(withRetry: false, accessToken: $accessToken)
                ->asForm()
                ->post($normalizedEndpoint, $safeParams);
        } catch (ConnectionException $connectionException) {
            throw new DeezerApiException(
                message: sprintf('Deezer connection error on %s %s: %s', $httpMethod, $normalizedEndpoint, $connectionException->getMessage()),
                endpoint: $normalizedEndpoint,
                httpMethod: $httpMethod,
                params: $safeParams,
                previous: $connectionException,
            );
        }
    }
}
