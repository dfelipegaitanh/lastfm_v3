# Contrato de Arquitectura — `lastfm-sync`

> **Estado:** Vigente en rama `dev` (pipeline único desversionado).

## 1. Reglas No Negociables

1. **Cero estado `static` mutable** en Services, Actions, DTOs ni telemetría de `LastFmClient`.
2. **Formato de caché determinista:** `lastfm:{method}:{sha256(canonical_json_params)}` (`LastFmClient::CACHE_PREFIX = 'lastfm:'`).
3. **`cache: false` nunca lee NI escribe en caché** (usado por `user.getweeklychartlist`).
4. **Invariante de dominio:** toda consulta sobre `last_fm_charts` filtra por `user` + `play_count_limit`.
5. **Comandos prohibidos:** nunca ejecutar `php artisan migrate`, `db:seed`, `lastfm:sync-weekly`, `cache:clear` ni leer `.env`.
6. **PHP estricto:** `declare(strict_types=1);` y `final` en todas las clases.

---

## 2. Migración de Índices

Archivo: `database/migrations/2026_12_04_000001_upgrade_last_fm_catalog_indexes.php`

- `last_fm_albums`: `unique(['last_fm_artist_id', 'name'], 'lfm_albums_artist_name_unique')`.
- `last_fm_tracks`: `unique(['last_fm_artist_id', 'last_fm_album_id', 'name'], 'lfm_tracks_artist_album_name_unique')` + `index(['last_fm_artist_id', 'name'], 'lfm_tracks_artist_name_index')`.

---

## 3. Excepción de Dominio (`app/Exceptions/LastFmApiException.php`)

`final class LastFmApiException extends RuntimeException` con `string $method`, `array $params` (nunca incluye `api_key`), `?int $apiErrorCode` y `?int $httpStatus`.

---

## 4. DTOs y Enum (`app/Data/LastFm/` y `app/Enums/LastFm/`)

Todos `declare(strict_types=1);` y `final readonly class` (o `enum`):
- `App\Data\LastFm\UserProfileData` (`username`, `registeredAt` — `fromApi()` valida `is_numeric` antes de castear a `int`)
- `App\Data\LastFm\ChartWindowData` (`from`, `to`, `isOnOrAfter()`, `periodLabel()`)
- `App\Data\LastFm\UserChartWindowsData` (`profile`, `windows`)
- `App\Data\LastFm\ChartTrackEntryData` (`artist`, `?string $artistMbid`, `track`, `?string $trackMbid`, `playcount`, `rank`, `lookupKey()` — normaliza `""` a `null`)
- `App\Data\LastFm\TrackMetadataData` (`UNKNOWN_ALBUM = 'Unknown Album'`, `album`, `?string $albumMbid`, `tags`, `unknown()`, `fromApi()`)
- `App\Data\LastFm\EnrichedChartTrackData` (`entry`, `metadata` — sin métodos de presentación CLI)
- `App\Enums\LastFm\ChartSyncStatus` (`Synced`, `AlreadySynced`, `Empty`, `Failed`)
- `App\Data\LastFm\ChartSyncResultData` (`chart`, `status`, `tracks`, `errorMessage`)
- `App\Data\LastFm\SyncTelemetrySnapshotData` (`apiCalls`, `cacheHits`, `apiCallsByMethod`, `dbQueries`, `dbQueriesByType`)
- `App\Data\LastFm\SyncRunSummaryData` (`user`, `limit`, `registeredAt`, `totalCharts`, `syncedCount`, `skippedCount`, `emptyCount`, `failedCount`, `elapsedSeconds`, `telemetry`)

---

## 5. Modelos `LastFm*`

- **`LastFmChart`:** `casts()` con `'from' => 'datetime:Y-m-d H:i:s'`, `'to' => 'datetime:Y-m-d H:i:s'`, `'synced' => 'boolean'`; `forChart()`, `existingCharts()`, `tracks()` (`BelongsToMany` vía `last_fm_track_playcounts`), `trackPlaycounts()` (`HasMany`).
- **`LastFmTrackPlaycounts`:** `#[Fillable(['last_fm_chart_id', 'last_fm_track_id', 'playcount', 'rank'])]`; `chart()` y `track()` (`BelongsTo`).
- **`LastFmTrack`:** `album()` (`BelongsTo`), `artist()` (`BelongsTo`), `playcounts()` (`HasMany`), `tags()` (`BelongsToMany`), `#[Scope] protected function byArtistName(Builder $query, string $artistName): void`.
- **`LastFmAlbum` / `LastFmArtist` / `LastFmTag`:** relaciones con FKs explícitas.

---

## 6. `LastFmClient`, Services, Actions y Comando

- **`LastFmServiceProvider`:** registra `App\Clients\LastFmClient` como singleton.
- **`LastFmClient`:**
  - `public const string CACHE_PREFIX = 'lastfm:';`
  - `public static function cacheKey(string $method, array $params): string`
  - Telemetría por instancia: `getCallLog()`, `getCallCount()`, `getCacheHitCount()`, `resetTelemetry()`.
  - Métodos públicos de consulta (retornan DTOs / `Collection` de DTOs hidratados en el `return`, apoyados en `resolve()` y `resolveBatch()` internos que mantienen transporte puro y caché en `array`): `getUserInfo(): UserProfileData`, `getWeeklyChartList(): Collection<int, ChartWindowData>` (`cache: false`), `getWeeklyTrackList(): Collection<int, ChartTrackEntryData>`, `getTrackInfo(): TrackMetadataData` (inyecta `'autocorrect' => 1`), `getTrackInfoBatch(): array<string, TrackMetadataData>` (inyecta `'autocorrect' => 1` por defecto en cada item).
  - Errores HTTP o JSON con `'error'` lanzan `LastFmApiException` sin cachear en `resolve()`, mientras que en `resolveBatch()` cualquier `LastFmApiException` al parsear retorna un fallback mínimo (`name`, `artist.name` desde `$item['params']`) y lo cachea con `Cache::forever()` (cuando `$cache` es `true`) para no abortar el lote.
- **`LastFmSyncTelemetry`:** `start(bool $trackDbQueries = false)`, `stop()`, `snapshot()`.
- **`TrackMetadataResolver`:** resolución en 3 niveles por corrida (RAM → BD batch chunk `400` → `getTrackInfoBatch()` + hidratación `TrackMetadataData`).
- **`ChartCatalogWriter`:** persistencia set-based `O(1)` dentro de `DB::transaction()` (`insertOrIgnore` + `SELECT` + `upsert` + `$chart->markAsSynced()`).
- **`DiscoverWeeklyChartsAction`** + **`SyncUserWeeklyChartsAction`** + **`SyncWeeklyCharts`** (`#[Signature('lastfm:sync-weekly {user?} {--limit=}')]`).
