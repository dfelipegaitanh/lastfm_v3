# DTOs y Enum de Last.fm v2 (`App\Data\LastFm`)

## 1. Propósito

Conjunto de nueve DTOs inmutables (`final readonly class` con `strict_types=1`) y un enum respaldado por `string` que tipan y normalizan los payloads de la API de Last.fm, los resultados del procesamiento por semana y los resúmenes de telemetría de ejecución. Actúan como contrato interno estricto entre la ingesta externa, la persistencia de dominio y la presentación tabular/CLI.

---

## 2. Firmas y Métodos / Propiedades Públicas

### `ChartWindowData` (`app/Data/LastFm/ChartWindowData.php`)
`final readonly class ChartWindowData`

| Miembro | Firma / Tipo | Detalle |
|---|---|---|
| Propiedad `$from` | `public int $from` | Timestamp Unix de inicio de la ventana. |
| Propiedad `$to` | `public int $to` | Timestamp Unix de fin de la ventana. |
| `__construct` | `public function __construct(public int $from, public int $to)` | Constructor con promoción de propiedades. |
| `fromApi` | `public static function fromApi(array $payload): self` | Lee `$payload['from'] ?? 0` y `$payload['to'] ?? 0` casteados a `int` (`array<string, mixed>`). |
| `isOnOrAfter` | `public function isOnOrAfter(int $timestamp): bool` | Retorna `$this->to >= $timestamp`. |
| `periodLabel` | `public function periodLabel(): string` | Formatea ambos timestamps en UTC/Carbon como `'Y-m-d - Y-m-d'`. |

---

### `DiscoveredChartsData` (`app/Data/LastFm/DiscoveredChartsData.php`)
`final readonly class DiscoveredChartsData`

| Miembro | Firma / Tipo | Detalle |
|---|---|---|
| Propiedad `$profile` | `public LastFmUserProfileData $profile` | Perfil normalizado del usuario de Last.fm. |
| Propiedad `$windows` | `public Collection $windows` | `Collection<int, ChartWindowData>` con las ventanas semanales descubiertas. |
| `__construct` | `public function __construct(public LastFmUserProfileData $profile, public Collection $windows)` | Constructor con promoción de propiedades. |

---

### `LastFmUserProfileData` (`app/Data/LastFm/LastFmUserProfileData.php`)
`final readonly class LastFmUserProfileData`

| Miembro | Firma / Tipo | Detalle |
|---|---|---|
| Propiedad `$username` | `public string $username` | Nombre de usuario normalizado con `mb_trim` (o `$fallbackUsername`). |
| Propiedad `$registeredAt` | `public int $registeredAt` | Timestamp Unix de registro del usuario. |
| `__construct` | `public function __construct(public string $username, public int $registeredAt)` | Constructor con promoción de propiedades. |
| `fromApi` | `public static function fromApi(array $payload, string $fallbackUsername): self` | Acepta `$payload['user']` o raíz; toma `name` no vacío o `$fallbackUsername`, y `registered.unixtime ?? registered.#text ?? 0` como `int`. |

---

### `WeeklyTrackEntryData` (`app/Data/LastFm/WeeklyTrackEntryData.php`)
`final readonly class WeeklyTrackEntryData`

| Miembro | Firma / Tipo | Detalle |
|---|---|---|
| Propiedad `$artist` | `public string $artist` | Nombre del artista. |
| Propiedad `$artistMbid` | `public string $artistMbid` | MBID del artista (o `''`). |
| Propiedad `$track` | `public string $track` | Nombre de la pista (`name`). |
| Propiedad `$trackMbid` | `public string $trackMbid` | MBID de la pista (o `''`). |
| Propiedad `$playcount` | `public int $playcount` | Reproducciones en la ventana semanal. |
| Propiedad `$rank` | `public int $rank` | Posición en el chart semanal. |
| `__construct` | `public function __construct(public string $artist, public string $artistMbid, public string $track, public string $trackMbid, public int $playcount, public int $rank)` | Constructor con promoción de propiedades. |
| `fromApi` | `public static function fromApi(array $payload): self` | Soporta artista en `artist.#text` o `artist` string; lee `artist.mbid`, `name`, `mbid`, `playcount` (`int`) y `@attr.rank` (`int`). |
| `lookupKey` | `public function lookupKey(): string` | Retorna `$this->artist . "\0" . $this->track` como clave única de búsqueda en memoria. |

---

### `TrackMetadataData` (`app/Data/LastFm/TrackMetadataData.php`)
`final readonly class TrackMetadataData`

| Miembro | Firma / Tipo | Detalle |
|---|---|---|
| Constante `UNKNOWN_ALBUM` | `public const string UNKNOWN_ALBUM = 'Unknown Album'` | Valor por defecto cuando el álbum viene vacío o ausente. |
| Propiedad `$album` | `public string $album` | Título del álbum normalizado con `mb_trim` (o `UNKNOWN_ALBUM`). |
| Propiedad `$albumMbid` | `public ?string $albumMbid` | MBID del álbum o `null` si está vacío. |
| Propiedad `$tags` | `public array $tags` | `array<int, string>` de etiquetas únicas normalizadas. |
| `__construct` | `public function __construct(public string $album, public ?string $albumMbid, public array $tags)` | Constructor con promoción de propiedades. |
| `fromApi` | `public static function fromApi(array $payload): self` | Acepta `$payload['track']` o raíz; normaliza `album.title`, `album.mbid` y `toptags.tag` (objeto único, lista o string), filtrando vacíos y duplicados. |
| `unknown` | `public static function unknown(): self` | Fábrica de fallback con `UNKNOWN_ALBUM`, `albumMbid: null` y `tags: []`. |

---

### `EnrichedWeeklyTrackData` (`app/Data/LastFm/EnrichedWeeklyTrackData.php`)
`final readonly class EnrichedWeeklyTrackData`

| Miembro | Firma / Tipo | Detalle |
|---|---|---|
| Propiedad `$entry` | `public WeeklyTrackEntryData $entry` | Entrada semanal cruda del chart. |
| Propiedad `$metadata` | `public TrackMetadataData $metadata` | Metadatos enriquecidos (`album`, `albumMbid`, `tags`). |
| `__construct` | `public function __construct(public WeeklyTrackEntryData $entry, public TrackMetadataData $metadata)` | Constructor con promoción de propiedades. |
| `toTableRow` | `public function toTableRow(): array` | Retorna `array{artist: string, album: string, track: string, playcount: int}` listo para renderizado tabular. |

---

### `WeekSyncStatus` (`app/Data/LastFm/WeekSyncStatus.php`)
`enum WeekSyncStatus: string`

| Caso | Valor respaldado (`string`) | Significado |
|---|---|---|
| `AlreadySynced` | `'already_synced'` | La semana ya estaba sincronizada previamente. |
| `Empty` | `'empty'` | La ventana semanal no devolvió pistas. |
| `Failed` | `'failed'` | Ocurrió un error al sincronizar la semana. |
| `Synced` | `'synced'` | La semana se sincronizó correctamente. |

---

### `WeekSyncResultData` (`app/Data/LastFm/WeekSyncResultData.php`)
`final readonly class WeekSyncResultData`

| Miembro | Firma / Tipo | Detalle |
|---|---|---|
| Propiedad `$chart` | `public LastFmChart $chart` | Modelo Eloquent `LastFmChart` asociado a la semana. |
| Propiedad `$status` | `public WeekSyncStatus $status` | Estado tipado del resultado semanal. |
| Propiedad `$tracks` | `public Collection $tracks` | `Collection<int, EnrichedWeeklyTrackData>` de pistas procesadas. |
| Propiedad `$errorMessage` | `public ?string $errorMessage = null` | Mensaje de error opcional cuando falla la semana. |
| `__construct` | `public function __construct(public LastFmChart $chart, public WeekSyncStatus $status, public Collection $tracks, public ?string $errorMessage = null)` | Constructor con promoción de propiedades. |

---

### `SyncTelemetrySnapshotData` (`app/Data/LastFm/SyncTelemetrySnapshotData.php`)
`final readonly class SyncTelemetrySnapshotData`

| Miembro | Firma / Tipo | Detalle |
|---|---|---|
| Propiedad `$apiCalls` | `public int $apiCalls` | Total de llamadas HTTP realizadas a Last.fm. |
| Propiedad `$cacheHits` | `public int $cacheHits` | Total de aciertos de caché. |
| Propiedad `$apiCallsByMethod` | `public array $apiCallsByMethod` | `array<string, int>` desglosado por método API. |
| Propiedad `$dbQueries` | `public int $dbQueries` | Total de consultas ejecutadas en base de datos. |
| Propiedad `$dbQueriesByType` | `public array $dbQueriesByType` | `array<string, int>` desglosado por tipo de consulta. |
| `__construct` | `public function __construct(public int $apiCalls, public int $cacheHits, public array $apiCallsByMethod, public int $dbQueries, public array $dbQueriesByType)` | Constructor con promoción de propiedades. |

---

### `SyncRunSummaryData` (`app/Data/LastFm/SyncRunSummaryData.php`)
`final readonly class SyncRunSummaryData`

| Miembro | Firma / Tipo | Detalle |
|---|---|---|
| Propiedad `$user` | `public string $user` | Usuario de Last.fm sincronizado. |
| Propiedad `$limit` | `public int $limit` | Límite de pistas aplicado por consulta/semana. |
| Propiedad `$registeredAt` | `public int $registeredAt` | Timestamp Unix de registro del usuario. |
| Propiedad `$totalWeeks` | `public int $totalWeeks` | Total de semanas evaluadas en la corrida. |
| Propiedad `$syncedCount` | `public int $syncedCount` | Cantidad de semanas sincronizadas. |
| Propiedad `$skippedCount` | `public int $skippedCount` | Cantidad de semanas omitidas. |
| Propiedad `$emptyCount` | `public int $emptyCount` | Cantidad de semanas vacías. |
| Propiedad `$failedCount` | `public int $failedCount` | Cantidad de semanas fallidas. |
| Propiedad `$elapsedSeconds` | `public float $elapsedSeconds` | Duración total de la ejecución en segundos. |
| Propiedad `$telemetry` | `public SyncTelemetrySnapshotData $telemetry` | Snapshot consolidado de llamadas API, caché y BD. |
| `__construct` | `public function __construct(public string $user, public int $limit, public int $registeredAt, public int $totalWeeks, public int $syncedCount, public int $skippedCount, public int $emptyCount, public int $failedCount, public float $elapsedSeconds, public SyncTelemetrySnapshotData $telemetry)` | Constructor con promoción de propiedades. |

---

## 3. Dependencias

- **Clases y librerías externas usadas dentro de `App\Data\LastFm`:**
  - `Carbon\CarbonImmutable` (en `ChartWindowData::periodLabel()`).
  - `Illuminate\Support\Collection` (en `DiscoveredChartsData` y `WeekSyncResultData`).
  - `App\Models\LastFmChart` (en `WeekSyncResultData`, vínculo directo al registro en tabla de charts).
  - Helpers globales de Laravel/PHP: `data_get`, `mb_trim`, `sprintf`, `is_array`, `is_string`, `array_key_exists`, `in_array`.
  - No utilizan facades ni ejecutan consultas SQL o peticiones HTTP directas.
- **Composición interna (quién consume a quién dentro del paquete):**
  - `DiscoveredChartsData` consume `LastFmUserProfileData` y `ChartWindowData`.
  - `EnrichedWeeklyTrackData` consume `WeeklyTrackEntryData` y `TrackMetadataData`.
  - `WeekSyncResultData` consume `WeekSyncStatus` y `EnrichedWeeklyTrackData` (además de `LastFmChart`).
  - `SyncRunSummaryData` consume `SyncTelemetrySnapshotData`.
  - *(Nota: esta ficha se elaboró inspeccionando exclusivamente los 10 archivos de `app/Data/LastFm/`, por lo que consumidores externos en Actions, Clients o Commands se documentan en sus respectivas fichas.)*

---

## 4. Qué problema resuelve frente a v1

- **Elimina arreglos asociativos frágiles y sin contrato:** en lugar de propagar payloads JSON crudos de Last.fm por toda la aplicación, encapsula cada estructura en objetos `final readonly` con tipos estrictos y valores por defecto seguros.
- **Absorbe las inconsistencias de forma de la API de Last.fm en un único punto (`fromApi`):**
  - `LastFmUserProfileData::fromApi` soporta envoltorio `user` opcional, `registered.unixtime` vs `registered.#text` y fallback de username.
  - `WeeklyTrackEntryData::fromApi` unifica `artist.#text` vs `artist` string plano y extrae `@attr.rank`.
  - `TrackMetadataData::fromApi` maneja `toptags.tag` cuando Last.fm devuelve un objeto único asociativo, una lista o un string, además de estandarizar álbumes ausentes con `UNKNOWN_ALBUM` y `TrackMetadataData::unknown()`.
- **Previene colisiones en deduplicación/indexación:** `WeeklyTrackEntryData::lookupKey()` usa separador nulo (`"\0"`) entre artista y pista, evitando ambigüedades de delimitadores visibles (como `:`, `|` o `-`) presentes en nombres de canciones o bandas.
- **Reemplaza banderas mágicas y métricas ad-hoc:** `WeekSyncStatus` tipa los cuatro desenlaces posibles de una semana (`already_synced`, `empty`, `failed`, `synced`) y `SyncTelemetrySnapshotData` / `SyncRunSummaryData` formalizan la observabilidad de llamadas API, cache hits y queries de BD por corrida.
