# `App\Models\LastFmTag` (Referencia `main`)

> Fuente inspeccionada: `git show main:app/Models/LastFmTag.php` (y migraciones/modelos relacionados en `main`).

## 1. Propósito

Modelo Eloquent `final` que representa una etiqueta o género musical (`tag`) de Last.fm persistido en la tabla `last_fm_tags`. Centraliza la asignación masiva del campo `name` y expone la relación muchos-a-muchos hacia los tracks (`LastFmTrack`) asociados a cada etiqueta.

## 2. Firmas y Métodos / Propiedades Públicas

- **Clase:** `final class LastFmTag extends Model`
- **Atributos de clase:** `#[Fillable(['name'])]`
- **Propiedades públicas declaradas:** ninguna explícita en la clase (atributos Eloquent de tabla: `id`, `name`, `created_at`, `updated_at`).

| Elemento | Visibilidad / Tipo | Firma / Detalle | Descripción |
| :--- | :--- | :--- | :--- |
| `#[Fillable(['name'])]` | Atributo PHP | `Fillable(['name'])` | Permite asignación masiva únicamente para `name`. |
| `tracks()` | `public` | `public function tracks(): BelongsToMany` | Retorna `$this->belongsToMany(LastFmTrack::class)` hacia `last_fm_tag_last_fm_track`. |

## 3. Dependencias

- **Clases y atributos PHP/Laravel:**
  - `Illuminate\Database\Eloquent\Model` (clase base Eloquent).
  - `Illuminate\Database\Eloquent\Attributes\Fillable` (control de *mass assignment*).
  - `Illuminate\Database\Eloquent\Relations\BelongsToMany` (tipo de retorno de `tracks()`).
  - `App\Models\LastFmTrack` (modelo destino de la relación muchos-a-muchos).
- **Tablas de base de datos (resolución por convención de Laravel en `main`):**
  - `last_fm_tags`: `id`, `name` (índice único `lfm_tags_name_unique`), `created_at`, `updated_at`.
  - `last_fm_tag_last_fm_track`: tabla pivote con `id`, `last_fm_tag_id`, `last_fm_track_id` (índice único `lfm_tag_track_unique`), `created_at`, `updated_at`.

## 4. Errores, Bugs o Falencias detectadas en `main`

- **Omisión de `->withTimestamps()` en `tracks()`:** La tabla pivote `last_fm_tag_last_fm_track` define `$table->timestamps()`, pero `tracks()` devuelve `$this->belongsToMany(LastFmTrack::class)` sin `->withTimestamps()`. Al adjuntar o sincronizar relaciones (`attach`/`sync`), `created_at` y `updated_at` en el pivote quedan en `NULL`.
- **Sin `#[Hidden]` para timestamps (inconsistencia con `LastFmTrack`):** A diferencia de `LastFmTrack` en `main` (que usa `#[Hidden(['created_at', 'updated_at'])]`), `LastFmTag` no oculta `created_at` ni `updated_at`, exponiendo columnas internas si el modelo se serializa directamente.
- **Falta de normalización en `name` frente a unicidad case-sensitive:** El modelo no define cast/mutador para normalizar `name` (por ejemplo, `trim`/minúsculas), delegándolo al llamador. Con `lfm_tags_name_unique` en motores case-sensitive (como SQLite o PostgreSQL), `"Rock"` y `"rock"` pueden persistirse como tags distintos.
- **Sin tipado genérico PHPDoc ni `HasFactory`:** `tracks()` carece de `@return BelongsToMany<LastFmTrack, $this>` y la clase no incluye `HasFactory` ni anotaciones `@property`, reduciendo la seguridad estática bajo `strict_types=1` y dificultando la creación de datos con factories en tests.
- **Nota sobre N+1, estado `static` y errores:** `LastFmTag.php` no contiene estado `static`, consultas directas (N+1) ni bloques de manejo de errores; el mapa estático y la carga de tags en `main` residen fuera del modelo (en `PersistWeeklyChartAction`).
