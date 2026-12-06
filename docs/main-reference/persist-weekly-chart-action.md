# `PersistWeeklyChartAction` (referencia `main`)

Referencia tomada directamente de `main:app/Actions/LastFm/PersistWeeklyChartAction.php`.

## 1. Propósito

Persiste en la base de datos una colección de tracks semanales (`WeeklyTrackData`) asociados a un `LastFmChart`: resuelve o crea los registros de artista, álbum, track y etiquetas (`tags`), asocia las etiquetas al track en la tabla pivote y realiza un `upsert` en lote de los `playcount` y `rank` en `LastFmTrackPlaycounts`.

## 2. Firmas y Métodos / Propiedades Públicas

La clase es `final class PersistWeeklyChartAction` y **no declara propiedades públicas** (únicamente cinco propiedades `private static array` de caché en memoria: `$albumIdMap`, `$artistIdMap`, `$tagIdMap`, `$trackIdMap`, `$trackTagsSyncedMap`).

| Visibilidad / Tipo | Firma exacta | Descripción |
| :--- | :--- | :--- |
| `public static` | `resetCacheMaps(): void` | Vacía los 5 mapas estáticos de caché en memoria. |
| `public static` | `run(LastFmChart $lastFmChart, Collection $weeklyTrackList): void` | Resuelve la clase mediante `app(self::class)` y delega en `execute()`. |
| `public` | `execute(LastFmChart $lastFmChart, Collection $weeklyTrackList): void` | Procesa cada `WeeklyTrackData`, sincroniza tags e inserta/actualiza los playcounts del chart. |

## 3. Dependencias

- **DTO:** `App\Data\LastFm\WeeklyTrackData`
- **Modelos Eloquent:**
  - `App\Models\LastFmAlbum`
  - `App\Models\LastFmArtist`
  - `App\Models\LastFmChart`
  - `App\Models\LastFmTag`
  - `App\Models\LastFmTrack`
  - `App\Models\LastFmTrackPlaycounts`
- **Facades y utilidades de Laravel:**
  - `Illuminate\Support\Collection`
  - `Illuminate\Support\Facades\DB`
  - Helpers globales: `app()`, `now()`, `collect()`
- **Tablas referenciadas explícitamente:**
  - `last_fm_tag_last_fm_track` (vía `DB::table('last_fm_tag_last_fm_track')->insertOrIgnore(...)`)
  - Tablas asociadas a los modelos `LastFmArtist`, `LastFmAlbum`, `LastFmTrack`, `LastFmTag` y `LastFmTrackPlaycounts`.

## 4. Errores, Bugs o Falencias detectadas en `main`

1. **Estado `static` global mutable y riesgo de datos obsoletos / fuga de memoria:**
   - Los mapas `$albumIdMap`, `$artistIdMap`, `$tagIdMap`, `$trackIdMap` y `$trackTagsSyncedMap` persisten entre ejecuciones dentro del mismo proceso (workers de colas, Octane o suites de tests) mientras no se invoque manualmente `resetCacheMaps()`.
   - Si se eliminan registros en BD o se procesan grandes volúmenes históricos en un mismo proceso, los IDs cacheados quedan desincronizados (errores de clave foránea) y la memoria crece sin límite.
2. **Desajuste entre claves de caché y criterios de `firstOrCreate`:**
   - `getCachedArtistId`: la clave incluye `artistMbid` (`$track->artist.'|'.($track->artistMbid ?? '')`), pero `LastFmArtist::firstOrCreate(['name' => $track->artist], ['mbid' => $track->artistMbid])` solo busca por `name`. Si cambia el `mbid`, dispara otra consulta redundante y no actualiza el `mbid`.
   - `getCachedAlbumId`: la clave es `$lastFmArtistId.'|'.$track->album` (sin `albumMbid`), mientras `firstOrCreate` busca incluyendo `'mbid' => $track->albumMbid` en el primer argumento. Dos álbumes con igual nombre y distinto `mbid` colisionan en caché en memoria y pueden duplicarse en BD entre procesos.
   - `getCachedTrack`: la clave es `$lastFmArtistId.'|'.$lastFmAlbumId.'|'.$track->track` (sin `trackMbid`), pero `firstOrCreate` incluye `'mbid' => $track->trackMbid` en el criterio de búsqueda. Si un track cambia o adquiere `mbid`, futuras ejecuciones sin caché crearán registros duplicados en lugar de reutilizar el existente.
3. **Consultas N+1 en caché fría:**
   - Dentro de `$weeklyTrackList->each(...)`, cada track nuevo ejecuta consultas individuales `firstOrCreate` para artista, álbum, track y cada uno de sus tags (`getCachedTagId`), en lugar de precargar existentes o hacer inserciones por lotes.
4. **Ausencia de transacción de base de datos (`DB::transaction`):**
   - Si falla el `insertOrIgnore` en `last_fm_tag_last_fm_track` o el `LastFmTrackPlaycounts::upsert(...)` al final de `execute()`, los artistas, álbumes, tracks y tags creados previamente quedan guardados de forma parcial y los mapas `static` ya quedaron marcados como sincronizados.
5. **Fallos en la sincronización de tags (`$trackTagsSyncedMap`):**
   - Aunque `$track->tags` venga vacío (`[]`), se marca `self::$trackTagsSyncedMap[$lastFmTrackId] = true`; si el mismo track aparece después en el mismo proceso con tags poblados, se omiten.
   - `getTagsIds()` no deduplica nombres de tags repetidos antes de llamar a `insertOrIgnore`.
6. **Riesgo de colisión en `upsert` por tracks repetidos dentro del mismo `$weeklyTrackList`:**
   - `$playcountsToInsert` no agrupa ni deduplica por `last_fm_track_id` antes de invocar `LastFmTrackPlaycounts::upsert($playcountsToInsert, ['last_fm_chart_id', 'last_fm_track_id'], ['playcount', 'rank'])`. Si dos entradas de la colección resuelven al mismo `last_fm_track_id`, se sobrescribe el valor o falla en motores estrictos (como PostgreSQL con doble afectación de fila en `ON CONFLICT DO UPDATE`).
7. **Falta de validación y manejo de errores:**
   - No valida que `$lastFmChart` esté persistido (`$lastFmChart->id` podría ser `null`), no captura errores de persistencia ni valida el contenido de `Collection` más allá de la firma del closure.
   - Acoplamiento al contenedor mediante `app(self::class)` dentro del método estático `run()`, combinando inyección de contenedor con estado estático en la propia clase.
