# Referencia Técnica de la API de Last.fm (v2.0)

Documentación técnica acotada exclusivamente a los métodos utilizados por `lastfm_v3` y las reglas de transporte JSON de Last.fm (`https://www.last.fm/api/intro`).

---

## 1. Transporte y Reglas de Uso

- **Endpoint Raíz:** `http://ws.audioscrobbler.com/2.0/` *(o `https://ws.audioscrobbler.com/2.0/`)*.
- **Verbo HTTP:** `GET` con parámetros en query string (RFC 3986, UTF-8).
- **Parámetros globales:**
  - `method` *(Requerido)*: nombre del método (`package.method`).
  - `api_key` *(Requerido)*: clave de aplicación de 32 caracteres.
  - `format=json` *(Requerido en `LastFmClient`)*: devuelve JSON en lugar de XML.
- **Reglas operativas:**
  - Usar caché local para evitar ráfagas continuas de llamadas por cada carga de página.
  - Uso estándar no comercial (límite de almacenamiento de referencia: 100 MB).

---

## 2. Reglas de Traducción XML → JSON (`format=json`)

1. **Atributos XML (`@attr`):** Se agrupan bajo la clave `"@attr"` (ej. `"@attr": { "rank": "1" }`).
2. **Nodos de texto con atributos (`#text`):** Cuando un nodo tiene texto y atributos (ej. `<artist mbid="...">Radiohead</artist>`), el texto va en `"#text"` y los atributos como claves hermanas.
3. **Escalares como `string`:** Conteos y timestamps (`playcount`, `rank`, `unixtime`, `from`, `to`, `uts`, `duration`) llegan como `string` en JSON → castear explícitamente a `int`.
4. **Objeto único vs lista:** Cuando una lista tiene un solo elemento (ej. un único `<track>`, `<chart>` o `<tag>`), Last.fm puede devolver un objeto asociativo en vez de un array de 1 elemento. Normalizar siempre antes de iterar.
5. **Errores en HTTP 200:** Last.fm puede responder HTTP `200` con `{"error": <int>, "message": "<string>"}`.

---

## 3. Métodos de la API en Uso

### 1. `track.getInfo`
Obtiene los metadatos de una canción usando artista + nombre de pista (o `mbid`).
- **Parámetros:**
  - `track` *(Requerido salvo `mbid`)*: Nombre de la canción.
  - `artist` *(Requerido salvo `mbid`)*: Nombre del artista.
  - `mbid` *(Opcional)*: MusicBrainz ID de la pista.
  - `autocorrect` *(Opcional, `0|1`)*: Corrige nombres de artista y canción mal escritos.
  - `api_key` *(Requerido)*.
- **Respuesta (`dataKey`: `track`):**
  - `name`, `mbid`, `url`, `duration` (en **milisegundos**), `listeners`, `playcount`.
  - `artist`: `{"name": "...", "mbid": "...", "url": "..."}`.
  - `album` *(si existe)*: `{"artist": "...", "title": "...", "mbid": "...", "url": "...", "image": [...], "@attr": {"position": "..."}}`.
  - `toptags.tag`: Array (u objeto único) de tags con `name` y `url`.

---

### 2. `user.getInfo`
Obtiene la información del perfil de un usuario.
- **Parámetros:**
  - `user` *(Requerido sin auth)*: Nombre de usuario de Last.fm.
  - `api_key` *(Requerido)*.
- **Respuesta (`dataKey`: `user`):**
  - `name`, `realname`, `url`, `image[]`, `country`, `age`, `gender`, `subscriber`, `playcount`, `artist_count`, `track_count`, `album_count`, `playlists`, `bootstrap`.
  - `registered`: `{"unixtime": "<timestamp>", "#text": "<timestamp o fecha>"}`.

---

### 3. `user.getRecentTracks`
Obtiene la lista paginada de scrobbles recientes de un usuario (soporta rango `from` / `to`).
- **Parámetros:**
  - `user` *(Requerido)*: Nombre de usuario de Last.fm.
  - `limit` *(Opcional)*: Resultados por página (por defecto `50`, **máximo `200`**).
  - `page` *(Opcional)*: Número de página (por defecto `1`).
  - `from` *(Opcional)*: Timestamp UNIX inicial (UTC).
  - `to` *(Opcional)*: Timestamp UNIX final (UTC).
  - `extended` *(Opcional, `0|1`)*: Si es `1`, incluye `artist.name` y `loved`; si es `0`, `artist` trae `#text` y `mbid`.
  - `api_key` *(Requerido)*.
- **Respuesta (`dataKey`: `recenttracks` o `recenttracks.track`):**
  - `@attr`: `user`, `page`, `perPage`, `totalPages`, `total`.
  - `track`: Array de scrobbles individuales:
    - `@attr.nowplaying`: `"true"` únicamente en la pista reproduciéndose en vivo (no trae nodo `date`).
    - `name`, `mbid`, `url`, `streamable`, `image[]`.
    - `album`: `{"mbid": "...", "#text": "..."}`.
    - `date` *(ausente si `nowplaying`)*: `{"uts": "<timestamp>", "#text": "..."}`.
    - `artist`: `{"mbid": "...", "#text": "..."}` (con `extended=0`) o `{"url": "...", "name": "...", "image": [...], "mbid": "..."}` (con `extended=1`).

---

### 4. `user.getWeeklyChartList`
Obtiene la lista de ventanas de tiempo (`from` y `to`) de charts semanales disponibles para un usuario.
- **Parámetros:**
  - `user` *(Requerido)*: Nombre de usuario de Last.fm.
  - `api_key` *(Requerido)*.
- **Respuesta (`dataKey`: `weeklychartlist.chart`):**
  - `@attr.user`: Nombre del usuario.
  - `chart`: Array (u objeto único) con `"from"` y `"to"` en timestamps UNIX.

---

### 5. `user.getWeeklyTrackChart`
Obtiene el ranking semanal de canciones de un usuario para un rango `from` / `to` de `user.getWeeklyChartList`.
- **Parámetros:**
  - `user` *(Requerido)*: Nombre de usuario de Last.fm.
  - `from` *(Opcional)*: Timestamp UNIX de inicio.
  - `to` *(Opcional)*: Timestamp UNIX de fin.
  - `api_key` *(Requerido)*.
- **Respuesta (`dataKey`: `weeklytrackchart` o `weeklytrackchart.track`):**
  - `@attr`: `{"user": "...", "from": "...", "to": "..."}`.
  - `track`: Array (u objeto único) con:
    - `@attr.rank`: Posición en el ranking (`"1"`, `"2"`, ...).
    - `artist`: `{"mbid": "...", "#text": "Nombre del artista"}`.
    - `name`: Nombre de la canción.
    - `mbid`: MusicBrainz ID de la canción.
    - `playcount`: Reproducciones en esa semana.
    - `image[]`, `url`.
