# `DatabaseSeeder` (`database/seeders/DatabaseSeeder.php`)

## 1. Propósito
Orquesta el seeding principal de la aplicación ejecutando `ResetLastFm` con los eventos de modelo deshabilitados y limpiando la caché de la aplicación al finalizar.

## 2. Firmas y Métodos / Propiedades Públicas

- **Namespace:** `Database\Seeders`
- **Declaración:** `final class DatabaseSeeder extends Seeder`
- **Traits:** `Illuminate\Database\Console\Seeds\WithoutModelEvents`
- **Métodos públicos:**
  - `public function run(): void` — Ejecuta `$this->call([ResetLastFm::class])` y luego dispara el comando Artisan `cache:clear` vía `$this->command?->call('cache:clear') ?? Artisan::call('cache:clear')`.
- **Propiedades públicas propias:** Ninguna declarada en el archivo (utiliza `$this->command` heredada de `Illuminate\Database\Seeder`).

## 3. Dependencias

- **Depende de:**
  - `Illuminate\Database\Seeder` (clase base que provee `call()` y `$this->command`).
  - `Illuminate\Database\Console\Seeds\WithoutModelEvents` (trait para suprimir eventos de Eloquent durante el seeding).
  - `Illuminate\Support\Facades\Artisan` (facade usada como fallback para ejecutar `cache:clear`).
  - `Database\Seeders\ResetLastFm` (`ResetLastFm::class`, seeder delegado en `run()`).
  - Comando Artisan `cache:clear`.
- **Tablas directas:** Ninguna referenciada directamente en `DatabaseSeeder.php` (el trabajo sobre datos se delega a `ResetLastFm`).
- **Quién lo consume:** Punto de entrada estándar de Laravel para `php artisan db:seed` y `RefreshDatabase` / `DatabaseSeeder` en pruebas o reinicios de base de datos.

## 4. Qué problema resuelve / mejoras

- **Prevención de caché obsoleta:** Al ejecutar `cache:clear` inmediatamente después de `ResetLastFm::class`, evita que la aplicación sirva entradas cacheadas desincronizadas tras reiniciar los datos de Last.fm.
- **Resiliencia fuera de CLI:** El operador null-safe con fallback (`$this->command?->call('cache:clear') ?? Artisan::call('cache:clear')`) resuelve el fallo potencial cuando `DatabaseSeeder::run()` se invoca programáticamente sin contexto de comando Artisan (`$this->command` nulo).
- **Aislamiento de eventos y tipado estricto:** Usa `WithoutModelEvents` para evitar disparos innecesarios de observers/listeners durante el seeding, e incorpora `declare(strict_types=1)` y clase `final`.
