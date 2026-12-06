# `App\Facades\LastFm`

Archivo fuente: [`app/Facades/LastFm.php`](../../app/Facades/LastFm.php)

## 1. Propósito

Facade de Laravel (`final class LastFm extends Facade`) que expone acceso estático a la instancia de `App\Clients\LastFmClient` registrada en el contenedor de servicios.

## 2. Firmas y Métodos / Propiedades Públicas

`App\Facades\LastFm` (`declare(strict_types=1);`, `@see LastFmClient`):

- **Propiedades públicas declaradas:** ninguna.
- **Métodos públicos declarados:** ninguno (expone dinámicamente los métodos de `App\Clients\LastFmClient` mediante `__callStatic` heredado de `Illuminate\Support\Facades\Facade`).
- **Método protegido declarado:**
  - `protected static function getFacadeAccessor(): string` — retorna `LastFmClient::class`.

## 3. Dependencias

- **De qué depende:**
  - `Illuminate\Support\Facades\Facade` (clase base de Facades de Laravel).
  - `App\Clients\LastFmClient` (binding en el contenedor de servicios devuelto por `getFacadeAccessor()`).
- **Quién lo consume:**
  - No inspeccionado en otros archivos del repositorio por restricción de alcance de lectura; cualquier consumidor que llame estáticamente a `App\Facades\LastFm` delega en `LastFmClient`.

## 4. Qué problema resuelve / mejoras

- Evita instanciar manualmente `LastFmClient` o propagar su inyección en puntos donde conviene una llamada estática concisa, delegando la resolución de dependencias al contenedor de Laravel.
- Facilita el mocking y desacople en pruebas unitarias/funcionales gracias a la resolución vía `Facade` (`LastFmClient::class`) y refuerza tipado estricto (`strict_types=1`, clase `final`).
