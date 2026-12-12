# Contrato de Arquitectura — `lastfm-sync`

> **Estado:** Vigente en rama `dev` (pipeline único desversionado).

## 1. Reglas No Negociables

1. **Cero estado `static` mutable** en Services, Actions, DTOs ni telemetría de `LastFmClient`.
2. **Formato de caché determinista:** `lastfm:{method}:{sha256(canonical_json_params)}` (`LastFmClient::CACHE_PREFIX = 'lastfm:'`).
3. **`cache: false` nunca lee NI escribe en caché** (usado por `user.getweeklychartlist`).
4. **Invariante de dominio:** toda consulta sobre `last_fm_charts` filtra por `user` + `play_count_limit` + `period` (`ChartPeriod`).
5. **Comandos prohibidos:** nunca ejecutar `php artisan migrate`, `db:seed`, `lastfm:sync-weekly`, `cache:clear` ni leer `.env`.
6. **PHP estricto:** `declare(strict_types=1);` y `final` en todas las clases.

---

## 2. Migraciones de Catálogo

- `database/migrations/2026_12_04_000001_upgrade_last_fm_catalog_indexes.php`:
  - `last_fm_albums`: `unique(['last_fm_artist_id', 'name'], 'lfm_albums_artist_name_unique')`.
  - `last_fm_tracks`: `unique(['last_fm_artist_id', 'last_fm_album_id', 'name'], 'lfm_tracks_artist_album_name_unique')` + `index(['last_fm_artist_id', 'name'], 'lfm_tracks_artist_name_index')`.
- `database/migrations/2026_12_12_000001_add_needs_review_to_last_fm_tracks_table.php`:
  - `last_fm_tracks`: agrega `boolean('needs_review')->default(false)->after('mbid')->index('lfm_tracks_needs_review_index')` (reversible en `down()`).
- `database/migrations/2026_12_12_000002_add_period_to_last_fm_charts_table.php`:
  - `last_fm_charts`: agrega `string('period', 16)->default('weekly')->after('play_count_limit')`, elimina `lfm_charts_user_from_limit_unique` y crea `unique(['user', 'period', 'from', 'play_count_limit'], 'lfm_charts_user_period_from_limit_unique')` (reversible en `down()`).

---

## 3. Excepción de Dominio (`app/Exceptions/LastFmApiException.php`)

`final class LastFmApiException extends RuntimeException` con `string $method`, `array $params` (nunca incluye `api_key`), `?int $apiErrorCode` y `?int $httpStatus`.

---

## 4. DTOs y Enum (`app/Data/LastFm/` y `app/Enums/LastFm/`)

Todos `declare(strict_types=1);` y `final readonly class` (o `enum`):
- `App\Data\LastFm\UserProfileData` (`username`, `registeredAt` — `fromApi()` valida `is_numeric` antes de castear a `int`)
- `App\Data\LastFm\ChartWindowData` (`from`, `to`, `isOnOrAfter()`, `periodLabel()`)
- `App\Data\LastFm\UserChartWindowsData` (`profile`, `windows`, `ChartPeriod $period = ChartPeriod::Weekly`)
- `App\Data\LastFm\ChartTrackEntryData` (`artist`, `?string $artistMbid`, `track`, `?string $trackMbid`, `playcount`, `rank`, `lookupKey()` — normaliza `""` a `null`)
- `App\Data\LastFm\TrackMetadataData` (`UNKNOWN_ALBUM = 'Unknown Album'`, `album`, `?string $albumMbid`, `tags`, `bool $needsReview = false`, `unknown(bool $needsReview = false)`, `fromApi()`)
- `App\Data\LastFm\EnrichedChartTrackData` (`entry`, `metadata` — sin métodos de presentación CLI)
- `App\Enums\LastFm\ChartPeriod` (`Monthly = 'monthly'`, `Weekly = 'weekly'`, `Yearly = 'yearly'`)
- `App\Enums\LastFm\ChartSyncStatus` (`Synced`, `AlreadySynced`, `Empty`, `Failed`)
- `App\Data\LastFm\ChartSyncResultData` (`chart`, `status`, `tracks`, `errorMessage`)
- `App\Data\LastFm\SyncTelemetrySnapshotData` (`apiCalls`, `cacheHits`, `apiCallsByMethod`, `dbQueries`, `dbQueriesByType`)
- `App\Data\LastFm\SyncRunSummaryData` (`user`, `limit`, `registeredAt`, `totalCharts`, `syncedCount`, `skippedCount`, `emptyCount`, `failedCount`, `elapsedSeconds`, `telemetry`, `ChartPeriod $period = ChartPeriod::Weekly`)

---

## 5. Modelos `LastFm*`

- **`LastFmChart`:** `#[Fillable(['from', 'to', 'user', 'synced', 'play_count_limit', 'period'])]`; `casts()` con `'from' => 'datetime:Y-m-d H:i:s'`, `'to' => 'datetime:Y-m-d H:i:s'`, `'synced' => 'boolean'`, `'period' => ChartPeriod::class`; `forChart(..., ChartPeriod $period = ChartPeriod::Weekly)`, `existingCharts(..., ChartPeriod $period = ChartPeriod::Weekly)`, `tracks()` (`BelongsToMany` vía `last_fm_track_playcounts`), `trackPlaycounts()` (`HasMany`).
- **`LastFmTrackPlaycounts`:** `#[Fillable(['last_fm_chart_id', 'last_fm_track_id', 'playcount', 'rank'])]`; `chart()` y `track()` (`BelongsTo`).
- **`LastFmTrack`:** `#[Fillable(['name', 'mbid', 'needs_review', 'last_fm_artist_id', 'last_fm_album_id'])]`; `casts()` con `'needs_review' => 'boolean'`; `album()` (`BelongsTo`), `artist()` (`BelongsTo`), `playcounts()` (`HasMany`), `tags()` (`BelongsToMany`), `#[Scope] protected function byArtistName(Builder $query, string $artistName): void`.
- **`LastFmAlbum` / `LastFmArtist` / `LastFmTag`:** relaciones con FKs explícitas.

---

## 6. `LastFmClient`, Services, Actions y Comando

- **`LastFmServiceProvider`:** registra `App\Clients\LastFmClient` como singleton.
- **`LastFmClient`:**
  - `public const string CACHE_PREFIX = 'lastfm:';`
  - `public static function cacheKey(string $method, array $params): string`
  - Telemetría por instancia: `getCallLog()`, `getCallCount()`, `getCacheHitCount()`, `resetTelemetry()`.
  - Métodos públicos de consulta (retornan DTOs / `Collection` de DTOs hidratados en el `return`, apoyados en `resolve()` y `resolveBatch()` internos que mantienen transporte puro y caché en `array`): `getUserInfo(): UserProfileData`, `getWeeklyChartList(): Collection<int, ChartWindowData>` (`cache: false`), `getWeeklyTrackList(): Collection<int, ChartTrackEntryData>`, `getTrackInfo(): TrackMetadataData` (inyecta `'autocorrect' => 1`), `getTrackInfoBatch(): array<string, TrackMetadataData>` (inyecta `'autocorrect' => 1` por defecto en cada item).
  - Errores HTTP o JSON con `'error'` lanzan `LastFmApiException` sin cachear en `resolve()`. En `resolveBatch()`:
    - Fallos de conexión/red (`$response instanceof Throwable` o respuesta no `Response`) lanzan `LastFmApiException` sin cachear.
    - Al fallar `parseResponse()` (`LastFmApiException`), retorna un fallback mínimo (`name`, `artist.name`, `'_needs_review' => true`) para no abortar el lote y **nunca cachea el fallo** (`$shouldCache = false` sin distinguir por `apiErrorCode`: ni errores permanentes como `6`, ni transitorios como `8`, `29`, HTTP 5xx o payload JSON inválido). Solo las respuestas válidas se cachean con `Cache::forever()` cuando `$cache === true`.
- **`LastFmSyncTelemetry`:** `start(bool $trackDbQueries = false)`, `stop()`, `snapshot()`.
- **`TrackMetadataResolver`:** resolución en 3 niveles por corrida (RAM → BD batch chunk `400` leyendo `needs_review` y reutilizando tracks ya guardados aunque `needs_review = true` para evitar repetir llamadas API cada semana → `getTrackInfoBatch()` + hidratación `TrackMetadataData`). Si `artist` o `track` llegan vacíos, retorna `TrackMetadataData::unknown(needsReview: true)`.
- **`ChartCatalogWriter`:** persistencia set-based `O(1)` dentro de `DB::transaction()` (`insertOrIgnore` + `SELECT` + `upsert` + `$chart->markAsSynced()`), persistiendo `needs_review` en `last_fm_tracks` tanto en `syncTracks()` como en `resolveTrackId()`.
- **`DiscoverWeeklyChartsAction`** + **`SyncUserWeeklyChartsAction`** + **`SyncWeeklyCharts`** (`#[Signature('lastfm:sync-weekly {user?} {--limit=}')]`).
- **`DiscoverMonthlyChartsAction`** (ventanas mensuales completas en UTC omitiendo el mes actual incompleto) + **`SyncUserMonthlyChartsAction`** *(stub)* + **`SyncMonthlyCharts`** (`#[Signature('lastfm:sync-monthly {user?} {--limit=}')]`, pendiente de completar).
