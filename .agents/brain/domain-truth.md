# Verdad del Dominio — `lastfm_v3`

> **Baseline verificado contra código real:** rama `dev` (limpia y sin versionamiento interno).
> **Regla de frescura:** si el código contradice este archivo, el código gana y este archivo se actualiza en el mismo cierre.

## 1. Stack Real del Proyecto

- **Backend:** Laravel `13.45` (`^13.0`), PHP `^8.3` (local `8.4`), Inertia Laravel `3.8` (`^3.0`), Laravel Wayfinder `0.1.23` (`^0.1.14`), Laravel Boost `2.11.1` (`^2.10` en `require-dev`), Pest `4.7.8` (`^4.4`), `pestphp/pest-plugin-browser` `4.3.1` (`^4.3`) + Playwright `1.65.2` (Chromium), Laravel Pint `1.32.3` (`^1.27`), Rector `2.9.2` (`^2.4`).
- **Frontend:** React `19.3.1`, `@inertiajs/react` / `@inertiajs/vite` `3.11.0`, TypeScript `6.0.3`, Tailwind CSS `4.3.5`, Vite `8.4.1` (`rolldown 1.3.4`), Radix UI / shadcn/ui, Lucide Icons, ESLint `9.39.5` + Prettier `3.10.2`.

## 2. Configuración (`.env` → `config/services.php` → código)

| Variable `.env` | Clave de config | Default | Uso real |
| :--- | :--- | :--- | :--- |
| `LASTFM_API_KEY` | `services.lastfm.key` | — | Inyectada por `LastFmClient` como `api_key`. **Secreto: jamás imprimir, loguear ni copiar a tests.** |
| `LASTFM_USER` | `services.lastfm.user` | `svigle` | `LastFmClient::getDefaultUser()` y usuario por defecto de `lastfm:sync-weekly`. |
| `LASTFM_API_URL` | `services.lastfm.url` | `http://ws.audioscrobbler.com/2.0/` | Base URL de `LastFmClient`. |
| `LASTFM_TOP_SONGS` | `services.lastfm.top_songs` | `20` | `--limit` por defecto en `lastfm:sync-weekly` → se guarda como `last_fm_charts.play_count_limit`. |
| `LASTFM_TOP_SONGS_BY_MONTH` | `services.lastfm.top_songs_by_month` | `50` | `--limit` por defecto en `lastfm:sync-monthly` (`SyncMonthlyCharts`). |
| `LASTFM_SHOW_LOGS` | `services.lastfm.show_logs` | `false` | Activa `trackDbQueries` (`DB::listen`) y tabla de telemetría en `SyncWeeklyCharts`. |
| `DEEZER_API_URL` | `services.deezer.url` | `https://api.deezer.com` | Base URL de `DeezerClient`. |
| `DEEZER_OAUTH_URL` | `services.deezer.oauth_url` | `https://connect.deezer.com/oauth` | Base URL OAuth (`auth.php` / `access_token.php`). |
| `DEEZER_APP_ID` / `SECRET` / `REDIRECT_URI` | `services.deezer.app_id`, `app_secret`, `redirect_uri` | `null` | Credenciales OAuth de Deezer. **Secretos: jamás imprimir ni loguear.** |
| `DEEZER_ACCESS_TOKEN` / `USER_ID` | `services.deezer.access_token`, `user_id` | `null` / `me` | Token por defecto y usuario destino en mutaciones de playlist. |
| `DEEZER_CACHE_TTL` | `services.deezer.cache_ttl` | `86400` | TTL en segundos para caché `deezer:*` (`0` desactiva lectura/escritura). |

- Leer **siempre** con `config('services.lastfm.*')`, `config('services.deezer.*')` o `config('services.gemini.*')`. Prohibido `env()` fuera de `config/`.

### Configuración Gemini (`config/services.php`, bloque `'gemini'`)
- `GEMINI_API_KEY` (`services.gemini.api_key`), `GEMINI_BACKUP_API_KEYS` (`services.gemini.backup_api_keys`, CSV), `GEMINI_API_URL` (`services.gemini.url`, default `https://generativelanguage.googleapis.com/v1`), `GEMINI_MODEL` (`services.gemini.model`, default `gemini-4-hydrogen`), `GEMINI_TIMEOUT` (`services.gemini.timeout`, default `60`).

## 3. Esquema Real de Base de Datos (8 tablas + 1 vista SQL de dominio `last_fm_*`)

| Tabla | Modelo (`App\Models\*`) | Columnas clave | Índices / Restricciones |
| :--- | :--- | :--- | :--- |
| `last_fm_charts` | `LastFmChart` (`#[WithoutTimestamps]`) | `id`, `from` (VARCHAR, cast `datetime`), `to` (VARCHAR, cast `datetime`), `user`, `synced` (bool, cast `boolean`), `play_count_limit` (int), `period` (`varchar(16)`, default `'weekly'`, cast `ChartPeriod`) | **UNIQUE `lfm_charts_user_period_from_limit_unique` (`user`, `period`, `from`, `play_count_limit`)** *(migración `2026_12_12_000002`)* |
| `last_fm_artists` | `LastFmArtist` | `id`, `name`, `mbid` (nullable), timestamps | UNIQUE `lfm_artists_name_unique` (`name`) |
| `last_fm_albums` | `LastFmAlbum` | `id`, `last_fm_artist_id`, `name`, `mbid` (nullable), timestamps | UNIQUE `lfm_albums_artist_name_unique` (`last_fm_artist_id`, `name`) *(migración `2026_12_04_000001`)* |
| `last_fm_tracks` | `LastFmTrack` | `id`, `last_fm_artist_id`, `last_fm_album_id`, `name`, `mbid` (nullable), `needs_review` (bool, default `false`, cast `boolean`), timestamps | UNIQUE `lfm_tracks_artist_album_name_unique` (`last_fm_artist_id`, `last_fm_album_id`, `name`) + INDEX `lfm_tracks_artist_name_index` (`last_fm_artist_id`, `name`) + INDEX `lfm_tracks_needs_review_index` (`needs_review`) *(migración `2026_12_12_000001`)* |
| `last_fm_track_playcounts` | `LastFmTrackPlaycounts` | `id`, `last_fm_track_id`, `last_fm_chart_id`, `playcount` (int), `rank` (unsigned, nullable), timestamps | UNIQUE `lfm_playcounts_chart_track_unique` (`last_fm_chart_id`, `last_fm_track_id`) |
| `last_fm_tags` | `LastFmTag` | `id`, `name`, timestamps | UNIQUE `lfm_tags_name_unique` (`name`) |
| `last_fm_tag_last_fm_track` | *(pivot)* | `id`, `last_fm_tag_id`, `last_fm_track_id`, timestamps | UNIQUE `lfm_tag_track_unique` (`last_fm_tag_id`, `last_fm_track_id`); FKs con `cascadeOnDelete` |
| `last_fm_track_reviews` | `LastFmTrackReview` | `id`, `last_fm_track_id`, `status` (`varchar(16)`, default `'pending'`, cast `CatalogReviewStatus`), `suggested_*`, `reason`, `confidence`, `deezer_*`, `deezer_verified` (bool), timestamps | INDEX en `last_fm_track_id`, `status`, `deezer_verified` *(migración `2026_12_13_000001`)* |
| `last_fm_catalog_review_candidates` | *(vista SQL)* | `track_id`, `artist_id`, `artist_name`, `album_id`, `album_name`, `track_name`, `needs_review` | Excluye tracks con revisión `pending`/`dismissed`; filtra `needs_review = 1` o `(`, `)`, `[`, `]` en track/álbum |

### Invariantes de dominio que nunca se pueden violar
1. **`play_count_limit` y `period` son parte de la identidad de cada chart.** Toda consulta sobre `last_fm_charts` debe filtrar por `user` + `play_count_limit` + `period` (como `LastFmChart::existingCharts($user, $limit, $period)`), o mezclará rankings de límites o granularidades distintas.
2. **`from` y `to` son columnas VARCHAR con cast `datetime:Y-m-d H:i:s`.** Comparar siempre usando `$chart->from->timestamp`, nunca comparando strings crudos.
3. **Solo el pivot `last_fm_tag_last_fm_track` tiene FKs reales.** Las demás relaciones (`foreignIdFor`) no tienen constraint en BD; la integridad referencial depende del código.
4. **Prohibido crear tablas o modelos paralelos genéricos** (`artists`, `tracks`, `charts`). Todo el dominio usa prefijo `last_fm_` / `LastFm*`.
5. **Convenciones PHP de modelos:** `final class`, `declare(strict_types=1);`, PHP Attributes (`#[Fillable]`, `#[Hidden]`, `#[WithoutTimestamps]`).

## 4. Pipeline Principal: `SyncWeeklyCharts` (`lastfm:sync-weekly`, ADR-0004)

Comando: `php artisan lastfm:sync-weekly {user?} {--limit=}` (`app/Console/Commands/SyncWeeklyCharts.php`).

1. **Validación:** retorna `self::FAILURE` si falta `{user}` o `--limit <= 0`.
2. **Descubrimiento (`DiscoverWeeklyChartsAction`):** usa `LastFmClient::getUserInfo()` + `getWeeklyChartList()` (`cache: false`), hidrata `UserProfileData` / `ChartWindowData` y filtra con `ChartWindowData::isOnOrAfter($profile->registeredAt)` (entero estricto).
3. **Orquestación (`SyncUserWeeklyChartsAction`):** desacoplada de CLI, obtiene tracks con `LastFmClient::getWeeklyTrackList()`, hidrata `ChartTrackEntryData`, aplica el filtro de negocio `$entry->rank >= 1 && $entry->rank <= $limit`, crea instancias frescas por corrida (cero estado `static`) de `LastFmSyncTelemetry`, `TrackMetadataResolver` y `ChartCatalogWriter`; maneja errores por semana con `try/catch (Throwable)` + `Log::error`.
4. **Resolución 3 niveles (`TrackMetadataResolver`):** memoria de la corrida → 1 query batch en BD local (`last_fm_tracks` + relaciones) → `LastFmClient::getTrackInfoBatch()` (`resolveBatch()` con `Http::pool()` concurrente) e hidrata `TrackMetadataData` solo para tracks desconocidos.
5. **Persistencia set-based O(1) (`ChartCatalogWriter`):** dentro de `DB::transaction()`, bulk `insertOrIgnore` + 1 `SELECT` por entidad (`LastFmArtist`, `LastFmAlbum`, `LastFmTrack`, `LastFmTag`, sin `mbid` en criterio único), `insertOrIgnore` batch en pivot, `upsert` deduplicado en `last_fm_track_playcounts` y `$chart->markAsSynced()` atómico.
6. **DTOs, Enums & Excepción:** `app/Data/LastFm/*` (8 `final readonly` DTOs), `app/Enums/LastFm/ChartSyncStatus.php` (`ChartSyncStatus`), `app/Enums/LastFm/ChartPeriod.php` (`ChartPeriod`: `Monthly = 'monthly'`, `Weekly = 'weekly'`, `Yearly = 'yearly'`) y `app/Exceptions/LastFmApiException.php`.

## 4b. Sync Mensual (WIP): `SyncMonthlyCharts` (`lastfm:sync-monthly`)

- **Descubrimiento (`DiscoverMonthlyChartsAction`):** usa `LastFmClient::getUserInfo($user)` y construye ventanas mensuales completas en **UTC** (`CarbonImmutable::createFromTimestampUTC($profile->registeredAt)->startOfMonth()`), iterando mes a mes (`addMonthNoOverflow()`) con `startOfMonth()->timestamp`..`endOfMonth()->timestamp` mientras `$cursor->lt(CarbonImmutable::now('UTC')->startOfMonth())` (omite el mes actual incompleto para no cachear ni marcar `synced = true` datos parciales). Retorna `UserChartWindowsData(..., period: ChartPeriod::Monthly)`.
- **Pendiente:** implementar `SyncUserMonthlyChartsAction` (stub en `app/Actions/LastFm/SyncUserMonthlyChartsAction.php`) y completar `SyncMonthlyCharts` (`app/Console/Commands/SyncMonthlyCharts.php`).

## 5. Cliente HTTP, API Last.fm y Caché (`App\Clients\LastFmClient`)

- **Documentación oficial:** https://www.last.fm/api (catálogo local bajo demanda: `lastfm_api_reference.md` en la raíz; no copiar endpoints no usados al Brain).
- **HTTP y DTOs:** `connectTimeout(5)`, `timeout(8)`, `retry(2, 200, throw: false)`, `api_key` + `format=json`, mediante `resolve()` y `resolveBatch()` internos (transporte puro y caché en `array`), mientras los métodos públicos hidratan y retornan DTOs / `Collection` de DTOs en el `return`.
- **Caché (`lastfm:*`):** `lastfm:{method}:{sha256(canonical_json_params)}` (`LastFmClient::cacheKey()`). Con `cache: false` (`getWeeklyChartList`) nunca lee ni escribe caché; errores HTTP 200 con `{"error": ...}` y fallos HTTP/conexión lanzan `LastFmApiException` (sin cachear y sin exponer `api_key`) en `resolve()`. En `resolveBatch()` (`getTrackInfoBatch()`), fallos de conexión/pool lanzan `LastFmApiException` sin cachear; cualquier `LastFmApiException` al parsear retorna un fallback mínimo (`name`, `artist.name`, `'_needs_review' => true`) para no abortar el lote y **nunca cachea el error** (`$shouldCache = false` sin distinguir `apiErrorCode`), guardando con `Cache::forever()` solo respuestas `200 OK` válidas cuando `$cache` es `true`. La telemetría (`getCallLog()`, `getCallCount()`, `getCacheHitCount()`, `resetTelemetry()`) es por instancia.
- **Singleton:** `LastFmServiceProvider` registra `App\Clients\LastFmClient` como singleton.
- **Métodos API activos (retornan DTOs / `Collection` de DTOs; si se suma otro, registrarlo aquí y añadir fixture en tests):**
  - `user.getinfo` → `UserProfileData` (`registered.unixtime`) — cache forever (`getUserInfo`).
  - `user.getweeklychartlist` → `Collection<int, ChartWindowData>` (`from`, `to`) — **sin caché** (`getWeeklyChartList`).
  - `user.getweeklytrackchart` → `Collection<int, ChartTrackEntryData>` (`name`, `mbid`, `playcount`, `artist.#text`, `artist.mbid`, `@attr.rank`) — cache forever (`getWeeklyTrackList`).
  - `track.getinfo` → `TrackMetadataData` / `array<string, TrackMetadataData>` (`album.title`, `album.mbid`, `toptags.tag[].name`) — cache forever con `'autocorrect' => 1` por defecto (`getTrackInfo` / `getTrackInfoBatch`).
- **Quirks JSON de Last.fm:** las claves usan `#text` y `@attr` (p. ej. `artist.#text`, `@attr.rank`), y campos numéricos (`playcount`, `rank`, `unixtime`) llegan como strings → castear explícitamente a `int`. Los ejemplos completos de respuestas viven como fixtures en `tests/Fixtures/LastFm/`, no en el Brain.
- Todo consumo externo pasa por `app/Clients/<Servicio>Client.php`, nunca `Http::` suelto en Actions o Controllers.

## 5b. Cliente HTTP y API Deezer (`App\Clients\DeezerClient`)

- **Contrato e integración:** `.agents/brain/contracts/deezer-client.md` y `docs/deezer-integration.md`.
- **Singleton y Soporte:** `DeezerServiceProvider` (registrado en `bootstrap/providers.php`), `App\Exceptions\DeezerApiException` (`isQuotaExceeded()`, `isNotFound()`, `isAuthError()`), `App\Enums\Deezer\DeezerSearchOrder` y 6 DTOs `final readonly` en `app/Data/Deezer/` (`DeezerArtistData`, `DeezerAlbumData`, `DeezerTrackData`, `DeezerPlaylistData`, `DeezerPaginatedResultData`, `DeezerOAuthTokenData`).
- **Transporte y Caché (`deezer:*`):** `GET` REST usa `retry(2, 200, throw: false)` y caché con TTL `services.deezer.cache_ttl` (`Cache::put()`); `POST`/`DELETE` y `exchangeAuthorizationCode()` omiten `retry()` y nunca cachean. `getPlaylist()`, `getPlaylistTracks()` y `getUserPlaylists()` usan `cache: false`. `sanitizeParams()` elimina `access_token`, `secret` y `code`.
- **Métodos activos:** Track (`getTrack`), Album (`getAlbum`, `getAlbumTracks`), Artist (`getArtist`, `getArtistTopTracks`, `getArtistAlbums`), Search (`search`, `searchTracks`, `searchTrackByMetadata`, `searchTracksBatch` con `Http::pool()` `concurrency: 5`, pacing `250ms` entre sub-pools, caché por ítem, backoff `[2, 5]` s máx. `2` reintentos ante `isQuotaExceeded()` y `?Closure $onProgress = null`, `searchAlbums`, `searchArtists`, `searchPlaylists`), Playlist (`getPlaylist`, `getPlaylistTracks`, `getUserPlaylists`, `createPlaylist`, `updatePlaylist`, `deletePlaylist`, `addTracksToPlaylist`, `removeTracksFromPlaylist` en lotes de `50`) y OAuth (`getAuthorizationUrl`, `exchangeAuthorizationCode`). *(Nota: portal Deezer mantiene bloqueada la creación de nuevas Apps OAuth desde 2024; catálogo público funciona sin token).*

## 5c. Cliente HTTP Gemini y Auditoría de Catálogo (`App\Clients\GeminiClient`, `lastfm:audit-catalog`)

- **Contrato:** `.agents/brain/contracts/catalog-review.md` (Fases 1–1.5 y Fase 2A completadas; Fase 2B Tests Gemini y Fase 3 UI pendientes).
- **Singleton y Soporte:** `GeminiServiceProvider` (registrado en `bootstrap/providers.php`), `App\Exceptions\GeminiApiException` (`isQuotaOrRateLimit()`, `isAuthError()`, `isRetryableWithAnotherKey()`, `isTransientServerError()`), `App\Data\Gemini\TrackNormalizationSuggestionData`, `App\Enums\LastFm\CatalogReviewStatus`.
- **Transporte y Failover:** `POST {baseUrl}/interactions` con `x-goog-api-key`, `store: false`, `response_format` JSON Schema estricto, rotación automática en memoria (`$currentKeyIndex`) ante `429`/`401`/`403` o `RESOURCE_EXHAUSTED`/`API_KEY_INVALID`/`quota` sin exponer keys, y backoff `[2, 5, 10]` s (máx. `3` reintentos via `Sleep::for()`) ante `500/502/503/504/ConnectionException`.
- **Pipeline (`AuditCatalogAction` + `CatalogDeezerVerifier` + `ResolveTrackReviewAction`):** lee vista `last_fm_catalog_review_candidates` → pre-filtro gratuito `CatalogDeezerVerifier::filterVerified()` (`DeezerClient::searchTracksBatch()`) → lotes resilientes a `GeminiClient::normalizeTracksBatch()` (`try/catch` + `Log::warning` por chunk para preservar lotes exitosos) → re-validación `CatalogDeezerVerifier::reverifyProposals()` → `last_fm_track_reviews`. `ResolveTrackReviewAction::approve()` fusiona `last_fm_track_playcounts` por `last_fm_chart_id` y migra tags dentro de `DB::transaction()`.

## 6. Reset de Datos y Rutas Actuales

- **Reset (`database/seeders/ResetLastFm.php`):** llamado por `DatabaseSeeder`. Hace `TRUNCATE` de las 8 tablas `last_fm_*` (incluyendo `last_fm_track_reviews`) dentro de `Schema::withoutForeignKeyConstraints()`. No toca `users` ni la caché. Debe actualizarse si una migración agrega o elimina una tabla del dominio.
- **Rutas (`routes/web.php`):** solo existe `GET /` (`name('home')`) devolviendo `Inertia::render('welcome')` (directorio estático actual funcional, sin props de backend).
- **Tests:** `phpunit.xml` corre `Unit`, `Feature` y `Browser` (`tests/Browser`) con SQLite `:memory:`, `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`. Suite Pest activa: `134` tests (`1030` assertions) — `HomePageTest`, `HomePageBrowserTest`, `LastFmChartModelTest`, suite Last.fm + Catalog Review Fase 2A (`tests/{Unit,Feature}/LastFm/*`, `14` fixtures) y suite Deezer (`tests/{Unit,Feature}/Deezer/*`, `17` fixtures en `tests/Fixtures/Deezer/`). *(Nota: la suite `Browser` consume `public/build/`, ejecutar `npm run build` tras cambios en `resources/`).*

## 7. Comandos Prohibidos sin Aprobación Explícita del Usuario

Ningún agente ejecuta estos comandos sin permiso explícito del usuario en el turno actual:
- `php artisan db:seed`, `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback`, `db:wipe`
- `php artisan migrate` contra BD local (solo tras revisar `php artisan migrate --pretend`)
- `php artisan lastfm:sync-weekly` (consume API real y escribe BD local)
- `php artisan cache:clear` / `cache:forget lastfm:*` (borra caché permanente de Last.fm)
- Cualquier comando que imprima o vuelque `.env`
