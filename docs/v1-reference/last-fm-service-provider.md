# `LastFmServiceProvider`

Archivo fuente: `app/Providers/LastFmServiceProvider.php`

## 1. Propósito
`App\Providers\LastFmServiceProvider` es el service provider encargado de registrar el cliente HTTP de Last.fm en el contenedor de inyección de dependencias de Laravel. Su única responsabilidad actual es exponer `App\Clients\LastFmClient` como singleton dentro del ciclo de vida de la aplicación.

## 2. Firmas y Métodos / Propiedades Públicas
Clase: `final class LastFmServiceProvider extends ServiceProvider` (`namespace App\Providers`, `strict_types=1`).

- `public function boot(): void` — Hook de arranque del provider; actualmente vacío (`//`).
- `public function register(): void` — Registra `LastFmClient::class` mediante `$this->app->singleton(LastFmClient::class, function (): LastFmClient { return new LastFmClient; })`.
- Propiedades públicas propias: ninguna declarada en la clase (únicamente las heredadas de `Illuminate\Support\ServiceProvider`).

## 3. Dependencias
- **Depende de:**
  - `Illuminate\Support\ServiceProvider` (clase base y acceso al contenedor vía `$this->app`).
  - `App\Clients\LastFmClient` (clase concreta instanciada dentro del singleton).
- **Tablas / Facades:** Ninguna directa en este archivo.
- **Quién lo consume:** El kernel/bootstrap de providers de Laravel al ejecutar `register()` y `boot()`, y cualquier clase, comando o acción que resuelva `App\Clients\LastFmClient` desde el contenedor de servicios (consumidores externos no inspeccionados por alcance de lectura).

## 4. Qué problema resuelve / mejoras
- **Centralización y reutilización de instancia:** Al registrar `LastFmClient` como `singleton`, evita construir múltiples instancias redundantes por request o ejecución CLI y concentra su creación en un solo punto.
- **Punto único de evolución:** Facilita inyectar configuración o dependencias al constructor de `LastFmClient` en el futuro dentro de `register()` sin modificar a quienes lo consumen.
- **Deuda técnica menor / margen de mejora:** `boot()` está vacío (puede omitirse si no se usará) y el closure de `singleton` ejecuta `new LastFmClient` sin parámetros, por lo que no inyecta aún configuración explícita desde el contenedor o `config()`.
