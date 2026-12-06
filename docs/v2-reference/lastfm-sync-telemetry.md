# LastFmSyncTelemetry (`App\Services\LastFm\LastFmSyncTelemetry`)

## 1. Propósito
Servicio `final` de instrumentación que captura métricas de ejecución durante un ciclo de sincronización v2 de Last.fm: volumen de llamadas a la API (total y por método), aciertos de caché en el cliente HTTP y, opcionalmente, consultas SQL ejecutadas clasificadas por verbo y tabla `cache`.

## 2. Firmas y Métodos / Propiedades Públicas

No expone propiedades públicas (la dependencia `$client` y los estados internos `$active`, `$dbQueriesByType`, `$listenerAttached` y `$trackingDbQueries` son privados).

- `public function __construct(private readonly LastFmClient $client)`
  Inyecta el cliente `LastFmClient` del cual extrae y reinicia la telemetría v2.

- `public function start(bool $trackDbQueries = false): void`
  Reinicia la telemetría del cliente (`$this->client->resetV2Telemetry()`), limpia `$this->dbQueriesByType`, activa la captura (`$active = true`) y, si `$trackDbQueries` es `true` y aún no hay listener registrado, adjunta `DB::listen(...)` una única vez (`attachDatabaseListener()`).

- `public function snapshot(): SyncTelemetrySnapshotData`
  Construye y devuelve un `SyncTelemetrySnapshotData` con:
  - `apiCalls`: `$this->client->getV2CallCount()` (`int`)
  - `cacheHits`: `$this->client->getV2CacheHitCount()` (`int`)
  - `apiCallsByMethod`: conteo de `$this->client->getV2CallLog()` agrupado por `'method'` (`array<string, int>`)
  - `dbQueries`: suma total de `$this->dbQueriesByType` (`int`)
  - `dbQueriesByType`: mapa de conteos por tipo de consulta (`array<string, int>`), donde el tipo corresponde al primer token SQL en mayúsculas (o `'OTHER'`) con prefijo `'CACHE '` si la consulta referencia `` `cache` `` o `"cache"`.

- `public function stop(): void`
  Detiene la captura estableciendo `$active = false` y `$trackingDbQueries = false` (el listener de BD permanece inactivo hasta un nuevo `start(true)`).

## 3. Dependencias

- **Clases y eventos:**
  - `App\Clients\LastFmClient` (métodos `resetV2Telemetry()`, `getV2CallLog()`, `getV2CallCount()`, `getV2CacheHitCount()`).
  - `App\Data\LastFm\SyncTelemetrySnapshotData` (DTO devuelto por `snapshot()`).
  - `Illuminate\Database\Events\QueryExecuted` (payload recibido en el listener SQL).
- **Facades:**
  - `Illuminate\Support\Facades\DB` (`DB::listen()`).
- **Tablas:**
  - No ejecuta consultas ni depende directamente de un esquema fijo, pero inspecciona las sentencias SQL ejecutadas para identificar explícitamente operaciones sobre la tabla `cache` (`` `cache` `` o `"cache"`).
- **Consumidores:**
  - No se declaran referencias entrantes dentro de este archivo; está diseñado para ser consumido por los flujos/comandos de sincronización v2 que delimitan un bloque de trabajo con `start()`, `snapshot()` y `stop()`.

## 4. Qué problema resuelve frente a v1

- **Observabilidad por corrida de sync:** Supera la falta de visibilidad en v1 sobre cuántas peticiones reales se envían a Last.fm por cada método frente a las resueltas desde caché.
- **Detección de cuellos de botella en BD:** Permite medir de forma opcional cuántas queries SQL (`SELECT`, `INSERT`, `UPDATE`, etc.) genera una sincronización y aislar el ruido del driver de caché en BD (`CACHE ...`) respecto a las consultas de dominio.
- **Seguridad en ejecuciones repetidas:** Evita registrar múltiples listeners globales acumulados en `DB::listen` mediante la bandera `$listenerAttached`, permitiendo reiniciar contadores entre corridas sin fugas ni doble conteo.
