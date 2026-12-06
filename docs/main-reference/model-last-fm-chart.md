# `App\Models\LastFmChart` (rama `main`)

Referencia técnica extraída de `main:app/Models/LastFmChart.php` (líneas 1–64).

## 1. Propósito

Modelo Eloquent (`final`) que representa un período de chart semanal de Last.fm asociado a un usuario (`from`, `to`, `user`, `synced`), centralizando sus relaciones con presets, conteos de reproducción y tracks. Además, expone helpers estáticos y de instancia para consultar charts existentes, crear registros y marcar un chart como sincronizado.

## 2. Firmas y Métodos / Propiedades Públicas

### Metadatos y configuración de clase (atributos PHP / propiedades protegidas)

- Declaración de clase: `final class LastFmChart extends Model` (`declare(strict_types=1);`)
- `#[WithoutTimestamps]` — Deshabilita la gestión automática de `created_at` y `updated_at`.
- `#[Fillable(['from', 'to', 'user', 'synced'])]` — Atributos asignables en masa.
- `#[Hidden(['created_at', 'updated_at'])]` — Atributos ocultos en serialización.
- `protected function casts(): array` — Casts definidos:
  - `'from' => 'datetime:Y-m-d H:i:s'`
  - `'to' => 'datetime:Y-m-d H:i:s'`
  - `'synced' => 'boolean'`

### Métodos públicos

- `public static function existingCharts(string $user): Collection`
  - Consulta todos los registros donde `user = $user` y retorna la colección indexada por `$c->from->timestamp`.
- `public static function forChart(string $from, string $to, string $user): static`
  - Crea y persiste una nueva instancia mediante `self::create(['from' => $from, 'to' => $to, 'user' => $user])`.
- `public function markAsSynced(): void`
  - Asigna `$this->synced = true` y ejecuta `$this->save()`.
- `public function presets(): HasMany`
  - Relación `hasMany` hacia `LastFmChartPreset::class`.
- `public function trackPlaycounts(): HasMany`
  - Relación `hasMany` hacia `LastFmTrackPlaycounts::class`.
- `public function tracks(): HasManyThrough`
  - Relación `hasManyThrough` hacia `LastFmTrack::class` a través de `LastFmTrackPlaycounts::class`.

*(No declara propiedades públicas explícitas ni constantes en el archivo.)*

## 3. Dependencias

- **Clase base y soporte de Laravel:**
  - `Illuminate\Database\Eloquent\Model`
  - `Illuminate\Support\Collection`
- **Atributos de Eloquent:**
  - `Illuminate\Database\Eloquent\Attributes\Fillable`
  - `Illuminate\Database\Eloquent\Attributes\Hidden`
  - `Illuminate\Database\Eloquent\Attributes\WithoutTimestamps`
- **Relaciones de Eloquent:**
  - `Illuminate\Database\Eloquent\Relations\HasMany`
  - `Illuminate\Database\Eloquent\Relations\HasManyThrough`
- **Modelos relacionados (`App\Models`):**
  - `LastFmChartPreset`
  - `LastFmTrackPlaycounts`
  - `LastFmTrack`
- **Tabla de base de datos:**
  - No define explícitamente `$table` ni atributo de tabla; por convención de Eloquent depende de la tabla `last_fm_charts` *(inferido por convención del framework)*.

## 4. Errores, Bugs o Falencias detectadas en `main`

1. **Bug potencial en `tracks()` por uso de `hasManyThrough` sin llaves personalizadas:**
   `return $this->hasManyThrough(LastFmTrack::class, LastFmTrackPlaycounts::class);` utiliza las claves foráneas por defecto de Eloquent (que esperan `last_fm_track_playcounts_id` en `last_fm_tracks`). Si `LastFmTrackPlaycounts` actúa como tabla intermedia con clave foránea hacia `LastFmTrack` (lo habitual en una relación chart-playcount-track), la consulta generada fallará por columna inexistente; correspondería especificar las llaves explícitas o usar `belongsToMany`.
2. **Contradicción/redundancia en atributos de timestamps:**
   Combina `#[WithoutTimestamps]` con `#[Hidden(['created_at', 'updated_at'])]`; si el modelo desactiva los timestamps, ocultar dichas columnas es redundante salvo que existan heredadas en BD sin gestión de Eloquent.
3. **Carga completa en memoria, falta de ordenamiento y riesgo de `null` en `existingCharts(string $user)`:**
   - Ejecuta `self::where('user', $user)->get()` cargando todas las columnas y todo el historial del usuario en memoria en lugar de proyectar solo columnas necesarias.
   - `keyBy(fn (LastFmChart $c) => $c->from->timestamp)` sobrescribe silenciosamente registros si hay colisión en `from->timestamp` y lanzaría un error fatal si `from` llegase `null` desde BD.
4. **Falta de idempotencia y estado inicial incompleto en `forChart()`:**
   - Llama directamente a `self::create(...)` sin `firstOrCreate` ni validación de fechas/rango, pudiendo duplicar charts o fallar ante índices únicos.
   - No inicializa `'synced' => false` en el payload de creación, por lo que la instancia recién creada en memoria no tendrá el atributo `synced` seteado hasta refrescar desde BD.
   - Usa tipo de retorno `: static` aunque la clase es `final`.
5. **Ignora fallos de persistencia en `markAsSynced()`:**
   Retorna `void` y descarta el resultado booleano de `$this->save()`, ocultando posibles fallos al guardar.
6. **Acoplamiento de consultas/creación mediante métodos estáticos en el modelo:**
   `existingCharts()` y `forChart()` mezclan lógica de repositorio/caso de uso dentro del modelo usando `self::...`, acoplando a los consumidores directamente a llamadas estáticas de Eloquent y dificultando pruebas aisladas.
7. **Ausencia de zona horaria explícita y tipado genérico:**
   `'from'` y `'to'` usan `'datetime:Y-m-d H:i:s'` sin especificar zona horaria explícita, y las relaciones/`Collection` carecen de PHPDoc genérico para análisis estático.
