# Referencia de `LastFmAlbum` (`main`)

Documentación técnica extraída directamente de `main:app/Models/LastFmAlbum.php`.

## 1. Propósito

`App\Models\LastFmAlbum` es el modelo Eloquent (`final`) que representa un álbum de Last.fm persistido en la tabla `last_fm_albums`. Configura la asignación masiva (`last_fm_artist_id`, `name`, `mbid`, `image_url`), oculta `created_at` y `updated_at` en la serialización y expone las relaciones hacia su artista propietario (`artist()`) y sus pistas (`tracks()`).

## 2. Firmas y Métodos / Propiedades Públicas

- **Definición de clase y atributos PHP:**
  - `#[Fillable(['last_fm_artist_id', 'name', 'mbid', 'image_url'])]`
  - `#[Hidden(['created_at', 'updated_at'])]`
  - `final class LastFmAlbum extends Model`
- **Propiedades públicas declaradas:** Ninguna propiedad pública explícita en la clase (las columnas `id`, `last_fm_artist_id`, `name`, `mbid`, `image_url`, `created_at` y `updated_at` se resuelven dinámicamente vía `Model`).
- **Métodos públicos:**
  - `public function artist(): BelongsTo` — relación inversa hacia `LastFmArtist`.
  - `public function tracks(): HasMany` — relación uno-a-muchos hacia `LastFmTrack`.

## 3. Dependencias

- **Clases y atributos:**
  - `Illuminate\Database\Eloquent\Model`
  - `Illuminate\Database\Eloquent\Attributes\Fillable`
  - `Illuminate\Database\Eloquent\Attributes\Hidden`
  - `Illuminate\Database\Eloquent\Relations\BelongsTo`
  - `Illuminate\Database\Eloquent\Relations\HasMany`
  - `App\Models\LastFmArtist` (destino de `artist()`)
  - `App\Models\LastFmTrack` (destino de `tracks()`)
- **Facades:** Ninguno.
- **Tablas de BD:**
  - `last_fm_albums` (tabla principal inferida por convención; columnas `id`, `last_fm_artist_id`, `name`, `mbid`, `image_url`, `created_at`, `updated_at`).
  - `last_fm_artists` (tabla padre referenciada en `artist()`).
  - `last_fm_tracks` (tabla hija referenciada en `tracks()` mediante `last_fm_album_id`).

## 4. Errores, Bugs o Falencias detectadas en `main`

1. **Bug crítico en `artist()` por clave foránea inferida incorrecta:** `return $this->belongsTo(LastFmArtist::class);` omite el segundo parámetro (`$foreignKey`). Eloquent infiere la columna a partir del nombre del método (`artist` → `artist_id`), pero la columna real en `last_fm_albums` (definida con `foreignIdFor(LastFmArtist::class)` y listada en `#[Fillable]`) es `last_fm_artist_id`. Al acceder a `$album->artist`, ejecutar `with('artist')` o usar `whereHas('artist', ...)`, la consulta apunta a la columna inexistente `last_fm_albums.artist_id` y falla en SQL. Debe declararse como `belongsTo(LastFmArtist::class, 'last_fm_artist_id')`.
2. **Ausencia de genéricos PHPDoc en relaciones y `@property` en la clase:** `artist(): BelongsTo` y `tracks(): HasMany` carecen de anotaciones `@return BelongsTo<LastFmArtist, $this>` / `@return HasMany<LastFmTrack, $this>` y de `@property` para sus columnas, impidiendo que herramientas de análisis estático infieran tipos concretos.
3. **Resolución implícita de tabla y ausencia de `HasFactory` / `casts()`:** Depende de la convención automática de nombres para `last_fm_albums` (sin `$table` o atributo `#[Table]` explícito), no incorpora `HasFactory` para factories en tests ni define `casts()`.
4. **Riesgo de duplicados en `last_fm_albums` por índice no único e integridad referencial laxa:** En `main`, la tabla solo cuenta con un índice no único (`lfm_albums_artist_name_index` sobre `['last_fm_artist_id', 'name']`) y la columna `last_fm_artist_id` se creó con `foreignIdFor(LastFmArtist::class)` sin `->constrained()`. Esto permite álbumes duplicados bajo concurrencia (además de que `PersistWeeklyChartAction` llama `LastFmAlbum::firstOrCreate` incluyendo `mbid` dentro de los criterios de búsqueda).
5. **Exposición a N+1 sin protecciones de carga:** No impone ni provee helpers/scopes para carga controlada de `artist` o `tracks`, por lo que iterar colecciones accediendo a `$album->tracks` provoca consultas N+1 (y `$album->artist` directamente falla por el bug #1).
