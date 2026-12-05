# Contrato de Arquitectura — `lastfm-sync-v2` (100% Aditivo / Nuevo Comando)

> **Rama:** `feat/lastfm-sync-v2` (creada desde `feat/ai-software-factory` @ `f612eee`)
> **Principio rector:** **NO eliminar ni romper nada existente.** El comando actual (`lastfm:sync-weekly`), las actions actuales (`FetchWeeklyTracksAction`, `PersistWeeklyChartAction`), todas las migraciones existentes y los 42 tests existentes se quedan **100% intactos y en verde**. La nueva arquitectura vive en paralelo con un **nuevo comando** (`lastfm:sync-weekly-v2`), nuevo formato de caché aislado (`lastfm:v2:*`), migración aditiva de índices únicos y extensiones retrocompatibles en `LastFmClient` y modelos `LastFm*`.

## 1. Archivos Intocables (Prohibido modificar o eliminar)

- `app/Console/Commands/LastFmSyncWeekly.php` — **INTOCABLE**
- `app/Actions/LastFm/FetchWeeklyTracksAction.php` — **INTOCABLE**
- `app/Actions/LastFm/PersistWeeklyChartAction.php` — **INTOCABLE**
- Todas las migraciones previas en `database/migrations/` — **INTOCABLES**
- Todos los tests previos en `tests/Feature/LastFm/*.php`, `tests/Feature/HomePageTest.php`, `tests/Browser/HomePageBrowserTest.php`, `tests/Support/LastFmTestHelper.php` y los 9 fixtures JSON existentes en `tests/Fixtures/LastFm/*.json` — **INTOCABLES**
- `resources/`, `routes/web.php`, `config/` — **INTOCABLES**

## 2. Reglas No Negociables de la Nueva Arquitectura v2

1. **Cero estado `static` mutable** en toda la capa v2 (Services, Actions, DTOs, telemetría v2 de `LastFmClient`).
2. **Nuevo formato de caché aislado:** `lastfm:v2:{method}:{sha256(canonical_json_params)}`. Prohibido leer o escribir en el prefijo legacy `lfm.*` desde el flujo v2.
3. **`cache: false` en v2 nunca lee NI escribe en caché** (usado por `user.getweeklychartlist`).
4. **Invariante de dominio:** toda consulta sobre `last_fm_charts` filtra por `user` + `play_count_limit`.
5. **Comandos prohibidos:** nunca ejecutar `php artisan migrate`, `db:seed`, `lastfm:sync-weekly`, `lastfm:sync-weekly-v2`, `cache:clear` ni leer `.env`.
6. **PHP estricto:** `declare(strict_types=1);` y `final` en todas las clases nuevas.

---

## 3. Migración Nueva (Aditiva)

Archivo: `database/migrations/2026_12_04_000001_upgrade_last_fm_catalog_indexes.php`

- `up()`:
  - `last_fm_albums`: `dropIndex('lfm_albums_artist_name_index')` → `unique(['last_fm_artist_id', 'name'], 'lfm_albums_artist_name_unique')`.
  - `last_fm_tracks`: `dropIndex('lfm_tracks_artist_album_name_index')` → `unique(['last_fm_artist_id', 'last_fm_album_id', 'name'], 'lfm_tracks_artist_album_name_unique')` + `index(['last_fm_artist_id', 'name'], 'lfm_tracks_artist_name_index')`.
- `down()`:
  - Reversa limpia a `lfm_albums_artist_name_index` y `lfm_tracks_artist_album_name_index`.
- Mantiene las 7 tablas `last_fm_*` intactas (`ResetLastFm` y todos los tests previos siguen en verde).

---

## 4. Excepción de Dominio

Archivo: `app/Exceptions/LastFmApiException.php` (`final class LastFmApiException extends RuntimeException`)

```php
public function __construct(
    string $message,
    public readonly string $method,
    /** @var array<string, mixed> */
    public readonly array $params = [],
    public readonly ?int $apiErrorCode = null,
    public readonly ?int $httpStatus = null,
    ?Throwable $previous = null,
)
```

- `$params` **nunca** incluye `api_key`.

---

## 5. DTOs y Enum (`app/Data/LastFm/`)

Todos `declare(strict_types=1);` y `final readonly class` (o `enum`).

| Archivo / Clase | Propiedades / Casos | Métodos obligatorios |
| :--- | :--- | :--- |
| `LastFmUserProfileData` | `string $username`, `int $registeredAt` | `fromApi(array $payload, string $fallbackUsername): self` |
| `ChartWindowData` | `int $from`, `int $to` | `fromApi(array $payload): self`, `isOnOrAfter(int $timestamp): bool`, `periodLabel(): string` (`CarbonImmutable::createFromTimestamp(...)->format('Y-m-d')`) |
| `DiscoveredChartsData` | `LastFmUserProfileData $profile`, `Collection<int, ChartWindowData> $windows` | — |
| `WeeklyTrackEntryData` | `string $artist`, `string $artistMbid`, `string $track`, `string $trackMbid`, `int $playcount`, `int $rank` | `fromApi(array $payload): self`, `lookupKey(): string` (`$this->artist."\0".$this->track`) |
| `TrackMetadataData` | `const string UNKNOWN_ALBUM = 'Unknown Album'`, `string $album`, `?string $albumMbid`, `array<int, string> $tags` | `unknown(): self`, `fromApi(array $payload): self` (normaliza `album.title` vacío → `'Unknown Album'`, `album.mbid` vacío → `null`, `toptags.tag` lista o objeto único → array deduplicado de strings no vacíos) |
| `EnrichedWeeklyTrackData` | `WeeklyTrackEntryData $entry`, `TrackMetadataData $metadata` | `toTableRow(): array{artist: string, album: string, track: string, playcount: int}` |
| `WeekSyncStatus` (`enum : string`) | `Synced = 'synced'`, `AlreadySynced = 'already_synced'`, `Empty = 'empty'`, `Failed = 'failed'` | — |
| `WeekSyncResultData` | `LastFmChart $chart`, `WeekSyncStatus $status`, `Collection<int, EnrichedWeeklyTrackData> $tracks`, `?string $errorMessage = null` | — |
| `SyncTelemetrySnapshotData` | `int $apiCalls`, `int $cacheHits`, `array<string, int> $apiCallsByMethod`, `int $dbQueries`, `array<string, int> $dbQueriesByType` | — |
| `SyncRunSummaryData` | `string $user`, `int $limit`, `int $registeredAt`, `int $totalWeeks`, `int $syncedCount`, `int $skippedCount`, `int $emptyCount`, `int $failedCount`, `float $elapsedSeconds`, `SyncTelemetrySnapshotData $telemetry` | — |

---

## 6. Modelos `LastFm*` (Retrocompatibles + Mejoras Necesarias)

Mantener 100% compatibilidad con todo lo existente y agregar solo las correcciones necesarias:
- **`LastFmChart`:**
  - `casts()`: `'from' => 'datetime:Y-m-d H:i:s'`, `'to' => 'datetime:Y-m-d H:i:s'`, `'synced' => 'boolean'`.
  - `forChart(string|int $from, string|int $to, int $limit, string $user): static`.
  - `existingCharts(string $user, int $limit): Collection` (mismo comportamiento).
  - `tracks(): BelongsToMany` sobre `last_fm_track_playcounts` con `withPivot(['playcount', 'rank'])->withTimestamps()`.
  - `trackPlaycounts(): HasMany` con FK `'last_fm_chart_id'`.
- **`LastFmTrackPlaycounts`:**
  - `#[Fillable(['last_fm_chart_id', 'last_fm_track_id', 'playcount', 'rank'])]`.
  - `chart(): BelongsTo` (`last_fm_chart_id`), `track(): BelongsTo` (`last_fm_track_id`).
- **`LastFmTrack`:**
  - `album(): BelongsTo` (`last_fm_album_id`), `artist(): BelongsTo` (`last_fm_artist_id`), `playcounts(): HasMany` (`last_fm_track_id`), `tags(): BelongsToMany` (`last_fm_tag_last_fm_track`, `last_fm_track_id`, `last_fm_tag_id`).
  - `#[Scope] protected function byArtistName(Builder $query, string $artistName): void`.
- **`LastFmAlbum`:** `artist(): BelongsTo` (`last_fm_artist_id`), `tracks(): HasMany` (`last_fm_album_id`).
- **`LastFmArtist`:** `albums(): HasMany` (`last_fm_artist_id`), `tracks(): HasMany` (`last_fm_artist_id`).
- **`LastFmTag`:** `tracks(): BelongsToMany` (`last_fm_tag_last_fm_track`, `last_fm_tag_id`, `last_fm_track_id`).

---

## 7. `LastFmClient` y `LastFmServiceProvider` (Mantener legacy + Agregar capa v2)

- **`LastFmServiceProvider`:** corregir import a `App\Clients\LastFmClient` y registrar singleton.
- **`LastFmClient`:**
  - **CONSERVAR 100% INTACTO el comportamiento de todos los métodos existentes:** `getUserInfo()`, `getWeeklyChartList()`, `getWeeklyTrackList()`, `getTrackInfo()`, `getAlbumInfo()`, `getDefaultUser()`, `getCallLog()`, `getCallCount()`, `resetCallLog()`, su caché `lfm.*` y su excepción `RequestException` en HTTP 500 (todos los tests actuales de `LastFmClientTest` deben seguir pasando sin tocarlos).
  - **Constructor seguro:** aceptar `?string $apiKey` en propiedad interna (`private ?string $apiKey;`) leyendo `config('services.lastfm.*')` sin lanzar `TypeError` si `services.lastfm.key` es `null`.
  - **AGREGAR capa v2 aislada:**
    - `public const string V2_CACHE_PREFIX = 'lastfm:v2:';`
    - `public static function v2CacheKey(string $method, array $params): string`: `ksort($params)`, retorna `self::V2_CACHE_PREFIX.$method.':'.hash('sha256', json_encode($params, JSON_THROW_ON_ERROR))`.
    - Telemetría v2 **por instancia** (cero `static`):
      - `private array $v2CallLog = [];`
      - `private int $v2CacheHits = 0;`
      - `public function getV2CallLog(): Collection`
      - `public function getV2CallCount(): int`
      - `public function getV2CacheHitCount(): int`
      - `public function resetV2Telemetry(): void`
    - Métodos públicos v2 tipados:
      - `public function fetchUserProfile(string $user): LastFmUserProfileData` (`user.getinfo`, `cache: true`)
      - `public function fetchWeeklyChartWindows(string $user): Collection` (`Collection<int, ChartWindowData>`, `user.getweeklychartlist`, **`cache: false`** — nunca lee ni escribe caché, soporta single-object)
      - `public function fetchWeeklyTrackEntries(string $user, int $from, int $to, int $limit): Collection` (`Collection<int, WeeklyTrackEntryData>`, `user.getweeklytrackchart`, `cache: true`, soporta single-object, filtra estrictamente `rank >= 1 && rank <= $limit`)
      - `public function fetchTrackMetadata(string $artist, string $track): TrackMetadataData` (`track.getinfo`, `cache: true`)
      - `public function fetchTrackMetadataBatch(array $pairs, int $concurrency = 10): array` (`array<string, array{artist: string, track: string}>` → `array<string, TrackMetadataData>`): sirve primero hits de `lastfm:v2:track.getinfo:*` (sumando `$v2CacheHits`), luego ejecuta `Http::pool()` en chunks de `$concurrency` solo para los misses, valida cada respuesta (HTTP + error JSON 200), guarda cada respuesta exitosa con `Cache::forever(self::v2CacheKey(...), $data)` y retorna el mapa indexado por las mismas llaves.
    - Validación v2 de errores:
      - Si `$this->apiKey` es `null` o `''` al ejecutar HTTP v2 → lanza `LastFmApiException`.
      - Usa `connectTimeout(5)->timeout(8)->retry(2, 200, throw: false)`: si `! $response->successful()` → lanza `LastFmApiException` con `httpStatus`.
      - Si JSON contiene `'error'` (error lógico HTTP 200 de Last.fm) → lanza `LastFmApiException` con `apiErrorCode` y **NUNCA cachea**.

---

## 8. Nueva Arquitectura de Services, Actions y Comando

- **`App\Services\LastFm\LastFmSyncTelemetry`:**
  - `__construct(private readonly LastFmClient $client)`
  - `start(bool $trackDbQueries = false): void`, `stop(): void`, `snapshot(): SyncTelemetrySnapshotData`.
  - Resetea telemetría v2 del cliente, adjunta `DB::listen(...)` una sola vez y solo contabiliza mientras `$this->active === true`.
- **`App\Services\LastFm\TrackMetadataResolver`:**
  - `__construct(private readonly LastFmClient $client)`
  - `resolveBatch(Collection $entries): Collection` (`Collection<int, WeeklyTrackEntryData>` → `Collection<int, EnrichedWeeklyTrackData>`).
  - Resolución 3 niveles (estado por instancia, cero `static`):
    1. Caché en memoria de la corrida (`$this->memoryCache`).
    2. 1 query batch al catálogo local (`last_fm_tracks` + `artist` + `album` + `tags`) para tracks ya persistidos → 0 HTTP!
    3. `$this->client->fetchTrackMetadataBatch($missingPairs)` solo para tracks nuevos.
- **`App\Services\LastFm\WeeklyChartCatalogWriter`:**
  - `write(LastFmChart $chart, Collection $tracks): void` (`Collection<int, EnrichedWeeklyTrackData>`).
  - Persistencia **set-based O(1) queries** dentro de `DB::transaction()`:
    - Bulk `insertOrIgnore` + 1 `SELECT` para `LastFmArtist`, `LastFmAlbum` (sin `mbid` en criterio único), `LastFmTrack` (sin `mbid` en criterio único), `LastFmTag`.
    - 1 `insertOrIgnore` batch en `last_fm_tag_last_fm_track` (una vez por `track_id` en la instancia).
    - 1 `LastFmTrackPlaycounts::upsert(...)` sobre `['last_fm_chart_id', 'last_fm_track_id']` (deduplicando tracks repetidos en una misma semana).
    - `$chart->markAsSynced()` dentro de la misma transacción.
- **`App\Actions\LastFm\DiscoverWeeklyChartsAction`:**
  - `__construct(private readonly LastFmClient $client)`
  - `execute(string $user): DiscoveredChartsData` (obtiene perfil + ventanas y filtra `$window->isOnOrAfter($profile->registeredAt)`).
- **`App\Actions\LastFm\SyncUserWeeklyChartsAction`:**
  - `__construct(private readonly LastFmClient $client, private readonly DiscoverWeeklyChartsAction $discoverCharts)`
  - `execute(string $user, int $limit, ?Closure $onWeekProcessed = null, bool $trackDbQueries = false): SyncRunSummaryData`
  - Instancia fresca por corrida de `LastFmSyncTelemetry`, `TrackMetadataResolver` y `WeeklyChartCatalogWriter`.
  - Resiliente por semana (`try/catch (Throwable)` loguea con `Log::error` y sigue sin abortar el lote).
- **NUEVO Comando Artisan (`app/Console/Commands/SyncWeeklyChartsV2.php`):**
  - `#[Signature('lastfm:sync-weekly-v2 {user?} {--limit=}')]`
  - `#[Description('Sync weekly charts from Last.fm using v2 bulk pipeline')]`
  - `public function handle(SyncUserWeeklyChartsAction $syncAction, LastFmClient $client): int`
  - Sin usuario → `$this->error('No se especificó un usuario')` + `self::FAILURE`.
  - `--limit <= 0` → `$this->error('El límite debe ser mayor a 0')` + `self::FAILURE`.
  - Delega a `SyncUserWeeklyChartsAction`, imprime resultados por semana vía callback y telemetría cuando `config('services.lastfm.show_logs')` es `true`, retornando `self::SUCCESS`.
