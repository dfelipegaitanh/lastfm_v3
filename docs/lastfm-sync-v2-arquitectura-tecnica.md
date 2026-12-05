# Arquitectura Técnica: `lastfm:sync-weekly` (v1) vs `lastfm:sync-weekly-v2` (v2)

Este documento mapea **qué corresponde a qué** entre la versión original (`v1`) y la nueva arquitectura (`v2`), qué se mantuvo intacto, qué se mejoró y cómo fluyen los datos.

---

## 1. Flujo Comparado (v1 vs v2)

```mermaid
flowchart LR
    subgraph V1["Pipeline v1 (Intacto - Secuencial + N+1)"]
        A1["LastFmSyncWeekly"] --> B1["FetchWeeklyTracksAction\n(arrays crudos)"]
        B1 --> C1["Loop 1x1:\ntrack.getinfo por cada track\n(aunque ya exista en BD)"]
        C1 --> D1["PersistWeeklyChartAction\n(mapas static + firstOrCreate 1x1\ncon mbid en WHERE)"]
        D1 --> E1["markAsSynced()\n(fuera de transacción)"]
    end

    subgraph V2["Pipeline v2 (Nuevo - Set-Based + Paralelo)"]
        A2["SyncWeeklyChartsV2\n(solo CLI + validación)"] --> B2["SyncUserWeeklyChartsAction\n(orquestador desacoplado)"]
        B2 --> C2["DiscoverWeeklyChartsAction\n(user.getinfo + chartlist sin caché)"]
        B2 --> D2["TrackMetadataResolver (3 niveles)\n1. Memoria corrida\n2. Batch SELECT BD local\n3. Http::pool() solo misses"]
        D2 --> E2["WeeklyChartCatalogWriter\n(DB::transaction O(1) bulk\ninsertOrIgnore + upsert + synced)"]
    end
```

---

## 2. Mapa de Equivalencias: Código Viejo vs Código Nuevo

| Responsabilidad | Versión Original (`v1`, intacta) | Nueva Arquitectura (`v2`) | Estado |
| :--- | :--- | :--- | :--- |
| **Comando Artisan** | `app/Console/Commands/LastFmSyncWeekly.php` (`lastfm:sync-weekly`) | `app/Console/Commands/SyncWeeklyChartsV2.php` (`lastfm:sync-weekly-v2`) | Coexisten en paralelo |
| **Descubrimiento de semanas** | Inline dentro de `LastFmSyncWeekly::handle()` | `app/Actions/LastFm/DiscoverWeeklyChartsAction.php` | Extraído a Action dedicada |
| **Orquestación del lote** | Inline dentro de `LastFmSyncWeekly::handle()` | `app/Actions/LastFm/SyncUserWeeklyChartsAction.php` | Desacoplado de CLI |
| **Lectura y enriquecimiento** | `app/Actions/LastFm/FetchWeeklyTracksAction.php` | `LastFmClient::fetchWeeklyTrackEntries()` + `app/Services/LastFm/TrackMetadataResolver.php` | Reemplazado por DTOs + 3 niveles |
| **Persistencia en BD** | `app/Actions/LastFm/PersistWeeklyChartAction.php` | `app/Services/LastFm/WeeklyChartCatalogWriter.php` | Reemplazado por bulk O(1) |
| **Telemetría (API + SQL)** | `$this->dbQueries` + `LastFmClient::$callLog` (static) | `app/Services/LastFm/LastFmSyncTelemetry.php` + contadores por instancia | Sin estado `static` |
| **Contrato de datos** | Arrays asociativos crudos (9 llaves sin tipar) | 9 DTOs `final readonly` + `WeekSyncStatus` enum en `app/Data/LastFm/` | Tipado estricto PHP 8.3+ |
| **Errores de API** | `Exception` genérica / `RequestException` | `app/Exceptions/LastFmApiException.php` (sin `api_key` en contexto) | Tipado + detecta HTTP 200 error |
| **Cliente HTTP + Caché** | `app/Clients/LastFmClient.php` (`lfm.*`) | `app/Clients/LastFmClient.php` (conserva `lfm.*` + agrega capa `lastfm:v2:*`) | Extendido sin romper v1 |
| **Modelos y Migraciones** | 6 modelos `LastFm*` + migraciones base | Correcciones retrocompatibles + `2026_12_04_000001_upgrade_last_fm_catalog_indexes.php` | Aditivo |

> **Qué NO se eliminó ni modificó:** `LastFmSyncWeekly.php`, `FetchWeeklyTracksAction.php`, `PersistWeeklyChartAction.php`, todas las migraciones previas y los 42 tests existentes siguen exactamente igual.

---

## 3. Resolución en 3 Niveles (`TrackMetadataResolver`)

En `v1`, si escuchaste *"Creep"* en 50 semanas distintas, `FetchWeeklyTracksAction` llamaba 50 veces a `getTrackInfo()` (si no estaba en caché) y luego `PersistWeeklyChartAction` hacía `firstOrCreate` en BD cada vez.

En `v2`, `TrackMetadataResolver::resolveBatch()` resuelve cada `(artist, track)` en este orden:

```mermaid
flowchart TD
    T["Batch de tracks de la semana\n(WeeklyTrackEntryData)"] --> L1{"¿En memoria de\nesta corrida?"}
    L1 -- "Sí" --> OK["Reutiliza TrackMetadataData\n(0 SQL, 0 HTTP)"]
    L1 -- "No" --> L2{"¿Ya existe en BD\n(1 SELECT batch)?"}
    L2 -- "Sí" --> OK2["Carga album + tags de BD\ny guarda en memoria"]
    L2 -- "No (track nuevo)" --> L3["LastFmClient::fetchTrackMetadataBatch()\n1. Chequea caché lastfm:v2:*\n2. Solo misses van en Http::pool() paralelo"]
    L3 --> OK3["Guarda en caché lastfm:v2:*\ny en memoria"]
```

---

## 4. Mejoras Técnicas Puntuales (Problema v1 → Solución v2)

| Área | Problema en `v1` | Solución en `v2` |
| :--- | :--- | :--- |
| **Escritura en BD** | `firstOrCreate` uno por uno dentro de un `each()` ($O(N)$ queries por semana). | **Set-based $O(1)$:** `insertOrIgnore` + 1 `SELECT` por entidad (`artists`, `albums`, `tracks`, `tags`), `insertOrIgnore` batch en pivot y 1 `upsert()` en playcounts. |
| **Duplicados por `mbid`** | `firstOrCreate` metía `mbid` en el `WHERE`. Si Last.fm cambiaba o vaciaba el `mbid`, intentaba duplicar el track (causó `Duplicate entry '69-173-Read My Mind'` en prueba real). | `WeeklyChartCatalogWriter` solo busca/deduplica por `(artist_id, name)` y `(artist_id, album_id, name)` respaldado por `UNIQUE` reales en BD. |
| **Atomicidad** | `PersistWeeklyChartAction` y `$chart->markAsSynced()` corrían sin `DB::transaction()`. | Todo `write()` + `markAsSynced()` vive dentro de una sola `DB::transaction()`. |
| **Estado `static`** | 5 mapas `private static` en `PersistWeeklyChartAction` y `$callLog` `static` en `LastFmClient` (ensucian tests y procesos largos). | **Cero `static` mutable** en toda la capa v2; cada corrida crea instancias limpias. |
| **Caché `cache: false`** | `LastFmClient::resolve()` hacía `Cache::forget()` y luego `Cache::rememberForever()` (seguía escribiendo en caché). | En v2, `cache: false` (`user.getweeklychartlist`) **nunca lee ni escribe** en caché. |
| **Prefijo de caché** | Clave legacy `lfm.<md5(method+serialize)>`. | Clave aislada `lastfm:v2:<method>:<sha256(json_ordenado)>`. |
| **Errores HTTP 200** | Last.fm devuelve HTTP `200` con `{"error": 6, "message": "..."}` y v1 lo ignoraba como vacío. | v2 detecta `'error'` en JSON, lanza `LastFmApiException` y **no cachea** el fallo. |
| **Quirks JSON y tipos** | `to >= registered` comparaba strings; `rank ?? 0 <= limit` colaba tracks sin rank; single-object rompía `map()`. | `ChartWindowData::isOnOrAfter(int)`, `rank >= 1 && rank <= limit`, y normalización de objeto único vs lista en los DTOs. |
| **ServiceProvider y Modelos** | `LastFmServiceProvider` importaba `App\Services\LastFmClient` (inexistente); `LastFmChart::tracks()` tenía `hasManyThrough` roto y le faltaba cast `boolean` a `synced`; `LastFmTrackPlaycounts` usaba `HasOne` sin `last_fm_chart_id` fillable. | Singleton corregido en `LastFmServiceProvider`; relaciones `BelongsTo`/`BelongsToMany`, FKs explícitas, `synced => boolean` y scope `byArtistName(Builder $query, ...)` corregidos manteniendo retrocompatibilidad. |
| **Exit code CLI** | `LastFmSyncWeekly` retornaba `void` (código `0`) aunque faltara el usuario. | `SyncWeeklyChartsV2` retorna `self::FAILURE` si falta usuario o `--limit <= 0`. |

---

## 5. Resultado Medido en Vivo (`svigle`, `--limit=5`, 2 minutos desde cero)

| Métrica | `lastfm:sync-weekly` (v1) | `lastfm:sync-weekly-v2` (v2) |
| :--- | :--- | :--- |
| **Semanas sincronizadas en 2 min** | `85` semanas | **`106` semanas** (+24.7%) |
| **Playcounts / Tracks guardados** | `425` / `238` | **`530` / `294`** |
| **Re-ejecución sobre 106 semanas ya synced** | — | **`3` segundos** para saltarlas todas y seguir en la #108 |
| **Suite Pest (`php artisan test`)** | `42` tests existentes | **`84` tests (`615` assertions)** — 42 v1 intactos + 42 nuevos v2 |
