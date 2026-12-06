# Errores, Bugs y Falencias Consolidadas de `main`

Este documento reúne en **un solo lugar** todos los errores, bugs y debilidades detectados en los archivos de la rama `main` asociados a `lastfm:sync-weekly`, para evitar navegar por los 12 archivos individuales de `docs/main-reference/`.

---

## Mapa Rápido por Archivo y Severidad

| Archivo en `main` | Severidad máxima | Resumen de los fallos principales |
| :--- | :--- | :--- |
| `app/Providers/LastFmServiceProvider.php` | 🔴 Crítico | Importa `App\Services\LastFmClient` (clase inexistente); el singleton está muerto. |
| `app/Models/LastFmTrack.php` | 🔴 Crítico | `#[Scope] byArtistName()` lanza `TypeError` en runtime; `artist()`/`album()` omiten FK. |
| `app/Models/LastFmAlbum.php` | 🔴 Crítico | `artist()` omite `'last_fm_artist_id'` → SQL falla buscando `artist_id`; sin `UNIQUE`. |
| `app/Models/LastFmTrackPlaycounts.php` | 🔴 Crítico | `chart()` y `track()` son `HasOne` en vez de `BelongsTo`; `last_fm_chart_id` falta en `#[Fillable]`. |
| `app/Models/LastFmChart.php` | 🔴 Crítico | `tracks()` usa `hasManyThrough` con llaves inexistentes; `existingCharts()` carga todo en RAM; `forChart()` no es idempotente. |
| `app/Actions/LastFm/PersistWeeklyChartAction.php` | 🔴 Crítico | 5 mapas `static` mutables; `firstOrCreate` incluye `mbid` en `WHERE`; N+1; sin `DB::transaction()`; sin dedup en `upsert`. |
| `app/Clients/LastFmClient.php` | 🔴 Crítico | `cache: false` igual escribe en caché; errores HTTP 200 se cachean como `[]`; `static $callLog`; `TypeError` si falta API key. |
| `app/Actions/LastFm/FetchWeeklyTracksAction.php` | 🔴 Crítico | N+1 HTTP secuencial; `rank ?? 0` deja pasar tracks sin rank; `Array to string conversion`; sin `try/catch`. |
| `app/Console/Commands/LastFmSyncWeekly.php` | 🟠 Alto | `handle(): void` siempre sale con `0`; `DB::listen` acumulado + MySQL-only; `--viral-limit` anula `--limit`; semanas vacías marcadas `synced`. |
| `app/Data/LastFm/*` (`Data`, `LastFmUserData`, `WeeklyChartPeriodData`, `WeeklyTrackData`) | 🟠 Alto | Fallbacks silenciosos a `''`/`0`; `Array to string conversion`; pérdida de álbum/tags si `$trackInfo` llega incompleto; `toArray()` no recursivo. |
| `app/Models/LastFmArtist.php` | 🟡 Medio | `playcounts()` acoplado al esquema legado; sin normalización `trim`/null de `mbid` o `name`. |
| `app/Models/LastFmTag.php` | 🟡 Medio | Omite `->withTimestamps()` en `tracks()`; sin `#[Hidden]` para timestamps; sin normalización case-insensitive. |

---

## 1. `app/Providers/LastFmServiceProvider.php`
- 🔴 **Singleton muerto por importación de clase inexistente:** importa `App\Services\LastFmClient` (que no existe en `main`), mientras que la clase real es `App\Clients\LastFmClient`. Laravel auto-resuelve el cliente fuera del singleton y si alguien pide la clase importada lanza error fatal.
- 🟡 **Boilerplate innecesario:** `boot()` vacío y parámetro `$app` sin tipo ni uso en la closure.

## 2. `app/Clients/LastFmClient.php`
- 🔴 **Bug lógico en `cache: false`:** en `getWeeklyChartList()`, hace `Cache::forget($cacheKey)` e inmediatamente ejecuta `Cache::rememberForever(...)`, por lo que igual termina escribiendo en caché.
- 🔴 **Errores de negocio en HTTP 200 silenciados y cacheados:** solo valida `$response->successful()`. Si Last.fm responde `200 OK` con `{"error": ..., "message": "..."}`, `$response->json($dataKey)` retorna `null`, se convierte en `[]` y queda cacheado para siempre.
- 🔴 **Estado `static` mutable (`$callLog`):** acumula llamadas en memoria entre ejecuciones/tests/workers sin límite ni limpieza automática.
- 🟠 **`TypeError` al instanciar sin API key:** `private string $apiKey` recibe `config('services.lastfm.key')`; si es `null`, revienta con `strict_types=1`.
- 🟠 **Sin normalización de respuestas ni DTOs:** devuelve `Collection` cruda sin manejar el quiebre de Last.fm cuando devuelve un objeto asociativo único en lugar de una lista.
- 🟡 **Otros:** clave de caché frágil (`md5($method.serialize($params))` sensible al orden de claves), fallback `http://` sin TLS, excepción genérica `\Exception` y `client()` sin tipo de retorno.

## 3. `app/Console/Commands/LastFmSyncWeekly.php`
- 🟠 **Exit code siempre `0` (`handle(): void`):** aunque falte el usuario o fallen semanas en el lote, termina con código `0` (falso éxito para cron/CI).
- 🟠 **Contadores acumulados y `DB::listen()` persistente:** `renderLogStats()` lee `LastFmClient::getCallCount()` y `$this->dbQueries` sin reiniciarlos entre semanas ni entre ejecuciones; `DB::listen()` nunca se desregistra y busca ``'`cache`'`` con backticks de MySQL (falla en SQLite/PostgreSQL).
- 🟠 **Manejo de errores incompleto y sin transacción:** `try/catch` solo envuelve `FetchWeeklyTracksAction::run()`. Un fallo en `getUserInfo()`, `getWeeklyChartList()` o `PersistWeeklyChartAction` tumba todo el comando; además crea el `LastFmChart` antes de intentar el fetch y persiste sin `DB::transaction()`.
- 🟠 **Anulación silenciosa de `--limit` con `--viral-limit`:** si `--viral-limit != 0`, fuerza `$limit = 0` sin validar negativos ni entradas no numéricas.
- 🟠 **Semanas vacías marcadas como `synced`:** si `$weeklyTrackList->isEmpty()`, llama `$lastFmChart->markAsSynced()`, impidiendo reintentos automáticos si estuvo vacía por fallo transitorio o semana en curso.
- 🟡 **Alto acoplamiento en CLI:** mezcla lógica de negocio, telemetría SQL/HTTP, `config()` y renderizado de tablas.

## 4. `app/Actions/LastFm/FetchWeeklyTracksAction.php`
- 🔴 **N+1 de HTTP síncrono:** dentro de `->map()`, llama secuencialmente a `LastFm::getTrackInfo($artist, $trackName)` por cada canción, sin concurrencia ni memoización entre tracks repetidos.
- 🔴 **Bug `Array to string conversion` en `getArtist()` / `getTrackName()`:** si `$track['artist']` llega como `array` sin `#text` ni `name`, el fallback `data_get($track, 'artist')` devuelve el `array` completo y `(string)` lo convierte en `'Array'`, evadiendo la guarda vacía y consultando `track.getInfo('Array', ...)`.
- 🟠 **Bug de fallback `rank ?? 0`:** `(int) ($track['@attr']['rank'] ?? 0) <= $chart->play_count_limit` deja colar cualquier ítem sin `rank` válido porque `0 <= limit`.
- 🟠 **Evaluación *truthy* ambigua en `viral_limit`:** usa `($chart->viral_limit) ? ...` en vez de `!== null` / `> 0`.
- 🟠 **Cero manejo de errores y null-safety:** no hay `try/catch` en `getTrackInfo()`; un fallo en un solo track tumba toda la semana. Accede directo a `$chart->from->timestamp` asumiendo no nulidad.
- 🟡 **Índices dispersos y acoplamiento:** `filter()` seguido de `map()` conserva huecos en las llaves numéricas; usa `app(self::class)` + Facade estático `LastFm`.

## 5. `app/Actions/LastFm/PersistWeeklyChartAction.php`
- 🔴 **5 mapas `private static array` mutables:** sobreviven entre ejecuciones/tests/workers causando fugas de memoria y desincronización si cambian o se borran registros en BD.
- 🔴 **Desajuste entre claves de caché y `firstOrCreate` (duplicados por `mbid`):**
  - `getCachedAlbumId` cachea por `artistId|album`, pero `firstOrCreate` incluye `'mbid' => $track->albumMbid` en el `WHERE`.
  - `getCachedTrack` cachea por `artistId|albumId|track`, pero `firstOrCreate` incluye `'mbid' => $track->trackMbid` en el `WHERE`.
  - `getCachedArtistId` incluye `artistMbid` en la clave de caché, pero `firstOrCreate` solo busca por `name`.
  Si Last.fm cambia o vacía un `mbid`, intenta duplicar álbumes/tracks en BD.
- 🔴 **Consultas N+1 en caché fría:** hace `firstOrCreate` individual por artista, álbum, track y cada tag dentro del `each()`.
- 🔴 **Sin `DB::transaction()`:** si falla el pivote o el `upsert()`, deja artistas/álbumes/tracks creados a medias y mapas `static` marcados como sincronizados.
- 🟠 **Bugs en tags y `upsert()`:** marca `$trackTagsSyncedMap[$id] = true` aunque `$track->tags` esté vacío (`[]`), no deduplica nombres de tags antes de `insertOrIgnore`, y no deduplica `$playcountsToInsert` por `last_fm_track_id` antes del `upsert()` (colisión intra-semana).
- 🟡 **Sin validación:** no valida `$lastFmChart->id !== null` y mezcla `app(self::class)` con estado estático.

## 6. DTOs (`app/Data/Data.php`, `LastFmUserData.php`, `WeeklyChartPeriodData.php`, `WeeklyTrackData.php`)
- 🟠 **Pérdida de datos en `WeeklyTrackData::fromApi()`:** si `$trackInfo !== null` pero viene vacío o sin `album`/`toptags`, el `if/else` ignora los campos `album`, `album_mbid` y `tags` que sí venían en `$track`, pisándolos con `'Unknown Album'`, `null` y `[]`.
- 🟠 **Riesgo de `Array to string conversion`:** tanto `LastFmUserData` (`name`) como `WeeklyTrackData` (`artist`, `trackName`) castean resultados de `data_get()` con `(string)` sin verificar `is_string()`.
- 🟠 **Fallbacks silenciosos inválidos:** `LastFmUserData` convierte faltantes en `''` y `0` (`1970-01-01`); `WeeklyChartPeriodData` no valida `$from > 0`, `$to > 0` ni `$from <= $to`.
- 🟡 **Otros:** `Data::toArray()` no serializa recursivamente colecciones/arrays con DTOs o enums hijos; `normalizeTags()` no deduplica case-insensitive y descarta elementos `Collection`; `fromApi()` tiene firmas inconsistentes (`array` vs `array|Collection`).

## 7. Modelos (`app/Models/LastFm*.php`)
- 🔴 **`LastFmTrack::byArtistName()` roto en runtime:** el `#[Scope]` declara `string $artistName` sin `Builder $query` como primer parámetro (`TypeError` al invocarlo) y usa `$this->whereHas(...)` en lugar de `$query->whereHas(...)`.
- 🔴 **Claves foráneas omitidas en `BelongsTo` (`LastFmTrack` y `LastFmAlbum`):** `LastFmTrack::artist()`, `LastFmTrack::album()` y `LastFmAlbum::artist()` no especifican `'last_fm_artist_id'` / `'last_fm_album_id'`. Eloquent busca `artist_id` / `album_id` y falla en SQL.
- 🔴 **`LastFmTrackPlaycounts` invertido e incompleto:** `chart()` y `track()` están declaradas como `HasOne` en vez de `BelongsTo`; `#[Fillable]` omite `last_fm_chart_id` (rompe `create()`).
- 🔴 **`LastFmChart` con relación rota y carga excesiva:** `tracks()` usa `hasManyThrough` con llaves por defecto inexistentes; `existingCharts()` carga toda la historia en RAM y `keyBy(timestamp)` puede colisionar; `forChart()` no es idempotente y no inicializa `'synced' => false`; `markAsSynced()` ignora el retorno booleano de `save()`.
- 🟡 **`LastFmArtist` y `LastFmTag`:** `LastFmTag::tracks()` omite `->withTimestamps()` y no tiene `#[Hidden]` para timestamps; ninguno normaliza espacios/casing ni convierte `''` a `null` en `mbid`/`image_url`; faltan `casts()`, `HasFactory` y PHPDoc genéricos en los modelos.
