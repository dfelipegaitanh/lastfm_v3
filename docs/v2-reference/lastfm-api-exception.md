# `App\Exceptions\LastFmApiException`

## 1. Propósito
Excepción de dominio inmutable (`final class`) encargada de representar fallos al invocar la API de Last.fm, preservando el contexto completo de la petición y el código de error correspondiente. Extiende `RuntimeException` y prioriza el código de error propio de Last.fm sobre el estado HTTP al inicializar el código base de la excepción.

## 2. Firmas y Métodos / Propiedades Públicas

### Declaración de clase
- `final class LastFmApiException extends RuntimeException` (en `App\Exceptions`, con `declare(strict_types=1);`)

### Constructor
- `public function __construct(string $message, public readonly string $method, public readonly array $params = [], public readonly ?int $apiErrorCode = null, public readonly ?int $httpStatus = null, ?Throwable $previous = null)`
  - `@param array<string, mixed> $params`
  - Ejecuta `parent::__construct($message, $apiErrorCode ?? $httpStatus ?? 0, $previous);`

### Propiedades públicas (`readonly`)
- `public readonly string $method`: nombre del método de la API de Last.fm invocado.
- `public readonly array $params = []` (`array<string, mixed>`): parámetros enviados en la llamada.
- `public readonly ?int $apiErrorCode = null`: código de error devuelto por la API de Last.fm, si aplica.
- `public readonly ?int $httpStatus = null`: código de estado HTTP de la respuesta, si aplica.

*(Hereda los métodos y propiedades estándar de `RuntimeException` / `Exception`, con `$code` resuelto mediante `$apiErrorCode ?? $httpStatus ?? 0`.)*

## 3. Dependencias
- **Depende de:**
  - `RuntimeException` (clase base).
  - `Throwable` (parámetro opcional `$previous` para encadenamiento de excepciones).
  - No depende de facades, servicios, modelos ni tablas de base de datos.
- **Consumidores:** No verificados en este documento por restricción de lectura exclusiva sobre `app/Exceptions/LastFmApiException.php`.

## 4. Qué problema resuelve frente a v1
- **Contexto estructurado e inmutable:** Evita el manejo ad-hoc de errores HTTP o excepciones genéricas sin trazabilidad, encapsulando en propiedades `public readonly` el método (`$method`), parámetros (`$params`), código de error de Last.fm (`$apiErrorCode`) y estado HTTP (`$httpStatus`).
- **Normalización de códigos de fallo y encadenamiento:** Unifica errores de transporte HTTP y errores lógicos devueltos por la API de Last.fm bajo un único contrato (`$apiErrorCode ?? $httpStatus ?? 0`) conservando la excepción original en `$previous`.
