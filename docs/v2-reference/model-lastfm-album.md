# `LastFmAlbum` (`app/Models/LastFmAlbum.php`)

## 1. Propósito

Modelo Eloquent (`final`, `strict_types=1`) que representa un álbum normalizado de Last.fm asociado a un artista (`LastFmArtist`) y a sus canciones (`LastFmTrack`). Centraliza la asignación masiva y la serialización ocultando las marcas de tiempo mediante atributos PHP de Eloquent.

## 2. Firmas y Métodos / Propiedades Públicas

- **Clase:** `App\Models\LastFmAlbum extends Illuminate\Database\Eloquent\Model` (`final`)
- **Atributos de clase:**
  - `#[Fillable(['last_fm_artist_id', 'name', 'mbid'])]`
  - `#[Hidden(['created_at', 'updated_at'])]`
- **Métodos públicos:**
  - `public function artist(): BelongsTo` — Relación `belongsTo` hacia `App\Models\LastFmArtist` usando la llave foránea `'last_fm_artist_id'`.
  - `public function tracks(): HasMany` — Relación `hasMany` hacia `App\Models\LastFmTrack` usando la llave foránea `'last_fm_album_id'`.

## 3. Dependencias

- **Clases y atributos del framework:**
  - `Illuminate\Database\Eloquent\Model`
  - `Illuminate\Database\Eloquent\Attributes\Fillable`
  - `Illuminate\Database\Eloquent\Attributes\Hidden`
  - `Illuminate\Database\Eloquent\Relations\BelongsTo`
  - `Illuminate\Database\Eloquent\Relations\HasMany`
- **Modelos y tabla relacionados:**
  - `App\Models\LastFmArtist` (vía `last_fm_artist_id`)
  - `App\Models\LastFmTrack` (vía `last_fm_album_id`)
  - Tabla asociada por convención Eloquent: `last_fm_albums` (sin `#[Table]` explícito en el archivo).
- **Consumidores:** No se inspeccionaron otros archivos PHP por restricción de alcance; por las relaciones declaradas, se vincula directamente con `LastFmArtist` y `LastFmTrack`.

## 4. Qué problema resuelve frente a v1

- **Normalización relacional:** Modela el álbum como entidad independiente con `last_fm_artist_id` y `mbid`, enlazando artistas y pistas por llave foránea en lugar de duplicar cadenas de texto de álbum en registros planos.
- **Contrato estricto de modelo (Laravel 13 / PHP 8.3+):** Reemplaza propiedades dinámicas tradicionales (`$fillable`, `$hidden`) y herencia abierta por `strict_types=1`, clase `final` y atributos declarativos (`#[Fillable]`, `#[Hidden]`), reduciendo mutaciones accidentales y exposición innecesaria de `created_at`/`updated_at`.
