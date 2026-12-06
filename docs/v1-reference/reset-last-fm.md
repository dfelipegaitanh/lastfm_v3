# ResetLastFm

## 1. Propósito

`Database\Seeders\ResetLastFm` es un seeder de Laravel (`final class`) encargado de vaciar por completo todas las tablas de dominio de Last.fm en la base de datos mediante `truncate()`. Desactiva temporalmente las restricciones de llaves foráneas durante el truncado para reiniciar los datos y los contadores autoincrementales sin errores de integridad referencial.

## 2. Firmas y Métodos / Propiedades Públicas

Clase `Database\Seeders\ResetLastFm extends Illuminate\Database\Seeder`:

- `public function run(): void` — Ejecuta el bloque `Schema::withoutForeignKeyConstraints(function (): void { ... })` y trunca secuencialmente:
  - `LastFmChart::truncate()`
  - `LastFmArtist::truncate()`
  - `LastFmTrack::truncate()`
  - `LastFmTrackPlaycounts::truncate()`
  - `LastFmAlbum::truncate()`
  - `LastFmTag::truncate()`
  - `DB::table('last_fm_tag_last_fm_track')->truncate()`
- Propiedades públicas propias: ninguna definida.

## 3. Dependencias

- **Clase base y Facades:**
  - `Illuminate\Database\Seeder`
  - `Illuminate\Support\Facades\Schema`
  - `Illuminate\Support\Facades\DB`
- **Modelos Eloquent truncados:**
  - `App\Models\LastFmChart`
  - `App\Models\LastFmArtist`
  - `App\Models\LastFmTrack`
  - `App\Models\LastFmTrackPlaycounts`
  - `App\Models\LastFmAlbum`
  - `App\Models\LastFmTag`
- **Tablas referenciadas directamente:**
  - `last_fm_tag_last_fm_track` (tabla pivote truncada vía `DB::table(...)`).
- **Consumidores:** No se leyeron otros archivos del repositorio; por herencia de `Illuminate\Database\Seeder`, está pensado para invocarse mediante el runner de seeders de Laravel (`db:seed`).

## 4. Qué problema resuelve / mejoras

- **Reinicio limpio del dominio Last.fm sin migraciones destructivas:** Permite limpiar todas las entidades sincronizadas (charts, artistas, tracks, playcounts, álbumes, tags y la tabla pivote `last_fm_tag_last_fm_track`) sin reconstruir el esquema completo de la base de datos ni afectar tablas ajenas al dominio.
- **Evita fallos por orden de dependencias FK:** Al envolver los `truncate()` dentro de `Schema::withoutForeignKeyConstraints(...)`, evita errores de restricción referencial entre tablas relacionadas durante el vaciado.
- **Deuda / puntos de atención observables:**
  - El listado de modelos y la tabla pivote `last_fm_tag_last_fm_track` están hardcodeados en `run()`; cualquier tabla o pivote nuevo en el dominio Last.fm debe agregarse manualmente para evitar datos huérfanos.
  - No incluye protección por entorno (p. ej., bloqueo en producción) ni confirmación interactiva dentro del método `run()`.
