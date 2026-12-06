# `WeeklyChartCatalogWriter`

**Archivo:** `app/Services/LastFm/WeeklyChartCatalogWriter.php`  
**Namespace:** `App\Services\LastFm`  
**Declaración:** `final class WeeklyChartCatalogWriter`

---

## 1. Propósito

Servicio encargado de persistir de forma atómica e idempotente el catálogo musical completo de un chart semanal (`last_fm_artists`, `last_fm_albums`, `last_fm_tracks`, `last_fm_tags`, `last_fm_tag_last_fm_track`) junto con los playcounts por track (`LastFmTrackPlaycounts`) y de marcar el `LastFmChart` como sincronizado.

---

## 2. Firmas y Métodos / Propiedades Públicas

### Propiedades públicas
No declara propiedades públicas. Mantiene cinco mapas privados de memoización en instancia para reutilizar IDs entre invocaciones sucesivas dentro del mismo ciclo de vida:
- `private array $albumIdMap = []` (`array<string, int>`)
- `private array $artistIdMap = []` (`array<string, int>`)
- `private array $tagIdMap = []` (`array<string, int>`)
- `private array $trackIdMap = []` (`array<string, int>`)
- `private array $trackTagsSyncedMap = []` (`array<int, bool>`)

### Métodos públicos

| Firma | Parámetros | Retorno | Comportamiento |
|---|---|---|---|
| `public function write(LastFmChart $chart, Collection $tracks): void` | `$chart`: modelo del chart semanal.<br>`$tracks`: `Collection<int, EnrichedWeeklyTrackData>`. | `void` | Si `$tracks` no está vacío, ejecuta en orden `syncArtists` → `syncAlbums` → `syncTracks` → `syncTrackTags` → `upsertPlaycounts` dentro de `DB::transaction()`, usando el mismo `$now` (`CarbonImmutable::now()->toDateTimeString()`). Luego invoca `$chart->markAsSynced()` (incluso si `$tracks` está vacío). Solo actualiza los mapas privados de la instancia tras el commit exitoso. |

### Pipeline interno (métodos privados)

| Método privado | Responsabilidad exacta |
|---|---|
| `syncArtists(Collection $tracks, string $now, array &$artistIdMap): void` | Deduplica artistas no presentes en `$artistIdMap`, normaliza `artistMbid === ''` a `null`, inserta con `insertOrIgnore` en `last_fm_artists` y resuelve IDs por `whereIn('name', ...)`. |
| `syncAlbums(Collection $tracks, string $now, array $artistIdMap, array &$albumIdMap): void` | Deduplica álbumes por clave `"{$artistId}\0{$albumName}"`, inserta con `insertOrIgnore` en `last_fm_albums` y resuelve IDs por `whereIn('last_fm_artist_id', ...)` + `whereIn('name', ...)`. |
| `syncTracks(Collection $tracks, string $now, array $artistIdMap, array $albumIdMap, array &$trackIdMap): void` | Deduplica tracks por clave `"{$artistId}\0{$albumId}\0{$trackName}"`, normaliza `trackMbid === ''` a `null`, inserta con `insertOrIgnore` en `last_fm_tracks` y resuelve IDs. |
| `syncTrackTags(Collection $tracks, string $now, array $artistIdMap, array $albumIdMap, array $trackIdMap, array &$tagIdMap, array &$trackTagsSyncedMap): void` | Omite tracks ya registrados en `$trackTagsSyncedMap`, limpia tags con `mb_trim()`, descarta vacíos, inserta tags faltantes en `last_fm_tags` (`insertOrIgnore`), inserta pivotes en `last_fm_tag_last_fm_track` (`insertOrIgnore`) y marca `$trackTagsSyncedMap[$trackId] = true`. |
| `upsertPlaycounts(LastFmChart $chart, Collection $tracks, array $artistIdMap, array $albumIdMap, array $trackIdMap): void` | Deduplica por `$trackId` dentro del chart y ejecuta `LastFmTrackPlaycounts::upsert(...)` con clave única `['last_fm_chart_id', 'last_fm_track_id']` actualizando `['playcount', 'rank']`. |
| `albumKey(int $artistId, string $albumName): string` / `trackKey(int $artistId, int $albumId, string $trackName): string` | Generan claves compuestas separadas por `"\0"` para indexación sin colisiones. |

---

## 3. Dependencias

### Clases, modelos, DTOs y facades
- `App\Data\LastFm\EnrichedWeeklyTrackData` (lee `entry->artist`, `entry->artistMbid`, `entry->track`, `entry->trackMbid`, `entry->playcount`, `entry->rank` y `metadata->album`, `metadata->albumMbid`, `metadata->tags`).
- `App\Models\LastFmChart` (lee `$chart->id` y llama `$chart->markAsSynced()`).
- `App\Models\LastFmTrackPlaycounts` (`upsert()`).
- `Carbon\CarbonImmutable` (`now()->toDateTimeString()`).
- `Illuminate\Support\Collection`.
- `Illuminate\Support\Facades\DB` (`transaction()`, `table()`).

### Tablas de base de datos
- `last_fm_artists`
- `last_fm_albums`
- `last_fm_tracks`
- `last_fm_tags`
- `last_fm_tag_last_fm_track`
- Tabla respaldada por `App\Models\LastFmTrackPlaycounts`.

### Consumidores
- No se referencian consumidores dentro de `WeeklyChartCatalogWriter.php` (solo expone `write(LastFmChart $chart, Collection $tracks): void` para la capa de sincronización de charts semanales).

---

## 4. Qué problema resuelve frente a v1

- **Elimina el cuello de botella N+1 en escritura y lookup:** sustituye la creación/búsqueda individual por track (`firstOrCreate` / `updateOrCreate` en bucle) por lotes en memoria + `insertOrIgnore()` masivo + una sola lectura `whereIn()` por nivel jerárquico y `upsert()` único para playcounts.
- **Evita consultas redundantes entre semanas:** los cinco mapas en memoria (`$artistIdMap`, `$albumIdMap`, `$trackIdMap`, `$tagIdMap`, `$trackTagsSyncedMap`) evitan reconsultar entidades y re-procesar tags de tracks ya sincronizados en charts previos dentro de la misma ejecución.
- **Garantiza atomicidad sin envenenar la caché en memoria:** toda la persistencia (catálogo, pivotes, playcounts y `markAsSynced()`) corre dentro de `DB::transaction()`, operando sobre copias locales de los mapas que solo se asignan a la instancia tras el commit; si hay rollback, la caché interna no queda con IDs inexistentes.
- **Higiene e idempotencia ante datos repetidos o sucios de Last.fm:** deduplica dentro del mismo batch por claves compuestas con separador `"\0"`, normaliza MBIDs vacíos (`''` → `null`) rescatando el primer MBID no nulo en el lote, y limpia tags con `mb_trim()` descartando cadenas vacías.
