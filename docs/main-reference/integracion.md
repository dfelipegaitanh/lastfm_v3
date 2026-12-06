# Integración End-to-End de Last.fm en `main`

Síntesis de la arquitectura, el flujo de datos y los puntos de acoplamiento del módulo de sincronización semanal de Last.fm en la rama `main`.

---

## 1. Resumen del flujo end-to-end en `main`

La sincronización semanal parte del comando Artisan `lastfm:sync-weekly` (`App\Console\Commands\LastFmSyncWeekly`), cuya firma es:

```text
lastfm:sync-weekly {user?} {--limit=} {--viral-limit=}
```

El flujo completo se ejecuta de la siguiente manera:

1. **Arranque y resolución del cliente (`LastFmServiceProvider` y `LastFmClient`):**
   - `App\Providers\LastFmServiceProvider` está registrado en `bootstrap/providers.php` para vincular el cliente como *singleton*, pero importa la clase inexistente `App\Services\LastFmClient` en lugar de `App\Clients\LastFmClient`.
   - En la práctica, `App\Facades\LastFm` resuelve `App\Clients\LastFmClient` por auto-resolución del contenedor, leyendo `services.lastfm.url`, `services.lastfm.key` y `services.lastfm.user`, cacheando respuestas con `Cache::rememberForever()` y registrando llamadas en un arreglo `static $callLog`.
2. **Resolución de usuario y límites (`--limit` y `--viral-limit`):**
   - Si no se pasa `{user?}`, el comando consulta `LastFm::getDefaultUser()` (`services.lastfm.user`). Si no hay usuario, `handle(): void` termina sin retornar código de error.
   - Si se activa `services.lastfm.show_logs`, `activateQueryLog()` registra un listener global en `DB::listen()` (clasificando caché buscando literalmente `` '`cache`' ``).
   - Para los límites, toma `--limit` (con respaldo en `services.lastfm.top_songs`) y `--viral-limit`. **Regla en `main`:** si `--viral-limit` es distinto de `0`, `$limit` se fuerza a `0`, anulando silenciosamente cualquier valor pasado en `--limit`. Además, ambos parámetros se castean directamente a `(int)`.
3. **Obtención de usuario y períodos semanales:**
   - Consulta `LastFm::getUserInfo($user)` y lo hidrata en `LastFmUserData::fromApi()`.
   - Consulta `LastFm::getWeeklyChartList($user)` y convierte cada período en `WeeklyChartPeriodData::fromApi()`.
   - Carga los charts previos desde `LastFmChart::existingCharts($user)` (indexados por `from->timestamp`) para omitir semanas ya registradas.
4. **Iteración semanal y descarga (`FetchWeeklyTracksAction`):**
   - Por cada período faltante, crea un registro mediante `LastFmChart::forChart($from, $to, $user)` (sin inicializar `'synced' => false` ni incluir transacción).
   - Invoca `FetchWeeklyTracksAction::run($lastFmChart)` dentro de un `try/catch (Exception)`:
     - Llama a `LastFm::getWeeklyTrackList($chart->user, $chart->from->timestamp, $chart->to->timestamp)`.
     - Filtra la colección resultante: si `$chart->viral_limit` es *truthy*, filtra por umbral mínimo de `playcount`; en caso contrario, filtra por ranking máximo `(int) ($track['@attr']['rank'] ?? 0) <= $chart->play_count_limit`.
     - Por cada track filtrado, ejecuta de forma secuencial (N+1 HTTP) `LastFm::getTrackInfo($artist, $trackName)` y construye `WeeklyTrackData::fromApi($track, $trackInfo)`.
5. **Persistencia relacional (`PersistWeeklyChartAction`):**
   - Invoca `PersistWeeklyChartAction::run($lastFmChart, $weeklyTrackList)` fuera del `try/catch` de descarga y sin `DB::transaction()`.
   - Utiliza cinco mapas `static` en memoria (`$artistIdMap`, `$albumIdMap`, `$trackIdMap`, `$tagIdMap`, `$trackTagsSyncedMap`) para evitar consultas repetidas, ejecutando `firstOrCreate` sobre `LastFmArtist`, `LastFmAlbum`, `LastFmTrack` y `LastFmTag`.
   - Inserta relaciones de etiquetas en la tabla pivote `last_fm_tag_last_fm_track` mediante `DB::table(...)->insertOrIgnore(...)`.
   - Inserta o actualiza los conteos semanales con `LastFmTrackPlaycounts::upsert(...)` usando como clave única `['last_fm_chart_id', 'last_fm_track_id']` y actualizando `['playcount', 'rank']`.
6. **Cierre de semana y telemetría:**
   - Marca el período como sincronizado con `$lastFmChart->markAsSynced()` (incluso si `$weeklyTrackList` llegó vacía).
   - Imprime estadísticas semanales y acumuladas en consola (`renderWeeklyStats()` y `renderLogStats()`) leyendo `$this->dbQueries`, `LastFmClient::getCallCount()` y `LastFmClient::getCallLog()`, sin reiniciar contadores entre semanas.

---

## 2. Diagrama Mermaid del flujo en `main`

```mermaid
flowchart TD
    CLI["LastFmSyncWeekly (lastfm:sync-weekly)"] --> Config["Limites (--limit / --viral-limit) y user"]
    Config --> Facade["App\\Facades\\LastFm -> LastFmClient"]
    SP["LastFmServiceProvider (binding roto a Services\\LastFmClient)"] -. "Auto-resolucion IoC" .-> Facade

    Facade -->|"user.getInfo"| UserDTO["LastFmUserData::fromApi()"]
    Facade -->|"user.getWeeklyChartList"| PeriodDTO["WeeklyChartPeriodData::fromApi()"]

    UserDTO --> FilterWeeks["Filtrar contra LastFmChart::existingCharts()"]
    PeriodDTO --> FilterWeeks

    FilterWeeks --> CreateChart["LastFmChart::forChart() -> tabla last_fm_charts"]
    CreateChart --> FetchAction["FetchWeeklyTracksAction::run(chart)"]

    FetchAction -->|"user.getWeeklyTrackList"| FilterTracks["Filtro por viral_limit o play_count_limit"]
    FilterTracks -->|"N+1 secuencial: track.getInfo"| TrackDTO["WeeklyTrackData::fromApi()"]

    TrackDTO --> PersistAction["PersistWeeklyChartAction::run(chart, tracks)"]

    PersistAction -->|"firstOrCreate + cache static"| ArtistModel["LastFmArtist (last_fm_artists)"]
    PersistAction -->|"firstOrCreate + cache static"| AlbumModel["LastFmAlbum (last_fm_albums)"]
    PersistAction -->|"firstOrCreate + cache static"| TrackModel["LastFmTrack (last_fm_tracks)"]
    PersistAction -->|"firstOrCreate + cache static"| TagModel["LastFmTag (last_fm_tags)"]
    TrackModel --> PivotTags["Tabla pivote last_fm_tag_last_fm_track (insertOrIgnore)"]
    TagModel --> PivotTags
    PersistAction -->|"upsert por chart y track"| PlaycountsModel["LastFmTrackPlaycounts (last_fm_track_playcounts)"]

    PersistAction --> MarkSynced["LastFmChart::markAsSynced()"]
    MarkSynced --> Stats["renderWeeklyStats() y renderLogStats()"]
```

---

## 3. Tabla de Flujo de Datos en `main`

| Etapa | Componente Origen | Entrada | Transformación / Acción | Salida / Destino |
| :--- | :--- | :--- | :--- | :--- |
| 1. Inicialización | `LastFmSyncWeekly::handle()` | `{user?}`, `--limit`, `--viral-limit`, `services.lastfm.*` | Resuelve usuario por defecto y anula `$limit = 0` si `--viral-limit != 0`. Activa `DB::listen()` si `show_logs` está activo. | Parámetros de corrida (`$user`, `$limit`, `$viralLimit`) |
| 2. Perfil y calendario | `LastFmClient` (`getUserInfo`, `getWeeklyChartList`) | `$user` | Peticiones HTTP v2.0 cacheadas con `Cache::rememberForever()` y registradas en `static $callLog`. | `LastFmUserData` y colección de `WeeklyChartPeriodData` |
| 3. Filtrado de semanas | `LastFmChart::existingCharts()` | `$user` y períodos de `WeeklyChartPeriodData` | Indexa charts existentes por `from->timestamp` y omite semanas ya presentes. | Lista de períodos faltantes |
| 4. Registro de chart | `LastFmChart::forChart()` | `$from`, `$to`, `$user` | Inserta fila en `last_fm_charts` (sin `synced` explícito en payload). | Instancia `LastFmChart` |
| 5. Descarga de tracks | `FetchWeeklyTracksAction::execute()` | `LastFmChart` (`user`, `from`, `to`, `viral_limit`, `play_count_limit`) | Llama `getWeeklyTrackList()`, filtra por `viral_limit` (si *truthy*) o `@attr.rank <= play_count_limit`, y consulta `getTrackInfo()` 1 a 1. | `Collection<int, WeeklyTrackData>` |
| 6. Resolución de catálogo | `PersistWeeklyChartAction::execute()` | `WeeklyTrackData` | Resuelve IDs vía mapas `static` en memoria o `firstOrCreate()` en BD. | Registros en `last_fm_artists`, `last_fm_albums`, `last_fm_tracks`, `last_fm_tags` |
| 7. Vinculación de tags | `PersistWeeklyChartAction::getTagsIds()` | `$lastFmTrackId` y `$track->tags` | Inserta pares únicos ignorando duplicados en `last_fm_tag_last_fm_track` (marcado en `$trackTagsSyncedMap`). | Filas en `last_fm_tag_last_fm_track` |
| 8. Persistencia de conteos | `LastFmTrackPlaycounts::upsert()` | `last_fm_chart_id`, `last_fm_track_id`, `playcount`, `rank` | Inserción/actualización masiva por clave única `['last_fm_chart_id', 'last_fm_track_id']`. | Filas en `last_fm_track_playcounts` |
| 9. Cierre y reporte | `LastFmSyncWeekly` + `LastFmChart::markAsSynced()` | `LastFmChart` y `Collection<WeeklyTrackData>` | Actualiza `synced = true` (incluso con colección vacía) e imprime métricas de tracks, SQL y API. | Tabla `last_fm_charts` actualizada y salida en consola |

---

## 4. Índice de Referencia (`docs/main-reference/`)

- **Capa CLI y Orquestación:**
  - [last-fm-sync-weekly.md](./last-fm-sync-weekly.md) — Comando Artisan `LastFmSyncWeekly` (`lastfm:sync-weekly`), manejo de `--limit` / `--viral-limit`, logging SQL/API y fallas de atomicidad.
- **Capa de Acciones:**
  - [fetch-weekly-tracks-action.md](./fetch-weekly-tracks-action.md) — `FetchWeeklyTracksAction`, filtrado por `viral_limit` / `play_count_limit` y enriquecimiento N+1 con `getTrackInfo`.
  - [persist-weekly-chart-action.md](./persist-weekly-chart-action.md) — `PersistWeeklyChartAction`, mapas `static` en memoria, `firstOrCreate`, pivote de tags y `upsert` de playcounts.
- **Capa HTTP, Contenedor y DTOs:**
  - [last-fm-client.md](./last-fm-client.md) — `LastFmClient`, endpoints de la API v2.0, `Cache::rememberForever()` y `$callLog` estático.
  - [last-fm-service-provider.md](./last-fm-service-provider.md) — `LastFmServiceProvider` y el bug de binding muerto hacia `App\Services\LastFmClient`.
  - [dtos.md](./dtos.md) — `Data`, `LastFmUserData`, `WeeklyChartPeriodData` y `WeeklyTrackData`.
- **Capa de Modelos y Persistencia:**
  - [model-last-fm-chart.md](./model-last-fm-chart.md) — `LastFmChart` (`last_fm_charts`), helpers `existingCharts`, `forChart`, `markAsSynced` y relaciones.
  - [model-last-fm-artist.md](./model-last-fm-artist.md) — `LastFmArtist` (`last_fm_artists`), relaciones con álbumes, tracks y playcounts.
  - [model-last-fm-album.md](./model-last-fm-album.md) — `LastFmAlbum` (`last_fm_albums`), bug de clave foránea en `artist()` y relaciones.
  - [model-last-fm-track.md](./model-last-fm-track.md) — `LastFmTrack` (`last_fm_tracks`), relaciones, `presets()` y bug en `#[Scope] byArtistName`.
  - [model-last-fm-tag.md](./model-last-fm-tag.md) — `LastFmTag` (`last_fm_tags`) y relación pivote con `LastFmTrack`.
  - [model-last-fm-track-playcounts.md](./model-last-fm-track-playcounts.md) — `LastFmTrackPlaycounts` (`last_fm_track_playcounts`), relaciones `HasOne` invertidas y omisión de `last_fm_chart_id` en `#[Fillable]`.
