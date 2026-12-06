# Diferencias Completas: `v1` (Legacy) vs `v2` (Nueva Arquitectura)

Este documento compara cara a cara la implementación original **v1** (`php artisan lastfm:sync-weekly`, conservada intacta en esta rama) frente a la nueva arquitectura **v2** (`php artisan lastfm:sync-weekly-v2`), consolidando **todas las diferencias de diseño, los fallos de v1 y cómo los resuelve v2**.

---

## 1. Comparativa Directa (`v1` vs `v2`)

| Dimensión | `v1` Legacy (`lastfm:sync-weekly`) | `v2` Nueva Arquitectura (`lastfm:sync-weekly-v2`) |
| :--- | :--- | :--- |
| **Entrada CLI** | `LastFmSyncWeekly` (`handle(): void`, siempre retorna `0`) | `SyncWeeklyChartsV2` (`handle(): int`, retorna `SUCCESS` o `FAILURE` si falta usuario o `--limit <= 0`) |
| **Orquestación** | Lógica mezclada dentro del comando Artisan | Desacoplada en `DiscoverWeeklyChartsAction` + `SyncUserWeeklyChartsAction` (reutilizable desde Jobs/Controllers) |
| **Contrato de datos** | Arrays asociativos crudos de 9 llaves | 9 DTOs `final readonly` + enum `WeekSyncStatus` (`app/Data/LastFm/`) |
| **Llamadas HTTP (`track.getinfo`)** | Secuenciales 1x1 en loop (`FetchWeeklyTracksAction`), sin memoización | Resolución en 3 niveles (`TrackMetadataResolver`: memoria de corrida → batch BD → `Http::pool()` concurrente solo para tracks nuevos) |
| **Escritura en BD** | $O(N)$ queries: `firstOrCreate` 1x1 por artista, álbum, track y tag | Set-based $O(1)$ (`WeeklyChartCatalogWriter`): `insertOrIgnore` + 1 `SELECT` por entidad + 1 `upsert()` deduplicado |
| **Identidad de álbum/track** | `firstOrCreate` incluye `mbid` en `WHERE` (duplicados si cambia `mbid`) | Nunca busca por `mbid`; identidad por `(artist_id, name)` y `(artist_id, album_id, name)` + `UNIQUE` reales en migración `2026_12_04_000001` |
| **Atomicidad** | Sin `DB::transaction()`; deja registros a medias si falla a mitad | Todo `write()` + `markAsSynced()` dentro de una sola `DB::transaction()` |
| **Estado en memoria** | 5 mapas `private static` en `PersistWeeklyChartAction` + `static $callLog` en `LastFmClient` | **Cero `static` mutable**; todo estado y telemetría viven por instancia/corrida |
| **Caché de API** | `lfm.<md5(serialize)>` con bug en `cache: false` (escribe igual tras `forget`) | `lastfm:v2:<method>:<sha256(json_ordenado)>`; `cache: false` **nunca lee ni escribe** caché |
| **Manejo de errores API** | `retry(2, 200)` lanza `RequestException` antes del `if`; errores HTTP `200` (`{"error": ...}`) se guardan como `[]` en caché | `LastFmApiException` tipada (sin `api_key` en contexto); detecta errores HTTP `200` y **no los cachea** |
| **Telemetría** | `DB::listen()` acumulativo con backticks MySQL (``'`cache`'``) | `LastFmSyncTelemetry` con flag `$active` y limpieza por corrida |
| **Benchmark real (`svigle`, `--limit=5`, 2 min)** | `85` semanas (`425` playcounts, `238` tracks) | **`106` semanas** (+24.7%, `530` playcounts, `294` tracks); skip de 106 semanas en **3 s** |

---

## 2. Flujo Comparado

```mermaid
flowchart LR
    subgraph V1["v1 Legacy (Secuencial + N+1 + static)"]
        C1["LastFmSyncWeekly\n(CLI + lógica + SQL log)"] --> F1["FetchWeeklyTracksAction\n(arrays crudos + HTTP 1x1)"]
        F1 --> P1["PersistWeeklyChartAction\n(static maps + firstOrCreate 1x1\ncon mbid en WHERE)"]
        P1 --> M1["markAsSynced()\n(sin transacción)"]
    end

    subgraph V2["v2 Nueva (Desacoplada + 3 Niveles + Set-Based)"]
        C2["SyncWeeklyChartsV2\n(solo CLI + exit codes)"] --> O2["SyncUserWeeklyChartsAction\n(orquestador puro)"]
        O2 --> D2["DiscoverWeeklyChartsAction\n(chartlist cache: false)"]
        O2 --> R2["TrackMetadataResolver\n1. Memoria -> 2. Batch BD -> 3. Http::pool()"]
        R2 --> W2["WeeklyChartCatalogWriter\n(DB::transaction O(1) bulk + synced)"]
    end
```

---

## 3. Fallos de `v1` vs Cómo los Resuelve `v2`

### A. Comando y Orquestación (`LastFmSyncWeekly` → `SyncWeeklyChartsV2` + Actions)
1. **Exit code falso (`0`):** `v1` retorna `void` aunque falte el usuario; `v2` retorna `self::FAILURE` si falta `{user}` o `--limit <= 0`.
2. **Comparación de fechas como strings:** `v1` evalúa `$chart['to'] >= $registered` con strings crudos y sin validar si `registered` llega `null`; `v2` castea a `int` en `LastFmUserProfileData` y `ChartWindowData::isOnOrAfter(int)`.
3. **Listener `DB::listen()` fugado:** `v1` registra `DB::listen()` en cada corrida sin desactivarlo y solo reconoce tablas con backticks MySQL (``'`cache`'``); `v2` encapsula esto en `LastFmSyncTelemetry` con bandera `$active`.
4. **Acoplamiento total:** `v1` mezcla CLI, lógica de negocio, llamadas HTTP y renderizado en una sola clase; `v2` separa entrada CLI (`SyncWeeklyChartsV2`), descubrimiento (`DiscoverWeeklyChartsAction`) y orquestación (`SyncUserWeeklyChartsAction`).

### B. Lectura y Enriquecimiento (`FetchWeeklyTracksAction` → `TrackMetadataResolver` + `LastFmClient` v2)
1. **N+1 HTTP por canción:** `v1` llama `LastFm::getTrackInfo()` secuencialmente para cada track de cada semana, incluso si esa canción ya se consultó en semanas anteriores o ya existe en BD; `v2` resuelve primero en memoria de corrida, luego en **1 query batch** contra `last_fm_tracks`, y solo envía los desconocidos en paralelo con `Http::pool()`.
2. **Arrays mágicos sin contrato:** `v1` pasa arrays de 9 llaves sin tipar; `v2` tipa todo en `WeeklyTrackEntryData`, `TrackMetadataData` y `EnrichedWeeklyTrackData`.
3. **Quirks de Last.fm sin blindar:**
   - `v1` usa `($track['@attr']['rank'] ?? 0) <= $limit`, dejando pasar tracks sin ranking válido (`0 <= limit`); `v2` exige `rank >= 1 && rank <= $limit`.
   - `v1` falla si Last.fm devuelve un único objeto asociativo en vez de lista cuando hay 1 track o 1 tag; `v2` normaliza objeto único y lista en los DTOs y en `LastFmClient`.

### C. Persistencia e Integridad (`PersistWeeklyChartAction` → `WeeklyChartCatalogWriter` + Migración)
1. **Estado `static` global:** `v1` guarda 5 mapas `private static` (`$artistIdMap`, `$albumIdMap`, `$trackIdMap`, `$tagIdMap`, `$trackTagsSyncedMap`) que sobreviven entre ejecuciones/tests/queues; `v2` no tiene ninguna propiedad `static` mutable.
2. **Bug de duplicación por `mbid`:** `v1` pasa `'mbid'` en el primer parámetro (`WHERE`) de `LastFmAlbum::firstOrCreate` y `LastFmTrack::firstOrCreate`. Si Last.fm cambia o devuelve `mbid` vacío entre semanas, intenta duplicar registros (en prueba real detonó `Duplicate entry '69-173-Read My Mind'`); `v2` resuelve únicamente por `(artist_id, name)` y `(artist_id, album_id, name)` respaldado por índices `UNIQUE` reales (`2026_12_04_000001_upgrade_last_fm_catalog_indexes`).
3. **N+1 en BD y falta de atomicidad:** `v1` ejecuta `firstOrCreate` 1x1 dentro del `each()` y marca `synced = true` fuera de transacción; `v2` hace `insertOrIgnore` + `SELECT` en bloque y ejecuta todo junto con `upsert` deduplicado y `markAsSynced()` dentro de `DB::transaction()`.
4. **Bug de tags vacíos:** en `v1`, si la primera aparición de un track trae `tags = []`, igual marca `$trackTagsSyncedMap[$id] = true` y nunca más sincroniza sus tags; `v2` solo marca el track como sincronizado de tags cuando efectivamente trae tags para asociar.

### D. Cliente, Provider y Modelos (estado original de `v1` vs fixes compartidos en `feat/lastfm-sync-v2`)
1. **`LastFmServiceProvider`:** en `v1` importaba `App\Services\LastFmClient` (inexistente), dejando el singleton muerto; ya corregido a `App\Clients\LastFmClient`.
2. **`LastFmClient` (`cache: false` y errores HTTP 200):** los métodos v1 heredan el bug donde `cache: false` hace `Cache::forget()` y vuelve a escribir con `Cache::rememberForever()`, y donde errores JSON en HTTP `200` se cachean como `[]`. La capa v2 usa `lastfm:v2:*`, respeta `cache: false` sin leer ni escribir caché, y lanza `LastFmApiException` ante errores HTTP o JSON `200` sin cachear el fallo.
3. **Modelos `LastFm*`:** en `v1` `LastFmChart::tracks()` tenía `hasManyThrough` roto y omitía cast `'synced' => 'boolean'`; `LastFmTrackPlaycounts` usaba `HasOne` en vez de `BelongsTo` y omitía `last_fm_chart_id` en `#[Fillable]`; `LastFmTrack::byArtistName()` tenía firma `#[Scope]` rota (faltaba `Builder $query`) y `LastFmTrack`/`LastFmAlbum` omitían FKs explícitas en `belongsTo`. Todos quedaron corregidos de forma retrocompatible.

---

## 4. Referencias Cruzadas
- Arquitectura técnica v2 (detalle por componente): [lastfm-sync-v2-arquitectura-tecnica.md](file:///Users/felipegaitan/projects/laravel/lastfm_v3/docs/lastfm-sync-v2-arquitectura-tecnica.md)
- Referencia v1 archivo por archivo: [docs/v1-reference/integracion.md](file:///Users/felipegaitan/projects/laravel/lastfm_v3/docs/v1-reference/integracion.md)
- Referencia v2 archivo por archivo: [docs/v2-reference/integracion.md](file:///Users/felipegaitan/projects/laravel/lastfm_v3/docs/v2-reference/integracion.md)
