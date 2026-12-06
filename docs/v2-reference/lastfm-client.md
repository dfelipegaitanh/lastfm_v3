# `App\Clients\LastFmClient` (`app/Clients/LastFmClient.php`)

## 1. Propósito

Cliente HTTP único hacia la API 2.0 de Last.fm que concentra la capa v2 tipada (DTOs, caché determinística, batching concurrente con `Http::pool()`, manejo estructurado de errores y telemetría por instancia) junto con los métodos legacy v1 basados en `Collection` para compatibilidad hacia atrás.

---

## 2. Firmas y Métodos / Propiedades Públicas

### Constantes Públicas
- `public const string V2_CACHE_PREFIX = 'lastfm:v2:';`

*(No declara propiedades públicas; toda la configuración y telemetría interna es `private`.)*

### Constructor y Utilidades Estáticas
| Firma | Descripción |
| :--- | :--- |
| `public function __construct()` | Carga `services.lastfm.url` (fallback `'http://ws.audioscrobbler.com/2.0/'`), `services.lastfm.key` y `services.lastfm.user`. |
| `public static function v2CacheKey(string $method, array $params): string` | Ordena `$params` con `ksort()` y genera `lastfm:v2:{$method}:{sha256(json_encode($params))}` con `JSON_THROW_ON_ERROR`. |
| `public static function getCallCount(): int` | *(Legacy v1)* Retorna el total de llamadas registradas en `self::$callLog`. |
| `public static function getCallLog(): Collection` | *(Legacy v1)* Retorna `self::$callLog` envuelto en `Collection`. |
| `public static function resetCallLog(): void` | *(Legacy v1)* Reinicia `self::$callLog = []`. |

### Métodos Públicos v2 (Tipados y Telemetría de Instancia)
| Firma | Endpoint / Comportamiento |
| :--- | :--- |
| `public function fetchTrackMetadata(string $artist, string $track): TrackMetadataData` | `track.getinfo` (raíz `track`, `cache: true`) → `TrackMetadataData::fromApi()`. |
| `public function fetchTrackMetadataBatch(array $pairs, int $concurrency = 10): array` | `@param array<string, array{artist: string, track: string}> $pairs`, `@return array<string, TrackMetadataData>`. Resuelve hits de `Cache::get`, deduplica misses por `v2CacheKey`, consulta `track.getinfo` en chunks de `max(1, $concurrency)` vía `Http::pool()`, persiste con `Cache::forever()` y preserva claves y orden original de `$pairs`. |
| `public function fetchUserProfile(string $user): LastFmUserProfileData` | `user.getinfo` (raíz `user`, `cache: true`) → `LastFmUserProfileData::fromApi($data, $user)`. |
| `public function fetchWeeklyChartWindows(string $user): Collection` | `@return Collection<int, ChartWindowData>`. `user.getweeklychartlist` (raíz `weeklychartlist.chart`, `cache: false`), normaliza con `normalizeItemList()` y mapea a `ChartWindowData::fromApi()`. |
| `public function fetchWeeklyTrackEntries(string $user, int $from, int $to, int $limit): Collection` | `@return Collection<int, WeeklyTrackEntryData>`. `user.getweeklytrackchart` (raíz `weeklytrackchart.track`, `cache: true`), normaliza con `normalizeItemList()`, mapea a `WeeklyTrackEntryData::fromApi()` y filtra `rank >= 1 && rank <= $limit`. |
| `public function getDefaultUser(): ?string` | Retorna `$this->defaultUser` (`config('services.lastfm.user')`). |
| `public function getV2CacheHitCount(): int` | Retorna `$this->v2CacheHits` acumulados en la instancia (tanto en `resolveV2` como en `fetchTrackMetadataBatch`). |
| `public function getV2CallCount(): int` | Retorna el conteo de `$this->v2CallLog` (llamadas HTTP reales ejecutadas por la instancia). |
| `public function getV2CallLog(): Collection` | `@return Collection<int, array{method: string, params: array<string, mixed>}>`. Retorna el log v2 con `api_key` sanitizada. |
| `public function resetV2Telemetry(): void` | Reinicia `$this->v2CallLog = []` y `$this->v2CacheHits = 0`. |

### Métodos Públicos Legacy v1 (Mantenidos en la clase)
| Firma | Endpoint / Comportamiento |
| :--- | :--- |
| `public function getAlbumInfo(string $artist, string $album): Collection` | `album.getinfo` (raíz `album`) vía `resolve()` con caché `'lfm.' . md5(...)`. |
| `public function getTrackInfo(string $artist, string $track): Collection` | `track.getinfo` (raíz `track`) vía `resolve()`. |
| `public function getUserInfo(string $user): Collection` | `user.getinfo` (raíz `user`) vía `resolve()`. |
| `public function getWeeklyChartList(string $user): Collection` | `user.getweeklychartlist` (raíz `weeklychartlist.chart`, `cache: false`) vía `resolve()`. |
| `public function getWeeklyTrackList(string $user, int $from, int $to): Collection` | `user.getweeklytrackchart` (raíz `weeklytrackchart.track`) vía `resolve()`. |

---

## 3. Dependencias

- **DTOs (`App\Data\LastFm\*`):** `ChartWindowData`, `LastFmUserProfileData`, `TrackMetadataData`, `WeeklyTrackEntryData`.
- **Excepciones:** `App\Exceptions\LastFmApiException`.
- **Laravel HTTP / Support / Facades:** `Illuminate\Http\Client\ConnectionException`, `PendingRequest`, `Pool`, `Response`; `Illuminate\Support\Collection`; `Illuminate\Support\Facades\Cache`; `Illuminate\Support\Facades\Http`; helpers `config()`, `data_get()`, `mb_trim()`.
- **Configuración:** `services.lastfm.url`, `services.lastfm.key`, `services.lastfm.user`.
- **Tablas de BD:** Ninguna directa (solo HTTP + driver de `Cache`).
- **Consumidores:** No inspeccionados en esta lectura aislada de `app/Clients/LastFmClient.php` (a cruzar en la síntesis final con Actions/Commands de sincronización).

---

## 4. Qué problema resuelve frente a v1

1. **Cuello de botella secuencial en metadatos de tracks:** `fetchTrackMetadataBatch()` sustituye llamadas seriales por `Http::pool()` en lotes configurables (`$concurrency = 10`), deduplicando cache misses idénticos antes de emitir requests HTTP.
2. **Normalización de listas de un solo elemento y contratos tipados:** Frente a `Collection` crudas de v1, v2 entrega DTOs tipados y usa `normalizeItemList()` para evitar roturas cuando Last.fm serializa un único resultado como objeto asociativo (`! array_is_list($data)`) en lugar de lista.
3. **Detección real de errores de Last.fm y transporte:** v1 solo lanzaba `Exception` genérica cuando `! $response->successful()` y no validaba `api_key` previamente. v2 exige `api_key` con `requireApiKey()`, usa `retry(2, 200, throw: false)`, captura `ConnectionException`, valida payloads JSON no-array y errores lógicos de Last.fm en HTTP 200 (`array_key_exists('error', $payload)`), lanzando `LastFmApiException` con `method`, `params` sanitizados, `apiErrorCode` y `httpStatus`.
4. **Caché determinística sin envenenamiento ni fugas:**
   - Reemplaza `'lfm.' . md5($method . serialize($params))` por `lastfm:v2:{$method}:{sha256}` con `ksort($params)`.
   - Cuando `cache: false`, v2 omite lectura y escritura en caché (v1 hacía `Cache::forget()` pero volvía a escribir con `Cache::rememberForever()`).
   - Solo escribe `Cache::forever()` después de pasar `parseV2Response()`.
5. **Telemetría aislada y segura:** Sustituye `static array $callLog` global (propenso a contaminación entre ejecuciones/tests) por estado de instancia (`$v2CallLog`, `$v2CacheHits`, `resetV2Telemetry()`) eliminando `api_key` de los parámetros registrados mediante `sanitizeParams()`.
