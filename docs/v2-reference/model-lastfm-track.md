# `LastFmTrack` (`app/Models/LastFmTrack.php`)

## 1. Propósito

Modelo Eloquent (`final class LastFmTrack extends Model`) que representa una canción del catálogo local de Last.fm en la tabla `last_fm_tracks`. Centraliza la asignación masiva de metadatos básicos, el ocultamiento de timestamps en serialización y las relaciones con artista, álbum, tags y conteos semanales de reproducción.

## 2. Firmas y Métodos / Propiedades Públicas

Declarado con `declare(strict_types=1);` y atributos de clase Laravel:

- `#[Fillable(['name', 'mbid', 'last_fm_artist_id', 'last_fm_album_id'])]`
- `#[Hidden(['created_at', 'updated_at'])]`

| Método / Scope | Visibilidad | Firma | Detalle real |
| :--- | :--- | :--- | :--- |
| `album` | `public` | `album(): BelongsTo` | `belongsTo(LastFmAlbum::class, 'last_fm_album_id')` |
| `artist` | `public` | `artist(): BelongsTo` | `belongsTo(LastFmArtist::class, 'last_fm_artist_id')` |
| `playcounts` | `public` | `playcounts(): HasMany` | `hasMany(LastFmTrackPlaycounts::class, 'last_fm_track_id')` |
| `tags` | `public` | `tags(): BelongsToMany` | `belongsToMany(LastFmTag::class, 'last_fm_tag_last_fm_track', 'last_fm_track_id', 'last_fm_tag_id')` |
| `byArtistName` *(scope)* | `protected` *(invocable como scope)* | `#[Scope] protected function byArtistName(Builder $query, string $artistName): void` | Filtra con `whereHas('artist', ...)` donde `name = $artistName` |

## 3. Dependencias

- **Depende de:**
  - Framework Eloquent: `Illuminate\Database\Eloquent\Model`, `Builder`, atributos `Fillable`, `Hidden`, `Scope`, y relaciones `BelongsTo`, `BelongsToMany`, `HasMany`.
  - Modelos asociados: `App\Models\LastFmAlbum`, `App\Models\LastFmArtist`, `App\Models\LastFmTrackPlaycounts`, `App\Models\LastFmTag`.
  - Tablas: `last_fm_tracks` (principal) y `last_fm_tag_last_fm_track` (pivot), además de `last_fm_albums`, `last_fm_artists` y `last_fm_track_playcounts`.
- **Consumido por:**
  - **Pipeline v2:** `App\Services\LastFm\TrackMetadataResolver` (lectura batch del catálogo local precargando `artist`, `album` y `tags`) y `App\Services\LastFm\WeeklyChartCatalogWriter` (persistencia set-based mediante `insertOrIgnore` + `SELECT` y escritura en el pivot de tags).
  - **Pipeline v1 (legacy):** `App\Actions\LastFm\PersistWeeklyChartAction`.

## 4. Qué problema resuelve frente a v1

- **Resolución local sin N+1 ni HTTP redundante:** habilita en v2 que `TrackMetadataResolver` consulte en una sola query batch las canciones ya persistidas junto con sus relaciones (`artist`, `album`, `tags`) y aproveche el scope `byArtistName()` (respaldado por el índice compuesto `(last_fm_artist_id, name)`), evitando las llamadas repetidas a `track.getinfo` de v1.
- **Unicidad real y escritura set-based:** junto con el índice único `lfm_tracks_artist_album_name_unique` (`(last_fm_artist_id, last_fm_album_id, name)`), permite inserciones masivas idempotentes (`insertOrIgnore` sin usar `mbid` en el criterio único) en `WeeklyChartCatalogWriter`, superando el cuello de botella N+1 de `firstOrCreate` y los mapas `static` de v1 sin romper la retrocompatibilidad.
