# `LastFmSyncWeekly` (`main`)

Referencia técnica extraída de `main:app/Console/Commands/LastFmSyncWeekly.php`.

## 1. Propósito

Comando Artisan (`lastfm:sync-weekly`) encargado de sincronizar desde la API de Last.fm las listas semanales de canciones reproducidas por un usuario desde su fecha de registro, persistiendo cada periodo faltante en la base de datos y mostrando estadísticas de pistas, consultas SQL y llamadas a la API en consola.

## 2. Firmas y Métodos / Propiedades Públicas

- **Clase:** `App\Console\Commands\LastFmSyncWeekly extends Illuminate\Console\Command` (`final`)
- **Firma Artisan (`#[Signature]`):** `lastfm:sync-weekly {user?} {--limit=} {--viral-limit=}`
- **Descripción (`#[Description]`):** `Sync weekly data from Last.fm`
- **Propiedades públicas:** Ninguna declarada directamente en la clase (solo `private array $dbQueries = []`).
- **Métodos públicos:**
  - `public function handle(): void` — Punto de entrada del comando; resuelve usuario y límites, obtiene los periodos semanales del usuario desde su registro, omite semanas ya sincronizadas, ejecuta descarga y persistencia por semana y muestra tiempos y estadísticas.
- **Métodos privados (referencia interna):**
  - `private function activateQueryLog(): void`
  - `private function chartPeriod(LastFmChart $chart): string`
  - `private function renderLogStats(): void`
  - `private function renderWeeklyStats(LastFmChart $lastFmChart, Collection $weeklyTrackList): void`

## 3. Dependencias

- **Actions:** `App\Actions\LastFm\FetchWeeklyTracksAction`, `App\Actions\LastFm\PersistWeeklyChartAction`.
- **Facades y Clientes:** `App\Facades\LastFm` (`getDefaultUser`, `getUserInfo`, `getWeeklyChartList`), `App\Clients\LastFmClient` (`getCallLog`, `getCallCount`), `Illuminate\Support\Facades\DB`, `Illuminate\Support\Facades\Log`.
- **DTOs:** `App\Data\LastFm\LastFmUserData`, `App\Data\LastFm\WeeklyChartPeriodData`, `App\Data\LastFm\WeeklyTrackData`.
- **Modelos:** `App\Models\LastFmChart` (`existingCharts`, `forChart`, `markAsSynced`).
- **Configuración:** `services.lastfm.top_songs`, `services.lastfm.show_logs`.
- **Tablas implicadas:** Tabla del modelo `LastFmChart` (y tablas destino de `PersistWeeklyChartAction`) y tabla `cache` (inspeccionada literalmente vía ``str_contains($sql, '`cache`')`` en `activateQueryLog()`).

## 4. Errores, Bugs o Falencias detectadas en `main`

1. **Estado `static` y contadores acumulados sin reinicio:** `renderLogStats()` se ejecuta por cada semana sincronizada usando `LastFmClient::getCallCount()`, `LastFmClient::getCallLog()` y `$this->dbQueries`, pero ninguno se reinicia entre iteraciones ni al inicio/fin de `handle()`. Cada semana imprime los totales acumulados de toda la corrida (y arrastra estado `static` de `LastFmClient` entre ejecuciones en el mismo proceso).
2. **Listener global `DB::listen()` persistente y dependiente de MySQL:** `activateQueryLog()` registra un listener en `DB::listen()` que nunca se limpia y busca literalmente ``'`cache`'`` con backticks estilo MySQL, fallando al clasificar caché en otros motores (SQLite/PostgreSQL).
3. **Códigos de salida ausentes (`handle(): void`):** No retorna `Command::SUCCESS` ni `Command::FAILURE`. Si falta el usuario (`if (! $user)`) o si fallan semanas en el bucle, el proceso termina con exit code `0` (éxito falso para cron/CI).
4. **Anulación silenciosa de `--limit` con `--viral-limit` y sin validación:** Si `--viral-limit` es distinto de `0`, `$limit` se fuerza a `0` ignorando `--limit`. Además, el casteo directo `(int)` convierte entradas no numéricas en `0` y no valida valores negativos.
5. **Manejo de errores incompleto y sin atomicidad:**
   - El `try/catch (Exception)` solo cubre `FetchWeeklyTracksAction::run($lastFmChart)`. Fallos en `LastFm::getUserInfo()`, `LastFm::getWeeklyChartList()`, `PersistWeeklyChartAction::run()` o `markAsSynced()` abortan todo el comando.
   - `LastFmChart::forChart(...)` se crea antes de `FetchWeeklyTracksAction::run(...)`; si el fetch falla, el registro queda creado con `synced = false`, y `PersistWeeklyChartAction::run()` + `markAsSynced()` no están envueltos en una transacción de BD.
   - En el `catch`, solo se guarda `$exception->getMessage()` en `Log::error()` sin contexto ni stack trace, y el bucle sigue intentando el resto de semanas ante errores globales (como fallos de red o API key).
6. **Semanas vacías marcadas como `synced`:** Si `$weeklyTrackList->isEmpty()`, llama igualmente `$lastFmChart->markAsSynced()` e imprime un error, impidiendo reintentar esa semana automáticamente si estuvo vacía por un fallo transitorio o por ser una semana aún en curso.
7. **Alto acoplamiento en el comando:** Concentra en la capa CLI la lógica de negocio, la instrumentación de consultas SQL/HTTP, lectura directa de `config()` y renderizado de tablas, dificultando su reutilización y prueba aislada.
