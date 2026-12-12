# Integración de Deezer en `lastfm_v3` (Exportación Last.fm → Deezer)

Esta guía documenta la arquitectura real de `App\Clients\DeezerClient` y detalla cómo integrarlo con el dominio existente de `lastfm_v3` (`LastFmChart`, `LastFmTrack`, `LastFmArtist`, `LastFmAlbum`) para resolver el catálogo y exportar rankings semanales hacia Deezer.

---

## 1. Alerta Crítica sobre OAuth y Creación de Playlists en Deezer

Antes de construir pantallas de login OAuth o exportadores automáticos, ten presente la diferencia operativa actual entre **lectura pública** y **escritura autenticada** en la API de Deezer (`https://api.deezer.com`):

> [!WARNING]
> **Bloqueo de nuevas Apps en el portal de Deezer:** Desde inicios de 2024, el portal `developers.deezer.com/myapps` mantiene suspendida la creación de nuevas aplicaciones OAuth (`app_id` / `app_secret`).
> - **Lo que SÍ funciona hoy sin credenciales:** Toda consulta de catálogo público (`search*`, `getTrack`, `getAlbum`, `getAlbumTracks`, `getArtist`, `getArtistTopTracks`, `getArtistAlbums` y playlists públicas con `getPlaylist` / `getPlaylistTracks`).
> - **Lo que SÍ requiere OAuth 2.0 (`access_token` con `manage_library`):** Leer playlists privadas o `user/me/playlists`, crear playlists (`createPlaylist`), editar metadatos (`updatePlaylist`), borrar playlists (`deletePlaylist`) y agregar o quitar tracks (`addTracksToPlaylist`, `removeTracksFromPlaylist`).

### Dos caminos prácticos según tu caso

1. **Ya tienes una App OAuth registrada previamente (o un `DEEZER_ACCESS_TOKEN` válido):**
   - Puedes usar el flujo completo de `DeezerClient`: `getAuthorizationUrl()`, `exchangeAuthorizationCode()` y todos los métodos de escritura en playlists (`createPlaylist`, `addTracksToPlaylist`, `removeTracksFromPlaylist`, `updatePlaylist`, `deletePlaylist`).
   - Con el permiso `offline_access`, Deezer devuelve `expires: 0` (`DeezerOAuthTokenData::isPermanent() === true`), evitando expiraciones cortas.

2. **No tienes `app_id` / `app_secret` por el bloqueo del portal:**
   - **No intentes saltarte OAuth usando cookies privadas (`arl`) o endpoints internos no documentados**, porque rompen los ToS de Deezer y caducan sin aviso.
   - Ejecuta toda la fase de **matching y resolución** contra el catálogo público (`searchTracksBatch()`, `getTrack()`, `getAlbum()`, `getArtist()`), guarda el mapeo `last_fm_track_id → deezer_track_id / isrc` en BD local, y exporta archivos listos para importar en herramientas de transferencia compatibles (como **CSV con `ISRC` + `deezer_track_id`**, **JSON** o **M3U8** para **Soundiiz** / **TuneMyMusic**).
   - Si luego necesitas escritura 100% automatizada sin depender del portal de Deezer, puedes reutilizar exactamente el mismo pipeline de matching y cambiar únicamente el adaptador de destino (por ejemplo Spotify Web API o Apple Music).

---

## 2. Arquitectura de `DeezerClient`

### 2.1 Configuración (`.env` → `config/services.php`)

Todas las credenciales se leen vía `config('services.deezer.*')` (nunca con `env()` fuera de `config/`). El singleton queda registrado en `app/Providers/DeezerServiceProvider.php` y cargado en `bootstrap/providers.php`.

| Variable `.env` | Clave en `config('services.deezer.*')` | Default | Propósito |
| :--- | :--- | :--- | :--- |
| `DEEZER_API_URL` | `url` | `https://api.deezer.com` | Base URL de la API REST de Deezer |
| `DEEZER_OAUTH_URL` | `oauth_url` | `https://connect.deezer.com/oauth` | Base URL para `auth.php` y `access_token.php` |
| `DEEZER_APP_ID` | `app_id` | `null` | ID de aplicación OAuth (solo requerido para helpers OAuth) |
| `DEEZER_APP_SECRET` | `app_secret` | `null` | Secreto OAuth (jamás se loguea ni expone en excepciones) |
| `DEEZER_REDIRECT_URI` | `redirect_uri` | `null` | Callback URI configurado en la App de Deezer |
| `DEEZER_ACCESS_TOKEN` | `access_token` | `null` | Token por defecto para CLI/Jobs cuando no se pasa por parámetro |
| `DEEZER_USER_ID` | `user_id` | `'me'` | Usuario destino por defecto (`getDefaultUserId()`) |
| `DEEZER_CACHE_TTL` | `cache_ttl` | `86400` | TTL en segundos de caché `deezer:*` (`0` desactiva lectura/escritura) |

### 2.2 Catálogo de Métodos por Recurso

#### Search (`/search`, `/search/*`)
| Método | Endpoint | Caché | Retorno |
| :--- | :--- | :--- | :--- |
| `search(string $query, ?DeezerSearchOrder $order = null, bool $strict = false, int $limit = 25, int $index = 0)` | `GET /search` | Sí (TTL) | `DeezerPaginatedResultData<DeezerTrackData>` |
| `searchTracks(string $query, ?DeezerSearchOrder $order = null, bool $strict = false, int $limit = 25, int $index = 0)` | `GET /search/track` | Sí (TTL) | `DeezerPaginatedResultData<DeezerTrackData>` |
| `searchTrackByMetadata(string $artist, string $track, ?string $album = null, bool $strict = false, int $limit = 10, int $index = 0)` | `GET /search/track` | Sí (TTL) | `DeezerPaginatedResultData<DeezerTrackData>` |
| `searchTracksBatch(array $queries, int $concurrency = 5)` | `GET /search/track` (`Http::pool`) | Sí (TTL) | `array<string, DeezerPaginatedResultData<DeezerTrackData>>` |
| `searchAlbums(string $query, ?DeezerSearchOrder $order = null, bool $strict = false, int $limit = 25, int $index = 0)` | `GET /search/album` | Sí (TTL) | `DeezerPaginatedResultData<DeezerAlbumData>` |
| `searchArtists(string $query, ?DeezerSearchOrder $order = null, bool $strict = false, int $limit = 25, int $index = 0)` | `GET /search/artist` | Sí (TTL) | `DeezerPaginatedResultData<DeezerArtistData>` |
| `searchPlaylists(string $query, ?DeezerSearchOrder $order = null, bool $strict = false, int $limit = 25, int $index = 0)` | `GET /search/playlist` | Sí (TTL) | `DeezerPaginatedResultData<DeezerPlaylistData>` |

> **Helper estático:** `DeezerClient::buildSearchQuery(?string $artist = null, ?string $track = null, ?string $album = null)` elimina comillas dobles internas y arma filtros estructurados tipo `artist:"Radiohead" track:"Creep"`. El enum `App\Enums\Deezer\DeezerSearchOrder` expone los 11 criterios de ordenamiento (`RANKING`, `TRACK_ASC`, `TRACK_DESC`, `ARTIST_ASC`, `ARTIST_DESC`, `ALBUM_ASC`, `ALBUM_DESC`, `RATING_ASC`, `RATING_DESC`, `DURATION_ASC`, `DURATION_DESC`).

#### Track (`/track/{id}`)
| Método | Endpoint | Caché | Retorno |
| :--- | :--- | :--- | :--- |
| `getTrack(int $trackId)` | `GET /track/{id}` | Sí (TTL) | `DeezerTrackData` (`id`, `title`, `duration`, `isrc`, `rank`, `explicitLyrics`, `preview`, `artist`, `album`) |

#### Album (`/album/{id}`)
| Método | Endpoint | Caché | Retorno |
| :--- | :--- | :--- | :--- |
| `getAlbum(int $albumId)` | `GET /album/{id}` | Sí (TTL) | `DeezerAlbumData` (`upc`, `coverMedium`, `md5Image`, `releaseDate`, `artist`, `tracks`) |
| `getAlbumTracks(int $albumId, int $limit = 50, int $index = 0)` | `GET /album/{id}/tracks` | Sí (TTL) | `DeezerPaginatedResultData<DeezerTrackData>` |

#### Artist (`/artist/{id}`)
| Método | Endpoint | Caché | Retorno |
| :--- | :--- | :--- | :--- |
| `getArtist(int $artistId)` | `GET /artist/{id}` | Sí (TTL) | `DeezerArtistData` (`id`, `name`, `pictureMedium`, `nbAlbum`, `nbFan`) |
| `getArtistTopTracks(int $artistId, int $limit = 10, int $index = 0)` | `GET /artist/{id}/top` | Sí (TTL) | `DeezerPaginatedResultData<DeezerTrackData>` |
| `getArtistAlbums(int $artistId, int $limit = 25, int $index = 0)` | `GET /artist/{id}/albums` | Sí (TTL) | `DeezerPaginatedResultData<DeezerAlbumData>` |

#### Playlist (`/playlist/*`, `/user/{id}/playlists`) y OAuth
| Método | Endpoint | Caché | Auth | Retorno |
| :--- | :--- | :--- | :--- | :--- |
| `getPlaylist(int $playlistId, ?string $accessToken = null)` | `GET /playlist/{id}` | No | Opcional (pública) / Token (privada) | `DeezerPlaylistData` |
| `getPlaylistTracks(int $playlistId, int $limit = 50, int $index = 0, ?string $accessToken = null)` | `GET /playlist/{id}/tracks` | No | Opcional / Token | `DeezerPaginatedResultData<DeezerTrackData>` |
| `getUserPlaylists(?string $userId = null, int $limit = 25, int $index = 0, ?string $accessToken = null)` | `GET /user/{userId}/playlists` | No | Obligatorio si `$userId === 'me'` | `DeezerPaginatedResultData<DeezerPlaylistData>` |
| `createPlaylist(string $title, ?string $userId = null, ?string $accessToken = null)` | `POST /user/{userId}/playlists` | No | Obligatorio | `int` (ID creado) |
| `updatePlaylist(int $playlistId, ?string $title = null, ?string $description = null, ?bool $public = null, ?bool $collaborative = null, ?string $accessToken = null)` | `POST /playlist/{id}` | No | Obligatorio | `bool` |
| `deletePlaylist(int $playlistId, ?string $accessToken = null)` | `DELETE /playlist/{id}` | No | Obligatorio | `bool` |
| `addTracksToPlaylist(int $playlistId, array $trackIds, ?string $accessToken = null)` | `POST /playlist/{id}/tracks` | No | Obligatorio | `bool` (chunks de `50`) |
| `removeTracksFromPlaylist(int $playlistId, array $trackIds, ?string $accessToken = null)` | `DELETE /playlist/{id}/tracks` | No | Obligatorio | `bool` (chunks de `50`) |
| `getAuthorizationUrl(array $permissions = [...], ?string $redirectUri = null)` | `GET {oauth_url}/auth.php` (build URL) | No | `app_id` + `redirect_uri` | `string` |
| `exchangeAuthorizationCode(string $code)` | `GET {oauth_url}/access_token.php` | No | `app_id` + `app_secret` | `DeezerOAuthTokenData` |

### 2.3 Reglas de Transporte, Rate Limit, Caché y Errores

- **Rate Limit de Deezer (`50 req / 5s` por IP):** Por eso `searchTracksBatch()` usa `concurrency: 5` por defecto y `addTracksToPlaylist()` / `removeTracksFromPlaylist()` dividen automáticamente en lotes de `DeezerClient::PLAYLIST_TRACK_BATCH_SIZE` (`50` IDs por request).
- **Retries diferenciados:**
  - `GET` de API REST (`https://api.deezer.com`) usa `connectTimeout(5)->timeout(8)->retry(2, 200, throw: false)`.
  - `exchangeAuthorizationCode()` (`GET {oauth_url}/access_token.php`) y mutaciones `POST`/`DELETE` usan `connectTimeout(5)->timeout(8)` **sin `retry()`**, evitando quemar un `code` de un solo uso o crear playlists duplicadas si ocurre un timeout tras haberse procesado en Deezer.
- **Caché (`deezer:*`):** `DeezerClient::cacheKey($endpoint, $params)` genera `deezer:{endpoint}:{sha256(json_ordenado)}`. Solo se guarda con `Cache::put(..., $this->cacheTtl)` cuando `$cache === true` y `$cacheTtl > 0`. Las lecturas de playlists (`cache: false`), mutaciones y errores **nunca se cachean**.
- **Errores en HTTP 200 y `DeezerApiException`:** Deezer puede devolver HTTP `200 OK` con `{"error": {"type": "...", "message": "...", "code": ...}}`. `DeezerClient` lanza `App\Exceptions\DeezerApiException` con `apiErrorCode`, `apiErrorType`, `httpStatus` y helpers listos para manejo granular:
  - `4` / HTTP `429` → `$e->isQuotaExceeded()` (`Quota limit exceeded`)
  - `100` / `200` → `ParameterException` / `MissingParameterException` (o token ausente según contexto)
  - `300` / `500` / `501` / HTTP `401` / `403` → `$e->isAuthError()` (`OAuthException` en `200`/`300`/401/403, permisos o token inválido)
  - `600` / `700` → `Exception` / `ServiceException` (errores de consulta o servicio)
  - `800` / HTTP `404` → `$e->isNotFound()` (`DataException` / recurso inexistente)
- **Sanitización:** `access_token`, `secret` y `code` se eliminan siempre de `callLog`, `cacheKey()` y `DeezerApiException::$params`.

---

## 3. Plan de Integración con el Dominio `lastfm_v3`

### 3.1 Flujo End-to-End Propuesto

```mermaid
flowchart LR
    A["last_fm_charts\n(user + play_count_limit +\nfrom/to timestamps)"] --> B["ResolveDeezerTracksAction\n1. Cache BD (deezer_track_matches)\n2. searchTracksBatch (artist + track)\n3. Fallback normalizado + score"]
    B --> C{"¿Modo?"}
    C -- "--dry-run o sin OAuth" --> D["Exportar CSV / M3U8 / JSON\n(IDs, ISRC, URLs Deezer)"]
    C -- "Con OAuth token" --> E["ExportWeeklyChartToDeezerAction\n1. Buscar/crear deezer_playlists\n2. Diff vs getPlaylistTracks()\n3. addTracksToPlaylist() en lotes de 50"]
```

### 3.2 Esquema de Base de Datos Propuesto (sin tocar las 7 tablas `last_fm_*`)

Respeta las convenciones del repo: **no modificar** el esquema `last_fm_*` ni crear modelos genéricos (`Track`, `Playlist`). Toda tabla nueva lleva prefijo `deezer_`:

1. **`deezer_track_matches` (`App\Models\DeezerTrackMatch`):**
   - Evita repetir búsquedas en Deezer cuando varios charts semanales comparten las mismas canciones.
   - Columnas clave: `id`, `last_fm_track_id` (`UNIQUE`), `deezer_track_id` (`nullable` si no hubo match), `deezer_artist_id` (`nullable`), `deezer_album_id` (`nullable`), `isrc` (`nullable`), `matched_title` (`nullable`), `matched_artist` (`nullable`), `match_confidence` (`unsignedTinyInteger` `0..100`), `needs_review` (`boolean`, `default false`), `matched_at` (`timestamp`), timestamps.
2. **`deezer_playlists` (`App\Models\DeezerPlaylist`):**
   - Garantiza idempotencia: re-exportar la misma semana para el mismo `user` y `play_count_limit` actualiza la playlist existente en lugar de crear duplicados.
   - Columnas clave: `id`, `last_fm_chart_id` (`nullable` o FK lógica al chart semanal), `user` (`string`), `play_count_limit` (`unsignedInteger`), `from` (`unsignedInteger` timestamp), `to` (`unsignedInteger` timestamp), `deezer_playlist_id` (`unsignedBigInteger`), `title` (`string`), `synced_tracks_count` (`unsignedInteger`), `last_exported_at` (`timestamp`), timestamps.
   - Índice único recomendado: `UNIQUE (user, from, play_count_limit)` — alineado con la invariante de identidad de `last_fm_charts`.
3. **`deezer_oauth_tokens` (`App\Models\DeezerOAuthToken`):** *(solo si habilitas flujo OAuth web multi-usuario)*
   - Columnas clave: `id`, `user_id` (FK opcional a `users`), `deezer_user_id` (`string`), `access_token` (`text` con cast `'encrypted'` en el modelo), `expires_at` (`timestamp`, `nullable` si `isPermanent()`), timestamps.

### 3.3 Pipeline de Matching (`ResolveDeezerTracksAction`)

Sigue el patrón de 3 niveles de `App\Services\LastFm\TrackMetadataResolver`:

1. **Nivel 1 — BD local (`deezer_track_matches`):**
   - Carga en 1 `SELECT` batch todos los `last_fm_track_id` presentes en el ranking del chart.
2. **Nivel 2 — Búsqueda estricta en lote (`DeezerClient::searchTracksBatch()`):**
   - Para los `last_fm_tracks` sin match en BD, arma pares `artist` + `track` (sin `album` en el primer intento, porque las ediciones Deluxe/Remaster de Last.fm suelen fallar con filtro de álbum estricto).
   - Evalúa los primeros candidatos devueltos por `DeezerPaginatedResultData::$items` comparando título y artista normalizados (lowercase, sin acentos, comparando duración si aplica).
3. **Nivel 3 — Fallback limpio (solo para misses del Nivel 2):**
   - Limpia sufijos comunes del título en Last.fm antes de reintentar: `(Remastered ...)`, `(feat. ...)`, `- Live`, `[Explicit]`, etc.
   - Si no hay candidato con score aceptable, guarda `deezer_track_id = null` y `needs_review = true` para no volver a golpear la API en cada corrida hasta revisión manual.

### 3.4 Pipeline de Exportación (`ExportWeeklyChartToDeezerAction`)

1. **Consulta segura de `LastFmChart`:**
   - Filtra **siempre** por `user` + `play_count_limit` y ordena o compara ventanas usando `$chart->from->timestamp` (nunca strings crudos de fecha).
   - Carga `tracks` con `artist`, ordenando por `pivot.rank` ascendente y respetando `$rank <= $limit`.
2. **Idempotencia contra Deezer:**
   - Si no existe registro en `deezer_playlists` para `(user, from, play_count_limit)`, llama `createPlaylist($title, $userId, $token)` y persiste el `deezer_playlist_id`.
   - Si ya existe, consulta `getPlaylistTracks($playlistId, limit: 100, accessToken: $token)` (paginando si `hasMore()` es `true`) para obtener los IDs ya presentes en Deezer.
   - Calcula el diff (`array_diff($desiredTrackIds, $existingTrackIds)`) y llama `addTracksToPlaylist($playlistId, $missingTrackIds, $token)` (el cliente ya trocea automáticamente en lotes de 50).
   - Si Deezer devuelve `isNotFound()` (`code 800` / HTTP `404`) porque el usuario borró manualmente la playlist en Deezer, recrea la playlist y actualiza `deezer_playlists`.

### 3.5 Disparo CLI, Colas e Interfaz Web

- **Comando Artisan propuesto:** `php artisan deezer:export-weekly {user?} {--limit=} {--dry-run}`
  - Con `--dry-run`, ejecuta solo el matching contra el catálogo público y muestra una tabla en consola con porcentaje de acierto, tracks no encontrados e IDs/ISRCs resueltos (**100% funcional sin OAuth**).
- **Colas (`QUEUE_CONNECTION=database`):**
  - Para exportar muchas semanas seguidas sin tocar el límite de `50 req / 5s`, envuelve la exportación por semana en un Job (`ExportWeekToDeezerJob`) con `Illuminate\Queue\Middleware\RateLimited` configurado a ~40 requests cada 5 segundos y reintentos con `release(5)` cuando `$e->isQuotaExceeded()`.
- **Interfaz Web (Inertia v3 + Wayfinder):**
  - Cuando agregues rutas (`deezer.oauth.redirect`, `deezer.oauth.callback`, `deezer.export`), ejecuta `php artisan wayfinder:generate --no-interaction` y define primero el contrato PHP ↔ TS en `.agents/brain/contracts/`.

---

## 4. Ejemplos Reales de Uso con `DeezerClient`

### 4.1 Resolver un ranking semanal de Last.fm en lote (`searchTracksBatch`)

```php
use App\Clients\DeezerClient;
use App\Models\LastFmChart;

$deezer = app(DeezerClient::class);

// Siempre filtrar LastFmChart por user + play_count_limit
$chart = LastFmChart::query()
    ->where('user', 'svigle')
    ->where('play_count_limit', 20)
    ->with(['tracks' => fn ($query) => $query->with('artist')->orderByPivot('rank')])
    ->orderByDesc('from')
    ->firstOrFail();

$queries = [];

foreach ($chart->tracks as $track) {
    $queries[(string) $track->id] = [
        'artist' => $track->artist->name,
        'track' => $track->name,
        'limit' => 5,
    ];
}

// Ejecuta Http::pool() en chunks de 5 y cachea aciertos en deezer:*
$results = $deezer->searchTracksBatch($queries, concurrency: 5);

foreach ($results as $trackId => $page) {
    $bestMatch = $page->items->first(); // ?DeezerTrackData

    if ($bestMatch !== null) {
        // $bestMatch->id, $bestMatch->title, $bestMatch->isrc, $bestMatch->link
    }
}
```

### 4.2 Crear playlist y agregar tracks resueltos (OAuth)

```php
use App\Clients\DeezerClient;
use App\Exceptions\DeezerApiException;

$deezer = app(DeezerClient::class);
$token = config('services.deezer.access_token');

try {
    $playlistId = $deezer->createPlaylist(
        title: sprintf('Last.fm Weekly %s', $chart->from->format('Y-m-d')),
        accessToken: $token,
    );

    // Divide automáticamente en chunks de 50 IDs y deduplica preservando orden
    $deezer->addTracksToPlaylist(
        playlistId: $playlistId,
        trackIds: $resolvedDeezerTrackIds,
        accessToken: $token,
    );
} catch (DeezerApiException $e) {
    if ($e->isQuotaExceeded()) {
        // Reencolar con backoff (code 4 o HTTP 429)
    } elseif ($e->isAuthError()) {
        // Token expirado o sin scope manage_library (code 200/300 o HTTP 401/403)
    }

    throw $e;
}
```

### 4.3 Inspeccionar álbum, artista o track puntual

```php
use App\Clients\DeezerClient;
use App\Enums\Deezer\DeezerSearchOrder;

$deezer = app(DeezerClient::class);

$track = $deezer->getTrack(3135556);
$album = $deezer->getAlbum($track->album->id);
$topTracks = $deezer->getArtistTopTracks($track->artist->id, limit: 10);

$albumsPage = $deezer->searchAlbums(
    query: 'Discovery',
    order: DeezerSearchOrder::RANKING,
    strict: true,
    limit: 10,
);
```

### 4.4 Flujo OAuth 2.0 (cuando se dispone de App ID y Secret)

```php
use App\Clients\DeezerClient;

$deezer = app(DeezerClient::class);

// 1. Redirigir al usuario para autorizar permisos
$authUrl = $deezer->getAuthorizationUrl(
    permissions: ['basic_access', 'manage_library', 'offline_access'],
);

// 2. En el callback (?code=...), intercambiar por access_token
$tokenData = $deezer->exchangeAuthorizationCode($request->string('code')->toString());

// $tokenData->accessToken
// $tokenData->isPermanent() === true cuando expires === 0 (offline_access)
```
