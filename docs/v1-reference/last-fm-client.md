# `App\Clients\LastFmClient`

Archivo fuente: [`app/Clients/LastFmClient.php`](file:///Users/felipegaitan/projects/laravel/lastfm_v3/app/Clients/LastFmClient.php)

## 1. Propósito

Cliente HTTP único hacia la API 2.0 de Last.fm (`http://ws.audioscrobbler.com/2.0/` por defecto) que encapsula autenticación por `api_key`, timeouts, reintentos, caché persistente y telemetría de llamadas. Convive en la misma clase una capa v1/legacy que retorna `Collection` crudas y una capa v2 tipada con DTOs y soporte para batching concurrente.

---

## 2. Firmas y Métodos / Propiedades Públicas

`final class LastFmClient` no expone propiedades públicas; expone una constante pública, constructor y métodos públicos de instancia y estáticos:

### Constante pública y constructor

| Miembro | Firma | Detalle |
| :--- | :--- | :--- |
| Constante | `public const string V2_CACHE_PREFIX = 'lastfm:v2:'` | Prefijo de caché para claves v2. |
| Constructor | `public function __construct()` | Carga `services.lastfm.url` (fallback `http://ws.audioscrobbler.com/2.0/`), `services.lastfm.key` y `services.lastfm.user`. |

### Métodos v2 (tipados con DTOs y batching)

| Método | Firma | Endpoint / Estrategia |
| :--- | :--- | :--- |
| `fetchTrackMetadata` | `public function fetchTrackMetadata(string $artist, string $track): TrackMetadataData` | `track.getinfo` (caché `forever`, clave `track`). |
| `fetchTrackMetadataBatch` | `public function fetchTrackMetadataBatch(array $pairs, int $concurrency = 10): array` | `track.getinfo` vía `Http::pool` por chunks (`$pairs`: `array<string, array{artist: string, track: string}>`, retorna `array<string, TrackMetadataData>` en el orden original). |
| `fetchUserProfile` | `public function fetchUserProfile(string $user): LastFmUserProfileData` | `user.getinfo` (caché `forever`, clave `user`). |
| `fetchWeeklyChartWindows` | `public function fetchWeeklyChartWindows(string $user): Collection` | `user.getweeklychartlist` (sin caché, clave `weeklychartlist.chart`; retorna `Collection<int, ChartWindowData>`). |
| `fetchWeeklyTrackEntries` | `public function fetchWeeklyTrackEntries(string $user, int $from, int $to, int $limit): Collection` | `user.getweeklytrackchart` (caché `forever`, clave `weeklytrackchart.track`; retorna `Collection<int, WeeklyTrackEntryData>` filtrado por `1 <= rank <= $limit`). |

### Métodos v1 / legacy (retornan `Illuminate\Support\Collection` cruda)

| Método | Firma | Endpoint / Estrategia |
| :--- | :--- | :--- |
| `getAlbumInfo` | `public function getAlbumInfo(string $artist, string $album): Collection` | `album.getinfo` (caché `lfm.*`, clave `album`). |
| `getTrackInfo` | `public function getTrackInfo(string $artist, string $track): Collection` | `track.getinfo` (caché `lfm.*`, clave `track`). |
| `getUserInfo` | `public function getUserInfo(string $user): Collection` | `user.getinfo` (caché `lfm.*`, clave `user`). |
| `getWeeklyChartList` | `public function getWeeklyChartList(string $user): Collection` | `user.getweeklychartlist` (`cache: false` con `Cache::forget`, clave `weeklychartlist.chart`). |
| `getWeeklyTrackList` | `public function getWeeklyTrackList(string $user, int $from, int $to): Collection` | `user.getweeklytrackchart` (caché `lfm.*`, clave `weeklytrackchart.track`). |

### Utilidades, caché y telemetría

| Método | Firma | Descripción |
| :--- | :--- | :--- |
| `getDefaultUser` | `public function getDefaultUser(): ?string` | Retorna `services.lastfm.user` configurado. |
| `v2CacheKey` | `public static function v2CacheKey(string $method, array $params): string` | Ordena `$params` (`ksort`) y genera `lastfm:v2:{method}:{sha256(json)}`. |
| `getV2CacheHitCount` | `public function getV2CacheHitCount(): int` | Contador por instancia de aciertos de caché en v2. |
| `getV2CallCount` | `public function getV2CallCount(): int` | Número de requests HTTP v2 registrados en la instancia. |
| `getV2CallLog` | `public function getV2CallLog(): Collection` | Retorna `Collection<int, array{method: string, params: array<string, mixed>}>` sanitizados (sin `api_key`). |
| `resetV2Telemetry` | `public function resetV2Telemetry(): void` | Reinicia `$v2CallLog` y `$v2CacheHits` de la instancia. |
| `getCallCount` | `public static function getCallCount(): int` | Contador estático global de llamadas legacy (`self::$callLog`). |
| `getCallLog` | `public static function getCallLog(): Collection` | Retorna `Collection` del log estático legacy. |
| `resetCallLog` | `public static function resetCallLog(): void` | Limpia `self::$callLog`. |

---

## 3. Dependencias

- **DTOs de dominio (`App\Data\LastFm\*`):** `ChartWindowData`, `LastFmUserProfileData`, `TrackMetadataData`, `WeeklyTrackEntryData`.
- **Excepciones:** `App\Exceptions\LastFmApiException`, `Illuminate\Http\Client\ConnectionException`, `Exception`, `Throwable`.
- **Facades y utilidades Laravel:**
  - `Illuminate\Support\Facades\Http` (`PendingRequest`, `Pool`, `Response`) para cliente HTTP (`connectTimeout(5)`, `timeout(8)`, `retry(2, 200)`) y pool concurrente.
  - `Illuminate\Support\Facades\Cache` (`get`, `forever`, `forget`, `rememberForever`).
  - `Illuminate\Support\Collection`, `config('services.lastfm.*')`, `data_get`, `mb_trim`.
- **Tablas de BD:** Ninguna dependencia directa (persiste respuestas en el store de caché configurado bajo prefijos `lastfm:v2:` y `lfm.`).
- **Consumidores:** No verificados en este documento (el análisis se limitó exclusivamente a `app/Clients/LastFmClient.php`).

---

## 4. Qué problema resuelve / mejoras

La capa v2 dentro de `LastFmClient` resuelve varias limitaciones y deuda técnica presentes en los métodos legacy v1:

- **Cuello de botella N+1 en metadatos (`fetchTrackMetadataBatch`):** Sustituye llamadas secuenciales a `track.getinfo` por `Http::pool` limitado por `$concurrency`, deduplicando misses por `v2CacheKey` antes de consultar la API y preservando el orden original de entrada.
- **Manejo real de errores de Last.fm (`parseV2Response`, `requireApiKey`):** Valida presencia de `api_key` antes de ejecutar requests, usa `retry(2, 200, throw: false)` para inspeccionar cuerpos de error HTTP, detecta errores lógicos de Last.fm (`$payload['error']`, incluso con HTTP 200) y JSON inválido, lanzando `LastFmApiException` con contexto (`method`, `apiErrorCode`, `httpStatus`) en lugar de `Exception` genérica que además exponía parámetros sin sanitizar.
- **Seguridad en logs/excepciones (`sanitizeParams`):** Elimina `api_key` de `$params` antes de registrar en `$v2CallLog` o adjuntarlos a `LastFmApiException`.
- **Normalización de listas de un solo ítem (`normalizeItemList`):** Last.fm devuelve un objeto asociativo en vez de lista cuando una colección contiene exactamente un elemento; `normalizeItemList()` lo envuelve en `[$data]` y filtra entradas no-array.
- **Caché determinística y sin estado global:** Reemplaza claves legacy `lfm.` basadas en `serialize()`/`md5()` (sensibles al orden de llaves) y el contador estático global `$callLog` por `v2CacheKey()` (`ksort` + `sha256`) y telemetría aislada por instancia (`$v2CallLog`, `$v2CacheHits`). Además, con `cache: false`, `resolveV2` omite caché sin destruir entradas previas con `Cache::forget`.
