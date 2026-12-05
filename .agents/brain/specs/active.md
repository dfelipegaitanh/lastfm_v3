# Spec Activa — `lastfm_v3`

- **Rama actual:** `feat/lastfm-sync-v2` (creada desde `feat/ai-software-factory` @ `f612eee`).
- **Estado verificado en verde (QA `PASS`):**
  - Pipeline paralelo **`lastfm:sync-weekly-v2`** implementado sin eliminar ni modificar el comando/actions/tests v1 (ADR-0004, contrato `.agents/brain/contracts/lastfm-sync-v2.md`).
  - Migración aditiva `database/migrations/2026_12_04_000001_upgrade_last_fm_catalog_indexes.php` (UNIQUE en álbumes/tracks + índice `(last_fm_artist_id, name)`).
  - Capa v2 en `LastFmClient` con caché aislada `lastfm:v2:*`, `Http::pool()`, detección de errores HTTP 200 (`LastFmApiException`), telemetría por instancia y singleton corregido en `LastFmServiceProvider`.
  - Modelos `LastFm*` corregidos (relaciones, FKs explícitas, `synced` boolean cast, `byArtistName` scope, `last_fm_chart_id` fillable).
  - Quality gates en verde (`0` errores): `php artisan test` (**84 tests passed, 615 assertions** — 42 existentes intactos + 42 nuevos v2), `vendor/bin/pint --dirty --test`.
- **Pendientes manuales (requieren aprobación del usuario):**
  1. Revisar `php artisan migrate --pretend` y verificar que no haya duplicados previos en `last_fm_albums` / `last_fm_tracks` antes de aplicar `php artisan migrate` en local.
  2. Probar `php artisan lastfm:sync-weekly-v2` contra la API real / BD local (o agregar test de paridad v1 vs v2 en BD antes de hacer commit).
