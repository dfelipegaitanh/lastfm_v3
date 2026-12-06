# `App\Models\LastFmArtist` (Referencia `main`)

> Fuente inspeccionada: `git show main:app/Models/LastFmArtist.php` (y migraciones/modelos relacionados en `main`).

## 1. Propósito

Modelo Eloquent `final` que representa un artista de Last.fm persistido en la tabla `last_fm_artists`. Centraliza la asignación masiva de `name`, `mbid` e `image_url`, oculta los timestamps al serializar y expone relaciones hacia sus álbumes (`LastFmAlbum`), tracks (`LastFmTrack`) y conteos de reproducción (`LastFmTrackPlaycounts`).

## 2. Firmas y Métodos / Propiedades Públicas

- **Clase:** `final class LastFmArtist extends Model`
- **Atributos de clase:** `#[Fillable(['name', 'mbid', 'image_url'])]`, `#[Hidden(['created_at', 'updated_at'])]`
- **Propiedades públicas declaradas:** ninguna explícita en el archivo (atributos Eloquent de tabla: `id`, `name`, `mbid`, `image_url`, `created_at`, `updated_at`).

| Elemento | Visibilidad / Tipo | Firma / Detalle | Descripción |
| :--- | :--- | :--- | :--- |
| `#[Fillable(...)]` | Atributo PHP | `Fillable(['name', 'mbid', 'image_url'])` | Habilita asignación masiva únicamente para `name`, `mbid` e `image_url`. |
| `#[Hidden(...)]` | Atributo PHP | `Hidden(['created_at', 'updated_at'])` | Oculta los timestamps en la serialización a array/JSON. |
| `albums()` | `public` | `public function albums(): HasMany` | Retorna `$this->hasMany(LastFmAlbum::class)` usando `last_fm_artist_id`. |
| `playcounts()` | `public` | `public function playcounts(): HasManyThrough` | Retorna `$this->hasManyThrough(LastFmTrackPlaycounts::class, LastFmTrack::class)`. |
| `tracks()` | `public` | `public function tracks(): HasMany` | Retorna `$this->hasMany(LastFmTrack::class)` usando `last_fm_artist_id`. |

## 3. Dependencias

- **Clases y atributos PHP/Laravel:**
  - `Illuminate\Database\Eloquent\Model` (clase base Eloquent).
  - `Illuminate\Database\Eloquent\Attributes\Fillable` (control de *mass assignment*).
  - `Illuminate\Database\Eloquent\Attributes\Hidden` (ocultación de atributos al serializar).
  - `Illuminate\Database\Eloquent\Relations\HasMany` (tipo de retorno de `albums()` y `tracks()`).
  - `Illuminate\Database\Eloquent\Relations\HasManyThrough` (tipo de retorno de `playcounts()`).
- **Modelos relacionados:**
  - `App\Models\LastFmAlbum`
  - `App\Models\LastFmTrack`
  - `App\Models\LastFmTrackPlaycounts`
- **Tablas de base de datos (resolución por convención de Laravel en `main`):**
  - `last_fm_artists`: `id`, `name` (índice único `lfm_artists_name_unique`), `mbid` (`nullable`), `image_url` (`string(500)`, `nullable`), `created_at`, `updated_at`.
  - `last_fm_albums`: clave foránea `last_fm_artist_id` (índice `lfm_albums_artist_name_index`).
  - `last_fm_tracks`: clave foránea `last_fm_artist_id` (índice `lfm_tracks_artist_album_name_index`).
  - `last_fm_track_playcounts`: tabla destino de `playcounts()` vía `last_fm_tracks` (`last_fm_track_id`).

## 4. Errores, Bugs o Falencias detectadas en `main`

- **Acoplamiento de `playcounts()` al esquema legado (`LastFmTrackPlaycounts`):** `playcounts()` apunta exclusivamente a `LastFmTrackPlaycounts` (`last_fm_track_playcounts`) mediante `HasManyThrough`, sin reflejar las tablas de presets introducidas en `main` (`last_fm_chart_presets` y `last_fm_chart_preset_track`). Además, el modelo destino `LastFmTrackPlaycounts` tiene errores propios (nombre en plural, `track()` declarado como `HasOne` en lugar de `BelongsTo`, y `last_fm_chart_id` ausente de `#[Fillable]`).
- **Ausencia de normalización y casts para `name`, `mbid` e `image_url`:** El modelo no define `casts()` ni mutadores; cadenas vacías (`''`) provenientes de la API de Last.fm en `mbid` o `image_url` se persisten sin convertirse a `null`, y `name` carece de normalización (`trim` / casing) frente al índice único `lfm_artists_name_unique` (riesgo de duplicados por mayúsculas o espacios en motores *case-sensitive* como SQLite o PostgreSQL).
- **Sin tipado genérico PHPDoc ni trait `HasFactory`:** `albums()`, `playcounts()` y `tracks()` carecen de anotaciones `@return` con genéricos (`HasMany<LastFmAlbum, $this>`, etc.) y la clase no declara `@property` para sus columnas ni usa `HasFactory`, lo que reduce la cobertura de análisis estático y dificulta la creación de fixtures en tests.
- **Nota sobre N+1, estado `static` y manejo de errores:** `LastFmArtist.php` no contiene estado `static`, consultas directas con N+1 ni bloques `try/catch`; el cache estático en memoria (`$artistIdMap`) y las llamadas `firstOrCreate` sobre este modelo viven en `PersistWeeklyChartAction`.
