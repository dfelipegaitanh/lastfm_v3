# `SyncWeeklyChartsV2` Command

Archivo fuente: [`app/Console/Commands/SyncWeeklyChartsV2.php`](../../app/Console/Commands/SyncWeeklyChartsV2.php)

## 1. Propósito

Comando Artisan que expone la firma `lastfm:sync-weekly-v2` como punto de entrada CLI para sincronizar los charts semanales de Last.fm mediante el pipeline bulk v2. Valida los parámetros de entrada, delega la ejecución a `SyncUserWeeklyChartsAction` y renderiza en consola el progreso semanal, el resumen final y la telemetría opcional.

## 2. Firmas y Métodos / Propiedades Públicas

- **Clase:** `final class SyncWeeklyChartsV2 extends Command` (`App\Console\Commands`)
- **Atributos de clase:**
  - `#[Signature('lastfm:sync-weekly-v2 {user?} {--limit=}')]`
  - `#[Description('Sync weekly charts from Last.fm using v2 bulk pipeline')]`
- **Propiedades públicas:** Ninguna declarada en la clase (hereda de `Illuminate\Console\Command`).

| Miembro | Visibilidad | Firma | Comportamiento |
| --- | --- | --- | --- |
| `handle` | `public` | `handle(SyncUserWeeklyChartsAction $syncAction, LastFmClient $client): int` | Resuelve `user` (argumento o default del cliente) y `--limit` (opción o `services.lastfm.top_songs`), valida ambos (`self::FAILURE` si son inválidos), ejecuta `$syncAction->execute(...)` con callback `onWeekProcessed` y `trackDbQueries` según `services.lastfm.show_logs`, imprime resumen y telemetría opcional, y retorna `self::SUCCESS`. |

### Métodos auxiliares (`private`)

- `getUser(LastFmClient $client): ?string`: toma el argumento `user` con `mb_trim` o recurre a `$client->getDefaultUser()`.
- `renderWeekResult(WeekSyncResultData $result): void`: despacha la salida en consola según `WeekSyncStatus` (`AlreadySynced`, `Empty`, `Failed`, `Synced`).
- `renderSyncedWeek(WeekSyncResultData $result, string $period): void`: imprime encabezado de semana (`$result->chart->id`, período y conteo) y tabla `borderless` (`Artist`, `Album`, `Track`, `Playcount`) usando `$track->toTableRow()`.
- `renderEmptyWeek(string $period): void`: muestra advertencia para semanas sin canciones.
- `renderFailedWeek(string $period, ?string $errorMessage): void`: muestra mensaje de error opcional y el período fallido.
- `renderTelemetry(SyncTelemetrySnapshotData $telemetry): void`: imprime conteos de llamadas API, hits de caché y consultas BD, además de tablas `borderless` para `dbQueriesByType` y `apiCallsByMethod`.
- `chartPeriod(LastFmChart $chart): string`: formatea `$chart->from` y `$chart->to` como `Y-m-d - Y-m-d`.

## 3. Dependencias

- **Actions:** `App\Actions\LastFm\SyncUserWeeklyChartsAction` (orquestación completa de la sincronización y métricas de resumen/telemetría).
- **Clients:** `App\Clients\LastFmClient` (`getDefaultUser()`).
- **DTOs / Enums:**
  - `App\Data\LastFm\WeekSyncResultData` (`status`, `chart`, `errorMessage`, `tracks`).
  - `App\Data\LastFm\WeekSyncStatus` (`AlreadySynced`, `Empty`, `Failed`, `Synced`).
  - `App\Data\LastFm\EnrichedWeeklyTrackData` (`toTableRow()`).
  - `App\Data\LastFm\SyncTelemetrySnapshotData` (`apiCalls`, `cacheHits`, `dbQueries`, `dbQueriesByType`, `apiCallsByMethod`).
- **Modelos:** `App\Models\LastFmChart` (`id`, `from`, `to`).
- **Laravel / Configuración:** `Illuminate\Console\Command`, `Illuminate\Console\Attributes\{Signature, Description}`, `config('services.lastfm.top_songs')`, `config('services.lastfm.show_logs', false)`, `collect()`.
- **Tablas BD:** Ninguna directa; el comando no ejecuta consultas ni escrituras en BD por cuenta propia.
- **Consumidores:** Consola Artisan (`php artisan lastfm:sync-weekly-v2 {user?} {--limit=}`) y cualquier scheduler/proceso que invoque esta firma.

## 4. Qué problema resuelve frente a v1

- **Desacopla la capa CLI del pipeline de negocio:** el comando queda reducido a validación de argumentos/opciones y formateo de salida en consola, delegando toda la lógica de sincronización bulk al caso de uso `SyncUserWeeklyChartsAction`.
- **Feedback incremental y tipado estricto:** recibe resultados semanales tipados (`WeekSyncResultData` + `WeekSyncStatus`) mediante el callback `onWeekProcessed`, separando claramente estados `AlreadySynced`, `Empty`, `Failed` y `Synced` sin acoplar el Action a la salida de Artisan.
- **Observabilidad integrada bajo demanda:** habilita el rastreo de consultas BD (`trackDbQueries: $showLogs`) y presenta telemetría estructurada (`SyncTelemetrySnapshotData`) de API, caché y BD por método/tipo cuando `services.lastfm.show_logs` está activo.
