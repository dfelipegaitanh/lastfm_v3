# `LastFmAlbum` (`app/Models/LastFmAlbum.php`)

## 1. Propósito
Modelo Eloquent `final` (`App\Models\LastFmAlbum`) que representa un álbum del dominio Last.fm en base de datos, modelando su pertenencia a un artista (`LastFmArtist`) y su relación con múltiples pistas (`LastFmTrack`).

## 2. Firmas y Métodos / Propiedades Públicas
**Clase:** `final class LastFmAlbum extends Illuminate\Database\Eloquent\Model` (`declare(strict_types=1);`)

**Atributos de clase:**
- `#[Fillable(['last_fm_artist_id', 'name', 'mbid'])]`: permite asignación masiva únicamente para `last_fm_artist_id`, `name` y `mbid`.
- `#[Hidden(['created_at', 'updated_at'])]`: excluye `created_at` y `updated_at` de la serialización a array/JSON.

**Métodos públicos:**
- `public function artist(): BelongsTo` — relación `belongsTo(LastFmArtist::class, 'last_fm_artist_id')`.
- `public function tracks(): HasMany` — relación `hasMany(LastFmTrack::class, 'last_fm_album_id')`.

## 3. Dependencias
- **Clases y atributos del framework:**
  - `Illuminate\Database\Eloquent\Model`
  - `Illuminate\Database\Eloquent\Attributes\Fillable`
  - `Illuminate\Database\Eloquent\Attributes\Hidden`
  - `Illuminate\Database\Eloquent\Relations\BelongsTo`
  - `Illuminate\Database\Eloquent\Relations\HasMany`
- **Modelos del dominio:** `App\Models\LastFmArtist` (clave foránea `last_fm_artist_id`) y `App\Models\LastFmTrack` (clave foránea `last_fm_album_id`).
- **Tabla:** por convención de Eloquent al no definir `$table`, apunta a `last_fm_albums`.
- **Consumidores:** no verificados en esta sesión (lectura restringida exclusivamente a `app/Models/LastFmAlbum.php`).

## 4. Qué problema resuelve / mejoras
- **Modelo relacional explícito y soporte para `mbid`:** desacopla los álbumes de artistas y pistas con claves foráneas explícitas (`last_fm_artist_id`, `last_fm_album_id`) e incorpora `mbid` para identificación única externa.
- **Seguridad y serialización declarativa:** aplica `strict_types=1`, clase `final`, lista blanca de asignación masiva mediante el atributo `#[Fillable]` (estilo Laravel moderno sin propiedades `$fillable`/`$hidden` tradicionales) y ocultamiento automático de `created_at`/`updated_at` en respuestas serializadas.
