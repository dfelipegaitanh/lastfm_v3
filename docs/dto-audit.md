# Auditoría de DTOs — `app/Data/LastFm`

> [!IMPORTANT]
> **Veredicto general:** Los 10 archivos en `app/Data/LastFm/` cumplen bien su rol técnico (inmutabilidad con `final readonly class`, cero arrays sueltos entre capas), pero **el naming tiene deuda semántica clara**:
> 1. Hay DTOs con prefijo `Weekly*` que en realidad representan conceptos genéricos de Last.fm.
> 2. Hay DTOs cuyo nombre no describe lo que realmente contienen (`DiscoveredChartsData` no contiene charts, sino perfil + ventanas).
> 3. Hay un `enum` (`WeekSyncStatus`) viviendo dentro de `app/Data/` cuando no es un DTO.
> 4. Hay redundancia de namespace (`App\Data\LastFm\LastFmUserProfileData`).

---

## 1. Mapa de Flujo (Origen → Consumo)

```mermaid
flowchart LR
    API["LastFmClient"] -->|getUserInfo| P["LastFmUserProfileData"]
    API -->|getWeeklyChartList| W["ChartWindowData"]
    API -->|getWeeklyTrackChart| E["WeeklyTrackEntryData"]
    API -->|getTrackInfo| M["TrackMetadataData"]

    P & W -->|DiscoverWeeklyChartsAction| D["DiscoveredChartsData"]
    E & M -->|TrackMetadataResolver / SyncAction| EN["EnrichedWeeklyTrackData"]
    EN -->|WeeklyChartCatalogWriter| DB[("SQLite / MySQL")]

    SyncAction["SyncUserWeeklyChartsAction"] -->|callback por semana| WR["WeekSyncResultData"]
    WR --> ST["WeekSyncStatus (enum)"]
    SyncAction -->|retorno final| SR["SyncRunSummaryData"]
    Telemetry["LastFmSyncTelemetry"] -->|snapshot| TS["SyncTelemetrySnapshotData"]
    SR --> TS
    WR & SR -->|render en consola| CMD["SyncWeeklyCharts"]
```

---

## 2. Análisis Individual de los 10 Artefactos

### 1. `LastFmUserProfileData`
- **Archivo:** [LastFmUserProfileData.php](file:///Users/felipegaitan/projects/laravel/lastfm_v3/app/Data/LastFm/LastFmUserProfileData.php)
- **Propósito real:** Representar el perfil mínimo de un usuario de Last.fm (`username` y `registeredAt`).
- **Dónde se instancia:** `LastFmClient::getUserInfo()` (vía `fromApi()`).
- **Dónde se consume:** `DiscoverWeeklyChartsAction` (para filtrar ventanas anteriores al registro), `SyncUserWeeklyChartsAction` (para pasar `registeredAt` al resumen), `SyncWeeklyCharts` (indirectamente vía summary).
- **Diagnóstico de naming:** **Redundante.** El namespace ya es `App\Data\LastFm`. Repetir `LastFm` en el nombre de la clase es ruido.
- **Nombre recomendado:** `UserProfileData` (en `App\Data\LastFm\UserProfileData`).

---

### 2. `ChartWindowData`
- **Archivo:** [ChartWindowData.php](file:///Users/felipegaitan/projects/laravel/lastfm_v3/app/Data/LastFm/ChartWindowData.php)
- **Propósito real:** Representar un rango de tiempo (`from`, `to` en unix timestamps) de un chart semanal de Last.fm, con helpers `isOnOrAfter()` y `periodLabel()`.
- **Dónde se instancia:** `LastFmClient::getWeeklyChartList()` (vía `fromApi()`).
- **Dónde se consume:** `DiscoverWeeklyChartsAction`, `SyncUserWeeklyChartsAction`.
- **Diagnóstico de naming:** **Aceptable, pero ligeramente impreciso.** En Last.fm esto viene de `user.getWeeklyChartList` y representa una ventana de tiempo (`from`/`to`), no un chart completo. `ChartWindowData` funciona bien, aunque `ChartPeriodData` o `TimeWindowData` sería más claro si mañana hay charts mensuales/anuales.
- **Nombre recomendado:** Mantener `ChartWindowData` (o `ChartPeriodData` si se generaliza fuera de semanas).

---

### 3. `DiscoveredChartsData`
- **Archivo:** [DiscoveredChartsData.php](file:///Users/felipegaitan/projects/laravel/lastfm_v3/app/Data/LastFm/DiscoveredChartsData.php)
- **Propósito real:** Empaquetar el resultado de `DiscoverWeeklyChartsAction`: el perfil del usuario (`LastFmUserProfileData`) + la colección de ventanas válidas (`Collection<int, ChartWindowData>`).
- **Dónde se instancia:** `DiscoverWeeklyChartsAction::execute()`.
- **Dónde se consume:** `SyncUserWeeklyChartsAction::execute()`.
- **Diagnóstico de naming:** **No corresponde a lo que contiene.** Se llama `DiscoveredChartsData`, pero **no contiene charts** (ni modelos `LastFmChart`, ni tracks). Contiene un perfil de usuario y ventanas de tiempo (`windows`) elegibles para sincronizar.
- **Nombre recomendado:** `ChartDiscoveryResultData` o `UserChartWindowsData`.

---

### 4. `WeeklyTrackEntryData`
- **Archivo:** [WeeklyTrackEntryData.php](file:///Users/felipegaitan/projects/laravel/lastfm_v3/app/Data/LastFm/WeeklyTrackEntryData.php)
- **Propósito real:** Representar una entrada cruda de canción en un ranking (`artist`, `artistMbid`, `track`, `trackMbid`, `playcount`, `rank`) con `lookupKey()`.
- **Dónde se instancia:** `LastFmClient::getWeeklyTrackChart()` (vía `fromApi()`).
- **Dónde se consume:** `SyncUserWeeklyChartsAction`, `TrackMetadataResolver`, `EnrichedWeeklyTrackData`, `WeeklyChartCatalogWriter`.
- **Diagnóstico de naming:** **Demasiado específico (`Weekly*`).** Ni un solo campo de esta clase tiene nada que ver con "semanal" (`artist`, `track`, `playcount`, `rank`). Si mañana consumes `user.getTopTracks` o un chart mensual/anual, el shape es idéntico, pero el nombre `WeeklyTrackEntryData` te ata artificialmente a lo semanal.
- **Nombre recomendado:** `ChartTrackEntryData` o `RankedTrackData`.

---

### 5. `TrackMetadataData`
- **Archivo:** [TrackMetadataData.php](file:///Users/felipegaitan/projects/laravel/lastfm_v3/app/Data/LastFm/TrackMetadataData.php)
- **Propósito real:** Representar la metadata enriquecida de un track (`album`, `albumMbid`, `tags`) obtenida de `track.getInfo`, con fallback `unknown()`.
- **Dónde se instancia:** `LastFmClient::getTrackInfo()`, `LastFmClient::getTrackInfoBatch()`, `TrackMetadataResolver`.
- **Dónde se consume:** `TrackMetadataResolver`, `EnrichedWeeklyTrackData`, `WeeklyChartCatalogWriter`.
- **Diagnóstico de naming:** **Correcto.** Es global, claro y describe exactamente lo que contiene.
- **Nombre recomendado:** Mantener `TrackMetadataData`.

---

### 6. `EnrichedWeeklyTrackData`
- **Archivo:** [EnrichedWeeklyTrackData.php](file:///Users/felipegaitan/projects/laravel/lastfm_v3/app/Data/LastFm/EnrichedWeeklyTrackData.php)
- **Propósito real:** Combinar `WeeklyTrackEntryData` + `TrackMetadataData` y ofrecer `toTableRow()` para la tabla de consola.
- **Dónde se instancia:** `SyncUserWeeklyChartsAction::enrichTracks()`.
- **Dónde se consume:** `WeekSyncResultData`, `WeeklyChartCatalogWriter`, `SyncWeeklyCharts` (llama a `toTableRow()`).
- **Diagnóstico de naming:** **Doble problema:**
  1. **Demasiado específico (`Weekly*`):** Igual que `WeeklyTrackEntryData`, no tiene nada de semanal.
  2. **Acoplamiento de presentación:** Tiene `toTableRow()` (pensado para `SyncWeeklyCharts` en consola) dentro de un DTO de dominio.
- **Nombre recomendado:** `EnrichedChartTrackData` (y mover el formateo de tabla a `SyncWeeklyCharts` o a un presenter si crece).

---

### 7. `WeekSyncStatus`
- **Archivo:** [WeekSyncStatus.php](file:///Users/felipegaitan/projects/laravel/lastfm_v3/app/Data/LastFm/WeekSyncStatus.php)
- **Propósito real:** Enum con los 4 estados posibles al procesar un chart (`AlreadySynced`, `Empty`, `Failed`, `Synced`).
- **Dónde se usa:** `SyncUserWeeklyChartsAction`, `WeekSyncResultData`, `SyncWeeklyCharts`.
- **Diagnóstico de naming y ubicación:**
  1. **Ubicación incorrecta:** Es un `enum`, no un DTO. No debería vivir en `app/Data/LastFm/`.
  2. **Demasiado específico (`Week*`):** Los estados `AlreadySynced`, `Empty`, `Failed`, `Synced` aplican a cualquier sincronización de chart, no solo semanal.
- **Nombre y ubicación recomendados:** `App\Enums\LastFm\ChartSyncStatus` (o `App\Enums\ChartSyncStatus`).

---

### 8. `WeekSyncResultData`
- **Archivo:** [WeekSyncResultData.php](file:///Users/felipegaitan/projects/laravel/lastfm_v3/app/Data/LastFm/WeekSyncResultData.php)
- **Propósito real:** Payload emitido por el callback `onWeekProcessed` en `SyncUserWeeklyChartsAction` con el `LastFmChart`, su `WeekSyncStatus`, los tracks enriquecidos y el `errorMessage` opcional.
- **Dónde se instancia:** `SyncUserWeeklyChartsAction`.
- **Dónde se consume:** `SyncWeeklyCharts` (para imprimir progreso y tabla en consola).
- **Diagnóstico de naming:** **Demasiado específico (`Week*`)** si se generaliza el sync, aunque hoy el comando y la acción son semanales. Si renombras `WeekSyncStatus` → `ChartSyncStatus`, este debería ir en sintonía.
- **Nombre recomendado:** `ChartSyncResultData`.

---

### 9. `SyncRunSummaryData`
- **Archivo:** [SyncRunSummaryData.php](file:///Users/felipegaitan/projects/laravel/lastfm_v3/app/Data/LastFm/SyncRunSummaryData.php)
- **Propósito real:** Resumen final de una ejecución completa de sincronización (`user`, `limit`, `registeredAt`, contadores de semanas, `elapsedSeconds`, `telemetry`).
- **Dónde se instancia:** `SyncUserWeeklyChartsAction::execute()`.
- **Dónde se consume:** `SyncWeeklyCharts` (para imprimir el resumen final).
- **Diagnóstico de naming:** **Bueno, aunque algo largo.** El término `SyncRunSummaryData` es preciso y global.
- **Nombre recomendado:** Mantener `SyncRunSummaryData`.

---

### 10. `SyncTelemetrySnapshotData`
- **Archivo:** [SyncTelemetrySnapshotData.php](file:///Users/felipegaitan/projects/laravel/lastfm_v3/app/Data/LastFm/SyncTelemetrySnapshotData.php)
- **Propósito real:** Foto inmutable de métricas de ejecución (`apiCalls`, `cacheHits`, `apiCallsByMethod`, `dbQueries`, `dbQueriesByType`).
- **Dónde se instancia:** `LastFmSyncTelemetry::snapshot()`.
- **Dónde se consume:** `SyncRunSummaryData`, `SyncWeeklyCharts`.
- **Diagnóstico de naming:** **Correcto.** Describe exactamente lo que es: un snapshot de telemetría de sync.
- **Nombre recomendado:** Mantener `SyncTelemetrySnapshotData`.

---

## 3. Resumen de Cambios Propuestos

| Actual | Problema | Propuesta |
| :--- | :--- | :--- |
| `LastFmUserProfileData` | Prefijo `LastFm` redundante con el namespace | `UserProfileData` |
| `DiscoveredChartsData` | No contiene charts, contiene perfil + ventanas | `ChartDiscoveryResultData` |
| `WeeklyTrackEntryData` | `Weekly*` innecesario; el shape es genérico | `ChartTrackEntryData` |
| `EnrichedWeeklyTrackData` | `Weekly*` innecesario + `toTableRow()` acoplado a CLI | `EnrichedChartTrackData` |
| `WeekSyncStatus` | Es un `enum` en `app/Data/` + `Week*` específico | `App\Enums\LastFm\ChartSyncStatus` |
| `WeekSyncResultData` | `Week*` específico si se generaliza | `ChartSyncResultData` |
| `ChartWindowData` | Aceptable | Mantener |
| `TrackMetadataData` | Correcto | Mantener |
| `SyncRunSummaryData` | Correcto | Mantener |
| `SyncTelemetrySnapshotData` | Correcto | Mantener |

> [!TIP]
> **Impacto si decides refactorizar:** Todos los DTOs son internos al backend (ninguno se expone a Inertia ni a Wayfinder). El impacto se limita a **7 archivos en `app/`** y **3-4 archivos de tests en `tests/Feature/LastFm/`**.
