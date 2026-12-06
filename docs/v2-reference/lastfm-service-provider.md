# `LastFmServiceProvider`

Referencia fuente: `app/Providers/LastFmServiceProvider.php`

## 1. Propósito

Registra `App\Clients\LastFmClient` como singleton en el contenedor de servicios de Laravel (`$this->app`). Actúa como punto dedicado de enlace de dependencias para `LastFmClient` dentro de `App\Providers`.

## 2. Firmas y Métodos / Propiedades Públicas

Clase: `App\Providers\LastFmServiceProvider` (`final class LastFmServiceProvider extends ServiceProvider`, `declare(strict_types=1);`).

- `public function boot(): void` — Método de arranque sin implementación actual (cuerpo vacío).
- `public function register(): void` — Registra `LastFmClient::class` como singleton mediante `$this->app->singleton(LastFmClient::class, function (): LastFmClient { return new LastFmClient; });`.
- Propiedades públicas propias: ninguna declarada en la clase (hereda de `Illuminate\Support\ServiceProvider`).

## 3. Dependencias

- **Depende de:**
  - `Illuminate\Support\ServiceProvider` (clase base).
  - `App\Clients\LastFmClient` (clase concreta instanciada y vinculada como singleton).
  - Contenedor de servicios de Laravel (`$this->app`) heredado de `ServiceProvider`.
  - Facades y tablas: no utiliza facades ni consulta tablas de base de datos.
- **Quién lo consume:**
  - El ciclo de arranque de Laravel para registrar el binding y los consumidores que resuelvan `App\Clients\LastFmClient` desde el contenedor (archivos consumidores fuera del alcance de lectura).

## 4. Qué problema resuelve frente a v1

Desacopla la instanciación de `LastFmClient` de sus consumidores y garantiza una única instancia compartida mediante `$this->app->singleton(...)`, evitando instanciaciones manuales repetidas y estandarizando la resolución por inyección de dependencias con tipado estricto (`strict_types=1`).
