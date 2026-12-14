# Contrato: `DeezerClient` (Módulo Backend — Cliente API REST + OAuth Deezer)

- **Alcance:** Solo backend (`App\Clients\DeezerClient`, DTOs, Enum, Excepción, ServiceProvider, Config y Tests Pest). Sin rutas web, sin Inertia, sin migraciones en esta iteración.
- **Estilo PHP obligatorio:** `declare(strict_types=1);`, clases `final`, return types y parameter types explícitos, llaves en todos los `if`/`foreach`, constructor property promotion.

---

## 1. Alcance de Archivos Aprobados (`backend-developer`)

- `config/services.php` *(agregar bloque `'deezer'`)*
- `.env.example` *(agregar variables `DEEZER_*` vacías o con defaults; **prohibido** tocar o leer `.env`)*
- `bootstrap/providers.php` *(registrar `App\Providers\DeezerServiceProvider::class`)*
- `app/Providers/DeezerServiceProvider.php`
- `app/Exceptions/DeezerApiException.php`
- `app/Enums/Deezer/DeezerSearchOrder.php`
- `app/Data/Deezer/DeezerArtistData.php`
- `app/Data/Deezer/DeezerAlbumData.php`
- `app/Data/Deezer/DeezerTrackData.php`
- `app/Data/Deezer/DeezerPlaylistData.php`
- `app/Data/Deezer/DeezerPaginatedResultData.php`
- `app/Data/Deezer/DeezerOAuthTokenData.php`
- `app/Clients/DeezerClient.php`
- `tests/Support/DeezerTestHelper.php`
- `tests/Fixtures/Deezer/*.json`
- `tests/Unit/Deezer/DeezerClientCacheKeyTest.php`
- `tests/Unit/Deezer/DeezerDataTransferObjectsTest.php`
- `tests/Feature/Deezer/DeezerClientTest.php`

*(Fuera de alcance para `backend-developer`: `resources/js/`, `resources/css/`, `.agents/brain/`, `docs/`).*

---

## 2. Configuración (`config/services.php` → `'deezer'`) y `.env.example`

```php
'deezer' => [
    'url' => env('DEEZER_API_URL', 'https://api.deezer.com'),
    'oauth_url' => env('DEEZER_OAUTH_URL', 'https://connect.deezer.com/oauth'),
    'app_id' => env('DEEZER_APP_ID'),
    'app_secret' => env('DEEZER_APP_SECRET'),
    'redirect_uri' => env('DEEZER_REDIRECT_URI'),
    'access_token' => env('DEEZER_ACCESS_TOKEN'),
    'user_id' => env('DEEZER_USER_ID', 'me'),
    'cache_ttl' => (int) env('DEEZER_CACHE_TTL', 86400),
],
```

Variables en `.env.example`:
- `DEEZER_API_URL=https://api.deezer.com`
- `DEEZER_OAUTH_URL=https://connect.deezer.com/oauth`
- `DEEZER_APP_ID=`
- `DEEZER_APP_SECRET=`
- `DEEZER_REDIRECT_URI=`
- `DEEZER_ACCESS_TOKEN=`
- `DEEZER_USER_ID=me`
- `DEEZER_CACHE_TTL=86400`

---

## 3. Service Provider

- `App\Providers\DeezerServiceProvider` (`final class extends ServiceProvider`):
  - `register()`: registra `DeezerClient::class` como singleton (`$this->app->singleton(DeezerClient::class, fn (): DeezerClient => new DeezerClient);`).
- Registrado en `bootstrap/providers.php`.

---

## 4. Excepción (`App\Exceptions\DeezerApiException`)

`final class DeezerApiException extends RuntimeException`

Constructor:
```php
/**
 * @param  array<string, mixed>  $params
 */
public function __construct(
    string $message,
    public readonly string $endpoint,
    public readonly string $httpMethod = 'GET',
    public readonly array $params = [],
    public readonly ?int $apiErrorCode = null,
    public readonly ?string $apiErrorType = null,
    public readonly ?int $httpStatus = null,
    ?Throwable $previous = null,
)
```
- Llama `parent::__construct($message, $apiErrorCode ?? $httpStatus ?? 0, $previous);`.
- `$params` siempre sanitizado (jamás contiene `access_token`, `secret` ni `code`).
- Helpers:
  - `public function isQuotaExceeded(): bool` → `$this->apiErrorCode === 4 || $this->httpStatus === 429`
  - `public function isNotFound(): bool` → `$this->apiErrorCode === 800 || $this->httpStatus === 404`
  - `public function isAuthError(): bool` → `in_array($this->apiErrorCode, [200, 300], true) || in_array($this->httpStatus, [401, 403], true)`

---

## 5. Enum (`App\Enums\Deezer\DeezerSearchOrder: string`)

Casos exactos (valor string idéntico al nombre):
- `case RANKING = 'RANKING';`
- `case TRACK_ASC = 'TRACK_ASC';`
- `case TRACK_DESC = 'TRACK_DESC';`
- `case ARTIST_ASC = 'ARTIST_ASC';`
- `case ARTIST_DESC = 'ARTIST_DESC';`
- `case ALBUM_ASC = 'ALBUM_ASC';`
- `case ALBUM_DESC = 'ALBUM_DESC';`
- `case RATING_ASC = 'RATING_ASC';`
- `case RATING_DESC = 'RATING_DESC';`
- `case DURATION_ASC = 'DURATION_ASC';`
- `case DURATION_DESC = 'DURATION_DESC';`

---

## 6. DTOs (`app/Data/Deezer/*`)

Todos `final readonly class`, `declare(strict_types=1);`, con `public static function fromApi(array $payload): self`:

### `DeezerArtistData`
- `public int $id`
- `public string $name`
- `public ?string $link = null`
- `public ?string $picture = null`
- `public ?string $pictureMedium = null` (`picture_medium`)
- `public ?string $pictureBig = null` (`picture_big`)
- `public ?int $nbAlbum = null` (`nb_album`)
- `public ?int $nbFan = null` (`nb_fan`)
- `public ?bool $radio = null`
- `public ?string $tracklist = null`

### `DeezerAlbumData`
- `public int $id`
- `public string $title`
- `public ?string $upc = null`
- `public ?string $link = null`
- `public ?string $cover = null`
- `public ?string $coverMedium = null` (`cover_medium`)
- `public ?string $coverBig = null` (`cover_big`)
- `public ?string $md5Image = null` (`md5_image`)
- `public ?int $genreId = null` (`genre_id`)
- `public ?int $nbTracks = null` (`nb_tracks`)
- `public ?int $duration = null`
- `public ?int $fans = null`
- `public ?string $releaseDate = null` (`release_date`)
- `public ?string $recordType = null` (`record_type`)
- `public ?bool $explicitLyrics = null` (`explicit_lyrics`)
- `public ?string $tracklist = null`
- `public ?DeezerArtistData $artist = null`
- `public array $tracks = []` (`@param array<int, DeezerTrackData> $tracks`, hidrata desde `tracks.data` si viene como array de tracks en `/album/{id}`)

### `DeezerTrackData`
- `public int $id`
- `public string $title`
- `public ?string $titleShort = null` (`title_short`)
- `public ?string $link = null`
- `public int $duration = 0`
- `public ?int $rank = null`
- `public bool $explicitLyrics = false` (`explicit_lyrics`)
- `public ?string $preview = null`
- `public ?string $isrc = null`
- `public ?string $md5Image = null` (`md5_image`)
- `public ?int $trackPosition = null` (`track_position`)
- `public ?int $diskNumber = null` (`disk_number`)
- `public ?string $releaseDate = null` (`release_date`)
- `public ?DeezerArtistData $artist = null`
- `public ?DeezerAlbumData $album = null`

### `DeezerPlaylistData`
- `public int $id`
- `public string $title`
- `public ?string $description = null`
- `public int $duration = 0`
- `public bool $public = false`
- `public bool $collaborative = false`
- `public int $nbTracks = 0` (`nb_tracks`)
- `public ?int $fans = null`
- `public ?string $link = null`
- `public ?string $picture = null`
- `public ?string $pictureMedium = null` (`picture_medium`)
- `public ?string $pictureBig = null` (`picture_big`)
- `public ?string $checksum = null`
- `public ?string $tracklist = null`
- `public ?int $creatorId = null` (`creator.id` o `user.id`)
- `public ?string $creatorName = null` (`creator.name` o `user.name`)
- `public array $tracks = []` (`@param array<int, DeezerTrackData> $tracks`, hidrata desde `tracks.data` si viene en `/playlist/{id}`)

### `DeezerPaginatedResultData` (`@template TItem`)
- `public Collection $items` (`Collection<int, TItem>`)
- `public int $total`
- `public ?string $nextUrl = null` (`next`)
- `public ?string $prevUrl = null` (`prev`)
- `public function hasMore(): bool` (`$this->nextUrl !== null && $this->nextUrl !== ''`)
- `fromApi(array $payload, callable $mapper): self` *(o helper equivalente `fromApiPayload(array $payload, callable $mapper)` además de `fromApi(array $payload)` si aplica, asegurando tipado estricto `@param callable(array<string, mixed>): TItem $mapper`)*

### `DeezerOAuthTokenData`
- `public string $accessToken` (`access_token`)
- `public int $expires`
- `public function isPermanent(): bool` (`$this->expires === 0`)
- `fromApi(array $payload): self`

---

## 7. Cliente HTTP (`App\Clients\DeezerClient`)

`final class DeezerClient`

### Constantes
- `public const string CACHE_PREFIX = 'deezer:';`
- `public const int PLAYLIST_TRACK_BATCH_SIZE = 50;`

### Estáticos, configuración y telemetría
- `public static function cacheKey(string $endpoint, array $params = []): string`
  - Normaliza `$endpoint` con `trim($endpoint, '/')`.
  - Sanitiza secretos (`access_token`, `secret`, `code`).
  - Ordena con `ksort($params)` y retorna `'deezer:'.$normalizedEndpoint.':'.hash('sha256', json_encode($params, JSON_THROW_ON_ERROR))`.
- `public static function buildSearchQuery(?string $artist = null, ?string $track = null, ?string $album = null): string`
  - Recorta espacios, elimina `"` internas para no romper sintaxis avanzada de Deezer y arma `artist:"..." track:"..." album:"..."` con las partes no vacías separadas por un espacio.
- `public function getCacheHitCount(): int`
- `public function getCallCount(): int`
- `public function getCallLog(): Collection` (`Collection<int, array{http_method: string, endpoint: string, params: array<string, mixed>}>`)
- `public function resetTelemetry(): void`
- `public function getDefaultUserId(): string` (retorna `services.deezer.user_id` normalizado o `'me'`)

### Métodos públicos de dominio
- **Track:**
  - `public function getTrack(int $trackId): DeezerTrackData` (`GET /track/{id}`, `cache: true`)
- **Album:**
  - `public function getAlbum(int $albumId): DeezerAlbumData` (`GET /album/{id}`, `cache: true`)
  - `public function getAlbumTracks(int $albumId, int $limit = 50, int $index = 0): DeezerPaginatedResultData` (`GET /album/{id}/tracks`, `cache: true`, `DeezerTrackData`)
- **Artist:**
  - `public function getArtist(int $artistId): DeezerArtistData` (`GET /artist/{id}`, `cache: true`)
  - `public function getArtistTopTracks(int $artistId, int $limit = 10, int $index = 0): DeezerPaginatedResultData` (`GET /artist/{id}/top`, `cache: true`, `DeezerTrackData`)
  - `public function getArtistAlbums(int $artistId, int $limit = 25, int $index = 0): DeezerPaginatedResultData` (`GET /artist/{id}/albums`, `cache: true`, `DeezerAlbumData`)
- **Search:**
  - `public function search(string $query, ?DeezerSearchOrder $order = null, bool $strict = false, int $limit = 25, int $index = 0): DeezerPaginatedResultData` (`GET /search`, `cache: true`, `DeezerTrackData`)
  - `public function searchTracks(string $query, ?DeezerSearchOrder $order = null, bool $strict = false, int $limit = 25, int $index = 0): DeezerPaginatedResultData` (`GET /search/track`, `cache: true`, `DeezerTrackData`)
  - `public function searchTrackByMetadata(string $artist, string $track, ?string $album = null, bool $strict = false, int $limit = 10, int $index = 0): DeezerPaginatedResultData` (usa `buildSearchQuery()`, lanza `InvalidArgumentException` si queda vacío, delega a `searchTracks()`)
  - `public function searchTracksBatch(array $queries, int $concurrency = 5, ?Closure $onProgress = null): array`
    - Entrada: `array<string, array{q?: string, artist?: string, track?: string, album?: string, strict?: bool, order?: DeezerSearchOrder|string, limit?: int, index?: int}>` y callback opcional `@param ?Closure(int, int): void $onProgress`.
    - Resuelve query (`q` o `buildSearchQuery(artist, track, album)`), lanza `InvalidArgumentException` si alguna entrada produce query vacío.
    - Deduplica misses por `cacheKey`, usa `Http::pool()` sobre `GET /search/track` en chunks de `max(1, $concurrency)` con pacing de `250ms` entre sub-pools, caché por ítem (conserva éxitos vecinos aunque una hermana falle) y backoff `[2, 5]` s máx. `2` reintentos solo para `isQuotaExceeded()`, respetando el orden original de claves.
    - **Nunca cachea errores.** Propaga `DeezerApiException` ante fallo de pool/HTTP/API (si se agotan reintentos por cuota o ante error no-cuota tras cachear hermanas).
    - Retorna `array<string, DeezerPaginatedResultData<DeezerTrackData>>`.
  - `public function searchAlbums(string $query, ?DeezerSearchOrder $order = null, bool $strict = false, int $limit = 25, int $index = 0): DeezerPaginatedResultData` (`GET /search/album`, `cache: true`, `DeezerAlbumData`)
  - `public function searchArtists(string $query, ?DeezerSearchOrder $order = null, bool $strict = false, int $limit = 25, int $index = 0): DeezerPaginatedResultData` (`GET /search/artist`, `cache: true`, `DeezerArtistData`)
  - `public function searchPlaylists(string $query, ?DeezerSearchOrder $order = null, bool $strict = false, int $limit = 25, int $index = 0): DeezerPaginatedResultData` (`GET /search/playlist`, `cache: true`, `DeezerPlaylistData`)
- **Playlist (lectura sin caché + escritura autenticada):**
  - `public function getPlaylist(int $playlistId, ?string $accessToken = null): DeezerPlaylistData` (`GET /playlist/{id}`, `cache: false`; adjunta `access_token` solo si se pasa o existe en config, sin exigirlo para playlists públicas)
  - `public function getPlaylistTracks(int $playlistId, int $limit = 50, int $index = 0, ?string $accessToken = null): DeezerPaginatedResultData` (`GET /playlist/{id}/tracks`, `cache: false`, `DeezerTrackData`)
  - `public function getUserPlaylists(?string $userId = null, int $limit = 25, int $index = 0, ?string $accessToken = null): DeezerPaginatedResultData` (`GET /user/{userId}/playlists`, `cache: false`, `DeezerPlaylistData`; si el `$userId` resuelto es `'me'`, exige `access_token`)
  - `public function createPlaylist(string $title, ?string $userId = null, ?string $accessToken = null): int` (`POST /user/{userId}/playlists` con `title`, exige token y título no vacío, retorna `(int) $payload['id']`)
  - `public function updatePlaylist(int $playlistId, ?string $title = null, ?string $description = null, ?bool $public = null, ?bool $collaborative = null, ?string $accessToken = null): bool` (`POST /playlist/{id}`, exige token, lanza `InvalidArgumentException` si los 4 campos son `null`, parsea booleano `true`)
  - `public function deletePlaylist(int $playlistId, ?string $accessToken = null): bool` (`DELETE /playlist/{id}`, exige token, parsea booleano `true`)
  - `public function addTracksToPlaylist(int $playlistId, array $trackIds, ?string $accessToken = null): bool` (`POST /playlist/{id}/tracks` con `songs=id1,id2,...`, exige token, filtra/valida enteros `> 0`, deduplica preservando orden, lanza `InvalidArgumentException` si queda vacío, chunking automático de `PLAYLIST_TRACK_BATCH_SIZE` = 50, parsea booleano `true`)
  - `public function removeTracksFromPlaylist(int $playlistId, array $trackIds, ?string $accessToken = null): bool` (`DELETE /playlist/{id}/tracks` con `songs=id1,id2,...`, mismas validaciones y chunking de 50, parsea booleano `true`)
- **OAuth helpers:**
  - `public function getAuthorizationUrl(array $permissions = ['basic_access', 'manage_library', 'offline_access'], ?string $redirectUri = null): string` (`{oauth_url}/auth.php?app_id=...&redirect_uri=...&perms=...`; exige `app_id` y `redirect_uri`)
  - `public function exchangeAuthorizationCode(string $code): DeezerOAuthTokenData` (`GET {oauth_url}/access_token.php` con `app_id`, `secret`, `code`, `output=json`; exige `app_id`, `app_secret` y `code` no vacío; lanza `DeezerApiException` si Deezer devuelve `"wrong code"` o JSON inválido; jamás loguea `secret` ni `code`)

---

## 8. Reglas de Transporte, Caché y Seguridad

1. **`GET`:** `connectTimeout(5)->timeout(8)->retry(2, 200, throw: false)`.
2. **`POST` / `DELETE`:** `connectTimeout(5)->timeout(8)` **SIN `retry()`** (previene duplicación de playlists/mutaciones en timeouts).
3. **Errores en HTTP 200:** Deezer devuelve `{"error": {"type": "...", "message": "...", "code": 300}}` con status HTTP `200`. Siempre verificar `array_key_exists('error', $payload)` y lanzar `DeezerApiException` con `apiErrorCode` y `apiErrorType`.
4. **Caché:**
   - Solo en `GET` cuando `$cache === true` y `$this->cacheTtl > 0`.
   - Usa `Cache::put($cacheKey, $data, $this->cacheTtl)` (respetando `services.deezer.cache_ttl`).
   - Jamás cachear errores ni mutaciones (`POST`/`DELETE`).
5. **Sanitización de secretos:** `sanitizeParams()` elimina siempre `access_token`, `secret` y `code` antes de `callLog`, `cacheKey` y `DeezerApiException`.
6. **Parámetro `strict` en búsqueda:** solo enviar `'strict' => 'on'` cuando `$strict === true` (omitirlo cuando es `false` para no alterar queries normales ni llaves de caché).
