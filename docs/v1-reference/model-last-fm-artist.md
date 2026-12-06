# `App\Models\LastFmArtist`

## 1. Propósito

Modelo Eloquent `final` que representa a un artista de Last.fm persistido en la aplicación (`name` y `mbid`). Expone las relaciones uno-a-muchos hacia sus álbumes (`LastFmAlbum`) y canciones (`LastFmTrack`) asociados mediante la clave foránea `last_fm_artist_id`.

## 2. Firmas y Métodos / Propiedades Públicas

Declarado en `app/Models/LastFmArtist.php` como `final class LastFmArtist extends Model` con `strict_types=1`.

| Tipo | Firma / Atributo | Detalle |
| :--- | :--- | :--- |
| Atributo de clase | `#[Fillable(['name', 'mbid'])]` | Campos asignables en masa (`name`, `mbid`). |
| Atributo de clase | `#[Hidden(['created_at', 'updated_at'])]` | Oculta las marcas de tiempo en serialización. |
| Método público | `public function albums(): HasMany` | Relación `hasMany` hacia `LastFmAlbum::class` con clave foránea `'last_fm_artist_id'`. |
| Método público | `public function tracks(): HasMany` | Relación `hasMany` hacia `LastFmTrack::class` con clave foránea `'last_fm_artist_id'`. |

## 3. Dependencias

- **Clase base y relaciones Eloquent:** `Illuminate\Database\Eloquent\Model`, `Illuminate\Database\Eloquent\Relations\HasMany`.
- **Atributos PHP de Laravel 13:** `Illuminate\Database\Eloquent\Attributes\Fillable`, `Illuminate\Database\Eloquent\Attributes\Hidden`.
- **Modelos relacionados (referenciados en el archivo):** `App\Models\LastFmAlbum`, `App\Models\LastFmTrack` (vinculados por `'last_fm_artist_id'`).
- **Tabla asociada (por convención Eloquent, no verificada en migraciones en esta lectura):** `last_fm_artists`.
- **Consumidores:** No verificados directamente al haberse restringido la lectura únicamente a `app/Models/LastFmArtist.php`; potencialmente consumido por acciones de persistencia/consulta del dominio Last.fm y por `LastFmAlbum` / `LastFmTrack` en sus relaciones inversas.

## 4. Qué problema resuelve / mejoras

- **Centralización normalizada del catálogo de artistas:** Evita duplicar `name` y `mbid` del artista en registros de álbumes o pistas al modelar la entidad raíz con relaciones explícitas `hasMany` sobre `last_fm_artist_id`.
- **Declaración moderna y contrato limpio de serialización:** Usa atributos nativos `#[Fillable]` y `#[Hidden]` en lugar de propiedades mutables tradicionales y marca la clase como `final` con tipado estricto (`strict_types=1`), excluyendo `created_at` y `updated_at` de las respuestas serializadas.
