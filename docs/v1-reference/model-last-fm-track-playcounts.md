# `LastFmTrackPlaycounts` (`app/Models/LastFmTrackPlaycounts.php`)

## 1. Propósito
Modelo Eloquent `final` en `App\Models` que modela el registro de reproducciones (`playcount`) y posición (`rank`) de una pista (`LastFmTrack`) dentro de un chart (`LastFmChart`). Funciona como entidad relacional de detalle por chart sin duplicar la entidad de la pista.

## 2. Firmas y Métodos / Propiedades Públicas
Archivo: `app/Models/LastFmTrackPlaycounts.php` (`declare(strict_types=1);`)

- **Clase:** `final class LastFmTrackPlaycounts extends Model`
- **Atributo `#[Fillable]`:** `['last_fm_chart_id', 'last_fm_track_id', 'playcount', 'rank']`
- **Atributo `#[Hidden]`:** `['created_at', 'updated_at']`
- **`public function chart(): BelongsTo`** — retorna `$this->belongsTo(LastFmChart::class, 'last_fm_chart_id')`.
- **`public function track(): BelongsTo`** — retorna `$this->belongsTo(LastFmTrack::class, 'last_fm_track_id')`.

## 3. Dependencias
- **Framework / Eloquent:**
  - `Illuminate\Database\Eloquent\Model`
  - `Illuminate\Database\Eloquent\Attributes\Fillable`
  - `Illuminate\Database\Eloquent\Attributes\Hidden`
  - `Illuminate\Database\Eloquent\Relations\BelongsTo`
- **Modelos del dominio:**
  - `App\Models\LastFmChart` (FK `last_fm_chart_id`)
  - `App\Models\LastFmTrack` (FK `last_fm_track_id`)
- **Tabla de BD:** No define `$table` explícitamente; por convención de Eloquent corresponde a `last_fm_track_playcounts` (inferido, no declarado en el archivo).
- **Consumidores:** No observables directamente en `app/Models/LastFmTrackPlaycounts.php` (alcance limitado a este archivo).

## 4. Qué problema resuelve / mejoras
- Desacopla las métricas variables por periodo/chart (`playcount`, `rank`) de la entidad base `LastFmTrack` mediante relaciones `BelongsTo` explícitas hacia `LastFmChart` y `LastFmTrack`.
- Estandariza la asignación masiva (`#[Fillable]`) y la serialización limpia (`#[Hidden]` para timestamps) usando atributos de PHP 8 en una clase `final` con `strict_types=1`, reduciendo boilerplate respecto a propiedades protegidas tradicionales.
