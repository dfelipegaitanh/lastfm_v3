# `FetchWeeklyTracksAction`

Archivo fuente: `app/Actions/LastFm/FetchWeeklyTracksAction.php`

## 1. Propósito

Obtiene la lista semanal de tracks de un usuario en Last.fm para el rango de fechas de un `LastFmChart`, filtra los resultados según el límite de ranking indicado y los enriquece con metadatos de álbum y tags mediante `getTrackInfo`. Devuelve una `Illuminate\Support\Collection` de arrays normalizados listos para su posterior procesamiento o persistencia.

## 2. Firmas y Métodos / Propiedades Públicas

Clase: `App\Actions\LastFm\FetchWeeklyTracksAction` (`final class`) — sin propiedades públicas.

- `public static function run(string $user, int $limit, LastFmChart $chart): Collection`
  Resuelve la clase desde el contenedor (`app(self::class)`) y delega en `execute($user, $limit, $chart)`.
- `public function execute(string $user, int $limit, LastFmChart $chart): Collection`
  Consulta `LastFm::getWeeklyTrackList($user, $chart->from->timestamp, $chart->to->timestamp)`, filtra con `($track['@attr']['rank'] ?? 0) <= $limit` y transforma cada elemento en un `array` con las claves:
  - `artist` (`string`)
  - `artist_mbid` (`string`)
  - `track` (`string`)
  - `track_mbid` (`string`)
  - `playcount` (`int`)
  - `rank` (`int`)
  - `album` (`mixed`, por defecto `'Unknown Album'`)
  - `album_mbid` (`mixed`, por defecto `''` si no consulta `getTrackInfo`, o el resultado de `data_get($trackInfo->get('album'), 'mbid')`)
  - `tags` (`array`)

## 3. Dependencias

- **Depende de:**
  - `App\Facades\LastFm` (`getWeeklyTrackList`, `getTrackInfo`)
  - `App\Models\LastFmChart` (accede a `$chart->from->timestamp` y `$chart->to->timestamp`)
  - `Illuminate\Support\Collection`
  - Helpers de Laravel: `app()`, `data_get()`
- **Consumidores:**
  - No se inspeccionaron otros archivos en esta lectura; por su interfaz estática `run()`, está diseñado para ser invocado desde comandos Artisan, jobs u otras acciones de sincronización semanal.

## 4. Qué problema resuelve / mejoras

- **Problema que resuelve:** Centraliza la obtención, recorte por ranking y enriquecimiento de tracks semanales desde dos endpoints distintos de Last.fm (`getWeeklyTrackList` + `getTrackInfo`), desacoplando el mapeo de la API cruda (`#text`, `@attr.rank`, `toptags.tag`) de la lógica de persistencia.
- **Cuellos de botella y deuda técnica observada en el código:**
  - **Patrón N+1 sobre HTTP:** Ejecuta `LastFm::getTrackInfo($artist, $trackName)` de forma secuencial por cada track dentro del `map()`, multiplicando las peticiones externas según `$limit`.
  - **Contrato sin tipado fuerte:** Devuelve arrays asociativos sin DTO explícito e introduce inconsistencia menor de nulabilidad en `album_mbid` (`''` cuando falta artista/track vs. `null` posible desde `data_get`).
  - **Borde en filtro de ranking:** `($track['@attr']['rank'] ?? 0) <= $limit` permite pasar registros sin `@attr.rank` al evaluarlos como `0`.
