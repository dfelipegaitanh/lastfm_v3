# Arquitectura Técnica: `lastfm:sync-weekly`

Este documento describe la arquitectura completa de sincronización semanal de **LastFM v3**: cómo se orquestan las capas, cómo fluyen los datos y qué garantías técnicas ofrece cada componente.

---

## 1. Flujo General de la Arquitectura

```mermaid
flowchart LR
    subgraph Sync["Pipeline Set-Based + Paralelo"]
        A["SyncWeeklyCharts\n(CLI + validación)"] --> B["SyncUserWeeklyChartsAction\n(orquestador desacoplado)"]
        B --> C["DiscoverWeeklyChartsAction\n(user.getinfo + chartlist sin caché)"]
        B --> D["TrackMetadataResolver (3 niveles)\n1. Memoria corrida\n2. Batch SELECT BD local\n3. Http::pool() solo misses"]
        D --> E["WeeklyChartCatalogWriter\n(DB::transaction O(1) bulk\ninsertOrIgnore + upsert + synced)"]
    end
```

---

## 2. Mapa de Componentes

| Responsabilidad | Archivo / Implementación | Rol |
| :--- | :--- | :--- |
| **Comando Artisan** | `app/Console/Commands/SyncWeeklyCharts.php` (`lastfm:sync-weekly`) | Entrada CLI, validación de parámetros y renderizado |
| **Descubrimiento de semanas** | `app/Actions/LastFm/DiscoverWeeklyChartsAction.php` | Obtiene perfil + ventanas semanales filtradas por registro |
| **Orquestación del lote** | `app/Actions/LastFm/SyncUserWeeklyChartsAction.php` | Ejecuta corrida por semana desacoplada de CLI |
| **Resolución de metadatos** | `LastFmClient::fetchWeeklyTrackEntries()` + `app/Services/LastFm/TrackMetadataResolver.php` | DTOs tipados + resolución en 3 niveles |
| **Persistencia en BD** | `app/Services/LastFm/WeeklyChartCatalogWriter.php` | Escritura bulk `O(1)` dentro de `DB::transaction()` |
| **Telemetría (API + SQL)** | `app/Services/LastFm/LastFmSyncTelemetry.php` + contadores por instancia en `LastFmClient` | Cero estado `static` |
| **Contrato de datos** | 9 DTOs `final readonly` + `WeekSyncStatus` enum en `app/Data/LastFm/` | Tipado estricto PHP 8.3+ |
| **Errores de API** | `app/Exceptions/LastFmApiException.php` (sin `api_key` en contexto) | Tipado + detecta error JSON en HTTP 200 |
| **Cliente HTTP + Caché** | `app/Clients/LastFmClient.php` (`lastfm:*`) | Caché SHA-256 determinista + `Http::pool()` |
| **Modelos y Migraciones** | 6 modelos `LastFm*` + `2026_12_04_000001_upgrade_last_fm_catalog_indexes.php` | Índices `UNIQUE` reales sin `mbid` en criterio |

---

## 3. Resolución en 3 Niveles (`TrackMetadataResolver`)

`TrackMetadataResolver::resolveBatch()` resuelve cada `(artist, track)` en este orden para evitar consultas redundantes:

```mermaid
flowchart TD
    T["Batch de tracks de la semana\n(WeeklyTrackEntryData)"] --> L1{"¿En memoria de\nesta corrida?"}
    L1 -- "Sí" --> OK["Reutiliza TrackMetadataData\n(0 SQL, 0 HTTP)"]
    L1 -- "No" --> L2{"¿Ya existe en BD\n(1 SELECT batch)?"}
    L2 -- "Sí" --> OK2["Carga album + tags de BD\ny guarda en memoria"]
    L2 -- "No (track nuevo)" --> L3["LastFmClient::fetchTrackMetadataBatch()\n1. Chequea caché lastfm:*\n2. Solo misses van en Http::pool() paralelo"]
    L3 --> OK3["Guarda en caché lastfm:*\ny en memoria"]
```

---

## 4. Garantías Técnicas Clave

| Área | Garantía implementada |
| :--- | :--- |
| **Escritura en BD** | **Set-based $O(1)$:** `insertOrIgnore` + 1 `SELECT` por entidad (`artists`, `albums`, `tracks`, `tags`), `insertOrIgnore` batch en pivot y 1 `upsert()` en playcounts. |
| **Duplicados por `mbid`** | `WeeklyChartCatalogWriter` solo busca y deduplica por `(artist_id, name)` y `(artist_id, album_id, name)` respaldado por índices `UNIQUE` reales en BD. |
| **Atomicidad** | Todo `write()` + `markAsSynced()` vive dentro de una sola `DB::transaction()`. |
| **Sin estado `static`** | **Cero `static` mutable** en toda la capa de sync; cada corrida crea instancias limpias. |
| **Caché `cache: false`** | Con `cache: false` (`user.getweeklychartlist`) `LastFmClient` **nunca lee ni escribe** en caché. |
| **Prefijo de caché** | Clave determinista `lastfm:<method>:<sha256(json_ordenado)>`. |
| **Errores HTTP 200** | Detecta `'error'` en JSON, lanza `LastFmApiException` y **no cachea** el fallo. |
| **Quirks JSON y tipos** | `ChartWindowData::isOnOrAfter(int)`, `rank >= 1 && rank <= limit`, y normalización de objeto único vs lista en los DTOs. |
| **ServiceProvider y Modelos** | Singleton registrado en `LastFmServiceProvider`; relaciones `BelongsTo`/`BelongsToMany`, FKs explícitas, `synced => boolean` y scope `byArtistName(Builder $query, ...)`. |
| **Exit code CLI** | `SyncWeeklyCharts` retorna `self::FAILURE` si falta usuario o `--limit <= 0`. |

---

## 5. Rendimiento Medido (`svigle`, `--limit=5`, 2 minutos desde cero)

| Métrica | Resultado |
| :--- | :--- |
| **Semanas sincronizadas en 2 min** | **`106` semanas** |
| **Playcounts / Tracks guardados** | **`530` / `294`** |
| **Re-ejecución sobre 106 semanas ya synced** | **`3` segundos** para saltarlas todas y continuar en la #108 |
| **Suite Pest (`php artisan test`)** | **`60` tests (`480` assertions)** — Unit + Feature + Browser |
