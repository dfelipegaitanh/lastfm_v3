# Spec Activa — `lastfm_v3`

- **Rama actual:** `dev` (creada desde `main` @ `a047316`).
- **Estado verificado en verde (QA `PASS`):**
  - Código, tests, `README.md`, `docs/ficha-tecnica*` y Brain completamente libres de versionamiento (`SyncWeeklyCharts`, `lastfm:sync-weekly`, `LastFmClient::CACHE_PREFIX = 'lastfm:'`, `tests/Feature/LastFm/*`); eliminada documentación histórica anterior en `docs/`.
  - Pipeline **`lastfm:sync-weekly`** como única implementación vigente (ADR-0004, contrato `.agents/brain/contracts/lastfm-sync.md`).
  - Migración aditiva `database/migrations/2026_12_04_000001_upgrade_last_fm_catalog_indexes.php` (UNIQUE en álbumes/tracks + índice `(last_fm_artist_id, name)`).
  - `LastFmClient` con caché `lastfm:*`, `Http::pool()`, detección de errores HTTP 200 (`LastFmApiException`), telemetría por instancia y singleton en `LastFmServiceProvider`.
  - Quality gates en verde (`0` errores): `php artisan test` (**60 tests passed, 480 assertions** — Unit + Feature + Browser), `vendor/bin/pint --dirty --test`, `npx tsc --noEmit`, `npx eslint resources/js`.
- **Pendientes manuales (requieren aprobación del usuario):**
  1. Revisar `php artisan migrate --pretend` y verificar que no haya duplicados previos en `last_fm_albums` / `last_fm_tracks` antes de aplicar `php artisan migrate` en local.
  2. Probar `php artisan lastfm:sync-weekly` contra la API real / BD local.
