# `App\Clients\LastFmClient` (`app/Clients/LastFmClient.php`)

## 1. Propósito

Cliente HTTP único hacia la API 2.0 de Last.fm con contratos tipados (DTOs), caché determinista bajo `lastfm:*`, batching concurrente con `Http::pool()`, manejo estructurado de errores (`LastFmApiException`) y telemetría por instancia.

---

## 2. Firmas y Métodos / Propiedades Públicas

### Constantes Públicas
- `public const string CACHE_PREFIX = 'lastfm:';`

*(No declara propiedades públicas; toda la configuración y telemetría interna es `private`.)*

### Constructor y Utilidades Estáticas
| Firma | Descripción |
| :--- | :--- |
| `public function __construct()` | Carga `services.lastfm.url` (fallback `'http://ws.audioscrobbler.com/2.0/'`), `services.lastfm.key` y `services.lastfm.user`. |
| `public static function cacheKey(string $method, array $params): string` | Ordena `$params` con `ksort()` y genera `lastfm:{$method}:{sha256(json_encode($params))}` con `JSON_THROW_ON_ERROR`. |

### Métodos Públicos (Tipados y Telemetría de Instancia)
| Firma | Endpoint / Comportamiento |
| :--- | :--- |
| `public function fetchTrackMetadata(string $artist, string $track): TrackMetadataData` | `track.getinfo` (raíz `track`, `cache: true`) → `TrackMetadataData::fromApi()`. |
| `public function fetchTrackMetadataBatch(array $pairs, int $concurrency = 10): array` | `@param array<string, array{artist: string, track: string}> $pairs`, `@return array<string, TrackMetadataData>`. Resuelve hits de `Cache::get`, deduplica misses por `cacheKey`, consulta `track.getinfo` en chunks de `max(1, $concurrency)` vía `Http::pool()`, persiste con `Cache::forever()` y preserva claves y orden original de `$pairs`. |
| `public function fetchUserProfile(string $user): LastFmUserProfileData` | `user.getinfo` (raíz `user`, `cache: true`) → `LastFmUserProfileData::fromApi($data, $user)`. |
| `public function fetchWeeklyChartWindows(string $user): Collection` | `@return Collection<int, ChartWindowData>`. `user.getweeklychartlist` (raíz `weeklychartlist.chart`, `cache: false`), normaliza con `normalizeItemList()` y mapea a `ChartWindowData::fromApi()`. |
| `public function fetchWeeklyTrackEntries(string $user, int $from, int $to, int $limit): Collection` | `@return Collection<int, WeeklyTrackEntryData>`. `user.getweeklytrackchart` (raíz `weeklytrackchart.track`, `cache: true`), normaliza con `normalizeItemList()`, mapea a `WeeklyTrackEntryData::fromApi()` y filtra `rank >= 1 && rank <= $limit`. |
| `public function getDefaultUser(): ?string` | Retorna `$this->defaultUser` (`config('services.lastfm.user')`). |
| `public function getCacheHitCount(): int` | Retorna `$this->cacheHits` acumulados en la instancia (tanto en `resolve()` como en `fetchTrackMetadataBatch()`). |
| `public function getCallCount(): int` | Retorna el conteo de `$this->callLog` (llamadas HTTP reales ejecutadas por la instancia). |
| `public function getCallLog(): Collection` | `@return Collection<int, array{method: string, params: array<string, mixed>}>`. Retorna el log con `api_key` sanitizada. |
| `public function resetTelemetry(): void` | Reinicia `$this->callLog = []` y `$this->cacheHits = 0`. |

---

## 3. Dependencias

- **DTOs (`App\Data\LastFm\*`):** `ChartWindowData`, `LastFmUserProfileData`, `TrackMetadataData`, `WeeklyTrackEntryData`.
- **Excepciones:** `App\Exceptions\LastFmApiException`.
- **Laravel HTTP / Support / Facades:** `Illuminate\Http\Client\ConnectionException`, `PendingRequest`, `Pool`, `Response`; `Illuminate\Support\Collection`; `Illuminate\Support\Facades\Cache`; `Illuminate\Support\Facades\Http`; helpers `config()`, `data_get()`, `mb_trim()`.
- **Configuración:** `services.lastfm.url`, `services.lastfm.key`, `services.lastfm.user`.
- **Tablas de BD:** Ninguna directa (solo HTTP + driver de `Cache`).
- **Consumidores:** `DiscoverWeeklyChartsAction`, `SyncUserWeeklyChartsAction`, `TrackMetadataResolver`, `LastFmSyncTelemetry`, `SyncWeeklyCharts`.

---

## 4. Diseño y Garantías Clave

1. **Batching concurrente en metadatos de tracks:** `fetchTrackMetadataBatch()` usa `Http::pool()` en lotes configurables (`$concurrency = 10`), deduplicando cache misses idénticos antes de emitir requests HTTP.
2. **Normalización de listas de un solo elemento y contratos tipados:** entrega DTOs tipados y usa `normalizeItemList()` para evitar roturas cuando Last.fm serializa un único resultado como objeto asociativo (`! array_is_list($data)`) en lugar de lista.
3. **Detección real de errores de Last.fm y transporte:** exige `api_key` con `requireApiKey()`, usa `retry(2, 200, throw: false)`, captura `ConnectionException`, valida payloads JSON no-array y errores lógicos de Last.fm en HTTP 200 (`array_key_exists('error', $payload)`), lanzando `LastFmApiException` con `method`, `params` sanitizados, `apiErrorCode` y `httpStatus`.
4. **Caché determinística sin envenenamiento ni fugas:**
   - Genera llaves con `lastfm:{$method}:{sha256}` y `ksort($params)`.
   - Cuando `cache: false`, omite lectura y escritura en caché.
   - Solo escribe `Cache::forever()` después de pasar `parseResponse()`.
5. **Telemetría aislada y segura:** estado por instancia (`$callLog`, `$cacheHits`, `resetTelemetry()`) eliminando `api_key` de los parámetros registrados mediante `sanitizeParams()`.
