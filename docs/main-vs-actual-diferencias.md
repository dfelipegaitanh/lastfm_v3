# Diferencias entre `main` y la rama actual (`feat/lastfm-sync-v2`)

Análisis técnico comparativo entre la implementación original de Last.fm en `main`, la versión `v1` mantenida en la rama actual (`feat/lastfm-sync-v2`) y el nuevo pipeline `v2` (`lastfm:sync-weekly-v2`).

---

## 1. Grandes diferencias entre `main` y la rama actual (`feat/lastfm-sync-v2`)

### 1.1 Qué estaba intentando hacer `main`

En `main`, el módulo apuntaba a cubrir tanto la sincronización semanal como la preparación de presets de estadísticas para la interfaz web:

- **Modo dual de filtrado (`--limit` vs `--viral-limit`):** `LastFmSyncWeekly` (`lastfm:sync-weekly {user?} {--limit=} {--viral-limit=}`) intentaba soportar dos modos de captura: top-$N$ por posición (`play_count_limit`) o umbral mínimo de reproducciones (`viral_limit`).
- **DTOs iniciales (`App\Data\Data`):** Se introdujo una jerarquía `readonly` (`LastFmUserData`, `WeeklyChartPeriodData`, `WeeklyTrackData`) para normalizar respuestas de la API, junto con DTOs de lectura/UI (`StatChartSummaryData`, `StatTrackRowData`) pensados para `WelcomeController`.
- **Modelo de Presets (`LastFmChartPreset`):** Convivían dos esquemas de conteo en paralelo: la tabla clásica `last_fm_track_playcounts` y un esquema emergente de presets (`last_fm_chart_presets`, `last_fm_chart_preset_track` y el enum `LastFmChartPresetType`).
- **Optimización artesanal con estado `static`:** Para mitigar el costo de `firstOrCreate` en BD y el conteo de llamadas HTTP, `main` recurrió a 5 mapas `private static array` en `PersistWeeklyChartAction` y a `static $callLog` en `LastFmClient`.

### 1.2 Qué tenemos en `feat/lastfm-sync-v2` (`lastfm:sync-weekly-v2`)

La rama actual conserva intacto el flujo `v1` clásico (ya sin `--viral-limit` ni presets) para retrocompatibilidad de los 42 tests existentes, corrige los bugs estructurales en modelos/service provider e introduce un **pipeline `v2` paralelo, determinístico y set-based**:

- **Separación estricta de responsabilidades:** `SyncWeeklyChartsV2` (solo CLI y validación) delega en `SyncUserWeeklyChartsAction` (orquestador), `DiscoverWeeklyChartsAction` (descubrimiento y filtro temporal), `TrackMetadataResolver` (enriquecimiento), `WeeklyChartCatalogWriter` (persistencia) y `LastFmSyncTelemetry` (observabilidad).
- **Resolución en cascada de 3 niveles (`TrackMetadataResolver`):**
  1. **Nivel 1 (Memoria de instancia):** `$memoryCache` por corrida; 0 SQL y 0 HTTP para tracks repetidos entre semanas.
  2. **Nivel 2 (Catálogo local en BD):** `SELECT` en lotes de hasta `400` claves (`DB_LOOKUP_CHUNK_SIZE`) con `join`/`leftJoin` aprovechando `lfm_tracks_artist_name_index`.
  3. **Nivel 3 (`Http::pool()` concurrente):** Solo los *misses* reales van a `LastFmClient::fetchTrackMetadataBatch($pairs, concurrency: 10)`, consultando primero la caché aislada `lastfm:v2:*`.
- **Persistencia transaccional Set-Based $O(1)$ (`WeeklyChartCatalogWriter`):** Todo el guardado de una semana (`artists` → `albums` → `tracks` → `tags` + pivote → `upsert` de `playcounts` → `markAsSynced()`) ocurre dentro de una única `DB::transaction()` usando `insertOrIgnore` + `whereIn` por nivel, respaldado por restricciones `UNIQUE` reales en BD (`2026_12_04_000001_upgrade_last_fm_catalog_indexes`).
- **Cero estado `static` mutable:** Tanto la telemetría (`LastFmSyncTelemetry`) como los mapas de memoización del *writer* y *resolver* viven acotados a la instancia de cada ejecución.
- **Caché `lastfm:v2:*` y errores tipados:** Claves determinísticas `lastfm:v2:<method>:<sha256(json_ordenado)>`, detección explícita de errores lógicos de Last.fm bajo HTTP `200 OK` vía `LastFmApiException` (sin cachear fallos) y `cache: false` real en `user.getweeklychartlist`.

```mermaid
flowchart LR
    subgraph MAIN["Enfoque en main"]
        M1["LastFmSyncWeekly\n(--limit / --viral-limit)"] --> M2["FetchWeeklyTracksAction\n(N+1 secuencial track.getInfo)"]
        M2 --> M3["WeeklyTrackData\n(DTO con acoplamiento crudo)"]
        M3 --> M4["PersistWeeklyChartAction\n(mapas static + firstOrCreate 1x1\nsin DB::transaction)"]
    end

    subgraph V2["Pipeline v2 en feat/lastfm-sync-v2"]
        V1["SyncWeeklyChartsV2\n(solo CLI + exit codes)"] --> V2A["SyncUserWeeklyChartsAction\n+ LastFmSyncTelemetry"]
        V2A --> V2B["TrackMetadataResolver (3 niveles)\n1. Memoria -> 2. Batch BD (400) -> 3. Http::pool(10)"]
        V2B --> V2C["WeeklyChartCatalogWriter\n(DB::transaction O(1): insertOrIgnore + upsert + synced)"]
    end
```

---

## 2. Errores y falencias más grandes encontrados en `main` (por severidad)

### Severidad Crítica (Integridad de BD, fallos en runtime y arquitectura rota)

1. **Binding muerto en `LastFmServiceProvider`:** Importa la clase inexistente `App\Services\LastFmClient` en lugar de `App\Clients\LastFmClient`. El *singleton* nunca opera; Laravel auto-resuelve el cliente en cada inyección y fallaría con error fatal si alguien resolviera el namespace importado.
2. **Scope roto en `LastFmTrack::byArtistName`:** Declarado como `#[Scope] public function byArtistName(string $artistName): void` sin `Builder $query` como primer parámetro (dispara `TypeError` bajo `strict_types=1`) y llama a `$this->whereHas(...)` en vez de mutar `$query`.
3. **Claves foráneas mal inferidas en modelos (`LastFmTrack` y `LastFmAlbum`):**
   - `LastFmTrack::album()` y `artist()`, así como `LastFmAlbum::artist()`, omiten el parámetro `$foreignKey` en `belongsTo(...)`. Eloquent busca `album_id` / `artist_id` en lugar de `last_fm_album_id` / `last_fm_artist_id`, rompiendo eager loading, accesores y `whereHas`.
   - `LastFmChart::tracks()` usa `hasManyThrough(LastFmTrack::class, LastFmTrackPlaycounts::class)` sin llaves personalizadas, asumiendo `last_fm_track_playcounts_id` en `last_fm_tracks`.
4. **Relaciones invertidas y `#[Fillable]` incompleto en `LastFmTrackPlaycounts`:**
   - `chart()` y `track()` están declarados como `HasOne` en lugar de `BelongsTo`.
   - `last_fm_chart_id` falta en `#[Fillable]`, lo que rompe `LastFmTrackPlaycounts::create([...])` contra la restricción `NOT NULL` (enmascarado solo porque `upsert` omite `$fillable`).
   - Faltan `casts()` numéricos y `->constrained()` / `->cascadeOnDelete()` en su migración inicial.
5. **Duplicación de catálogo por `mbid` en `firstOrCreate` y falta de `UNIQUE` en BD:**
   - `PersistWeeklyChartAction` incluye `mbid` en el criterio de búsqueda de `firstOrCreate` para álbumes y tracks, y desalinea las claves de caché en memoria respecto a los `WHERE` (ej. `getCachedArtistId` incluye `artistMbid` en la clave pero busca por `name`; `getCachedAlbumId` y `getCachedTrack` omiten `mbid` en la clave pero lo meten en `firstOrCreate`).
   - Las tablas `last_fm_albums` y `last_fm_tracks` solo tenían índices no únicos, permitiendo duplicados si Last.fm cambia o vacía un `mbid`.
6. **Ausencia total de atomicidad (`DB::transaction`):** `LastFmChart::forChart()` inserta el chart antes de descargar los tracks (sin `'synced' => false` en payload), y `PersistWeeklyChartAction` + `markAsSynced()` corren sin transacción, dejando registros huérfanos o catálogo a medio guardar ante fallos.
7. **`upsert` sin deduplicación intra-semana:** `LastFmTrackPlaycounts::upsert(...)` no agrupa por `last_fm_track_id` antes de escribir; si dos entradas resuelven al mismo track, falla en motores estrictos como PostgreSQL (`ON CONFLICT DO UPDATE` afectando dos veces la misma fila).

### Severidad Alta (Rendimiento, Caché, HTTP y Estado Global)

8. **N+1 HTTP síncrono en `FetchWeeklyTracksAction`:** Ejecuta `LastFm::getTrackInfo()` de forma secuencial 1 a 1 por cada track de cada semana, sin concurrencia ni verificación previa contra el catálogo local en BD.
9. **N+1 SQL en `PersistWeeklyChartAction`:** En caché fría ejecuta `firstOrCreate` individual por cada artista, álbum, track y cada tag en lugar de operaciones por lotes.
10. **Bug lógico de `cache: false` en `LastFmClient::getWeeklyChartList()`:** Ejecuta `Cache::forget($cacheKey)` pero inmediatamente después llama `Cache::rememberForever(...)`, por lo que **sigue escribiendo en caché**.
11. **Falso negativo ante errores de Last.fm con HTTP `200 OK`:** `getRequest()` solo valida `$response->successful()`. Si Last.fm devuelve `200` con `{"error": ..., "message": "..."}`, `$response->json($dataKey)` retorna `null`, se convierte silenciosamente en `[]` y `Cache::rememberForever()` **lo cachea para siempre**.
12. **Cacheo infinito de datos mutables y claves frágiles:** `rememberForever()` se aplica incluso a `user.getinfo` y respuestas vacías `[]`, usando `md5($method.serialize($params))` (dependiente del orden de claves y sin incluir `$baseUrl` ni `$dataKey`).
13. **Estado `static` global mutable y fugas de memoria:**
    - Los 5 mapas `static` de `PersistWeeklyChartAction` y `static $callLog` de `LastFmClient` contaminan tests, workers de colas y Octane si no se resetean manualmente.
    - En `PersistWeeklyChartAction`, `$trackTagsSyncedMap[$id] = true` se marca incluso cuando `$track->tags` viene vacío `[]`, impidiendo sincronizar tags si el track aparece luego con metadatos completos.
    - En `LastFmSyncWeekly::renderLogStats()`, `$dbQueries` y `$callLog` nunca se reinician entre semanas, imprimiendo totales acumulados falsos por semana.

### Severidad Media / Baja (CLI, Edge Cases de Last.fm y DTOs)

14. **Exit codes rotos y anulación silenciosa de flags en CLI:** `LastFmSyncWeekly::handle(): void` retorna código `0` aunque falte el usuario o fallen semanas; si `--viral-limit != 0`, fuerza `$limit = 0` sin avisar; castea `(int)` sin validar negativos o strings no numéricos.
15. **Telemetría acoplada a MySQL:** `activateQueryLog()` adjunta un `DB::listen()` permanente que clasifica caché buscando literalmente ``'`cache`'`` con backticks de MySQL (inoperante en SQLite/PostgreSQL).
16. **Semanas vacías marcadas como `synced` y `try/catch` parcial:** Si `$weeklyTrackList` llega vacío (ej. fallo transitorio), marca `synced = true`. Además, el `try/catch` solo cubre `FetchWeeklyTracksAction`, dejando sin manejo `getUserInfo`, `getWeeklyChartList`, `PersistWeeklyChartAction` y `markAsSynced`.
17. **Edge cases de payloads Last.fm y DTOs:**
    - `(int) ($track['@attr']['rank'] ?? 0) <= $chart->play_count_limit` deja pasar tracks sin `rank`.
    - `Array to string conversion` en `FetchWeeklyTracksAction::getArtist()`, `LastFmUserData` y `WeeklyTrackData` si `artist` o `name` llegan como `array` sin `#text`/`name`.
    - `WeeklyTrackData::fromApi()` descarta `album` y `tags` de `$track` si `$trackInfo` no es `null` pero viene incompleto, hardcodea `'Unknown Album'` en el DTO y su `normalizeTags()` es *case-sensitive* y descarta objetos `Collection`.
    - `Data::toArray()` no serializa recursivamente `Data` o `BackedEnum` anidados dentro de arreglos/colecciones.
    - `LastFmClient` usa `http://` por defecto (enviando `api_key` sin TLS) y falla con `TypeError` en el constructor si `services.lastfm.key` es `null`.

---

## 3. Tabla comparativa directa (`main` vs `v1` en esta rama vs `v2` en esta rama)

| Dimensión | `main` | `v1` en `feat/lastfm-sync-v2` | `v2` en `feat/lastfm-sync-v2` |
| :--- | :--- | :--- | :--- |
| **Comando Artisan** | `lastfm:sync-weekly {user?} {--limit=} {--viral-limit=}` | `lastfm:sync-weekly {user?} {--limit=}` | `lastfm:sync-weekly-v2 {user?} {--limit=}` |
| **Exit code CLI** | `void` (siempre `0`) | `void` (siempre `0`) | `int` (`SUCCESS` / `FAILURE` con validación) |
| **Orquestación** | Acoplada en `LastFmSyncWeekly::handle()` | Acoplada en `LastFmSyncWeekly::handle()` | `SyncUserWeeklyChartsAction` + `DiscoverWeeklyChartsAction` |
| **Contrato de datos** | `LastFmUserData`, `WeeklyChartPeriodData`, `WeeklyTrackData` (con bugs) + `Stat*Data` | Arrays asociativos crudos (9 llaves sin tipar) | 9 DTOs `final readonly` + enum `WeekSyncStatus` en `App\Data\LastFm\*` |
| **Filtrado de tracks** | `--viral-limit` (truthy) o `rank ?? 0 <= limit` | `rank ?? 0 <= limit` | `rank >= 1 && rank <= limit` (estricto) |
| **Resolución de metadata** | N+1 HTTP secuencial (`getTrackInfo` 1x1) | N+1 HTTP secuencial (`getTrackInfo` 1x1) | **3 niveles:** Memoria corrida → Batch BD (`400`) → `Http::pool(10)` solo misses |
| **Persistencia en BD** | `firstOrCreate` 1x1 + mapas `static` (con `mbid` en `WHERE`) | `firstOrCreate` 1x1 + mapas `static` | **Set-based $O(1)$:** `insertOrIgnore` + `whereIn` + `upsert` en `WeeklyChartCatalogWriter` |
| **Transacción atómica** | No (`forChart` antes de fetch; `markAsSynced` suelto) | No | Sí (`DB::transaction()` cubre writer + `markAsSynced()`) |
| **Índices únicos catálogo** | No (`lfm_albums_artist_name_index`, `lfm_tracks_artist_album_name_index`) | Sí (hereda migración `2026_12_04_000001` en esta rama) | Sí (`unique` reales + `lfm_tracks_artist_name_index`) |
| **Estado `static` mutable** | Sí (5 mapas en Action + `$callLog` en Client) | Sí (en `PersistWeeklyChartAction` y `LastFmClient` v1) | **Cero** (`LastFmSyncTelemetry` y mapas por instancia) |
| **Caché HTTP** | `lfm.*` con `rememberForever` (bug `cache: false`) | `lfm.*` con `rememberForever` | `lastfm:v2:<method>:<sha256>` (`cache: false` real en `chartlist`) |
| **Errores API (HTTP 200)** | Silenciados como `[]` y cacheados para siempre | Silenciados como `[]` | Detecta `'error'` en JSON, lanza `LastFmApiException` y **no cachea** |
| **ServiceProvider y Modelos** | Rotos (`Services\LastFmClient`, FKs faltantes, `HasOne` invertido, scope roto) | Corregidos (comparte modelos y provider corregidos de esta rama) | Corregidos + `LastFmChart` con `play_count_limit` en `existingCharts`/`forChart` |
| **Modelos de Presets** | `LastFmChartPreset` + `LastFmChartPresetType` + pivote | Eliminados / no presentes | No incluidos (enfocado en pipeline de sync) |
| **Tests Pest** | Sin suite v2 | 42 tests v1 intactos | 42 v1 + 42 v2 (**84 tests, 615 assertions**) |

---

## 4. Qué vale la pena rescatar de `main` y qué NO se debe traer tal cual

### Qué SÍ vale la pena rescatar (conceptualmente)

- **Concepto de `--viral-limit` (o estrategias de selección de chart):** La idea de capturar tracks que superen un umbral mínimo de reproducciones semanales (en lugar de cortar siempre por top-$N$) tiene valor de producto para detectar picos de escucha. Si se implementa a futuro en `v2`, debe modelarse como una estrategia explícita en `SyncUserWeeklyChartsAction` / `WeeklyTrackEntryData` sin anular silenciosamente `--limit` ni depender de evaluaciones *truthy*.
- **DTOs de consulta/presentación (`StatChartSummaryData`, `StatTrackRowData`):** El patrón de separar DTOs de lectura agregada para Inertia (`WelcomeController`) es útil cuando se construya el dashboard frontend, siempre alineado al contrato `.agents/brain/contracts/` y sin mezclar consultas N+1.
- **Concepto de `LastFmChartPreset` (a evaluar según producto):** Si el producto requiere vistas o agrupaciones precalculadas sobre charts sincronizados, el concepto de presets puede retomarse más adelante sobre `last_fm_track_playcounts`, evitando duplicar tablas de hechos en paralelo sin una fuente de verdad única.

### Qué NO se debe traer tal cual de `main`

- **Nada de estado `static` mutable:** Ni los 5 mapas de `PersistWeeklyChartAction` ni `LastFmClient::$callLog`.
- **Ningún `firstOrCreate` en bucle ni `mbid` en criterios de unicidad:** Rompe el rendimiento ($O(N)$) y provoca duplicados o `Integrity constraint violation` cuando Last.fm muta el `mbid`.
- **No traer `FetchWeeklyTracksAction` ni `PersistWeeklyChartAction` de `main`:** Su diseño síncrono N+1, su falta de `DB::transaction()` y sus fallos de manejo de strings/arrays están superados por `TrackMetadataResolver` + `WeeklyChartCatalogWriter`.
- **No traer `Data::toArray()` ni `WeeklyTrackData::fromApi()` tal cual:** Omiten serialización recursiva, hardcodean `'Unknown Album'`, pierden datos cuando `$trackInfo` viene parcial y tienen riesgo de `Array to string conversion`.
- **No traer las definiciones de modelos ni `LastFmServiceProvider` de `main`:** Contienen bugs confirmados (`Services\LastFmClient`, `#[Scope] byArtistName`, FKs omitidas en `belongsTo`, `HasOne` invertidos y `hasManyThrough` sin llaves).
- **No traer `DB::listen()` con detección ``'`cache`'`` ni `handle(): void`:** Rompen portabilidad entre motores SQL y dejan ciegos a cron/CI ante fallos reales.
