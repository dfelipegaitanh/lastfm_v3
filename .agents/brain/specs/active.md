# Spec Activa — `lastfm_v3`

- **Rama actual:** `dev` (creada desde `main` @ `a047316`).
- **Estado verificado en verde (QA `PASS` sobre refactor de DTOs):**
  - Refactor de DTOs, Enum y Writer completado y auditado (`QA PASS`, Pint en verde, `32 passed / 240 assertions` en los 5 archivos de test del dominio): `UserProfileData` (`is_numeric` en `registeredAt`), `UserChartWindowsData`, `ChartTrackEntryData` (`?string` en mbids), `EnrichedChartTrackData` (sin `toTableRow()`), `App\Enums\LastFm\ChartSyncStatus`, `ChartSyncResultData`, `SyncRunSummaryData::$totalCharts` y `ChartCatalogWriter`.
  - `lastfm_api_reference.md` podado exclusivamente a los 5 endpoints del proyecto (`track.getInfo`, `user.getInfo`, `user.getRecentTracks`, `user.getWeeklyChartList`, `user.getWeeklyTrackChart`).
  - Código, tests, `README.md`, `docs/ficha-tecnica*` y Brain completamente libres de versionamiento (`SyncWeeklyCharts`, `lastfm:sync-weekly`, `LastFmClient::CACHE_PREFIX = 'lastfm:'`, `tests/Feature/LastFm/*`).
  - Pipeline **`lastfm:sync-weekly`** como única implementación vigente (ADR-0004, contrato `.agents/brain/contracts/lastfm-sync.md`).
  - Migración aditiva `database/migrations/2026_12_04_000001_upgrade_last_fm_catalog_indexes.php` (UNIQUE en álbumes/tracks + índice `(last_fm_artist_id, name)`).
  - `LastFmClient` con caché `lastfm:*`, `Http::pool()`, detección de errores HTTP 200 (`LastFmApiException`), telemetría por instancia y singleton en `LastFmServiceProvider`.
  - Nota de suite global (`php artisan test --compact`): `61 passed`, `3 failed` preexistentes en `SyncWeeklyChartsCommandTest.php` (originados en commit `b14cd915`, registrados en `lessons/gotchas.md`).
- **Pendientes manuales (requieren aprobación del usuario):**
  1. Revisar `php artisan migrate --pretend` y verificar que no haya duplicados previos en `last_fm_albums` / `last_fm_tracks` antes de aplicar `php artisan migrate` en local.
  2. Probar `php artisan lastfm:sync-weekly` contra la API real / BD local.
