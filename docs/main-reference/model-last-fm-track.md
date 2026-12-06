# `App\Models\LastFmTrack` (referencia `main`)

Fuente verificada en `main`: `app/Models/LastFmTrack.php` (`declare(strict_types=1)`).

## 1. Propósito

Representa una pista musical (track) persistida desde Last.fm dentro de la tabla `last_fm_tracks`, vinculándola con su artista, álbum, etiquetas (`tags`), conteos históricos (`playcounts`) y presets de charts semanales (`presets`). Actúa como entidad central del dominio para consultar y relacionar tracks en los charts y catálogos sincronizados.

## 2. Firmas y Métodos / Propiedades Públicas

Clase: `final class LastFmTrack extends Model`

Atributos de clase (Laravel Eloquent):
- `#[Fillable(['name', 'mbid', 'last_fm_artist_id', 'last_fm_album_id'])]`
- `#[Hidden(['created_at', 'updated_at'])]`

| Miembro | Visibilidad | Firma exacta | Retorno / Rol |
| --- | --- | --- | --- |
| `album` | `public` | `album(): BelongsTo` | Relación `belongsTo(LastFmAlbum::class)` |
| `artist` | `public` | `artist(): BelongsTo` | Relación `belongsTo(LastFmArtist::class)` |
| `byArtistName` | `public` (`#[Scope]`) | `byArtistName(string $artistName): void` | Scope local que filtra por `artist.name` |
| `playcounts` | `public` | `playcounts(): HasMany` | Relación `hasMany(LastFmTrackPlaycounts::class)` |
| `presets` | `public` | `presets(): BelongsToMany` | Relación `belongsToMany(LastFmChartPreset::class, 'last_fm_chart_preset_track', 'last_fm_track_id', 'last_fm_chart_preset_id')->withPivot(['playcount', 'rank'])->withTimestamps()` |
| `tags` | `public` | `tags(): BelongsToMany` | Relación `belongsToMany(LastFmTag::class)` |

## 3. Dependencias

- **Framework / Eloquent:**
  - `Illuminate\Database\Eloquent\Model`
  - Atributos: `Illuminate\Database\Eloquent\Attributes\Fillable`, `Hidden`, `Scope`
  - Relaciones: `Illuminate\Database\Eloquent\Relations\BelongsTo`, `BelongsToMany`, `HasMany`
- **Modelos relacionados:**
  - `App\Models\LastFmAlbum`
  - `App\Models\LastFmArtist`
  - `App\Models\LastFmTrackPlaycounts`
  - `App\Models\LastFmChartPreset`
  - `App\Models\LastFmTag`
- **Tablas en BD (según migraciones de `main`):**
  - `last_fm_tracks` (`id`, `last_fm_artist_id`, `last_fm_album_id`, `name`, `mbid`, `created_at`, `updated_at`)
  - `last_fm_albums`, `last_fm_artists`, `last_fm_track_playcounts`, `last_fm_chart_presets`, `last_fm_tags`
  - Pivotes: `last_fm_chart_preset_track` (con `playcount`, `rank`, `timestamps`) y `last_fm_tag_last_fm_track` (con `timestamps`)

## 4. Errores, Bugs o Falencias detectadas en `main`

1. **Bug crítico en `#[Scope] byArtistName(string $artistName): void`:**
   - **Firma incompatible (`TypeError` en runtime):** En Laravel, los métodos marcados con `#[Scope]` reciben `Illuminate\Database\Eloquent\Builder $query` como primer argumento (y suelen declararse `protected`). Al declarar `string $artistName` como primer parámetro con `declare(strict_types=1)`, invocar `LastFmTrack::byArtistName('...')` pasa el `Builder` en `$artistName` y dispara un `TypeError`.
   - **Uso incorrecto de `$this` en lugar de `$query`:** El cuerpo llama a `$this->whereHas(...)` sobre la instancia del modelo en vez de mutar el `$query` recibido, por lo que nunca aplicaría el filtro al builder original.
2. **Claves foráneas mal resueltas en `album()` y `artist()`:**
   - `album()` llama `$this->belongsTo(LastFmAlbum::class)` sin pasar `'last_fm_album_id'`. Eloquent infiere la FK desde el nombre del método (`album_id`), mientras la columna real (y declarada en `#[Fillable]`) es `last_fm_album_id`.
   - `artist()` llama `$this->belongsTo(LastFmArtist::class)` sin pasar `'last_fm_artist_id'`. Eloquent infiere `artist_id` en lugar de `last_fm_artist_id`. Esto rompe tanto `$track->artist` / `$track->album` como consultas con `whereHas('artist', ...)` (como la que intenta `byArtistName`) o eager loading.
3. **Acoplamiento con modelo/tabla heredada (`playcounts()`):**
   - Mantiene la relación `hasMany(LastFmTrackPlaycounts::class)` (modelo con nombre en plural `LastFmTrackPlaycounts`) junto a la nueva estructura basada en `presets()` (`last_fm_chart_preset_track`), dejando conviviendo ambos mecanismos de conteo en el mismo modelo.
4. **Inconsistencia menor de timestamps en `tags()`:**
   - La tabla pivote `last_fm_tag_last_fm_track` define `timestamps()`, pero `tags()` retorna `$this->belongsToMany(LastFmTag::class)` sin `->withTimestamps()`, a diferencia de `presets()`.
