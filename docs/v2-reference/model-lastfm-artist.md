# `App\Models\LastFmArtist` (`app/Models/LastFmArtist.php`)

## 1. Propósito
Modelo Eloquent `final` que representa a un artista de Last.fm en la tabla `last_fm_artists` y expone sus relaciones hacia álbumes (`LastFmAlbum`) y canciones (`LastFmTrack`). Es el modelo compartido de catálogo de artistas usado tanto por el pipeline legacy (v1) como por el pipeline paralelo v2.

## 2. Firmas y Métodos / Propiedades Públicas

Definido en `namespace App\Models;` con `declare(strict_types=1);`:

```php
#[Fillable(['name', 'mbid'])]
#[Hidden(['created_at', 'updated_at'])]
final class LastFmArtist extends Model
```

| Elemento | Tipo / Firma | Detalle real en código |
| :--- | :--- | :--- |
| Atributo `#[Fillable]` | `['name', 'mbid']` | Campos asignables en masa del artista. |
| Atributo `#[Hidden]` | `['created_at', 'updated_at']` | Oculta las marcas de tiempo al serializar el modelo. |
| `albums()` | `public function albums(): HasMany` | Retorna `$this->hasMany(LastFmAlbum::class, 'last_fm_artist_id')`. |
| `tracks()` | `public function tracks(): HasMany` | Retorna `$this->hasMany(LastFmTrack::class, 'last_fm_artist_id')`. |

*(No declara métodos estáticos, scopes ni propiedades públicas propias adicionales.)*

## 3. Dependencias

- **Clases y atributos de framework:**
  - `Illuminate\Database\Eloquent\Model`
  - `Illuminate\Database\Eloquent\Attributes\Fillable`
  - `Illuminate\Database\Eloquent\Attributes\Hidden`
  - `Illuminate\Database\Eloquent\Relations\HasMany`
- **Modelos relacionados:**
  - `App\Models\LastFmAlbum` (vía `last_fm_artist_id`)
  - `App\Models\LastFmTrack` (vía `last_fm_artist_id`)
- **Tabla de base de datos:**
  - `last_fm_artists` (`id`, `name` con índice único `lfm_artists_name_unique`, `mbid` nullable, `created_at`, `updated_at`). Sin foreign keys físicas hacia otras tablas; la integridad referencial depende del código.
- **Consumidores en el dominio:**
  - **Pipeline v2:** `TrackMetadataResolver` (lectura batch mediante relaciones de `LastFmTrack`) y `WeeklyChartCatalogWriter` (escritura set-based por lote).
  - **Pipeline v1 (legacy):** `PersistWeeklyChartAction` (resolución individual vía `firstOrCreate`).
  - **Utilidades/Seeders:** `ResetLastFm` (`TRUNCATE` de las tablas `last_fm_*`).

## 4. Qué problema resuelve frente a v1

El archivo `LastFmArtist.php` en sí no fue bifurcado ni modificado para v2: comparte la misma definición con atributos PHP (`#[Fillable]`, `#[Hidden]`, `final class`, `strict_types=1`). La mejora frente a v1 proviene de cómo el pipeline v2 lo utiliza sobre la tabla `last_fm_artists`:

- **Elimina el cuello de botella N+1 y estado `static`:** en v1, `PersistWeeklyChartAction` resolvía artistas uno por uno con `firstOrCreate` y un mapa `static $artistIdMap` persistente en memoria. En v2, `WeeklyChartCatalogWriter` inserta todos los artistas de la semana en bloque (`insertOrIgnore`) y resuelve sus IDs en un único `SELECT` dentro de `DB::transaction()`, sin estado global entre corridas.
- **Matching estable por `name` sin duplicados por `mbid`:** en v2 el criterio único de catálogo descansa exclusivamente en `name` (`UNIQUE lfm_artists_name_unique`), evitando fallos de coincidencia o divergencias cuando Last.fm omite o cambia el `mbid` entre respuestas.
