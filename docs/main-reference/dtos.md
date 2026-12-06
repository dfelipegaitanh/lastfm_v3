# Referencia Técnica: DTOs de Last.fm en `main`

Documentación extraída directamente de la rama `main` para la capa `App\Data` (`Data`, `LastFmUserData`, `WeeklyChartPeriodData`, `WeeklyTrackData`).

---

## `app/Data/Data.php`

### 1. Propósito
Clase base abstracta e inmutable (`readonly`) para los DTOs del proyecto en `main`. Centraliza la conversión de propiedades de instancia a arreglos asociativos y su serialización JSON estándar.

### 2. Firmas y Métodos / Propiedades Públicas
- **Clase:** `abstract readonly class Data implements Arrayable, JsonSerializable` (`@implements Arrayable<string, mixed>`)
- **Propiedades públicas:** Ninguna definida en la clase base.
- **Métodos públicos:**
  - `final public function jsonSerialize(): array` (`@return array<string, mixed>`)
  - `final public function toArray(): array` (`@return array<string, mixed>`)

### 3. Dependencias
- **Interfaces:** `Illuminate\Contracts\Support\Arrayable`, `JsonSerializable`.
- **Funciones nativas PHP:** `get_object_vars()`, `array_map()`.
- **Tablas / Facades:** Ninguna.

### 4. Errores, Bugs o Falencias detectadas en `main`
- **Serialización parcial en `toArray()`:** Solo convierte a array las propiedades directas que implementan `Arrayable`. Si una subclase tiene un `array` o `Collection` que contiene otros objetos `Data` o enums (`BackedEnum`), esos elementos internos no se transforman recursivamente dentro de `toArray()`.
- **Visibilidad de `get_object_vars($this)`:** Al ejecutarse en el ámbito de la clase padre `Data`, `get_object_vars($this)` omitiría cualquier propiedad `private` que declare una subclase (mitigado hoy únicamente porque todas las propiedades son `public`).
- **Ausencia de contrato común de hidratación:** No define convención ni contrato para fábricas estáticas (`fromApi()`), por lo que cada DTO hijo termina declarando firmas inconsistentes (`array` vs `array|Collection`).

---

## `app/Data/LastFm/LastFmUserData.php`

### 1. Propósito
DTO inmutable que representa el perfil resumido de un usuario de Last.fm (`name`, timestamp Unix de registro y total de reproducciones) hidratado desde la respuesta de la API.

### 2. Firmas y Métodos / Propiedades Públicas
- **Clase:** `final readonly class LastFmUserData extends Data`
- **Propiedades públicas (constructor):**
  - `public string $name`
  - `public int $registeredUnixtime`
  - `public int $playcount = 0`
- **Métodos públicos:**
  - `public static function fromApi(array|Collection $data): self`

### 3. Dependencias
- **Clases:** `App\Data\Data`, `Illuminate\Support\Collection`.
- **Helpers de Laravel:** `data_get()`.
- **Tablas / Facades:** Ninguna.

### 4. Errores, Bugs o Falencias detectadas en `main`
- **Fallbacks silenciosos a datos inválidos:** Si faltan `name` o `registered.unixtime`, `fromApi()` construye silenciosamente el DTO con `''` y `0` (epoch `1970-01-01`) en lugar de validar o fallar explícitamente.
- **Casteo inseguro a `(string)`:** Si el campo `name` llegara como `array` por una respuesta anómala de la API, `(string) data_get(...)` disparará un error en tiempo de ejecución (`Array to string conversion`).
- **Falta de normalización de texto:** A diferencia de `WeeklyTrackData`, no aplica `mb_trim()` sobre `$name`.
- **Acoplamiento implícito al desempaquetado previo y tipado PHPDoc incompleto:** Asume que el consumidor ya extrajo el nodo `'user'` del payload de `user.getInfo` y carece de PHPDoc para la forma esperada de `$data`.

---

## `app/Data/LastFm/WeeklyChartPeriodData.php`

### 1. Propósito
DTO inmutable que encapsula el rango temporal (`from` y `to` en timestamps Unix) de un período de chart semanal devuelto por la API de Last.fm.

### 2. Firmas y Métodos / Propiedades Públicas
- **Clase:** `final readonly class WeeklyChartPeriodData extends Data`
- **Propiedades públicas (constructor):**
  - `public int $from`
  - `public int $to`
- **Métodos públicos:**
  - `public static function fromApi(array $data): self`

### 3. Dependencias
- **Clases:** `App\Data\Data`.
- **Tablas / Facades:** Ninguna.

### 4. Errores, Bugs o Falencias detectadas en `main`
- **Inconsistencia de firma respecto a otros DTOs:** `fromApi(array $data)` solo acepta `array` (no `array|Collection` como `LastFmUserData`), y no utiliza `data_get()` ni define PHPDoc con los tipos de clave esperados.
- **Sin validación de invariantes del rango:** No valida que `from` ni `to` sean mayores a `0` ni que `$from <= $to`; si faltan claves o vienen valores vacíos/corruptos, los coerciona silenciosamente a `0` (o `1` si alguna clave llegara como `array` no vacío por el cast `(int)` de PHP).

---

## `app/Data/LastFm/WeeklyTrackData.php`

### 1. Propósito
DTO inmutable que normaliza una pista de un chart semanal de Last.fm (`artist`, `track`, `album`, MBIDs, `playcount`, `rank` y `tags`), combinando opcionalmente el payload del chart con la respuesta detallada de `track.getInfo`.

### 2. Firmas y Métodos / Propiedades Públicas
- **Clase:** `final readonly class WeeklyTrackData extends Data`
- **Propiedades públicas (constructor):**
  - `public string $artist`
  - `public ?string $artistMbid`
  - `public string $track`
  - `public ?string $trackMbid`
  - `public string $album`
  - `public ?string $albumMbid`
  - `public int $playcount`
  - `public int $rank`
  - `public array $tags = []` (`@var list<string>`)
- **Métodos públicos:**
  - `public static function fromApi(array $track, array|Collection|null $trackInfo = null): self`

### 3. Dependencias
- **Clases:** `App\Data\Data`, `Illuminate\Support\Collection`.
- **Helpers de Laravel:** `data_get()`.
- **Funciones PHP / extensión:** `mb_trim()`, `is_string()`, `is_array()`, `array_values()`, `array_unique()`.
- **Tablas / Facades:** Ninguna.

### 4. Errores, Bugs o Falencias detectadas en `main`
- **Pérdida de datos de álbum y tags cuando `$trackInfo` no es `null` pero viene incompleto:** La rama `if ($trackInfo !== null)` excluye completamente al `else`. Si se pasa un `$trackInfo` vacío (`[]`) o sin bloque `album`/`toptags`, el método ignora los campos `album`, `album_mbid` y `tags` que sí existían en `$track`, sobrescribiéndolos con `'Unknown Album'`, `null` y `[]`.
- **Riesgo de `Array to string conversion` en `$artist` y `$trackName`:** La expresión `data_get($track, 'artist.#text') ?? data_get($track, 'artist.name') ?? data_get($track, 'artist') ?? ''` cae en `data_get($track, 'artist')` si `artist` es un `array` sin `#text` ni `name`; castear ese `array` a `(string)` lanza error fatal/excepción. Además, ni `$artist` ni `$trackName` reciben `mb_trim()` ni validación `is_string()`.
- **Hardcodeo de `'Unknown Album'` en el DTO:** Usa el literal `'Unknown Album'` como valor por defecto en lugar de `null` (`?string`), mezclando ausencia de metadata con un título real y acoplando texto de presentación/UI dentro de la capa de datos.
- **Acoplamiento a múltiples formatos en un único `fromApi()`:** Mezcla el mapeo de respuestas crudas de Last.fm (`artist.#text`, `@attr.rank`, `toptags.tag`) con formatos internos ya aplanados (`track`, `rank`, `album_mbid`, `tags`) y fomenta el flujo acoplado a llamadas previas por pista (`track.getInfo`).
- **Normalización incompleta en `normalizeTags()`:**
  - `array_unique($tags)` distingue mayúsculas/minúsculas (`'Rock'` vs `'rock'`), permitiendo duplicados semánticos.
  - Si `toptags.tag` contiene elementos individuales que son instancias de `Collection` (y no `array`), `is_array($tag)` falla y los descarta silenciosamente.
- **Asimetría de tipos en `fromApi()`:** `$track` solo acepta `array` mientras `$trackInfo` acepta `array|Collection|null`, sin anotaciones PHPDoc de estructura.
