# `FetchWeeklyTracksAction` (referencia de rama `main`)

> Fuente: `git show main:app/Actions/LastFm/FetchWeeklyTracksAction.php`  
> Namespace: `App\Actions\LastFm` | Declaración: `final class FetchWeeklyTracksAction` (`strict_types=1`)

## 1. Propósito

Obtiene desde la API de Last.fm el listado semanal de tracks correspondiente al usuario y rango de fechas (`from` / `to`) de un modelo `LastFmChart`, filtrando los resultados por umbral de reproducciones (`viral_limit`) o por posición máxima en el ranking (`play_count_limit`). Para cada track resultante consulta su información detallada individual y mapea la salida a una colección de DTOs `WeeklyTrackData`.

## 2. Firmas y Métodos / Propiedades Públicas

La clase **no define propiedades públicas** (ni constructor explícito).

| Visibilidad | Firma | Descripción |
| :--- | :--- | :--- |
| `public static` | `run(LastFmChart $chart): Collection` | Resuelve `app(self::class)` desde el contenedor y delega en `execute($chart)`. |
| `public` | `execute(LastFmChart $chart): Collection` | PHPDoc `@return Collection<int, WeeklyTrackData>`. Consulta `getWeeklyTrackList`, filtra por `viral_limit` o `play_count_limit`, enriquece cada track con `getTrackInfo` y retorna DTOs `WeeklyTrackData`. |

*Métodos privados auxiliares en `main` (para referencia):*
- `private function getArtist(array $track): string`
- `private function getTrackInfo(array $track): ?Collection`
- `private function getTrackName(array $track): string`

## 3. Dependencias

- **Facades / Servicios:**
  - `App\Facades\LastFm` — invoca `LastFm::getWeeklyTrackList(string|mixed $user, int $from, int $to)` y `LastFm::getTrackInfo(string $artist, string $trackName)`.
- **Modelos:**
  - `App\Models\LastFmChart` — accede a las propiedades `$chart->user`, `$chart->from->timestamp`, `$chart->to->timestamp`, `$chart->viral_limit` y `$chart->play_count_limit`. No realiza consultas directas a tablas ni usa `DB`.
- **DTOs:**
  - `App\Data\LastFm\WeeklyTrackData` — invoca `WeeklyTrackData::fromApi(array $track, ?Collection $trackInfo)`.
- **Framework / Helpers:**
  - `Illuminate\Support\Collection`
  - Helpers globales de Laravel: `app(self::class)` y `data_get(...)`.

## 4. Errores, Bugs o Falencias detectadas en `main`

1. **N+1 de peticiones HTTP externas (sin concurrencia ni caché en ejecución):**
   Dentro de `$weeklyTrackList->map(...)`, `execute()` invoca secuencialmente `$this->getTrackInfo($track)` → `LastFm::getTrackInfo($artist, $trackName)` por cada track filtrado. Una semana con decenas o cientos de tracks genera decenas/cientos de llamadas HTTP síncronas individuales, elevando latencia, riesgo de *timeout* y exposición a *rate limiting* de Last.fm. Tampoco memoiza tracks repetidos dentro del mismo ciclo.

2. **Bug de fallback a `0` en filtro por `rank` (`play_count_limit`):**
   ```php
   (int) ($track['@attr']['rank'] ?? 0) <= $chart->play_count_limit
   ```
   Si un ítem de la API omite `@attr.rank`, el valor por defecto `0` cumple `0 <= $chart->play_count_limit` para cualquier límite positivo, dejando pasar tracks sin rango válido en lugar de descartarlos.

3. **Evaluación *truthy* ambigua en `$chart->viral_limit`:**
   Usa `($chart->viral_limit) ? ... : ...` en lugar de validar explícitamente `!== null` o `> 0`. Si `viral_limit` vale `0`, se evalúa como *falsy* y aplica silenciosamente la rama de `play_count_limit`.

4. **Bug `Array to string conversion` en `getArtist()` (y riesgo análogo en `getTrackName()`):**
   ```php
   (string) (data_get($track, 'artist.#text') ?? data_get($track, 'artist.name') ?? data_get($track, 'artist') ?? '')
   ```
   Si `$track['artist']` llega como un `array` sin claves `#text` ni `name`, el tercer fallback `data_get($track, 'artist')` devuelve el arreglo completo; castearlo con `(string)` dispara un warning `Array to string conversion` de PHP y produce la cadena literal `'Array'`, evadiendo la guarda `if ($artist === '')` y consultando `LastFm::getTrackInfo('Array', $trackName)`. El mismo patrón ocurre en `getTrackName()` si `name` o `track` es un arreglo.

5. **Colección resultante con llaves no reindexadas:**
   `filter(...)` conserva las llaves originales del arreglo/colección antes de `map(...)`. Esto deja huecos en los índices (`Collection<int, WeeklyTrackData>` no secuencial), pudiendo serializarse como objeto JSON en lugar de array si se pasa directamente a respuestas HTTP/Inertia.

6. **Ausencia total de manejo de errores y null-safety:**
   - No hay `try/catch` en torno a `LastFm::getWeeklyTrackList`, `LastFm::getTrackInfo` ni `WeeklyTrackData::fromApi`. Un fallo transitorio al obtener `getTrackInfo` para un solo track aborta toda la sincronización semanal, pese a que `getTrackInfo()` declara retorno `?Collection` y `fromApi` acepta `trackInfo` nullable.
   - Accede directamente a `$chart->from->timestamp` y `$chart->to->timestamp` asumiendo que ambos atributos son objetos fecha no nulos.

7. **Acoplamiento a estado global / Facade estático:**
   - `run()` usa `app(self::class)` aunque la clase no tiene dependencias inyectadas por constructor.
   - Depende estáticamente de `App\Facades\LastFm` en lugar de recibir un cliente o contrato por inyección de dependencias.
