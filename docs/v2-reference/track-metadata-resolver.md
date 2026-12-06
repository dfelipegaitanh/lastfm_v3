# `TrackMetadataResolver` (`app/Services/LastFm/TrackMetadataResolver.php`)

## 1. Propósito

`App\Services\LastFm\TrackMetadataResolver` (`final class`) enriquece lotes de entradas semanales (`WeeklyTrackEntryData`) con sus metadatos de álbum y tags (`TrackMetadataData`), devolviendo una colección de `EnrichedWeeklyTrackData`. Resuelve cada pista en tres niveles en cascada: caché en memoria por instancia, catálogo local en base de datos por lotes de hasta 400 claves y consulta remota en lote a la API de Last.fm únicamente para los faltantes.

## 2. Firmas y Métodos / Propiedades Públicas

No expone propiedades ni constantes públicas (`DB_LOOKUP_CHUNK_SIZE = 400`, `$memoryCache` y `$client` son privados).

| Miembro | Visibilidad | Firma exacta / Tipo | Detalle |
| --- | --- | --- | --- |
| `__construct` | `public` | `__construct(private readonly LastFmClient $client)` | Inyecta el cliente HTTP de Last.fm. |
| `resolveBatch` | `public` | `resolveBatch(Collection $entries): Collection` | `@param Collection<int, WeeklyTrackEntryData> $entries`<br>`@return Collection<int, EnrichedWeeklyTrackData>` |

Comportamiento de `resolveBatch`:
- Retorna una `Collection` vacía si `$entries->isEmpty()`.
- Si `mb_trim($entry->artist) === ''` o `mb_trim($entry->track) === ''`, almacena y usa `TrackMetadataData::unknown()`.
- Deduplica pendientes usando `$entry->lookupKey()` (emparejado con `"{$row->artist_name}\0{$row->track_name}"` en el catálogo local).
- Al consolidar filas de BD con el mismo `lookupKey()`, prefiere el candidato cuyo `album` sea distinto de `TrackMetadataData::UNKNOWN_ALBUM`.
- Devuelve los elementos reindexados con `->values()`, usando `TrackMetadataData::unknown()` como respaldo si la API tampoco retorna datos.

## 3. Dependencias

- **Clases y DTOs:**
  - `App\Clients\LastFmClient` (`fetchTrackMetadataBatch(array $pairs)`)
  - `App\Data\LastFm\WeeklyTrackEntryData` (`lookupKey()`, `$artist`, `$track`)
  - `App\Data\LastFm\TrackMetadataData` (`unknown()`, `UNKNOWN_ALBUM`, constructor `album`, `albumMbid`, `tags`)
  - `App\Data\LastFm\EnrichedWeeklyTrackData` (constructor `entry`, `metadata`)
  - `Illuminate\Support\Collection`
- **Facades:**
  - `Illuminate\Support\Facades\DB`
- **Tablas de base de datos (`resolveFromLocalCatalog`):**
  - `last_fm_tracks` (base: `id`, `name`, `last_fm_artist_id`, `last_fm_album_id`)
  - `last_fm_artists` (`join`: `id`, `name`)
  - `last_fm_albums` (`leftJoin`: `id`, `name`, `mbid`)
  - `last_fm_tag_last_fm_track` (`leftJoin`: `last_fm_track_id`, `last_fm_tag_id`)
  - `last_fm_tags` (`leftJoin`: `id`, `name`)
- **Consumidores:** No referenciados dentro de este archivo; su diseño apunta a flujos de sincronización/enriquecimiento de charts semanales que reciben lotes `Collection<int, WeeklyTrackEntryData>` (alcance restringido a la lectura de `TrackMetadataResolver.php`).

## 4. Qué problema resuelve frente a v1

- **Elimina el patrón N+1 en BD y HTTP:** en lugar de consultar tabla por tabla o disparar peticiones individuales a Last.fm por cada entrada del chart semanal, deduplica pistas repetidas en el lote (`lookupKey()`), memoriza resultados en `$memoryCache`, agrupa búsquedas SQL en bloques de 400 (`DB_LOOKUP_CHUNK_SIZE`) y delega solo las pistas ausentes a `LastFmClient::fetchTrackMetadataBatch()`.
- **Normalización y desambiguación determinista:** estandariza entradas incompletas o sin coincidencia con `TrackMetadataData::unknown()` / `UNKNOWN_ALBUM` y resuelve colisiones de un mismo par artista-pista en el catálogo local priorizando el registro que posea nombre de álbum válido.
