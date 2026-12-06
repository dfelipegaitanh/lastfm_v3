# `App\Models\LastFmTrack`

Archivo fuente: [`app/Models/LastFmTrack.php`](file:///Users/felipegaitan/projects/laravel/lastfm_v3/app/Models/LastFmTrack.php)

## 1. Propósito

Modelo Eloquent `final` que representa una pista (track) de Last.fm y expone sus relaciones con artista, álbum, conteos de reproducciones y etiquetas. Además define un scope local para filtrar pistas por el nombre exacto del artista.

## 2. Firmas y Métodos / Propiedades Públicas

Declaración de clase (`strict_types=1`):

- `final class LastFmTrack extends Illuminate\Database\Eloquent\Model`

Configuración por atributos de clase (sin propiedades públicas declaradas explícitamente):

- `#[Fillable(['name', 'mbid', 'last_fm_artist_id', 'last_fm_album_id'])]` — atributos asignables en masa.
- `#[Hidden(['created_at', 'updated_at'])]` — campos ocultos en la serialización.

Métodos públicos:

- `public function album(): BelongsTo` — relación `belongsTo(LastFmAlbum::class, 'last_fm_album_id')`.
- `public function artist(): BelongsTo` — relación `belongsTo(LastFmArtist::class, 'last_fm_artist_id')`.
- `public function playcounts(): HasMany` — relación `hasMany(LastFmTrackPlaycounts::class, 'last_fm_track_id')`.
- `public function tags(): BelongsToMany` — relación `belongsToMany(LastFmTag::class, 'last_fm_tag_last_fm_track', 'last_fm_track_id', 'last_fm_tag_id')`.

Scopes locales (protegidos con atributo `#[Scope]`):

- `#[Scope] protected function byArtistName(Builder $query, string $artistName): void` — filtra la consulta usando `$query->whereHas('artist', ...)` donde `'name'` coincide con `$artistName`.

## 3. Dependencias

- **Clase base y atributos de Eloquent:**
  - `Illuminate\Database\Eloquent\Model`
  - `Illuminate\Database\Eloquent\Builder`
  - `Illuminate\Database\Eloquent\Attributes\Fillable`
  - `Illuminate\Database\Eloquent\Attributes\Hidden`
  - `Illuminate\Database\Eloquent\Attributes\Scope`
  - `Illuminate\Database\Eloquent\Relations\BelongsTo`
  - `Illuminate\Database\Eloquent\Relations\BelongsToMany`
  - `Illuminate\Database\Eloquent\Relations\HasMany`
- **Modelos relacionados:**
  - `App\Models\LastFmAlbum`
  - `App\Models\LastFmArtist`
  - `App\Models\LastFmTrackPlaycounts`
  - `App\Models\LastFmTag`
- **Tablas referenciadas explícitamente:**
  - `last_fm_tag_last_fm_track` (tabla pivote declarada en `tags()`, con claves `last_fm_track_id` y `last_fm_tag_id`).
- **Consumidores:** no observables directamente desde `app/Models/LastFmTrack.php` (archivo único inspeccionado).

## 4. Qué problema resuelve / mejoras

- **Modelo normalizado de pistas:** desacopla la entidad de pista (`name`, `mbid`) de sus entidades relacionadas (`LastFmArtist`, `LastFmAlbum`, `LastFmTrackPlaycounts`, `LastFmTag`) con claves foráneas explícitas en todas las relaciones.
- **Convenciones modernas de Laravel / PHP 8.3+:** usa `declare(strict_types=1)`, clase `final`, tipos de retorno estrictos y atributos PHP (`#[Fillable]`, `#[Hidden]`, `#[Scope]`) en lugar de propiedades mágicas o prefijos heredados.
- **Serialización limpia y consulta reutilizable:** oculta `created_at` y `updated_at` por defecto y encapsula el filtro relacional por nombre de artista en `byArtistName`.
