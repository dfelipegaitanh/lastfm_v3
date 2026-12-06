# `PersistWeeklyChartAction`

**Archivo:** `app/Actions/LastFm/PersistWeeklyChartAction.php`  
**Namespace:** `App\Actions\LastFm`  
**Declaración:** `final class PersistWeeklyChartAction` (`declare(strict_types=1);`)

## 1. Propósito

Persiste en base de datos la lista de canciones de un chart semanal (`LastFmChart`), creando o reutilizando artistas, álbumes, tracks y tags asociados. Consolida los conteos de reproducción y posiciones de ranking del periodo mediante inserción/actualización por lotes (`upsert`).

## 2. Firmas y Métodos / Propiedades Públicas

### Propiedades públicas
No declara propiedades públicas (únicamente 5 mapas `private static array` de caché en memoria: `$albumIdMap`, `$artistIdMap`, `$tagIdMap`, `$trackIdMap`, `$trackTagsSyncedMap`).

### Métodos públicos

| Firma | Comportamiento |
| --- | --- |
| `public static function run(LastFmChart $lastFmChart, Collection $weeklyTrackList): void` | Resuelve la instancia mediante `app(self::class)` y delega la ejecución a `execute($lastFmChart, $weeklyTrackList)`. |
| `public function execute(LastFmChart $lastFmChart, Collection $weeklyTrackList): void` | Recorre `$weeklyTrackList`, resuelve/crea cada track con su artista y álbum, inserta en bloque la relación con tags en `last_fm_tag_last_fm_track` (si `$track['tags']` es truthy y el track no ha sido marcado en `$trackTagsSyncedMap`), acumula las filas de playcount y ejecuta `LastFmTrackPlaycounts::upsert(...)` si hay registros. |

*(Métodos privados internos de resolución cacheada: `getCachedAlbumId(int $lastFmArtistId, array $album): int`, `getCachedArtistId(array $track): int`, `getCachedTagId(string $tagName): int`, `getCachedTrack(array $track): int`.)*

## 3. Dependencias

- **Modelos Eloquent:**
  - `App\Models\LastFmChart` (parámetro de entrada; lectura de `$lastFmChart->id`).
  - `App\Models\LastFmArtist` (`firstOrCreate`).
  - `App\Models\LastFmAlbum` (`firstOrCreate`).
  - `App\Models\LastFmTrack` (`firstOrCreate`).
  - `App\Models\LastFmTag` (`firstOrCreate`).
  - `App\Models\LastFmTrackPlaycounts` (`upsert` con clave `['last_fm_chart_id', 'last_fm_track_id']` y columnas actualizables `['playcount', 'rank']`).
- **Facades, clases y helpers:**
  - `DB` (global; `DB::table('last_fm_tag_last_fm_track')->insertOrIgnore(...)`).
  - `Illuminate\Support\Collection`.
  - Helpers de Laravel: `app()`, `collect()`, `now()`.
- **Tablas referenciadas directamente:**
  - `last_fm_tag_last_fm_track` (columnas `last_fm_tag_id`, `last_fm_track_id`, `created_at`, `updated_at`). Las demás tablas se acceden vía los modelos Eloquent listados.
- **Consumidores:**
  - No verificados en este documento (el alcance de lectura se restringió a `PersistWeeklyChartAction.php`). Expone `PersistWeeklyChartAction::run(...)` como punto de entrada estático y `execute(...)` como método de instancia.

## 4. Qué problema resuelve / mejoras

- **Idempotencia y escritura por lotes de playcounts:** Reemplaza inserciones fila por fila por un único `LastFmTrackPlaycounts::upsert(...)` al final del recorrido, evitando duplicados sobre `(last_fm_chart_id, last_fm_track_id)` y actualizando `playcount` y `rank`.
- **Reducción de queries repetidas (memoización estática):** Cachea en memoria los IDs de artistas, álbumes, tags, tracks y tracks ya sincronizados para evitar `firstOrCreate` y escrituras redundantes en el pivote de tags dentro de la ejecución.
- **Inserción directa en pivote de tags:** Sustituye el `LastFmTrack::find($lastFmTrackId)->tags()->syncWithoutDetaching($tagIds)` comentado por `DB::table('last_fm_tag_last_fm_track')->insertOrIgnore(...)`, evitando hidratar el modelo `LastFmTrack` por cada canción.
- **Deuda técnica y riesgos observables en el código:**
  - **Estado `static` persistente:** Los mapas estáticos no se reinician al finalizar `execute()`, lo que en procesos de larga duración o tests consecutivos puede retener IDs inexistentes tras limpiezas/rollbacks o acumular memoria.
  - **Criterio de `firstOrCreate` inconsistente:** `getCachedArtistId()` busca solo por `name` y pasa `mbid` como segundo argumento, mientras `getCachedAlbumId()` y `getCachedTrack()` incluyen `mbid` dentro del primer argumento de búsqueda, lo que puede generar duplicados si cambia o llega vacío el `mbid`.
  - **Entrada sin tipado fuerte:** `$weeklyTrackList` depende de arreglos asociativos con claves implícitas (`artist`, `artist_mbid`, `album`, `album_mbid`, `track`, `track_mbid`, `tags`, `playcount`, `rank`) y sin validación estructural.
  - **Sin transacción ni limpieza parcial:** `execute()` no envuelve las escrituras en `DB::transaction()`. Además, `$trackTagsSyncedMap[$lastFmTrackId] = true` se asigna incluso cuando `$track['tags']` viene vacío, omitiendo futuras inserciones de tags para ese track en la misma instancia del proceso.
