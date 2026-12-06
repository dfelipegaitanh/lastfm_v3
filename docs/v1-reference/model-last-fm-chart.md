# `LastFmChart` (`app/Models/LastFmChart.php`)

## 1. Propósito

Modelo Eloquent `final` que representa una ventana temporal de chart semanal de Last.fm (`from`–`to`) asociada a un usuario y un límite de reproducciones (`play_count_limit`), junto con su estado de sincronización (`synced`). Expone consultas de indexación por timestamp, creación del registro, marcado de sincronización y relaciones hacia los conteos y pistas del chart.

## 2. Firmas y Métodos / Propiedades Públicas

Declaración: `final class LastFmChart extends Model` (con `declare(strict_types=1)`).

### Atributos de clase y casts

- **`#[WithoutTimestamps]`**: desactiva la gestión automática de `created_at` y `updated_at` en el modelo.
- **`#[Fillable(['from', 'to', 'user', 'synced', 'play_count_limit'])]`**: atributos asignables en masa.
- **`#[Hidden(['created_at', 'updated_at'])]`**: atributos ocultos en serialización.
- **Casts (`casts(): array`)**:
  - `from`: `'datetime:Y-m-d H:i:s'`
  - `to`: `'datetime:Y-m-d H:i:s'`
  - `synced`: `'boolean'`

### Métodos públicos

| Método | Firma exacta | Comportamiento |
| --- | --- | --- |
| `existingCharts` | `public static function existingCharts(string $user, int $limit): Collection` | Consulta registros filtrados por `user` y `play_count_limit` e indexa la colección resultante por `$c->from->timestamp` (`int`). |
| `forChart` | `public static function forChart(string\|int $from, string\|int $to, int $limit, string $user): static` | Crea y persiste un nuevo `LastFmChart` con `from`, `to`, `user` y `play_count_limit`. |
| `markAsSynced` | `public function markAsSynced(): void` | Asigna `$this->synced = true` y ejecuta `$this->save()`. |
| `trackPlaycounts` | `public function trackPlaycounts(): HasMany` | Define relación `hasMany` hacia `LastFmTrackPlaycounts` con clave foránea `last_fm_chart_id`. |
| `tracks` | `public function tracks(): BelongsToMany` | Define relación `belongsToMany` hacia `LastFmTrack` vía pivote `last_fm_track_playcounts` (`last_fm_chart_id`, `last_fm_track_id`) con `withPivot(['playcount', 'rank'])` y `withTimestamps()`. |

## 3. Dependencias

- **Framework / Eloquent:**
  - `Illuminate\Database\Eloquent\Model`
  - `Illuminate\Database\Eloquent\Attributes\WithoutTimestamps`
  - `Illuminate\Database\Eloquent\Attributes\Fillable`
  - `Illuminate\Database\Eloquent\Attributes\Hidden`
  - `Illuminate\Database\Eloquent\Relations\HasMany`
  - `Illuminate\Database\Eloquent\Relations\BelongsToMany`
  - `Illuminate\Support\Collection`
- **Modelos y tablas relacionadas:**
  - Tabla del modelo (`last_fm_charts` por convención de Eloquent; no sobrescribe `$table`).
  - `App\Models\LastFmTrackPlaycounts` (relación `hasMany` mediante `last_fm_chart_id`).
  - `App\Models\LastFmTrack` (relación `belongsToMany` mediante tabla pivote `last_fm_track_playcounts`).
- **Consumidores:** No verificables únicamente a partir de `app/Models/LastFmChart.php` (los consumidores externos del modelo residen fuera de este archivo).

## 4. Qué problema resuelve / mejoras

- **Aislamiento por usuario y límite:** `existingCharts(string $user, int $limit)` acota la consulta por `user` y `play_count_limit`, evitando mezclar ventanas de sincronización entre configuraciones distintas.
- **Búsqueda en memoria por ventana temporal:** al indexar con `keyBy(fn (self $c): int => $c->from->timestamp)`, permite consultar charts ya registrados directamente por timestamp de inicio en memoria en lugar de lanzar consultas repetidas por cada semana.
- **Estado de sincronización explícito:** `markAsSynced()` centraliza el cierre del estado `synced = true` tras completar la carga de datos del chart.
- **Acceso estructurado a rankings:** `tracks()` expone directamente `playcount` y `rank` en la tabla pivote `last_fm_track_playcounts` junto con timestamps en la relación muchos-a-muchos, mientras `WithoutTimestamps` evita exigir `created_at`/`updated_at` en el propio modelo `LastFmChart`.
