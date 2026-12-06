# Pipeline de Sincronización (`lastfm:sync-weekly`)

Documentación técnica de la arquitectura de ingestión semanal desde Last.fm, diseñada con **DTOs tipados**, **resolución de metadatos en 3 niveles**, **`Http::pool()` concurrente**, **persistencia set-based `O(1)`** y **cero estado `static` mutable**.

> [← Volver a la Ficha Técnica Global](../ficha-tecnica.md) · [README](../../README.md)

---

## 1. Flujo Completo de Ejecución

```mermaid
flowchart TD
    Cmd["SyncWeeklyCharts\nlastfm:sync-weekly {user?} {--limit=}"] --> Valid{"¿user válido y\nlimit > 0?"}
    Valid -- No --> Fail["Imprimir error\nreturn Command::FAILURE"]
    Valid -- Sí --> Exec["SyncUserWeeklyChartsAction::execute()"]

    Exec --> Inst["Instanciar por corrida:\nLastFmSyncTelemetry\nTrackMetadataResolver\nWeeklyChartCatalogWriter"]
    Inst --> Disc["DiscoverWeeklyChartsAction::execute(user)\nuser.getinfo + user.getweeklychartlist (cache: false)"]
    Disc --> Filter["Filtrar ChartWindowData::isOnOrAfter(registeredAt)"]
    Filter --> Existing["LastFmChart::existingCharts(user, limit)\nindexados por from->timestamp"]
    Existing --> Loop["Iterar cada ventana semanal"]

    Loop --> Skip{"¿chart->synced\n=== true?"}
    Skip -- Sí --> NotifySkip["WeekSyncStatus::AlreadySynced"] --> Loop
    Skip -- No --> EnsureChart["Recuperar o LastFmChart::forChart(...)"]
    EnsureChart --> WeeklyTracks["LastFmClient::fetchWeeklyTrackEntries()\nfiltro: 1 <= rank <= limit"]

    WeeklyTracks --> IsEmpty{"¿entries->isEmpty()?"}
    IsEmpty -- Sí --> EmptySync["$chart->markAsSynced()\nWeekSyncStatus::Empty"] --> Loop
    IsEmpty -- No --> Resolve["TrackMetadataResolver::resolveBatch(entries)\n1. RAM -> 2. DB Batch (chunks 400) -> 3. Http::pool()"]

    Resolve --> Write["WeeklyChartCatalogWriter::write(chart, tracks)\nDB::transaction(): insertOrIgnore + SELECT + upsert + markAsSynced()"]
    Write --> NotifyOk["WeekSyncStatus::Synced"] --> Loop

    WeeklyTracks -. "Throwable" .-> Catch["Log::error + failedCount++\nWeekSyncStatus::Failed (no aborta lote)"] -.-> Loop
    Loop --> Done["Return SyncRunSummaryData\n+ renderTelemetry() si show_logs=true"]
```

---

## 2. Capas y Responsabilidades

### 2.1 Entrada CLI: `SyncWeeklyCharts`
- **Archivo:** [`app/Console/Commands/SyncWeeklyCharts.php`](../../app/Console/Commands/SyncWeeklyCharts.php)
- **Firma:** `lastfm:sync-weekly {user?} {--limit=}`
- **Validaciones estrictas:**
  - Si `{user}` y `LastFmClient::getDefaultUser()` están vacíos/nulos → error y `self::FAILURE` (`exit 1`) sin disparar HTTP.
  - Si `--limit` (o `services.lastfm.top_songs`) no es numérico o es `<= 0` → error y `self::FAILURE`.
- **Salida:** imprime estado por cada semana mediante callback `onWeekProcessed`, resumen total (`synced`, `skipped`, `empty`, `failed`), tiempo transcurrido y tabla de telemetría si `services.lastfm.show_logs` es `true`.

### 2.2 Orquestación Desacoplada: `SyncUserWeeklyChartsAction` + `DiscoverWeeklyChartsAction`
- **Archivos:**
  - [`app/Actions/LastFm/DiscoverWeeklyChartsAction.php`](../../app/Actions/LastFm/DiscoverWeeklyChartsAction.php)
  - [`app/Actions/LastFm/SyncUserWeeklyChartsAction.php`](../../app/Actions/LastFm/SyncUserWeeklyChartsAction.php)
- **Propiedad clave:** `SyncUserWeeklyChartsAction::execute()` instancia `LastFmSyncTelemetry`, `TrackMetadataResolver` y `WeeklyChartCatalogWriter` **por cada ejecución** (sin propiedades `static` ni estado compartido entre corridas en queue workers, Octane o tests).
- **Resiliencia:** los fallos por semana (`LastFmApiException` o `Throwable`) se capturan en el bucle semanal, se registran con `Log::error`, dejan `$chart->synced = false` y permiten continuar con el resto del historial.

### 2.3 Cliente HTTP y Caché: `LastFmClient`
- **Archivo:** [`app/Clients/LastFmClient.php`](../../app/Clients/LastFmClient.php) (registrado como singleton en [`LastFmServiceProvider.php`](../../app/Providers/LastFmServiceProvider.php)).
- **Excepción dedicada:** [`app/Exceptions/LastFmApiException.php`](../../app/Exceptions/LastFmApiException.php) (preserva `method`, `params` sanitizados sin `api_key`, `apiErrorCode` y `httpStatus`).
- **Configuración HTTP:** `connectTimeout(5)`, `timeout(8)`, `retry(2, 200, throw: false)` y `api_key` + `format=json`.
- **Llave de caché determinista:**
  ```text
  lastfm:{method}:{sha256(json_encode(ksort($params)))}
  ```
- **Telemetría por instancia:** `getCallLog()`, `getCallCount()`, `getCacheHitCount()`, `resetTelemetry()`.
- **Manejo de errores y quirks de Last.fm:**
  - **Errores lógicos con HTTP 200:** si el JSON contiene la clave `error`, lanza `LastFmApiException` y **nunca cachea** la respuesta.
  - **Single-object quirk:** `normalizeItemList()` envuelve objetos únicos (`! array_is_list($data)`) en `[ $data ]` cuando una semana o lista de tags trae un solo elemento.
  - **`cache: false` estricto:** `fetchWeeklyChartWindows()` ejecuta `request()` directo sin leer ni escribir caché.

| Método `LastFmClient` | Endpoint Last.fm | Caché | Retorno tipado |
| :--- | :--- | :--- | :--- |
| `fetchUserProfile(string $user)` | `user.getinfo` | `forever` | `LastFmUserProfileData` |
| `fetchWeeklyChartWindows(string $user)` | `user.getweeklychartlist` | **No cachea** | `Collection<int, ChartWindowData>` |
| `fetchWeeklyTrackEntries(string $user, int $from, int $to, int $limit)` | `user.getweeklytrackchart` | `forever` | `Collection<int, WeeklyTrackEntryData>` |
| `fetchTrackMetadata(string $artist, string $track)` | `track.getinfo` | `forever` | `TrackMetadataData` |
| `fetchTrackMetadataBatch(array $pairs, int $concurrency = 10)` | `track.getinfo` (`Http::pool`) | `forever` | `array<string, TrackMetadataData>` |

---

## 3. Resolución de Metadatos en 3 Niveles (`TrackMetadataResolver`)

**Archivo:** [`app/Services/LastFm/TrackMetadataResolver.php`](../../app/Services/LastFm/TrackMetadataResolver.php)

```mermaid
sequenceDiagram
    participant Action as SyncUserWeeklyChartsAction
    participant Resolver as TrackMetadataResolver
    participant DB as Base de Datos Local
    participant Client as LastFmClient (Cache + Http::pool)

    Action->>Resolver: resolveBatch(entries)
    Resolver->>Resolver: Nivel 1: revisar $memoryCache por lookupKey()
    alt Hay tracks no resueltos en RAM
        Resolver->>DB: Nivel 2: SELECT batch en chunks de 400\n(last_fm_tracks + artist + album + tags)
        DB-->>Resolver: Tracks ya conocidos (0 llamadas HTTP)
    end
    alt Quedan tracks desconocidos en BD
        Resolver->>Client: Nivel 3: fetchTrackMetadataBatch(missing, concurrency: 10)
        Client->>Client: Revisar Cache::get(lastfm:track.getinfo:...)
        Client->>Client: Http::pool() concurrente solo para cache misses
        Client-->>Resolver: array<string, TrackMetadataData>
    end
    Resolver-->>Action: Collection<int, EnrichedWeeklyTrackData>
```

---

## 4. Persistencia Set-Based `O(1)` (`WeeklyChartCatalogWriter`)

**Archivo:** [`app/Services/LastFm/WeeklyChartCatalogWriter.php`](../../app/Services/LastFm/WeeklyChartCatalogWriter.php)

Toda la escritura de una semana ocurre dentro de `DB::transaction()` con un número constante de consultas independiente del tamaño del chart:

1. **Artistas:** `LastFmArtist::insertOrIgnore(...)` + `1 SELECT` para mapear IDs por `name`.
2. **Álbumes:** `LastFmAlbum::insertOrIgnore(...)` + `1 SELECT` por `(last_fm_artist_id, name)` *(sin usar `mbid` como llave de unicidad)*.
3. **Tracks:** `LastFmTrack::insertOrIgnore(...)` + `1 SELECT` por `(last_fm_artist_id, last_fm_album_id, name)`.
4. **Tags y Pivot:** `LastFmTag::insertOrIgnore(...)` + `1 SELECT` + `DB::table('last_fm_tag_last_fm_track')->insertOrIgnore(...)`.
5. **Playcounts:** deduplicación previa por `(last_fm_chart_id, last_fm_track_id)` + `LastFmTrackPlaycounts::upsert(...)`.
6. **Cierre atómico:** `$chart->markAsSynced()` (`synced = true`). Si cualquier paso falla, la transacción hace rollback completo y la semana queda con `synced = false`.

---

## 5. Catálogo de DTOs (`app/Data/LastFm/`) y Telemetría

| Tipo | Propiedades principales | Responsabilidad |
| :--- | :--- | :--- |
| `LastFmUserProfileData` | `username`, `registeredAt` | Perfil de usuario y timestamp de registro |
| `ChartWindowData` | `from`, `to` | Rango semanal Unix + `isOnOrAfter()` y `periodLabel()` |
| `DiscoveredChartsData` | `profile`, `windows` | Resultado de `DiscoverWeeklyChartsAction` |
| `WeeklyTrackEntryData` | `artist`, `artistMbid`, `track`, `trackMbid`, `playcount`, `rank` | Track crudo de `user.getweeklytrackchart` + `lookupKey()` |
| `TrackMetadataData` | `album`, `albumMbid`, `tags` | Metadatos de `track.getinfo` (`UNKNOWN_ALBUM` fallback) |
| `EnrichedWeeklyTrackData` | `entry`, `metadata` | Par listo para persistencia y `toTableRow()` |
| `WeekSyncStatus` *(enum)* | `AlreadySynced`, `Empty`, `Failed`, `Synced` | Estado por semana procesada |
| `WeekSyncResultData` | `chart`, `status`, `tracks`, `errorMessage` | Evento emitido al callback `onWeekProcessed` |
| `SyncTelemetrySnapshotData` | `apiCalls`, `cacheHits`, `apiCallsByMethod`, `dbQueries`, `dbQueriesByType` | Métricas de red, caché y SQL |
| `SyncRunSummaryData` | `user`, `limit`, `registeredAt`, contadores, `elapsedSeconds`, `telemetry` | Resumen final de la corrida |

La telemetría corre en [`app/Services/LastFm/LastFmSyncTelemetry.php`](../../app/Services/LastFm/LastFmSyncTelemetry.php): solo engancha `DB::listen` cuando `$trackDbQueries === true`, clasifica sentencias (`CACHE SELECT`, `SELECT`, `INSERT`, `UPDATE`, etc.) sin acumular listeners globales residuales.
