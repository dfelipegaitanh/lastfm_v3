# Referencia de `LastFmClient` (`main`)

Documentación técnica extraída directamente de `main:app/Clients/LastFmClient.php`.

## 1. Propósito

`App\Clients\LastFmClient` es el cliente HTTP encargado de consultar la API v2.0 de Last.fm para obtener información de usuarios, álbumes, pistas y charts semanales. Centraliza la configuración de conexión (`url`, `api_key`, `user`), el cacheo de respuestas en `Cache` y un registro estático en memoria de las peticiones realizadas.

## 2. Firmas y Métodos / Propiedades Públicas

- **Propiedades públicas:** Ninguna (todas las propiedades internas son `private`: `$apiKey`, `$baseUrl`, `static $callLog`, `$defaultUser`).
- **Métodos públicos:**
  - `public function __construct()`
  - `public static function getCallCount(): int`
  - `public static function getCallLog(): Collection`
  - `public static function resetCallLog(): void`
  - `public function getAlbumInfo(string $artist, string $album): Collection`
  - `public function getDefaultUser(): ?string`
  - `public function getTrackInfo(string $artist, string $track): Collection`
  - `public function getUserInfo(string $user): Collection`
  - `public function getWeeklyChartList(string $user): Collection`
  - `public function getWeeklyTrackList(string $user, int $from, int $to): Collection`

## 3. Dependencias

- **Clases y Facades:**
  - `Exception` (`\Exception`)
  - `Illuminate\Support\Collection`
  - `Illuminate\Support\Facades\Cache` (`Cache::forget()`, `Cache::rememberForever()`)
  - `Illuminate\Support\Facades\Http` (`Http::baseUrl()`)
- **Configuración (`config()`):**
  - `services.lastfm.url` (fallback: `'http://ws.audioscrobbler.com/2.0/'`)
  - `services.lastfm.key`
  - `services.lastfm.user`
- **Tablas de BD:** Ninguna de forma directa (solo depende del store configurado para `Cache`).

## 4. Errores, Bugs o Falencias detectadas en `main`

1. **Estado mutable estático (`private static array $callLog = []`):** Acumula cada llamada en memoria a nivel de clase sin límite de tamaño; en workers persistentes (queue, Octane) o entre tests genera fuga de memoria y contaminación de estado si no se invoca `resetCallLog()`.
2. **Cacheo infinito de respuestas vacías o mutables (`Cache::rememberForever`):** `resolve()` guarda para siempre incluso resultados `[]` o entidades que cambian con el tiempo (como `user.getinfo`).
3. **Bug lógico con `$cache = false`:** En `getWeeklyChartList()`, pasar `cache: false` borra la clave con `Cache::forget($cacheKey)` pero **igualmente ejecuta `Cache::rememberForever(...)`** justo después, por lo que sigue escribiendo y persistiendo el resultado en caché.
4. **Falso negativo ante errores de Last.fm con HTTP 200:** `getRequest()` solo valida `$response->successful()`. Si la API responde `200 OK` con un JSON de error de negocio (`{"error": ..., "message": "..."}`), `$response->json($dataKey)` retorna `null`, se convierte silenciosamente en `[]` y queda cacheado indefinidamente.
5. **`TypeError` potencial en el constructor:** Con `declare(strict_types=1)`, `private string $apiKey` recibe `config('services.lastfm.key')` sin valor por defecto; si la config es `null`, falla al instanciar la clase.
6. **Fallback HTTP sin cifrado:** El valor por defecto de `services.lastfm.url` usa `http://ws.audioscrobbler.com/2.0/` en lugar de `https://`, enviando la `api_key` en query params sin TLS si no se sobreescribe.
7. **Acoplamiento al esquema crudo de Last.fm y ausencia de DTOs:** Devuelve `Collection` sin tipado ni normalización de estructura (por ejemplo, casos donde la API devuelve un objeto asociativo en lugar de una lista cuando hay un único track), acoplando a los consumidores a los nombres de nodos JSON.
8. **Excepción genérica y falta de tipo de retorno interno:** `getRequest()` lanza `\Exception` genérica concatenando `json_encode($params)` y `$response->body()`, mientras que `private function client()` omite su tipo de retorno (`PendingRequest`).
9. **Clave de caché frágil (`md5($method.serialize($params))`):** Depende del orden de las claves de `$params` y no contempla `$dataKey` ni `$baseUrl`.
10. **Acoplamiento estático a facades (`Http`, `Cache`, `config`) y clase `final` sin contrato/interfaz:** Dificulta la sustitución o el desacople en pruebas sin depender del contenedor y facades de Laravel.
