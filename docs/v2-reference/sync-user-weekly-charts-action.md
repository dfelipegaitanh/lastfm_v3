# `SyncUserWeeklyChartsAction` (`app/Actions/LastFm/SyncUserWeeklyChartsAction.php`)

## 1. Propósito

Orquestador principal del pipeline v2 de sincronización semanal de Last.fm para un usuario y límite (`$limit`) dados. Descubre las ventanas semanales elegibles, omite semanas ya sincronizadas, resuelve metadatos en lote, persiste los charts de forma tolerante a fallos por semana y devuelve un resumen tipado con telemetría de la ejecución.

## 2. Firmas y Métodos / Propiedades Públicas

- **Clase:** `App\Actions\LastFm\SyncUserWeeklyChartsAction` (`final`, `declare(strict_types=1);`)
- **Propiedades públicas:** Ninguna (`$client` y `$discoverCharts` son `private readonly`).
- **Constructor:**
  ```php
  public function __construct(
      private readonly LastFmClient $client,
      private readonly DiscoverWeeklyChartsAction $discoverCharts,
  )
  ```
- **Método público:**
  ```php
  /**
   * @param  ?Closure(WeekSyncResultData): void  $onWeekProcessed
   */
  public function execute(
      string $user,
      int $limit,
      ?Closure $onWeekProcessed = null,
      bool $trackDbQueries = false,
  ): SyncRunSummaryData
  ```
  - Ejecuta `DiscoverWeeklyChartsAction::execute($user)` y precarga `LastFmChart::existingCharts($user, $limit)`.
  - Por cada ventana, emite un `WeekSyncResultData` al callback `$onWeekProcessed` (si no es `null`) con estado `WeekSyncStatus::AlreadySynced`, `Empty`, `Synced` o `Failed`.
  - Garantiza `$telemetry->stop()` en bloque `finally` y retorna `SyncRunSummaryData` con contadores (`syncedCount`, `skippedCount`, `emptyCount`, `failedCount`), `elapsedSeconds` y `telemetry`.

## 3. Dependencias

- **Actions y Cliente HTTP:**
  - `App\Actions\LastFm\DiscoverWeeklyChartsAction`
  - `App\Clients\LastFmClient` (`fetchWeeklyTrackEntries`)
- **Servicios (instanciados frescos por cada `execute()`):**
  - `App\Services\LastFm\LastFmSyncTelemetry` (`start`, `stop`, `snapshot`)
  - `App\Services\LastFm\TrackMetadataResolver` (`resolveBatch`)
  - `App\Services\LastFm\WeeklyChartCatalogWriter` (`write`)
- **DTOs y Enum:**
  - `App\Data\LastFm\SyncRunSummaryData`
  - `App\Data\LastFm\WeekSyncResultData`
  - `App\Data\LastFm\WeekSyncStatus` (`AlreadySynced`, `Empty`, `Synced`, `Failed`)
- **Modelos y tablas:**
  - `App\Models\LastFmChart` (`existingCharts`, `forChart`, `markAsSynced`, propiedades `synced`, `id`) → tabla `last_fm_charts` (el resto de tablas de catálogo/playcounts se operan indirectamente vía `TrackMetadataResolver` y `WeeklyChartCatalogWriter`).
- **Facades y utilidades:**
  - `Illuminate\Support\Facades\Log` (`Log::error` en fallos por semana)
  - `Illuminate\Support\Collection`, `Closure`, `Throwable`, `microtime`
- **Consumidores:**
  - Según `.agents/brain/domain-truth.md`, es consumida por el comando Artisan v2 `App\Console\Commands\SyncWeeklyChartsV2` (`php artisan lastfm:sync-weekly-v2`). *(No se inspeccionaron otros archivos PHP fuera de `SyncUserWeeklyChartsAction.php` por restricción de alcance).*

## 4. Qué problema resuelve frente a v1

- **Desacoplamiento de la capa CLI:** en v1 (`LastFmSyncWeekly`), el ciclo por semana, la gestión de errores y el reporte vivían acoplados al comando Artisan; aquí el flujo se aísla en una Action reutilizable que reporta progreso mediante el hook `$onWeekProcessed` y retorna `SyncRunSummaryData`.
- **Cero estado `static` entre corridas:** frente a los mapas estáticos en memoria de `PersistWeeklyChartAction` (v1), cada invocación de `execute()` crea instancias nuevas de `LastFmSyncTelemetry`, `TrackMetadataResolver` y `WeeklyChartCatalogWriter`, evitando contaminación entre ejecuciones y tests.
- **Coordinación batch y telemetría segura:** integra resolución concurrente en lote (`resolveBatch`) y escritura set-based (`write`) manteniendo aislamiento de fallos por semana (`try/catch (Throwable)`) y cierre garantizado de métricas (`try/finally` con `$telemetry->stop()`).
