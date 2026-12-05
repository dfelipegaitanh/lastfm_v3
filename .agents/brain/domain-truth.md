# Verdad del Dominio — `lastfm_v3`

> **Baseline verificado contra código real:** rama `feat/lastfm-sync-v2` (base `f612eee`).
> **Regla de frescura:** si el código contradice este archivo, el código gana y este archivo se actualiza en el mismo cierre.

## 1. Stack Real del Proyecto

- **Backend:** Laravel `13.45` (`^13.0`), PHP `^8.3` (local `8.4`), Inertia Laravel `3.8` (`^3.0`), Laravel Wayfinder `0.1.23` (`^0.1.14`), Laravel Boost `2.11.1` (`^2.10` en `require-dev`), Pest `4.7.8` (`^4.4`), `pestphp/pest-plugin-browser` `4.3.1` (`^4.3`) + Playwright `1.65.2` (Chromium), Laravel Pint `1.32.3` (`^1.27`), Rector `2.9.2` (`^2.4`).
- **Frontend:** React `19.3.1`, `@inertiajs/react` / `@inertiajs/vite` `3.11.0`, TypeScript `6.0.3`, Tailwind CSS `4.3.5`, Vite `8.4.1` (`rolldown 1.3.4`), Radix UI / shadcn/ui, Lucide Icons, ESLint `9.39.5` + Prettier `3.10.2`.

## 2. Configuración (`.env` → `config/services.php` → código)

| Variable `.env` | Clave de config | Default | Uso real |
| :--- | :--- | :--- | :--- |
| `LASTFM_API_KEY` | `services.lastfm.key` | — | Inyectada por `LastFmClient` como `api_key`. **Secreto: jamás imprimir, loguear ni copiar a tests.** |
| `LASTFM_USER` | `services.lastfm.user` | `svigle` | `LastFm::getDefaultUser()` y usuario por defecto de `lastfm:sync-weekly`. |
| `LASTFM_API_URL` | `services.lastfm.url` | `http://ws.audioscrobbler.com/2.0/` | Base URL de `LastFmClient`. |
| `LASTFM_TOP_SONGS` | `services.lastfm.top_songs` | `20` | `--limit` por defecto en `lastfm:sync-weekly` → se guarda como `last_fm_charts.play_count_limit`. |
| `LASTFM_SHOW_LOGS` | `services.lastfm.show_logs` | `false` | Activa `activateQueryLog()` (`DB::listen`) y `renderLogStats()` en `LastFmSyncWeekly`. |

- Leer **siempre** con `config('services.lastfm.*')`. Prohibido `env()` fuera de `config/`.

## 3. Esquema Real de Base de Datos (7 tablas de dominio `last_fm_*`)

| Tabla | Modelo (`App\Models\*`) | Columnas clave | Índices / Restricciones |
| :--- | :--- | :--- | :--- |
| `last_fm_charts` | `LastFmChart` (`#[WithoutTimestamps]`) | `id`, `from` (VARCHAR, cast `datetime`), `to` (VARCHAR, cast `datetime`), `user`, `synced` (bool, cast `boolean`), `play_count_limit` (int) | **UNIQUE `lfm_charts_user_from_limit_unique` (`user`, `from`, `play_count_limit`)** |
| `last_fm_artists` | `LastFmArtist` | `id`, `name`, `mbid` (nullable), timestamps | UNIQUE `lfm_artists_name_unique` (`name`) |
| `last_fm_albums` | `LastFmAlbum` | `id`, `last_fm_artist_id`, `name`, `mbid` (nullable), timestamps | UNIQUE `lfm_albums_artist_name_unique` (`last_fm_artist_id`, `name`) *(migración `2026_12_04_000001`)* |
| `last_fm_tracks` | `LastFmTrack` | `id`, `last_fm_artist_id`, `last_fm_album_id`, `name`, `mbid` (nullable), timestamps | UNIQUE `lfm_tracks_artist_album_name_unique` (`last_fm_artist_id`, `last_fm_album_id`, `name`) + INDEX `lfm_tracks_artist_name_index` (`last_fm_artist_id`, `name`) |
| `last_fm_track_playcounts` | `LastFmTrackPlaycounts` | `id`, `last_fm_track_id`, `last_fm_chart_id`, `playcount` (int), `rank` (unsigned, nullable), timestamps | UNIQUE `lfm_playcounts_chart_track_unique` (`last_fm_chart_id`, `last_fm_track_id`) |
| `last_fm_tags` | `LastFmTag` | `id`, `name`, timestamps | UNIQUE `lfm_tags_name_unique` (`name`) |
| `last_fm_tag_last_fm_track` | *(pivot)* | `id`, `last_fm_tag_id`, `last_fm_track_id`, timestamps | UNIQUE `lfm_tag_track_unique` (`last_fm_tag_id`, `last_fm_track_id`); FKs con `cascadeOnDelete` |

### Invariantes de dominio que nunca se pueden violar
1. **`play_count_limit` es parte de la identidad de cada semana.** Toda consulta sobre `last_fm_charts` debe filtrar por `user` + `play_count_limit` (como `LastFmChart::existingCharts($user, $limit)`), o mezclará rankings de límites distintos.
2. **`from` y `to` son columnas VARCHAR con cast `datetime:Y-m-d H:i:s`.** Comparar siempre usando `$chart->from->timestamp`, nunca comparando strings crudos.
3. **Solo el pivot `last_fm_tag_last_fm_track` tiene FKs reales.** Las demás relaciones (`foreignIdFor`) no tienen constraint en BD; la integridad referencial depende del código.
4. **Prohibido crear tablas o modelos paralelos genéricos** (`artists`, `tracks`, `charts`). Todo el dominio usa prefijo `last_fm_` / `LastFm*`.
5. **Convenciones PHP de modelos:** `final class`, `declare(strict_types=1);`, PHP Attributes (`#[Fillable]`, `#[Hidden]`, `#[WithoutTimestamps]`).

## 4. Pipeline Principal: `LastFmSyncWeekly` y sus Dependencias

Comando: `php artisan lastfm:sync-weekly {user?} {--limit=}` (`app/Console/Commands/LastFmSyncWeekly.php`).

1. **Resolución y telemetría:** toma `{user}` o `LastFm::getDefaultUser()`, y `--limit` o `config('services.lastfm.top_songs')`. Si `services.lastfm.show_logs` es `true`, engancha `DB::listen` en `activateQueryLog()`.
2. **Descubrimiento de semanas:** pide `LastFm::getUserInfo($user)` (para `registered.unixtime`) y `LastFm::getWeeklyChartList($user)` (sin caché), filtra `$chart['to'] >= $registered` y carga `LastFmChart::existingCharts($user, $limit)`.
3. **Lectura externa (`FetchWeeklyTracksAction::run($user, $limit, $lastFmChart)`):**
   - Llama `LastFm::getWeeklyTrackList($user, $from, $to)`, filtra con `($track['@attr']['rank'] ?? 0) <= $limit`, y para cada track pide `LastFm::getTrackInfo($artist, $trackName)` para extraer `album.title`, `album.mbid` y `toptags.tag`.
   - Devuelve una `Collection` de arrays con claves: `artist`, `artist_mbid`, `track`, `track_mbid`, `playcount`, `rank`, `album`, `album_mbid`, `tags`.
   - Si lanza `Exception`, el comando registra con `Log::error` y continúa con la siguiente semana sin abortar el lote.
4. **Persistencia idempotente (`PersistWeeklyChartAction::run($lastFmChart, $weeklyTrackList)`):**
   - Usa mapas estáticos en memoria (`$artistIdMap`, `$albumIdMap`, `$trackIdMap`, `$tagIdMap`, `$trackTagsSyncedMap`) con `firstOrCreate`.
   - Inserta tags con `DB::table('last_fm_tag_last_fm_track')->insertOrIgnore(...)`.
   - Hace `LastFmTrackPlaycounts::upsert(...)` sobre `['last_fm_chart_id', 'last_fm_track_id']`.
   - Solo al terminar marca `$lastFmChart->markAsSynced()`.

### Pipeline v2 Paralelo (`lastfm:sync-weekly-v2`, ADR-0004)

Comando: `php artisan lastfm:sync-weekly-v2 {user?} {--limit=}` (`app/Console/Commands/SyncWeeklyChartsV2.php`). Coexiste sin modificar `lastfm:sync-weekly` ni sus actions legacy.

1. **Validación:** retorna `self::FAILURE` si falta `{user}` o `--limit <= 0`.
2. **Descubrimiento (`DiscoverWeeklyChartsAction`):** usa `LastFmClient::fetchUserProfile()` + `fetchWeeklyChartWindows()` (`cache: false`), filtra con `ChartWindowData::isOnOrAfter($profile->registeredAt)` (entero estricto).
3. **Orquestación (`SyncUserWeeklyChartsAction`):** desacoplada de CLI, crea instancias frescas por corrida (cero estado `static`) de `LastFmSyncTelemetry`, `TrackMetadataResolver` y `WeeklyChartCatalogWriter`; maneja errores por semana con `try/catch (Throwable)` + `Log::error`.
4. **Resolución 3 niveles (`TrackMetadataResolver`):** memoria de la corrida → 1 query batch en BD local (`last_fm_tracks` + relaciones) → `LastFmClient::fetchTrackMetadataBatch()` (`Http::pool()` concurrente) solo para tracks desconocidos.
5. **Persistencia set-based O(1) (`WeeklyChartCatalogWriter`):** dentro de `DB::transaction()`, bulk `insertOrIgnore` + 1 `SELECT` por entidad (`LastFmArtist`, `LastFmAlbum`, `LastFmTrack`, `LastFmTag`, sin `mbid` en criterio único), `insertOrIgnore` batch en pivot, `upsert` deduplicado en `last_fm_track_playcounts` y `$chart->markAsSynced()` atómico.
6. **DTOs & Excepción:** `app/Data/LastFm/*` (9 `final readonly` DTOs + `WeekSyncStatus` enum) y `app/Exceptions/LastFmApiException.php`.

## 5. Cliente HTTP, API Last.fm y Caché (`App\Clients\LastFmClient`, Facade `App\Facades\LastFm`)

- **Documentación oficial:** https://www.last.fm/api (catálogo local bajo demanda: `lastfm_api_reference.md` en la raíz; no copiar endpoints no usados al Brain).
- **HTTP:** `connectTimeout(5)`, `timeout(8)`, `retry(2, 200)`, `api_key` + `format=json`.
- **Caché:**
  - **Legacy (v1):** `Cache::rememberForever('lfm.'.md5($method.serialize($params)))` (`CACHE_STORE=file` en local) para los métodos originales (`getUserInfo`, `getWeeklyTrackList`, `getTrackInfo`, `getAlbumInfo`); `getWeeklyChartList` usa `cache: false`.
  - **v2 (aislado):** `lastfm:v2:{method}:{sha256(canonical_json_params)}` (`LastFmClient::v2CacheKey()`). En v2 `cache: false` nunca lee ni escribe caché, errores HTTP 200 con `{"error": ...}` y fallos HTTP lanzan `LastFmApiException` (sin cachear y sin exponer `api_key`), y la telemetría (`getV2CallLog`, `getV2CallCount`, `getV2CacheHitCount`) es por instancia.
- **Singleton:** `LastFmServiceProvider` registra `App\Clients\LastFmClient` como singleton.
- **Únicos 5 métodos definidos hoy (no agregar otros sin pedido explícito; si se suma uno, registrarlo aquí y añadir fixture en tests):**
  - `user.getinfo` → `user` (`registered.unixtime`) — cache forever.
  - `user.getweeklychartlist` → `weeklychartlist.chart` (`from`, `to`) — **sin caché**.
  - `user.getweeklytrackchart` → `weeklytrackchart.track` (`name`, `mbid`, `playcount`, `artist.#text`, `artist.mbid`, `@attr.rank`) — cache forever.
  - `track.getinfo` → `track` (`album.title`, `album.mbid`, `toptags.tag[].name`) — cache forever.
  - `album.getinfo` → `album` — cache forever *(definido en el cliente, sin uso actual en pipeline)*.
- **Quirks JSON de Last.fm:** las claves usan `#text` y `@attr` (p. ej. `artist.#text`, `@attr.rank`), y campos numéricos (`playcount`, `rank`, `unixtime`) llegan como strings → castear explícitamente a `int`. Los ejemplos completos de respuestas viven como fixtures en `tests/Fixtures/LastFm/`, no en el Brain.
- Todo consumo externo pasa por `app/Clients/<Servicio>Client.php` (`resolve()` + `callLog`), nunca `Http::` suelto en Actions o Controllers.

## 6. Reset de Datos y Rutas Actuales

- **Reset (`database/seeders/ResetLastFm.php`):** llamado por `DatabaseSeeder`. Hace `TRUNCATE` de las 7 tablas `last_fm_*` dentro de `Schema::withoutForeignKeyConstraints()`. No toca `users` ni la caché. Debe actualizarse si una migración agrega o elimina una tabla del dominio.
- **Rutas (`routes/web.php`):** solo existe `GET /` (`name('home')`) devolviendo `Inertia::render('welcome')` (directorio estático actual funcional, sin props de backend).
- **Tests:** `phpunit.xml` corre `Unit`, `Feature` y `Browser` (`tests/Browser`) con SQLite `:memory:`, `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`. Suite Pest activa: `84` tests (`615` assertions) — 42 existentes intactos (`HomePageTest`, `HomePageBrowserTest` + 5 suites v1) + 42 nuevos v2 (`tests/Unit/LastFm/*` y `tests/Feature/LastFm/V2/*`), con 14 fixtures compartidos en `tests/Fixtures/LastFm/`. *(Nota: la suite `Browser` consume `public/build/`, ejecutar `npm run build` tras cambios en `resources/`).*

## 7. Comandos Prohibidos sin Aprobación Explícita del Usuario

Ningún agente ejecuta estos comandos sin permiso explícito del usuario en el turno actual:
- `php artisan db:seed`, `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback`, `db:wipe`
- `php artisan migrate` contra BD local (solo tras revisar `php artisan migrate --pretend`)
- `php artisan lastfm:sync-weekly` / `php artisan lastfm:sync-weekly-v2` (consumen API real y escriben BD local)
- `php artisan cache:clear` / `cache:forget lfm.*` (borra caché permanente de Last.fm)
- Cualquier comando que imprima o vuelque `.env`
