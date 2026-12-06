# Spec Activa — `lastfm_v3`

- **Rama actual:** `refactor/remove-lastfm-v1` (creada desde `feat/lastfm-sync-v2`).
- **Estado verificado en verde (QA `PASS`):**
  - Pipeline legacy v1 eliminada por completo (`LastFmSyncWeekly`, `FetchWeeklyTracksAction`, `PersistWeeklyChartAction`, `App\Facades\LastFm`, métodos v1 en `LastFmClient`, 4 suites de test v1 y limpieza de `LastFmTestHelper` + `LastFmChartModelTest`).
  - Pipeline **`lastfm:sync-weekly-v2`** como única implementación vigente (ADR-0004, contrato `.agents/brain/contracts/lastfm-sync-v2.md`).
  - Migración aditiva `database/migrations/2026_12_04_000001_upgrade_last_fm_catalog_indexes.php` (UNIQUE en álbumes/tracks + índice `(last_fm_artist_id, name)`).
  - Capa v2 en `LastFmClient` con caché aislada `lastfm:v2:*`, `Http::pool()`, detección de errores HTTP 200 (`LastFmApiException`), telemetría por instancia y singleton corregido en `LastFmServiceProvider`.
  - Modelos `LastFm*` corregidos (relaciones, FKs explícitas, `synced` boolean cast, `byArtistName` scope, `last_fm_chart_id` fillable).
  - Quality gates en verde (`0` errores): `php artisan test` (**60 tests passed, 481 assertions** — Unit + Feature + Browser), `vendor/bin/pint --dirty --test`, `npx tsc --noEmit`, `npx eslint resources/js`.
- **Pendientes manuales (requieren aprobación del usuario):**
  1. Revisar `php artisan migrate --pretend` y verificar que no haya duplicados previos en `last_fm_albums` / `last_fm_tracks` antes de aplicar `php artisan migrate` en local.
  2. Probar `php artisan lastfm:sync-weekly-v2` contra la API real / BD local.
