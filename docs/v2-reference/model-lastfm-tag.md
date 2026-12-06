# `App\Models\LastFmTag`

## 1. Propósito
Modelo Eloquent (`final`) que representa una etiqueta (tag) de Last.fm persistida en base de datos y su relación muchos-a-muchos con los tracks (`LastFmTrack`).

## 2. Firmas y Métodos / Propiedades Públicas
Leído directamente de [LastFmTag.php](file:///Users/felipegaitan/projects/laravel/lastfm_v3/app/Models/LastFmTag.php):

- **Declaración de clase:** `final class LastFmTag extends Model` (`declare(strict_types=1);`, namespace `App\Models`)
- **Atributos de clase:** `#[Fillable(['name'])]` — habilita asignación masiva únicamente para el campo `name`.
- **Métodos públicos:**
  - `public function tracks(): BelongsToMany` — Define la relación muchos-a-muchos hacia `LastFmTrack::class` usando la tabla pivote `'last_fm_tag_last_fm_track'` con claves `'last_fm_tag_id'` y `'last_fm_track_id'`.

## 3. Dependencias
- **Clases y atributos:**
  - `Illuminate\Database\Eloquent\Model`
  - `Illuminate\Database\Eloquent\Attributes\Fillable`
  - `Illuminate\Database\Eloquent\Relations\BelongsToMany`
  - `App\Models\LastFmTrack`
- **Tablas:**
  - Tabla del modelo: `last_fm_tags` (inferida por convención Eloquent; no define `$table` explícito).
  - Tabla pivote explícita: `last_fm_tag_last_fm_track` (`last_fm_tag_id`, `last_fm_track_id`).
- **Consumidores:** No se inspeccionaron otros archivos por alcance de lectura; por la relación definida, se vincula directamente con `LastFmTrack` a través de `last_fm_tag_last_fm_track`.

## 4. Qué problema resuelve frente a v1
- **Normalización relacional de tags:** Modela las etiquetas como entidad independiente (`LastFmTag`) vinculada por tabla pivote explícita (`last_fm_tag_last_fm_track`), en lugar de depender de estructuras desnormalizadas o acopladas sin relación Eloquent tipada.
- **Contrato de modelo estricto y acotado:** Adopta `declare(strict_types=1)`, clase `final`, tipo de retorno explícito (`BelongsToMany`) y el atributo de Laravel 13 `#[Fillable(['name'])]` para restringir de forma declarativa la asignación masiva a un único campo (`name`).
