# `App\Models\LastFmTrackPlaycounts` (referencia `main`)

Archivo fuente en `main`: `app/Models/LastFmTrackPlaycounts.php`

## 1. Propósito

Modelo Eloquent (`final`) que representa la tabla puente/registro de reproducciones semanales (`last_fm_track_playcounts`) vinculando una pista (`LastFmTrack`) con un chart semanal (`LastFmChart`), junto con su conteo de reproducciones (`playcount`) y posición (`rank`). En `main` actúa como destino de escritura masiva vía `upsert` en `PersistWeeklyChartAction` y como punto de acceso relacional desde `LastFmChart` y `LastFmTrack`.

## 2. Firmas y Métodos / Propiedades Públicas

Declaración de clase y atributos PHP en `main`:

- **Clase:** `final class LastFmTrackPlaycounts extends Model` (`declare(strict_types=1);`)
- **`#[Fillable(['playcount', 'last_fm_track_id', 'rank'])]`**: habilita asignación masiva únicamente para `playcount`, `last_fm_track_id` y `rank`.
- **`#[Hidden(['created_at', 'updated_at'])]`**: oculta las columnas de timestamps al serializar el modelo.
- **Métodos públicos:**
  - `public function chart(): HasOne` — devuelve `$this->hasOne(LastFmChart::class, 'id', 'last_fm_chart_id')`.
  - `public function track(): HasOne` — devuelve `$this->hasOne(LastFmTrack::class, 'id', 'last_fm_track_id')`.

*(No define propiedades públicas declaradas explícitamente, ni `casts()`, scopes, accessors o métodos estáticos propios.)*

## 3. Dependencias

- **Clases de Laravel / Eloquent:**
  - `Illuminate\Database\Eloquent\Attributes\Fillable`
  - `Illuminate\Database\Eloquent\Attributes\Hidden`
  - `Illuminate\Database\Eloquent\Model`
  - `Illuminate\Database\Eloquent\Relations\HasOne`
- **Modelos del dominio:**
  - `App\Models\LastFmChart` (vía `chart()`)
  - `App\Models\LastFmTrack` (vía `track()`)
- **Tabla en base de datos:**
  - `last_fm_track_playcounts` (resolución implícita por convención de Eloquent): columnas `id`, `last_fm_track_id`, `last_fm_chart_id`, `playcount` (`integer`), `rank` (`unsignedInteger`, nullable), `created_at`, `updated_at`, con índice único `lfm_playcounts_chart_track_unique` sobre `(['last_fm_chart_id', 'last_fm_track_id'])`.

## 4. Errores, Bugs o Falencias detectadas en `main`

1. **Relaciones inversas mal modeladas (`HasOne` en lugar de `BelongsTo`):**
   - `chart()` y `track()` están definidas como `HasOne` (`hasOne(LastFmChart::class, 'id', 'last_fm_chart_id')` y `hasOne(LastFmTrack::class, 'id', 'last_fm_track_id')`), cuando las llaves foráneas residen en `last_fm_track_playcounts` y los modelos padre (`LastFmChart::trackPlaycounts()`, `LastFmTrack::playcounts()`) declaran `HasMany`.
   - Semánticamente ambas deben ser `BelongsTo`. Definirlas como `HasOne` invierte la semántica de pertenencia, impide usar métodos nativos de `BelongsTo` (`associate()`, `dissociate()`, `whereBelongsTo()`) y genera problemas al resolver relaciones inversas o consultas relacionales dependientes del tipo de relación.
2. **`last_fm_chart_id` omitido en `#[Fillable]`:**
   - El atributo `#[Fillable(['playcount', 'last_fm_track_id', 'rank'])]` no incluye `last_fm_chart_id`.
   - En `main` este fallo queda enmascarado porque `PersistWeeklyChartAction::execute()` inserta filas con `LastFmTrackPlaycounts::upsert(...)` (que omite la protección `$fillable`). Sin embargo, cualquier creación directa con `LastFmTrackPlaycounts::create([...])` falla al descartar `last_fm_chart_id` y violar la restricción `NOT NULL` de la columna.
3. **Ausencia de `casts()` para columnas numéricas:**
   - El modelo no define `protected function casts(): array` para castear `playcount`, `rank`, `last_fm_chart_id` y `last_fm_track_id` como `'integer'`, dejando el tipo de retorno dependiente del driver de base de datos.
4. **Convención de nombre en plural (`LastFmTrackPlaycounts`):**
   - A diferencia del resto de modelos del dominio (`LastFmChart`, `LastFmTrack`, `LastFmArtist`, `LastFmAlbum`, `LastFmTag`, `LastFmChartPreset`), la clase está nombrada en plural.
5. **Acoplamiento con `LastFmChart::tracks()` (`HasManyThrough`) sujeto a desajuste de claves y esquema sin FK físicas:**
   - En su migración inicial (`2026_04_16_204234_create_last_fm_track_playcounts_table.php`), `foreignIdFor(LastFmTrack::class)` y `foreignIdFor(LastFmChart::class)` se definieron sin `->constrained()` ni `->cascadeOnDelete()`, por lo que la integridad referencial no está reforzada a nivel de motor SQL.
