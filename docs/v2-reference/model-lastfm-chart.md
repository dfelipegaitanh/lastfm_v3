# `App\Models\LastFmChart`

Referencia técnica de `app/Models/LastFmChart.php` (`declare(strict_types=1)`).

## 1. Propósito

Modelo Eloquent `final` que representa una ventana semanal de chart de Last.fm (`from`–`to`) asociada a un `user` y a un `play_count_limit`, gestionando su estado de sincronización (`synced`) y sus relaciones con los tracks y sus playcounts registrados.

## 2. Firmas y Métodos / Propiedades Públicas

### Configuración del modelo (Atributos y Casts)

- **Clase:** `final class LastFmChart extends Model` (tabla por convención Eloquent: `last_fm_charts`).
- **`#[WithoutTimestamps]`:** deshabilita `created_at` y `updated_at` automáticos en este modelo.
- **`#[Fillable]`:** `['from', 'to', 'user', 'synced', 'play_count_limit']`.
- **`#[Hidden]`:** `['created_at', 'updated_at']`.
- **`protected function casts(): array`:**
  - `'from' => 'datetime:Y-m-d H:i:s'`
  - `'to' => 'datetime:Y-m-d H:i:s'`
  - `'synced' => 'boolean'`

### Métodos públicos

| Método | Visibilidad / Tipo | Firma exacta | Comportamiento |
| :--- | :--- | :--- | :--- |
| `existingCharts` | `public static` | `existingCharts(string $user, int $limit): Collection` | Consulta los registros filtrando por `user` y `play_count_limit` y retorna una `Collection` indexada por `$c->from->timestamp` (`int`). |
| `forChart` | `public static` | `forChart(string\|int $from, string\|int $to, int $limit, string $user): static` | Crea y persiste una instancia con `from`, `to`, `user` y `play_count_limit`. |
| `markAsSynced` | `public` | `markAsSynced(): void` | Asigna `$this->synced = true` y ejecuta `$this->save()`. |
| `trackPlaycounts` | `public` | `trackPlaycounts(): HasMany` | Relación `hasMany` hacia `LastFmTrackPlaycounts` usando la clave foránea `'last_fm_chart_id'`. |
| `tracks` | `public` | `tracks(): BelongsToMany` | Relación `belongsToMany` hacia `LastFmTrack` mediante la tabla pivote `'last_fm_track_playcounts'` (`'last_fm_chart_id'`, `'last_fm_track_id'`), incluyendo pivote `['playcount', 'rank']` y `withTimestamps()`. |

## 3. Dependencias

- **Clases y atributos importados:**
  - `Illuminate\Database\Eloquent\Model`
  - `Illuminate\Database\Eloquent\Attributes\{Fillable, Hidden, WithoutTimestamps}`
  - `Illuminate\Database\Eloquent\Relations\{BelongsToMany, HasMany}`
  - `Illuminate\Support\Collection`
- **Modelos y tablas relacionados:**
  - `App\Models\LastFmTrackPlaycounts` (vía `last_fm_chart_id`).
  - `App\Models\LastFmTrack` (vía tabla pivote `last_fm_track_playcounts`).
- **Consumidores:** No se inspeccionaron otros archivos del repositorio (lectura restringida a `app/Models/LastFmChart.php`). Su API pública (`existingCharts`, `forChart`, `markAsSynced`, `trackPlaycounts`, `tracks`) expone las operaciones de consulta, creación, marcado de estado y lectura relacional de charts semanales.

## 4. Qué problema resuelve frente a v1

- **Eliminación de consultas N+1 al verificar semanas existentes:** `existingCharts(string $user, int $limit)` precarga los charts en una sola query y los indexa por `$c->from->timestamp`, permitiendo búsquedas en memoria por timestamp.
- **Aislamiento explícito por usuario y límite:** tanto `existingCharts()` como `forChart()` exigen `user` y `play_count_limit`, evitando colisiones o mezclas de charts entre distintos usuarios o umbrales de conteo.
- **Estado de sincronización verificable y tipado estricto:** incorpora `synced` (cast a `boolean`) con `markAsSynced()`, casts explícitos de fechas (`datetime:Y-m-d H:i:s`), clase `final` con `strict_types=1` y atributos declarativos de Laravel (`#[WithoutTimestamps]`, `#[Fillable]`, `#[Hidden]`) en lugar de propiedades mágicas sin tipado.
