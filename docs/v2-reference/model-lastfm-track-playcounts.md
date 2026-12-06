# `LastFmTrackPlaycounts` (`App\Models\LastFmTrackPlaycounts`)

Archivo fuente: [`app/Models/LastFmTrackPlaycounts.php`](../../app/Models/LastFmTrackPlaycounts.php)

## 1. Propósito

Modelo Eloquent final que representa el registro de reproducciones (`playcount`) y posición (`rank`) de una pista (`LastFmTrack`) dentro de un chart semanal (`LastFmChart`). Actúa como entidad relacional entre un chart específico y una pista normalizada.

## 2. Firmas y Métodos / Propiedades Públicas

- **Clase:** `final class LastFmTrackPlaycounts extends Model` (`declare(strict_types=1);`)
- **Atributos de clase:**
  - `#[Fillable(['last_fm_chart_id', 'last_fm_track_id', 'playcount', 'rank'])]`
  - `#[Hidden(['created_at', 'updated_at'])]`
- **Métodos públicos:**
  - `public function chart(): BelongsTo` — Retorna `$this->belongsTo(LastFmChart::class, 'last_fm_chart_id')`.
  - `public function track(): BelongsTo` — Retorna `$this->belongsTo(LastFmTrack::class, 'last_fm_track_id')`.
- **Propiedades públicas declaradas:** Ninguna declarada explícitamente en la clase.

## 3. Dependencias

- **Framework / Eloquent:**
  - `Illuminate\Database\Eloquent\Model`
  - `Illuminate\Database\Eloquent\Relations\BelongsTo`
  - `Illuminate\Database\Eloquent\Attributes\Fillable`
  - `Illuminate\Database\Eloquent\Attributes\Hidden`
- **Modelos del dominio:**
  - `App\Models\LastFmChart` (vía clave foránea `last_fm_chart_id`)
  - `App\Models\LastFmTrack` (vía clave foránea `last_fm_track_id`)
- **Tabla asociada (inferida por convención Eloquent):** `last_fm_track_playcounts` (la clase no sobrescribe `$table`).
- **Consumidores:** No inspeccionados (alcance restringido exclusivamente a `app/Models/LastFmTrackPlaycounts.php`).

## 4. Qué problema resuelve frente a v1

- **Desacoplamiento métrico por chart:** Modela explícitamente `playcount` y `rank` como entidad vinculada a `last_fm_chart_id` y `last_fm_track_id` con relaciones tipadas (`chart(): BelongsTo`, `track(): BelongsTo`), evitando mezclar métricas semanales variables en la entidad maestra del track.
- **Contratos modernos y estrictos (PHP 8.3+ / Laravel 13):** Usa `declare(strict_types=1)`, clase `final` y atributos nativos `#[Fillable]` y `#[Hidden]` en lugar de propiedades dinámicas o arreglos heredables (`$fillable`, `$hidden`), reduciendo superficie de mutación accidental y ruido en serialización (`created_at`, `updated_at` ocultos).
