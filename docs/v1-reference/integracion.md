# Integración Punta a Punta (`v1-reference`)

Síntesis arquitectónica del flujo completo de sincronización, consulta, caché, persistencia y reinicio de datos del dominio Last.fm en `lastfm_v3`, basada en los documentos de referencia en `docs/v1-reference/`.

---

## 1. Resumen del flujo end-to-end

### Entrada y reinicio del dominio
- **Sincronización CLI (`LastFmSyncWeekly`):** El punto de entrada operativo es el comando Artisan `php artisan lastfm:sync-weekly {user?} {--limit=}`. Resuelve `user` desde el argumento o `LastFm::getDefaultUser()` (`services.lastfm.user`, fallback `'svigle'`), y `limit` desde `--limit` o `config('services.lastfm.top_songs', 20)`.
- **Seeding y reinicio (`DatabaseSeeder` -> `ResetLastFm`):** `DatabaseSeeder::run()` usa `WithoutModelEvents` para delegar en `ResetLastFm::run()`, que envuelve `truncate()` en `Schema::withoutForeignKeyConstraints(...)` sobre `LastFmChart`, `LastFmArtist`, `LastFmTrack`, `LastFmTrackPlaycounts`, `LastFmAlbum`, `LastFmTag` y la tabla pivote `last_fm_tag_last_fm_track`. Al terminar, `DatabaseSeeder` ejecuta `cache:clear` vía `$this->command?->call('cache:clear') ?? Artisan::call('cache:clear')` para evitar caché obsoleta.

### Configuración, contenedor y Facade
- **`config/services.php`:** Centraliza la configuración bajo `services.lastfm` (`key`, `user`, `url`, `top_songs`, `show_logs`) leyendo variables de entorno (`LASTFM_API_KEY`, `LASTFM_USER`, `LASTFM_API_URL`, `LASTFM_TOP_SONGS`, `LASTFM_SHOW_LOGS`).
- **`LastFmServiceProvider`:** Registra `App\Clients\LastFmClient` como `singleton` en el contenedor de Laravel dentro de `register()`.
- **`App\Facades\LastFm`:** Facade que apunta a `LastFmClient::class` mediante `getFacadeAccessor()`, permitiendo llamadas estáticas desde comandos y acciones sin acoplar la instanciación.

### Orquestación incremental (`LastFmSyncWeekly::handle()`)
1. Si `config('services.lastfm.show_logs')` está activo, registra un listener SQL con `DB::listen` para contabilizar consultas separando accesos a la tabla `` `cache` `` y recolecta métricas de `LastFmClient::getCallLog()` / `getCallCount()`.
2. Consulta `LastFm::getUserInfo($user)` para obtener la fecha de registro (`$registered`) y `LastFm::getWeeklyChartList($user)` para obtener las ventanas semanales, descartando semanas anteriores (`$chart['to'] >= $registered`).
3. Precarga los charts ya almacenados con `LastFmChart::existingCharts($user, $limit)`, que filtra por `user` y `play_count_limit` e indexa la colección en memoria por `$c->from->timestamp`.
4. Itera cada ventana semanal:
   - Si el chart ya existe y tiene `synced === true`, lo omite.
   - Si no existe, lo crea con `LastFmChart::forChart($from, $to, $limit, $user)`.
   - Ejecuta `FetchWeeklyTracksAction::run($user, $limit, $lastFmChart)` dentro de `try/catch (Exception)`; si falla, registra el error con `Log::error` y continúa con las demás semanas.
   - Si la colección de tracks no está vacía, delega la escritura en `PersistWeeklyChartAction::run($lastFmChart, $weeklyTrackList)`.
   - Ejecuta `$lastFmChart->markAsSynced()` (también en semanas vacías para evitar reintentos repetidos).

### Cliente HTTP, caché, DTOs y excepciones (`LastFmClient`)
En `App\Clients\LastFmClient` conviven dos capas sobre la API 2.0 de Last.fm (`http://ws.audioscrobbler.com/2.0/`):
- **Capa v1 / legacy (consumida actualmente por `LastFmSyncWeekly` y `FetchWeeklyTracksAction`):**
  - Métodos: `getUserInfo`, `getWeeklyChartList` (`cache: false` con `Cache::forget`), `getWeeklyTrackList`, `getTrackInfo`, `getAlbumInfo`.
  - Retornan `Illuminate\Support\Collection` crudas, usan caché con prefijo `lfm.*` (claves basadas en `serialize()`/`md5()`) y telemetría estática global (`self::$callLog`).
- **Capa v2 (implementada en el cliente con tipado fuerte y batching):**
  - Métodos y DTOs (`App\Data\LastFm\*`): `fetchUserProfile()` -> `LastFmUserProfileData`, `fetchWeeklyChartWindows()` -> `Collection<int, ChartWindowData>`, `fetchWeeklyTrackEntries()` -> `Collection<int, WeeklyTrackEntryData>`, `fetchTrackMetadata()` / `fetchTrackMetadataBatch()` (con `Http::pool` concurrente) -> `TrackMetadataData`.
  - Caché determinística bajo `lastfm:v2:{method}:{sha256(json)}` (`v2CacheKey` con `ksort`), telemetría por instancia (`$v2CallLog`, `$v2CacheHits`) y sanitización de `api_key`.
  - Manejo de errores mediante `App\Exceptions\LastFmApiException` (con `method`, `apiErrorCode`, `httpStatus`) ante falta de `api_key`, respuestas HTTP/JSON inválidas o errores lógicos de Last.fm (`$payload['error']`).

### Enriquecimiento, persistencia por lotes y modelos/BD
1. **Obtención y normalización (`FetchWeeklyTracksAction`):** Llama a `LastFm::getWeeklyTrackList(...)`, filtra por `($track['@attr']['rank'] ?? 0) <= $limit` y ejecuta `LastFm::getTrackInfo($artist, $trackName)` secuencialmente por cada pista (patrón N+1 en v1). Devuelve una `Collection` de arrays asociativos (`artist`, `artist_mbid`, `track`, `track_mbid`, `playcount`, `rank`, `album`, `album_mbid`, `tags`).
2. **Persistencia (`PersistWeeklyChartAction`):** Usa 5 mapas `private static array` en memoria (`$artistIdMap`, `$albumIdMap`, `$trackIdMap`, `$tagIdMap`, `$trackTagsSyncedMap`) para evitar `firstOrCreate` repetidos sobre:
   - `LastFmArtist` (`last_fm_artists`)
   - `LastFmAlbum` (`last_fm_albums`, FK `last_fm_artist_id`)
   - `LastFmTrack` (`last_fm_tracks`, FKs `last_fm_artist_id`, `last_fm_album_id`)
   - `LastFmTag` (`last_fm_tags`)
   Luego inserta relaciones track-tag en bloque con `DB::table('last_fm_tag_last_fm_track')->insertOrIgnore(...)` y consolida métricas del periodo en un único `LastFmTrackPlaycounts::upsert(...)` sobre `['last_fm_chart_id', 'last_fm_track_id']` actualizando `['playcount', 'rank']`.
3. **Esquema relacional Eloquent:** `LastFmChart` (`last_fm_charts`, `#[WithoutTimestamps]`) se vincula con `LastFmTrackPlaycounts` (`HasMany`) y `LastFmTrack` (`BelongsToMany` vía `last_fm_track_playcounts` con `playcount` y `rank`). `LastFmTrack` se relaciona `BelongsTo` con `LastFmArtist` y `LastFmAlbum`, `HasMany` con `LastFmTrackPlaycounts` y `BelongsToMany` con `LastFmTag` vía `last_fm_tag_last_fm_track`.

---

## 2. Diagrama de arquitectura e integración

```mermaid
flowchart TD
    CLI["Artisan CLI: lastfm:sync-weekly"] --> CMD["LastFmSyncWeekly"]
    SEED["DatabaseSeeder (WithoutModelEvents)"] --> RESET["ResetLastFm::run()"]
    SEED --> CACHE_CLR["Artisan cache:clear"]
    RESET --> DB_TABLES["Tablas LastFm* y pivote (truncate sin FK)"]

    CFG["config/services.php (services.lastfm.*)"] --> PROV["LastFmServiceProvider (singleton)"]
    CFG --> CMD
    PROV --> FAC["Facade App\\Facades\\LastFm"]
    FAC --> CLIENT["App\\Clients\\LastFmClient"]

    CMD -->|"1. getUserInfo / getWeeklyChartList"| FAC
    CMD -->|"2. existingCharts / forChart / markAsSynced"| M_CHART["LastFmChart (last_fm_charts)"]
    CMD -->|"3. run(user, limit, chart)"| FETCH["FetchWeeklyTracksAction"]
    CMD -->|"5. run(chart, weeklyTrackList)"| PERSIST["PersistWeeklyChartAction"]

    FETCH -->|"getWeeklyTrackList + getTrackInfo (N+1 v1)"| FAC
    CLIENT -->|"HTTP / Http::pool (v2)"| API["Last.fm API 2.0"]
    CLIENT <-->|"lfm.* (v1) / lastfm:v2:* (v2)"| CACHE["Store de Cache"]
    CLIENT -.->|"Errores API/HTTP/JSON (v2)"| EXC["LastFmApiException"]
    CLIENT -.->|"Capa v2 tipada"| DTOS["DTOs App\\Data\\LastFm\\*"]

    FETCH -->|"4. Collection de tracks normalizados"| CMD
    PERSIST -->|"firstOrCreate (cacheado en static)"| M_ARTIST["LastFmArtist (last_fm_artists)"]
    PERSIST -->|"firstOrCreate (cacheado en static)"| M_ALBUM["LastFmAlbum (last_fm_albums)"]
    PERSIST -->|"firstOrCreate (cacheado en static)"| M_TRACK["LastFmTrack (last_fm_tracks)"]
    PERSIST -->|"firstOrCreate (cacheado en static)"| M_TAG["LastFmTag (last_fm_tags)"]
    PERSIST -->|"insertOrIgnore"| PIVOT["last_fm_tag_last_fm_track"]
    PERSIST -->|"upsert (chart_id, track_id)"| M_PLAY["LastFmTrackPlaycounts (last_fm_track_playcounts)"]

    M_CHART <-->|"HasMany / BelongsTo"| M_PLAY
    M_TRACK <-->|"HasMany / BelongsTo"| M_PLAY
    M_ARTIST <-->|"HasMany / BelongsTo"| M_ALBUM
    M_ARTIST <-->|"HasMany / BelongsTo"| M_TRACK
    M_ALBUM <-->|"HasMany / BelongsTo"| M_TRACK
    M_TRACK <-->|"BelongsToMany"| M_TAG
```

---

## 3. Tabla de Flujo de Datos

| Paso | Componente origen | Dato / DTO transferido | Componente destino | Persistencia / Caché |
| :--- | :--- | :--- | :--- | :--- |
| 1 | `config/services.php` | Claves `services.lastfm` (`key`, `user`, `url`, `top_songs`, `show_logs`) | `LastFmClient`, `LastFmSyncWeekly` | Config cacheable de Laravel (`env()`) |
| 2 | `LastFmServiceProvider` | Instancia singleton de `LastFmClient` | Contenedor IoC / `App\Facades\LastFm` | Singleton en memoria durante el ciclo de vida |
| 3 | `LastFmSyncWeekly` | `user` (`string`), `limit` (`int`) | `LastFm::getUserInfo`, `LastFm::getWeeklyChartList`, `LastFmChart::existingCharts` | Lee tabla `last_fm_charts`; `getUserInfo` cachea en `lfm.*`; `getWeeklyChartList` hace `Cache::forget` |
| 4 | `LastFmSyncWeekly` | `$from`, `$to`, `$limit`, `$user` | `LastFmChart::forChart(...)` | Inserta registro en `last_fm_charts` (`synced = false`) |
| 5 | `LastFmSyncWeekly` | `$user`, `$limit`, `LastFmChart` | `FetchWeeklyTracksAction::run(...)` | Sin persistencia directa |
| 6 | `FetchWeeklyTracksAction` | Parámetros `user`, `from`, `to` y pares `(artist, track)` | `LastFm::getWeeklyTrackList` y `LastFm::getTrackInfo` (`LastFmClient`) | Lee/escribe respuestas crudas en caché `lfm.*` (en capa v2: `lastfm:v2:*` y DTOs `ChartWindowData`, `LastFmUserProfileData`, `WeeklyTrackEntryData`, `TrackMetadataData` o lanza `LastFmApiException`) |
| 7 | `FetchWeeklyTracksAction` | `Collection` de arrays (`artist`, `artist_mbid`, `track`, `track_mbid`, `playcount`, `rank`, `album`, `album_mbid`, `tags`) | `LastFmSyncWeekly` -> `PersistWeeklyChartAction::run(...)` | En memoria |
| 8 | `PersistWeeklyChartAction` | Datos de artista, álbum, pista y tags | `LastFmArtist`, `LastFmAlbum`, `LastFmTrack`, `LastFmTag` (`firstOrCreate`) | Mapas `static` en memoria (`$artistIdMap`, `$albumIdMap`, `$trackIdMap`, `$tagIdMap`) + tablas `last_fm_artists`, `last_fm_albums`, `last_fm_tracks`, `last_fm_tags` |
| 9 | `PersistWeeklyChartAction` | Pares `(last_fm_tag_id, last_fm_track_id)` + timestamps | `DB::table('last_fm_tag_last_fm_track')->insertOrIgnore(...)` | `$trackTagsSyncedMap` en memoria + tabla pivote `last_fm_tag_last_fm_track` |
| 10 | `PersistWeeklyChartAction` | Filas `[last_fm_chart_id, last_fm_track_id, playcount, rank]` | `LastFmTrackPlaycounts::upsert(...)` | Tabla `last_fm_track_playcounts` (clave única compuesta `last_fm_chart_id`, `last_fm_track_id`) |
| 11 | `LastFmSyncWeekly` | Instancia `LastFmChart` | `$lastFmChart->markAsSynced()` | Actualiza `synced = true` en `last_fm_charts` |
| 12 | `DatabaseSeeder` | Lista de modelos y pivote del dominio | `ResetLastFm::run()` + `cache:clear` | `truncate()` sin FK en las 7 tablas Last.fm y limpieza total del store de caché |

---

## 4. Índice de Referencia

### Orquestación y Actions
- [last-fm-sync-weekly.md](./last-fm-sync-weekly.md) — Comando Artisan `LastFmSyncWeekly` (`lastfm:sync-weekly`), orquestador incremental semanal y telemetría de consola.
- [fetch-weekly-tracks-action.md](./fetch-weekly-tracks-action.md) — `FetchWeeklyTracksAction`, obtención de tracks semanales y enriquecimiento con metadatos/tags desde Last.fm.
- [persist-weekly-chart-action.md](./persist-weekly-chart-action.md) — `PersistWeeklyChartAction`, resolución cacheada en memoria, pivote de tags e `upsert` de playcounts.

### Cliente HTTP, Facade, Provider y Configuración
- [last-fm-client.md](./last-fm-client.md) — `App\Clients\LastFmClient`, cliente HTTP único (capa legacy v1 y capa tipada v2 con `Http::pool`, DTOs, `LastFmApiException` y caché `lastfm:v2:*`).
- [last-fm.md](./last-fm.md) — `App\Facades\LastFm`, Facade estático hacia `LastFmClient`.
- [last-fm-service-provider.md](./last-fm-service-provider.md) — `LastFmServiceProvider`, registro singleton de `LastFmClient` en el contenedor.
- [services.md](./services.md) — `config/services.php`, esquema de claves y variables de entorno para servicios externos y `services.lastfm`.

### Modelos Eloquent de Dominio
- [model-last-fm-chart.md](./model-last-fm-chart.md) — `LastFmChart`, ventanas temporales de chart (`user`, `play_count_limit`, `from`, `to`, `synced`) y relaciones a tracks/playcounts.
- [model-last-fm-artist.md](./model-last-fm-artist.md) — `LastFmArtist`, entidad raíz de artistas y relaciones `HasMany` hacia álbumes y tracks.
- [model-last-fm-album.md](./model-last-fm-album.md) — `LastFmAlbum`, entidad de álbumes vinculada a artista y tracks.
- [model-last-fm-track.md](./model-last-fm-track.md) — `LastFmTrack`, entidad de pistas, relaciones completas y scope `byArtistName`.
- [model-last-fm-tag.md](./model-last-fm-tag.md) — `LastFmTag`, entidad normalizada de etiquetas y relación `BelongsToMany` vía `last_fm_tag_last_fm_track`.
- [model-last-fm-track-playcounts.md](./model-last-fm-track-playcounts.md) — `LastFmTrackPlaycounts`, detalle de `playcount` y `rank` por chart y pista.

### Seeders y Reinicio
- [database-seeder.md](./database-seeder.md) — `DatabaseSeeder`, orquestador de seeding sin eventos que ejecuta `ResetLastFm` y `cache:clear`.
- [reset-last-fm.md](./reset-last-fm.md) — `ResetLastFm`, truncado sin restricciones FK de todas las tablas de dominio Last.fm.
