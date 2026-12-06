# Migración `2026_12_04_000001_upgrade_last_fm_catalog_indexes`

Archivo: [`database/migrations/2026_12_04_000001_upgrade_last_fm_catalog_indexes.php`](../../database/migrations/2026_12_04_000001_upgrade_last_fm_catalog_indexes.php)

## 1. Propósito

Actualiza los índices del catálogo de Last.fm en las tablas `last_fm_albums` y `last_fm_tracks`, promoviendo índices compuestos no únicos a restricciones `unique` e incorporando un índice auxiliar para búsquedas de tracks por artista y nombre.

## 2. Firmas y Métodos / Propiedades Públicas

Clase anónima que extiende `Illuminate\Database\Migrations\Migration` (`declare(strict_types=1);`), sin propiedades públicas definidas.

- `public function up(): void`
  - En `last_fm_albums`:
    - Elimina el índice `lfm_albums_artist_name_index` (`dropIndex`).
    - Crea el índice único `lfm_albums_artist_name_unique` sobre `['last_fm_artist_id', 'name']` (`unique`).
  - En `last_fm_tracks`:
    - Elimina el índice `lfm_tracks_artist_album_name_index` (`dropIndex`).
    - Crea el índice único `lfm_tracks_artist_album_name_unique` sobre `['last_fm_artist_id', 'last_fm_album_id', 'name']` (`unique`).
    - Crea el índice `lfm_tracks_artist_name_index` sobre `['last_fm_artist_id', 'name']` (`index`).
- `public function down(): void`
  - En `last_fm_tracks`:
    - Elimina `lfm_tracks_artist_album_name_unique` (`dropUnique`) y `lfm_tracks_artist_name_index` (`dropIndex`).
    - Restaura el índice no único `lfm_tracks_artist_album_name_index` sobre `['last_fm_artist_id', 'last_fm_album_id', 'name']` (`index`).
  - En `last_fm_albums`:
    - Elimina `lfm_albums_artist_name_unique` (`dropUnique`).
    - Restaura el índice no único `lfm_albums_artist_name_index` sobre `['last_fm_artist_id', 'name']` (`index`).

## 3. Dependencias

- **Clases y Facades:**
  - `Illuminate\Database\Migrations\Migration`
  - `Illuminate\Database\Schema\Blueprint`
  - `Illuminate\Support\Facades\Schema`
- **Tablas e índices previos requeridos:**
  - `last_fm_albums` con columnas `last_fm_artist_id`, `name` e índice previo `lfm_albums_artist_name_index`.
  - `last_fm_tracks` con columnas `last_fm_artist_id`, `last_fm_album_id`, `name` e índice previo `lfm_tracks_artist_album_name_index`.
- **Consumidores:**
  - El runner de migraciones de Laravel (`migrate` / `migrate:rollback`) y, a nivel de esquema en base de datos, las operaciones de consulta y persistencia sobre `last_fm_albums` y `last_fm_tracks`.

## 4. Qué problema resuelve frente a v1

- **Prevención de duplicados en catálogo a nivel de base de datos:** en el esquema anterior, `lfm_albums_artist_name_index` y `lfm_tracks_artist_album_name_index` eran índices simples no únicos, por lo que no impedían registros duplicados para el mismo `(last_fm_artist_id, name)` en álbumes ni para `(last_fm_artist_id, last_fm_album_id, name)` en tracks; la migración los convierte en índices `unique` (`lfm_albums_artist_name_unique` y `lfm_tracks_artist_album_name_unique`).
- **Cobertura de consultas por artista y nombre de track:** agrega `lfm_tracks_artist_name_index` sobre `['last_fm_artist_id', 'name']` para indexar búsquedas de tracks filtradas por artista y nombre sin depender de `last_fm_album_id` en el prefijo del índice único de 3 columnas.
