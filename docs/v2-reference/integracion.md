# Integración Punta a Punta — Pipeline Last.fm v2

Este documento sintetiza cómo se conectan todos los componentes de la arquitectura paralela v2 de sincronización semanal de Last.fm, desde el punto de entrada CLI hasta las 7 tablas `last_fm_*` y la caché determinística `lastfm:v2:*`.

---

## 1. Resumen del Flujo End-to-End

1. **Resolución de dependencias (`LastFmServiceProvider`)**:
   Al arrancar Laravel, `App\Providers\LastFmServiceProvider` registra `App\Clients\LastFmClient` como **singleton** en el contenedor de servicios, garantizando una única instancia compartida por ejecución para centralizar configuración (`services.lastfm.url`, `services.lastfm.key`, `services.lastfm.user`), caché y telemetría v2.

2. **Entrada CLI (`SyncWeeklyChartsV2`)**:
   El comando `php artisan lastfm:sync-weekly-v2 {user?} {--limit=}` valida los parámetros de entrada (`$user` o `$client->getDefaultUser()`, y `--limit` o `config('services.lastfm.top_songs')`). Si son válidos, delega la ejecución a `SyncUserWeeklyChartsAction::execute($user, $limit, $onWeekProcessed, $trackDbQueries)`, activando el rastreo SQL cuando `config('services.lastfm.show_logs', false)` es `true`.

3. **Inicio de telemetría y descubrimiento (`LastFmSyncTelemetry` + `DiscoverWeeklyChartsAction`)**:
   `SyncUserWeeklyChartsAction` instancia frescos `LastFmSyncTelemetry`, `TrackMetadataResolver` y `WeeklyChartCatalogWriter` (sin estado `static` entre corridas).
   - Inicia `LastFmSyncTelemetry::start($trackDbQueries)`, reiniciando la telemetría de instancia del cliente (`resetV2Telemetry()`) y adjuntando un listener único `DB::listen()` si `$trackDbQueries` está activo.
   - Ejecuta `DiscoverWeeklyChartsAction::execute($user)`, que solicita al `LastFmClient` el perfil (`fetchUserProfile` → `user.getinfo`, cacheado) y las ventanas semanales (`fetchWeeklyChartWindows` → `user.getweeklychartlist`, sin caché). Filtra las ventanas con `ChartWindowData::isOnOrAfter($profile->registeredAt)` y retorna `DiscoveredChartsData`.

4. **Precarga de estado e iteración semanal (`LastFmChart` + `LastFmClient`)**:
   `SyncUserWeeklyChartsAction` precarga en una sola consulta los charts ya registrados para `(user, play_count_limit)` mediante `LastFmChart::existingCharts($user, $limit)` (indexados por `$c->from->timestamp`). Por cada `ChartWindowData`:
   - Si ya existe y `$chart->synced === true`, emite `WeekSyncResultData` con `WeekSyncStatus::AlreadySynced` y omite llamadas externas.
   - Si no está sincronizada, crea o recupera el `LastFmChart` vía `LastFmChart::forChart($window->from, $window->to, $limit, $user)` y consulta las pistas semanales con `LastFmClient::fetchWeeklyTrackEntries($user, $window->from, $window->to, $limit)` (`user.getweeklytrackchart`, cacheado en `lastfm:v2:*`), filtrando `rank >= 1 && rank <= $limit`.
   - Si la colección de `WeeklyTrackEntryData` viene vacía, ejecuta `WeeklyChartCatalogWriter::write($chart, collect())` (que marca el chart como sincronizado) y emite `WeekSyncStatus::Empty`.

5. **Resolución de metadatos en 3 niveles (`TrackMetadataResolver`)**:
   Para semanas con pistas, `TrackMetadataResolver::resolveBatch($entries)` deduplica por `lookupKey()` (`"{$artist}\0{$track}"`) y resuelve `TrackMetadataData` en cascada:
   - **Nivel 1 (Memoria de instancia)**: `$memoryCache` en el resolver para evitar repetir consultas de un mismo track entre semanas de la misma corrida.
   - **Nivel 2 (Catálogo local en BD)**: consulta en bloques de hasta `400` claves (`DB_LOOKUP_CHUNK_SIZE`) haciendo `join` / `leftJoin` sobre `last_fm_tracks`, `last_fm_artists`, `last_fm_albums`, `last_fm_tag_last_fm_track` y `last_fm_tags` (aprovechando el índice `lfm_tracks_artist_name_index`). Si hay colisión de álbumes, prioriza aquel distinto de `TrackMetadataData::UNKNOWN_ALBUM`.
   - **Nivel 3 (API remota concurrente)**: únicamente para los faltantes, invoca `LastFmClient::fetchTrackMetadataBatch($pairs, concurrency: 10)`, que revisa `Cache::get` bajo `lastfm:v2:track.getinfo:{sha256}`, agrupa los cache misses únicos con `Http::pool()` y persiste respuestas válidas con `Cache::forever()`. Si la API no devuelve datos, asigna `TrackMetadataData::unknown()`.

6. **Persistencia transaccional O(1) por nivel (`WeeklyChartCatalogWriter`)**:
   Recibe `Collection<int, EnrichedWeeklyTrackData>` y, dentro de `DB::transaction()`, ejecuta en orden estricto:
   1. `syncArtists` → `insertOrIgnore` + `whereIn` en `last_fm_artists`.
   2. `syncAlbums` → `insertOrIgnore` + `whereIn` en `last_fm_albums` (protegido por `lfm_albums_artist_name_unique`).
   3. `syncTracks` → `insertOrIgnore` + `whereIn` en `last_fm_tracks` (protegido por `lfm_tracks_artist_album_name_unique`).
   4. `syncTrackTags` → `insertOrIgnore` en `last_fm_tags` y en la pivote `last_fm_tag_last_fm_track`.
   5. `upsertPlaycounts` → `LastFmTrackPlaycounts::upsert(...)` sobre `['last_fm_chart_id', 'last_fm_track_id']` actualizando `['playcount', 'rank']` en `last_fm_track_playcounts`.
   6. `$chart->markAsSynced()` → actualiza `synced = true` en `last_fm_charts`.
   Los cinco mapas de memoización en instancia (`$artistIdMap`, `$albumIdMap`, `$trackIdMap`, `$tagIdMap`, `$trackTagsSyncedMap`) solo se actualizan después de que la transacción hace commit.

7. **Manejo de fallos y cierre de telemetría (`LastFmApiException` + `SyncRunSummaryData`)**:
   - Ante errores de configuración (`api_key` faltante), transporte (`ConnectionException` tras `retry(2, 200)`), payload inválido o error lógico de Last.fm en HTTP 200, `LastFmClient` lanza `LastFmApiException` con `$method`, `$params` sanitizados, `$apiErrorCode` y `$httpStatus`.
   - `SyncUserWeeklyChartsAction` captura `Throwable` por semana, registra con `Log::error()`, emite `WeekSyncResultData` con `WeekSyncStatus::Failed` y continúa con la siguiente semana.
   - En el bloque `finally`, llama a `$telemetry->stop()` y construye `SyncRunSummaryData` (con `SyncTelemetrySnapshotData`) para que `SyncWeeklyChartsV2` renderice el resumen y las tablas de telemetría.

---

## 2. Diagrama de Integración

```mermaid
flowchart TD
    CLI["SyncWeeklyChartsV2 (lastfm:sync-weekly-v2)"] -->|"execute(user, limit, onWeekProcessed, trackDbQueries)"| ORCH["SyncUserWeeklyChartsAction"]
    SP["LastFmServiceProvider (singleton)"] -.->|"Inyecta"| CLIENT["LastFmClient"]
    SP -.->|"Inyecta"| ORCH

    ORCH -->|"start / snapshot / stop"| TEL["LastFmSyncTelemetry"]
    ORCH -->|"execute(user)"| DISC["DiscoverWeeklyChartsAction"]
    ORCH -->|"existingCharts / forChart"| M_CHART["LastFmChart (last_fm_charts)"]

    DISC -->|"fetchUserProfile + fetchWeeklyChartWindows"| CLIENT
    ORCH -->|"fetchWeeklyTrackEntries"| CLIENT

    CLIENT -->|"v2CacheKey lastfm:v2:*"| CACHE[("Cache Laravel")]
    CLIENT -->|"Http + Http::pool (concurrency=10)"| API["Last.fm API 2.0"]
    CLIENT -.->|"Error HTTP / API / Config"| EXC["LastFmApiException"]
    EXC -.->|"catch Throwable por semana"| ORCH

    ORCH -->|"Collection WeeklyTrackEntryData"| RES["TrackMetadataResolver"]
    RES -->|"Nivel 1: $memoryCache"| RES
    RES -->|"Nivel 2: SELECT chunks 400"| DB_READ[("BD: last_fm_tracks, artists, albums, tags")]
    RES -->|"Nivel 3: fetchTrackMetadataBatch"| CLIENT

    RES -->|"Collection EnrichedWeeklyTrackData"| WRITER["WeeklyChartCatalogWriter"]
    WRITER -->|"DB::transaction: insertOrIgnore + whereIn + upsert"| BD_WRITE[("7 Tablas last_fm_*")]
    WRITER -->|"markAsSynced()"| M_CHART

    ORCH -->|"WeekSyncResultData (WeekSyncStatus)"| CLI
    ORCH -->|"SyncRunSummaryData + SyncTelemetrySnapshotData"| CLI
```

---

## 3. Tabla de Flujo de Datos

| Paso | Componente origen | Dato / DTO transferido | Componente destino | Persistencia / Caché |
| :--- | :--- | :--- | :--- | :--- |
| **1** | Usuario / Scheduler | Argumento `{user?}`, opción `{--limit=}` | `SyncWeeklyChartsV2` | Lee `config('services.lastfm.*')` |
| **2** | `SyncWeeklyChartsV2` | `string $user`, `int $limit`, `?Closure $onWeekProcessed`, `bool $trackDbQueries` | `SyncUserWeeklyChartsAction` | N/A |
| **3** | `SyncUserWeeklyChartsAction` | `bool $trackDbQueries` | `LastFmSyncTelemetry` | Reinicia contadores en `LastFmClient`; adjunta `DB::listen()` opcional |
| **4** | `DiscoverWeeklyChartsAction` | `string $user` | `LastFmClient` (`fetchUserProfile`, `fetchWeeklyChartWindows`) | `user.getinfo` cacheado en `lastfm:v2:user.getinfo:*`; `user.getweeklychartlist` sin caché |
| **5** | `LastFmClient` | `LastFmUserProfileData` + `Collection<int, ChartWindowData>` | `DiscoverWeeklyChartsAction` | N/A (filtrado en memoria por `isOnOrAfter(registeredAt)`) |
| **6** | `DiscoverWeeklyChartsAction` | `DiscoveredChartsData` | `SyncUserWeeklyChartsAction` | N/A |
| **7** | `SyncUserWeeklyChartsAction` | `string $user`, `int $limit` | `LastFmChart::existingCharts` / `forChart` | Lee/inserta en tabla `last_fm_charts` |
| **8** | `SyncUserWeeklyChartsAction` | `$user`, `$from`, `$to`, `$limit` | `LastFmClient::fetchWeeklyTrackEntries` | Cachea respuesta en `lastfm:v2:user.getweeklytrackchart:*` (`Cache::forever`) |
| **9** | `LastFmClient` | `Collection<int, WeeklyTrackEntryData>` (o lanza `LastFmApiException`) | `SyncUserWeeklyChartsAction` | N/A |
| **10** | `SyncUserWeeklyChartsAction` | `Collection<int, WeeklyTrackEntryData>` | `TrackMetadataResolver::resolveBatch` | Lee `$memoryCache` (Nivel 1) y `last_fm_tracks`, `last_fm_artists`, `last_fm_albums`, `last_fm_tag_last_fm_track`, `last_fm_tags` en chunks de 400 (Nivel 2) |
| **11** | `TrackMetadataResolver` | `array<string, array{artist, track}>` (solo faltantes) | `LastFmClient::fetchTrackMetadataBatch` | Lee `Cache::get` y persiste misses vía `Http::pool()` en `lastfm:v2:track.getinfo:*` (`Cache::forever`) |
| **12** | `TrackMetadataResolver` | `Collection<int, EnrichedWeeklyTrackData>` | `WeeklyChartCatalogWriter::write` | N/A |
| **13** | `WeeklyChartCatalogWriter` | `LastFmChart` + `Collection<int, EnrichedWeeklyTrackData>` | Modelos / BD (`DB::transaction`) | Escribe en las 7 tablas: `last_fm_artists`, `last_fm_albums`, `last_fm_tracks`, `last_fm_tags`, `last_fm_tag_last_fm_track`, `last_fm_track_playcounts` y actualiza `synced = true` en `last_fm_charts` |
| **14** | `SyncUserWeeklyChartsAction` | `WeekSyncResultData` (`WeekSyncStatus`: `AlreadySynced` \| `Empty` \| `Synced` \| `Failed`) | `SyncWeeklyChartsV2` (vía `$onWeekProcessed`) | N/A (renderizado en consola) |
| **15** | `LastFmSyncTelemetry` | `SyncTelemetrySnapshotData` | `SyncUserWeeklyChartsAction` → `SyncRunSummaryData` → `SyncWeeklyChartsV2` | N/A (renderizado final de resumen y telemetría) |

---

## 4. Índice de Referencia

### Contratos, DTOs y Excepciones
- [dtos.md](dtos.md) — 9 DTOs inmutables (`App\Data\LastFm\*`) y enum `WeekSyncStatus`.
- [lastfm-api-exception.md](lastfm-api-exception.md) — Excepción `App\Exceptions\LastFmApiException`.

### Punto de Entrada, Orquestación y Cliente
- [sync-weekly-charts-v2-command.md](sync-weekly-charts-v2-command.md) — Comando Artisan `SyncWeeklyChartsV2` (`lastfm:sync-weekly-v2`).
- [discover-weekly-charts-action.md](discover-weekly-charts-action.md) — `DiscoverWeeklyChartsAction`.
- [sync-user-weekly-charts-action.md](sync-user-weekly-charts-action.md) — `SyncUserWeeklyChartsAction`.
- [lastfm-client.md](lastfm-client.md) — Cliente HTTP, caché v2 y `Http::pool()` en `App\Clients\LastFmClient`.
- [lastfm-service-provider.md](lastfm-service-provider.md) — Binding singleton en `App\Providers\LastFmServiceProvider`.

### Servicios de Dominio y Observabilidad
- [lastfm-sync-telemetry.md](lastfm-sync-telemetry.md) — Instrumentación de API, caché y SQL en `LastFmSyncTelemetry`.
- [track-metadata-resolver.md](track-metadata-resolver.md) — Resolución en cascada de 3 niveles en `TrackMetadataResolver`.
- [weekly-chart-catalog-writer.md](weekly-chart-catalog-writer.md) — Persistencia transaccional por lotes en `WeeklyChartCatalogWriter`.

### Modelos Eloquent y Esquema de Base de Datos
- [model-lastfm-chart.md](model-lastfm-chart.md) — Modelo `LastFmChart` (`last_fm_charts`).
- [model-lastfm-artist.md](model-lastfm-artist.md) — Modelo `LastFmArtist` (`last_fm_artists`).
- [model-lastfm-album.md](model-lastfm-album.md) — Modelo `LastFmAlbum` (`last_fm_albums`).
- [model-lastfm-track.md](model-lastfm-track.md) — Modelo `LastFmTrack` (`last_fm_tracks`).
- [model-lastfm-tag.md](model-lastfm-tag.md) — Modelo `LastFmTag` (`last_fm_tags` y pivote `last_fm_tag_last_fm_track`).
- [model-lastfm-track-playcounts.md](model-lastfm-track-playcounts.md) — Modelo `LastFmTrackPlaycounts` (`last_fm_track_playcounts`).
- [migration-upgrade-catalog-indexes.md](migration-upgrade-catalog-indexes.md) — Migración `2026_12_04_000001_upgrade_last_fm_catalog_indexes` (restricciones `unique` e índice de búsqueda).
