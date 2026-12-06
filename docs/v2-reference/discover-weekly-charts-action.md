# `DiscoverWeeklyChartsAction`

**Archivo:** [`app/Actions/LastFm/DiscoverWeeklyChartsAction.php`](../../app/Actions/LastFm/DiscoverWeeklyChartsAction.php)

## 1. Propósito

Action encargada de obtener el perfil de un usuario de Last.fm y descubrir su listado de ventanas de charts semanales válidas, descartando aquellas anteriores a su fecha de registro (`registeredAt`). Empaqueta ambos resultados en un DTO `DiscoveredChartsData` listo para ser procesado aguas abajo.

## 2. Firmas y Métodos / Propiedades Públicas

`final class DiscoverWeeklyChartsAction` (namespace `App\Actions\LastFm`, `strict_types=1`). No expone propiedades públicas (su única propiedad `$client` es `private readonly`).

| Miembro | Visibilidad | Firma | Retorno / Detalle |
| --- | --- | --- | --- |
| `__construct` | `public` | `__construct(private readonly LastFmClient $client)` | Inyecta el cliente HTTP de Last.fm. |
| `run` | `public static` | `run(string $user): DiscoveredChartsData` | Resuelve la clase mediante `app(self::class)` y delega en `execute($user)`. |
| `execute` | `public` | `execute(string $user): DiscoveredChartsData` | Obtiene el perfil, filtra las ventanas con `$window->isOnOrAfter($profile->registeredAt)`, reindexa con `->values()` y retorna `DiscoveredChartsData`. |

## 3. Dependencias

- **Clases y DTOs importados:**
  - `App\Clients\LastFmClient` — invoca `fetchUserProfile(string $user)` y `fetchWeeklyChartWindows(string $user)`.
  - `App\Data\LastFm\ChartWindowData` — usado en el closure de filtrado mediante `isOnOrAfter($profile->registeredAt)`.
  - `App\Data\LastFm\DiscoveredChartsData` — DTO retornado con los argumentos nombrados `profile` y `windows`.
- **Helpers / Facades:**
  - `app(self::class)` (helper del contenedor de servicios de Laravel) en `run()`. No usa facades directamente.
- **Tablas de base de datos:**
  - Ninguna directa; opera exclusivamente sobre respuestas del cliente y DTOs en memoria.
- **Quién lo consume:**
  - Al haberse inspeccionado únicamente este archivo, los consumidores concretos no figuran en él; por su interfaz (`run(string $user)` / `execute(string $user)`), está diseñado para ser invocado por comandos Artisan u orquestadores de sincronización semanal de Last.fm *(inferido de su contrato público)*.

## 4. Qué problema resuelve frente a v1

- **Evita sincronizar ventanas inválidas previas al registro:** al cruzar `fetchWeeklyChartWindows($user)` contra `$profile->registeredAt` mediante `ChartWindowData::isOnOrAfter()`, elimina semanas históricas anteriores a la existencia de la cuenta que generarían peticiones HTTP innecesarias o registros vacíos/erróneos.
- **Desacoplamiento y contrato tipado:** separa la fase de descubrimiento de semanas en una Action de responsabilidad única con `strict_types=1` y retorno `DiscoveredChartsData`, superando acoplamientos monolíticos en comandos o manipulación de arreglos sin tipado.
- **Índices consistentes:** aplica `->values()` tras `->filter()` para entregar una colección secuencial limpia sin huecos de claves al siguiente paso del pipeline.
