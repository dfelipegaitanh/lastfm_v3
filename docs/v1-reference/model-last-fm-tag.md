# `LastFmTag` (`app/Models/LastFmTag.php`)

## 1. Propósito
Modelo Eloquent (`final`) que representa una etiqueta (tag) de Last.fm dentro del dominio de la aplicación y define su relación muchos-a-muchos con los tracks musicales (`LastFmTrack`).

## 2. Firmas y Métodos / Propiedades Públicas

### `App\Models\LastFmTag` (`final class LastFmTag extends Model`)
- **Atributo de clase:** `#[Fillable(['name'])]` (habilita asignación masiva únicamente para `name`).
- **Método público:**
  - `public function tracks(): BelongsToMany` — Retorna `$this->belongsToMany(LastFmTrack::class, 'last_fm_tag_last_fm_track', 'last_fm_tag_id', 'last_fm_track_id')`.
- **Propiedades públicas declaradas en la clase:** Ninguna explícita (hereda el comportamiento de `Illuminate\Database\Eloquent\Model`).

## 3. Dependencias
- **Clases y atributos:**
  - `Illuminate\Database\Eloquent\Model`
  - `Illuminate\Database\Eloquent\Attributes\Fillable`
  - `Illuminate\Database\Eloquent\Relations\BelongsToMany`
  - `App\Models\LastFmTrack` (modelo destino de la relación `tracks()`)
- **Tablas:**
  - `last_fm_tags` (por convención de Eloquent al no redefinir `$table`)
  - `last_fm_tag_last_fm_track` (tabla pivote explícita con llaves `last_fm_tag_id` y `last_fm_track_id`)
- **Consumidores:** No inspeccionados en este archivo (solo se leyó `app/Models/LastFmTag.php`); expone la relación `tracks()` para consultas Eloquent de tracks asociados a un tag.

## 4. Qué problema resuelve / mejoras
- **Normalización de etiquetas musicales:** Desacopla los tags de Last.fm en una entidad dedicada vinculada vía tabla pivote (`last_fm_tag_last_fm_track`), evitando repetir strings o estructuras desnormalizadas en cada track.
- **Mapeo explícito de pivote:** Declara explícitamente tabla pivote y claves foráneas (`last_fm_tag_id`, `last_fm_track_id`) para evitar errores por convenciones de nombres compuestos con prefijo `LastFm`.
- **Seguridad y tipado estricto:** Usa `declare(strict_types=1);`, clase `final`, tipo de retorno `BelongsToMany` y atributo `#[Fillable(['name'])]` de Laravel para restringir asignación masiva al campo `name`.
