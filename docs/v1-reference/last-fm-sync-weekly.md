# `LastFmSyncWeekly`

Archivo fuente: [`app/Console/Commands/LastFmSyncWeekly.php`](../../app/Console/Commands/LastFmSyncWeekly.php)

## 1. Propósito

Comando Artisan (`lastfm:sync-weekly`) que orquesta la sincronización semanal de tracks escuchados en Last.fm para un usuario y un límite de canciones (`--limit`), evitando reprocesar semanas ya sincronizadas y persistiendo cada chart semanal junto con sus estadísticas en consola.

## 2. Firmas y Métodos / Propiedades Públicas

### Declaración y atributos de consola

- **Clase:** `final class LastFmSyncWeekly extends Command` (`namespace App\Console\Commands`)
- **Atributo `Signature`:** `#[Signature('lastfm:sync-weekly {user?} {--limit=}')]`
- **Atributo `Description`:** `#[Description('Sync weekly data from Last.fm')]`

### Propiedades públicas

La clase no declara propiedades públicas propias (únicamente `private array $dbQueries = []`).

### Métodos públicos

| Firma | Descripción |
| :--- | :--- |
| `public function handle(): void` | Resuelve `user` (`argument('user')` o `LastFm::getDefaultUser()`) y `limit` (`(int) (option('limit') ?? config('services.lastfm.top_songs'))`), obtiene la lista semanal de charts posteriores al registro del usuario, omite semanas ya sincronizadas, ejecuta `FetchWeeklyTracksAction` y `PersistWeeklyChartAction`, marca el chart como sincronizado y muestra estadísticas y tiempo total. |

*(Métodos auxiliares internos `private`: `activateQueryLog(): void`, `chartPeriod(LastFmChart $chart): string`, `renderLogStats(): void`, `renderWeeklyStats(LastFmChart $lastFmChart, Collection $weeklyTrackList): void`.)*

## 3. Dependencias

- **Actions:**
  - `App\Actions\LastFm\FetchWeeklyTracksAction::run($user, $limit, $lastFmChart)`
  - `App\Actions\LastFm\PersistWeeklyChartAction::run($lastFmChart, $weeklyTrackList)`
- **Facades y Configuración:**
  - `App\Facades\LastFm` (`getDefaultUser`, `getUserInfo`, `getWeeklyChartList`)
  - `Illuminate\Support\Facades\DB` (`DB::listen` cuando `config('services.lastfm.show_logs')` es verdadero)
  - `Illuminate\Support\Facades\Log` (`Log::error` ante excepciones en `FetchWeeklyTracksAction`)
  - Claves de configuración: `services.lastfm.top_songs` y `services.lastfm.show_logs`
- **Modelos y Clientes:**
  - `App\Models\LastFmChart` (`existingCharts`, `forChart`, `markAsSynced`, atributos `id`, `synced`, `from`, `to`)
  - `App\Clients\LastFmClient` (`getCallLog`, `getCallCount`)
- **Base / Utilidades:** `Illuminate\Console\Command`, `Illuminate\Console\Attributes\Signature`, `Illuminate\Console\Attributes\Description`, `Illuminate\Support\Collection`, `Exception`
- **Tablas:**
  - Tabla asociada al modelo `LastFmChart` (leída y actualizada vía métodos del modelo)
  - Tabla `` `cache` `` (detectada en el listener SQL dentro de `activateQueryLog()`)
- **Consumidores:** Se ejecuta vía Artisan CLI (`php artisan lastfm:sync-weekly {user?} {--limit=}`).

## 4. Qué problema resuelve / mejoras

- **Sincronización incremental e idempotente:** Filtra las semanas anteriores a la fecha de registro (`$chart['to'] >= $registered`), precarga los registros existentes con `LastFmChart::existingCharts($user, $limit)` y salta cualquier semana con `synced` activo.
- **Tolerancia a fallos y semanas vacías:** Captura `Exception` al consultar cada semana, registra el error en `Log::error` y consola sin detener el resto del lote; además marca como sincronizadas (`markAsSynced()`) las semanas sin tracks para evitar reintentos repetidos.
- **Separación de responsabilidades y observabilidad:** Delega fetch y persistencia en Actions dedicadas e incluye telemetría opcional (`services.lastfm.show_logs`) que contabiliza llamadas a la API (`LastFmClient`) y consultas SQL separando accesos a `` `cache` ``. *(Nota observada en el código: `renderLogStats()` imprime los contadores acumulados de `$this->dbQueries` y `LastFmClient` en cada semana sin reiniciarlos entre iteraciones.)*
